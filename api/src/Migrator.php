<?php

declare(strict_types=1);

namespace RpPay;

/** Uma migração deu erro. [applied] são as aplicadas antes dela nesta execução. */
final class MigrationFailed extends \RuntimeException
{
    /** @param list<string> $applied */
    public function __construct(
        public readonly string $migration,
        public readonly array $applied,
        \Throwable $previous,
    ) {
        parent::__construct("Migração $migration falhou", 0, $previous);
    }
}

/**
 * Aplica, em ordem, os arquivos `NNNN_descricao.sql` de [dir] que ainda não
 * estão em `schema_migrations`.
 *
 * Cada arquivo é dividido em comandos e executado comando a comando; só depois
 * do último ele é registrado. No primeiro erro, para: os seguintes não rodam.
 * No MySQL, DDL (CREATE, ALTER...) faz commit implícito, então um arquivo que
 * falha no meio pode deixar os comandos anteriores aplicados. Por isso as
 * migrações são só aditivas e idempotentes (IF NOT EXISTS...): rodar de novo,
 * depois de corrigir, é seguro.
 */
final class Migrator
{
    private const FILE_PATTERN = '/^\d{4}_[a-z0-9_]+\.sql$/';
    /** Evita duas execuções ao mesmo tempo (deploy e curl manual, por exemplo). */
    private const LOCK_NAME = 'rppay_migrations';

    public function __construct(
        private readonly \PDO $db,
        private readonly string $dir,
        private readonly int $lockTimeoutSeconds = 10,
    ) {
    }

    /**
     * Aplica as pendentes e devolve os nomes das que aplicou.
     *
     * @return list<string>
     * @throws MigrationFailed
     */
    public function migrate(): array
    {
        $lock = $this->db->prepare('SELECT GET_LOCK(?, ?)');
        $lock->execute([self::LOCK_NAME, $this->lockTimeoutSeconds]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new HttpException(409, 'Outra migração está em andamento');
        }
        try {
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(255) NOT NULL,
                    applied_at DATETIME NOT NULL,
                    PRIMARY KEY (version)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            );
            $applied = [];
            foreach ($this->pending() as $file) {
                try {
                    foreach (self::statements((string) file_get_contents("$this->dir/$file")) as $sql) {
                        $this->db->exec($sql);
                    }
                    $this->db->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, UTC_TIMESTAMP())')
                        ->execute([$file]);
                } catch (\Throwable $e) {
                    throw new MigrationFailed($file, $applied, $e);
                }
                $applied[] = $file;
            }
            return $applied;
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK_NAME]);
        }
    }

    /**
     * Arquivos ainda não aplicados, em ordem. Precisa da tabela
     * schema_migrations.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        $done = array_flip($this->db->query('SELECT version FROM schema_migrations')->fetchAll(\PDO::FETCH_COLUMN));
        return array_values(array_filter($this->files(), fn ($file) => !isset($done[$file])));
    }

    /**
     * Arquivos de migração de [dir], em ordem. Um .sql fora do padrão ou dois
     * com o mesmo número são erro: ficariam fora da ordem sem ninguém notar.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = array_map('basename', glob("$this->dir/*.sql") ?: []);
        sort($files, SORT_STRING);
        $numbers = [];
        foreach ($files as $file) {
            if (!preg_match(self::FILE_PATTERN, $file)) {
                throw new \RuntimeException("Nome de migração fora do padrão NNNN_descricao.sql: $file");
            }
            $number = substr($file, 0, 4);
            if (isset($numbers[$number])) {
                throw new \RuntimeException("Duas migrações com o número $number");
            }
            $numbers[$number] = true;
        }
        return $files;
    }

    /**
     * Divide um script SQL nos `;` que estão fora de strings, identificadores
     * entre crases e comentários (`-- `, `#` e `/* *\/`). Comandos vazios ou só
     * com comentários são descartados. Não entende DELIMITER: nada de
     * procedures nem triggers nas migrações.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $statements = [];
        $start = 0;
        $hasCode = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($char === "'" || $char === '"' || $char === '`') {
                $hasCode = true;
                for ($i++; $i < $length && $sql[$i] !== $char; $i++) {
                    if ($sql[$i] === '\\' && $char !== '`') {
                        $i++;
                    }
                }
                // Aspas dobradas ('it''s') fecham e reabrem: o loop externo
                // vê a segunda e entra de novo na string.
            } elseif ($char === '#' || ($char === '-' && $next === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true))) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
            } elseif ($char === ';') {
                if ($hasCode) {
                    $statements[] = trim(substr($sql, $start, $i - $start));
                }
                $start = $i + 1;
                $hasCode = false;
            } elseif (!ctype_space($char)) {
                $hasCode = true;
            }
        }
        if ($hasCode) {
            $statements[] = trim(substr($sql, $start));
        }
        return $statements;
    }
}

/**
 * POST /admin/migrate: chamada pelo deploy (servidor a servidor), com
 * `Authorization: Bearer <migration_token>`. Sem o token na configuração, a
 * rota não existe (404).
 */
final class Migrations
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly Auth $auth,
        private readonly ?string $token,
    ) {
    }

    public function migrate(Request $request): Response
    {
        if ($this->token === null || $this->token === '') {
            throw new HttpException(404, 'Rota não encontrada');
        }
        // Mesmo limite (e mesma contagem) por IP do login do admin.
        if ($this->beforeLoginAttempts(fn () => $this->auth->ipBlocked($request->ip), false)) {
            throw new HttpException(429, 'Muitas tentativas. Tente novamente mais tarde.');
        }
        if (!hash_equals($this->token, $request->bearerToken() ?? '')) {
            $this->beforeLoginAttempts(fn () => $this->auth->registerIpFailure($request->ip), null);
            throw new HttpException(401, 'Token de migração inválido');
        }

        try {
            $applied = $this->migrator->migrate();
        } catch (MigrationFailed $e) {
            // O erro do banco só vai para o log; a resposta diz só o arquivo.
            error_log('[rppay_api] ' . $e->getMessage() . ': ' . $e->getPrevious());
            return Response::json([
                'error' => 'Falha ao aplicar a migração',
                'failed' => $e->migration,
                'applied' => $e->applied,
            ], 500);
        }
        return Response::json(['applied' => $applied, 'pending' => $this->migrator->pending()]);
    }

    /**
     * Roda [action] e, se a tabela login_attempts ainda não existe (banco
     * novo, antes da 0002), devolve [default]: sem isso a primeira migração
     * de um banco vazio nunca rodaria. Nesse caso o limite por IP não vale.
     */
    private function beforeLoginAttempts(callable $action, mixed $default): mixed
    {
        try {
            return $action();
        } catch (\PDOException $e) {
            if ($e->getCode() === '42S02') {
                return $default;
            }
            throw $e;
        }
    }
}
