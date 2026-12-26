<?php

declare(strict_types=1);

namespace RpPay;

/**
 * CRUD de uma tabela ordenada por `position`, com flag `active`. Cada
 * subclasse define as colunas, a validação e o formato JSON.
 */
abstract class Resource
{
    public function __construct(protected readonly \PDO $db)
    {
    }

    abstract protected function table(): string;

    /**
     * Valida o corpo de criação/edição e devolve as colunas a gravar
     * (sem id, position e active). Lança HttpException 422 com os erros.
     *
     * @return array<string, mixed>
     */
    abstract protected function validate(array $data): array;

    /** Formato público (o que o app lê): sem id, position e active. */
    abstract protected function toPublic(array $row): array;

    /** Formato do admin: o público mais id, position e active. */
    protected function toAdmin(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            ...$this->toPublic($row),
            'position' => (int) $row['position'],
            'active' => (bool) $row['active'],
        ];
    }

    /** GET público: só itens ativos, na ordem. */
    public function listPublic(Request $request): Response
    {
        $rows = $this->db->query(
            "SELECT * FROM {$this->table()} WHERE active = 1 ORDER BY position, id",
        )->fetchAll();
        return Response::json(array_map($this->toPublic(...), $rows));
    }

    public function listAdmin(Request $request): Response
    {
        $rows = $this->db->query("SELECT * FROM {$this->table()} ORDER BY position, id")->fetchAll();
        return Response::json(array_map($this->toAdmin(...), $rows));
    }

    /** Cria no fim da lista. */
    public function create(Request $request): Response
    {
        $data = $request->json();
        $columns = $this->validate($data);
        $columns['active'] = $this->activeFlag($data, true);
        $columns['position'] = (int) $this->db
            ->query("SELECT COALESCE(MAX(position) + 1, 0) FROM {$this->table()}")
            ->fetchColumn();

        $names = array_keys($columns);
        $this->db->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table(),
            implode(', ', $names),
            implode(', ', array_fill(0, count($names), '?')),
        ))->execute(array_values($columns));

        return Response::json($this->find((int) $this->db->lastInsertId()), 201);
    }

    /** Substitui os campos do item (PUT): o corpo deve vir completo. */
    public function update(Request $request, int $id): Response
    {
        $current = $this->find($id);
        $data = $request->json();
        $columns = $this->validate($data);
        $columns['active'] = $this->activeFlag($data, $current['active']);

        $sets = implode(', ', array_map(fn ($name) => "$name = ?", array_keys($columns)));
        $this->db->prepare("UPDATE {$this->table()} SET $sets WHERE id = ?")
            ->execute([...array_values($columns), $id]);

        return Response::json($this->find($id));
    }

    public function delete(Request $request, int $id): Response
    {
        $this->find($id);
        $this->db->prepare("DELETE FROM {$this->table()} WHERE id = ?")->execute([$id]);
        return Response::noContent();
    }

    /**
     * Reordena: o corpo `{"ids": [...]}` deve trazer todos os ids da tabela,
     * cada um uma vez, na nova ordem.
     */
    public function reorder(Request $request): Response
    {
        $ids = $request->json()['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_int') !== $ids) {
            throw new HttpException(422, 'Envie "ids" como uma lista de números');
        }
        $existing = array_map('intval', $this->db
            ->query("SELECT id FROM {$this->table()}")
            ->fetchAll(\PDO::FETCH_COLUMN));
        $sortedIds = $ids;
        sort($sortedIds);
        sort($existing);
        if ($sortedIds !== $existing) {
            throw new HttpException(422, 'A lista deve conter todos os itens, sem repetição');
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("UPDATE {$this->table()} SET position = ? WHERE id = ?");
            foreach ($ids as $position => $id) {
                $stmt->execute([$position, $id]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $this->listAdmin($request);
    }

    /** @return array<string, mixed> no formato do admin; 404 se não existir. */
    private function find(int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM {$this->table()} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'Item não encontrado');
        }
        return $this->toAdmin($row);
    }

    private function activeFlag(array $data, bool $default): int
    {
        $active = $data['active'] ?? $default;
        if (!is_bool($active)) {
            throw new HttpException(422, 'Dados inválidos', ['active' => 'Deve ser true ou false']);
        }
        return (int) $active;
    }
}

/** Acumula erros de validação por campo e lança um único 422 no fim. */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    public function __construct(private readonly array $data)
    {
    }

    /** Valor de uma lista fixa de opções (obrigatório). */
    public function enum(string $field, array $options): ?string
    {
        $value = $this->data[$field] ?? null;
        if (!is_string($value) || !in_array($value, $options, true)) {
            $this->errors[$field] = 'Use um destes valores: ' . implode(', ', $options);
            return null;
        }
        return $value;
    }

    /** Texto obrigatório, sem espaços nas pontas, de 1 a [max] caracteres. */
    public function text(string $field, int $max): ?string
    {
        $value = $this->data[$field] ?? null;
        $value = is_string($value) ? trim($value) : null;
        if ($value === null || $value === '' || mb_strlen($value) > $max) {
            $this->errors[$field] = "Obrigatório, até $max caracteres";
            return null;
        }
        return $value;
    }

    /** Identificador: letras minúsculas, números e `_` (ícones, rotas). */
    public function identifier(string $field, int $max): ?string
    {
        $value = $this->data[$field] ?? null;
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_]{0,' . ($max - 1) . '}$/', $value)) {
            $this->errors[$field] = 'Use letras minúsculas, números e _ (ex.: credit_card)';
            return null;
        }
        return $value;
    }

    /**
     * Url http(s) absoluta. Aceita marcadores `{user.campo}`, que o app troca
     * pelos dados do usuário.
     */
    public function url(string $field): ?string
    {
        $value = $this->data[$field] ?? null;
        $check = is_string($value) ? preg_replace('/\{[\w.]+\}/', 'x', $value) : null;
        if (
            !is_string($value) || mb_strlen($value) > 500 ||
            filter_var($check, FILTER_VALIDATE_URL) === false ||
            !preg_match('#^https?://#i', $value)
        ) {
            $this->errors[$field] = 'Informe uma url http(s) válida, até 500 caracteres';
            return null;
        }
        return $value;
    }

    /**
     * Url aberta na webview do app: como [url], mas só https e só de um host
     * de [WebViewHosts::ALLOWED]. Sem isso o item seria salvo e o app se
     * recusaria a abrir a página.
     */
    public function webviewUrl(string $field): ?string
    {
        $value = $this->url($field);
        if ($value === null) {
            return null;
        }
        $check = (string) preg_replace('/\{[\w.]+\}/', 'x', $value);
        $scheme = strtolower((string) parse_url($check, PHP_URL_SCHEME));
        $host = (string) parse_url($value, PHP_URL_HOST);
        if ($scheme !== 'https' || str_contains($host, '{') || !WebViewHosts::allows($host)) {
            $this->errors[$field] = 'A webview do app só abre urls https destes domínios: '
                . implode(', ', WebViewHosts::ALLOWED);
            return null;
        }
        return $value;
    }

    /** Cor opcional em #RRGGBB, devolvida em maiúsculas. */
    public function color(string $field): ?string
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
            $this->errors[$field] = 'Use o formato #RRGGBB';
            return null;
        }
        return strtoupper($value);
    }

    public function check(): void
    {
        if ($this->errors !== []) {
            throw new HttpException(422, 'Dados inválidos', $this->errors);
        }
    }
}

/** Hosts que a webview do app abre. */
final class WebViewHosts
{
    /**
     * Manter igual a `WebViewConstants.allowedHosts` do app
     * (rppay: lib/core/constants/web_view_constants.dart), com a mesma regra:
     * host exato, ou `*.` para qualquer subdomínio (sem o domínio puro).
     */
    public const ALLOWED = ['webview.ronipaschoal.com.br'];

    public static function allows(string $host): bool
    {
        $host = strtolower($host);
        foreach (self::ALLOWED as $pattern) {
            $pattern = strtolower($pattern);
            $ok = str_starts_with($pattern, '*.')
                ? str_ends_with($host, substr($pattern, 1))
                : $host === $pattern;
            if ($ok) {
                return true;
            }
        }
        return false;
    }
}
