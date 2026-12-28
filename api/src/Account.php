<?php

declare(strict_types=1);

namespace RpPay;

/**
 * Saldo, extrato, depósito e Pix das contas do app (token do app).
 *
 * Valores sempre em centavos inteiros. Toda mudança de saldo acontece numa
 * transação do banco que trava a linha da conta (SELECT ... FOR UPDATE) e
 * grava a linha do extrato junto, então duas requisições ao mesmo tempo
 * nunca deixam o saldo negativo nem aplicam a mesma operação duas vezes.
 *
 * Depósito e Pix exigem o header Idempotency-Key (o app manda um UUID por
 * tentativa): repetir a requisição com a mesma chave devolve a transação
 * original, sem mexer no saldo de novo.
 *
 * O Pix é simulado: aceita qualquer chave válida e só debita quem envia
 * (ninguém recebe, nem quando a chave é de outro usuário).
 */
final class Accounts
{
    /** Limite por depósito e por Pix: R$ 10.000,00. */
    public const MAX_AMOUNT_CENTS = 1_000_000;
    private const MAX_DESCRIPTION_LENGTH = 140;
    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE = 50;
    /** Senhas erradas seguidas no Pix antes do bloqueio, e por quanto tempo. */
    private const MAX_PASSWORD_FAILURES = 5;
    private const PASSWORD_LOCK_MINUTES = 15;

    public function __construct(private readonly \PDO $db, private readonly AppAuth $auth)
    {
    }

    /** GET /account: {balanceCents}. */
    public function show(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        $this->ensureAccount($user['id']);
        $stmt = $this->db->prepare('SELECT balance_cents FROM accounts WHERE user_id = ?');
        $stmt->execute([$user['id']]);
        return Response::json(['balanceCents' => (int) $stmt->fetchColumn()]);
    }

    /**
     * GET /account/transactions?limit=&before=: as mais novas primeiro.
     * [before] é o id da última transação da página anterior; `nextBefore`
     * é null quando não há mais páginas.
     */
    public function transactions(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        $errors = [];
        $limit = $this->queryInt($errors, $request, 'limit', 1, self::MAX_PAGE_SIZE) ?? self::DEFAULT_PAGE_SIZE;
        $before = $this->queryInt($errors, $request, 'before', 1, PHP_INT_MAX);
        if ($errors !== []) {
            throw new HttpException(422, 'Dados inválidos', $errors);
        }

        // Um a mais para saber se há outra página. LIMIT não aceita
        // parâmetro com prepares nativos em todo servidor: vai como inteiro.
        $sql = 'SELECT * FROM account_transactions WHERE user_id = ?'
            . ($before !== null ? ' AND id < ?' : '')
            . ' ORDER BY id DESC LIMIT ' . ($limit + 1);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($before !== null ? [$user['id'], $before] : [$user['id']]);
        $rows = $stmt->fetchAll();

        $hasMore = count($rows) > $limit;
        $items = array_map($this->toJson(...), array_slice($rows, 0, $limit));
        return Response::json([
            'items' => $items,
            'nextBefore' => $hasMore ? $items[count($items) - 1]['id'] : null,
        ]);
    }

    /** GET /account/transactions/{id}: só as do próprio usuário (senão 404). */
    public function transaction(Request $request, int $id): Response
    {
        $user = $this->auth->requireUser($request);
        $row = $this->findTransaction($user['id'], 'id = ?', $id);
        if ($row === null) {
            throw new HttpException(404, 'Transação não encontrada');
        }
        return Response::json($this->toJson($row));
    }

    /** POST /account/deposits {amountCents}: 201 com a transação. */
    public function deposit(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        $data = $request->json();
        $idempotencyKey = $this->idempotencyKey($request);
        $errors = [];
        $amount = $this->validAmount($errors, $data['amountCents'] ?? null);
        if ($errors !== []) {
            throw new HttpException(422, 'Dados inválidos', $errors);
        }

        return $this->apply($user['id'], $idempotencyKey, [
            'type' => 'deposit',
            'amount' => $amount,
        ]);
    }

    /**
     * POST /pix/payments {amountCents, key, keyType?, description?, password}:
     * 201 com a transação. Senha errada dá 403 (não 401: a sessão continua
     * válida) e 5 seguidas bloqueiam o Pix da conta por 15 minutos (429).
     */
    public function pix(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        $data = $request->json();
        $idempotencyKey = $this->idempotencyKey($request);
        $errors = [];
        $amount = $this->validAmount($errors, $data['amountCents'] ?? null);
        $key = PixKeys::validate($errors, $data['key'] ?? null, $data['keyType'] ?? null);
        $description = $this->validDescription($errors, $data['description'] ?? null);
        $password = $data['password'] ?? null;
        if (!is_string($password) || $password === '') {
            $errors['password'] = 'Informe a senha';
        }
        if ($errors !== []) {
            throw new HttpException(422, 'Dados inválidos', $errors);
        }

        $this->ensureAccount($user['id']);
        $this->verifyPassword($user['id'], $password);

        return $this->apply($user['id'], $idempotencyKey, [
            'type' => 'pix_out',
            'amount' => $amount,
            'key' => $key['key'],
            'keyType' => $key['type'],
            'description' => $description,
        ]);
    }

    /**
     * Aplica um depósito ou Pix numa transação do banco: trava a conta,
     * devolve a transação original se a Idempotency-Key já foi usada, confere
     * o saldo, atualiza e grava o extrato.
     *
     * @param array{type: string, amount: int, key?: string, keyType?: string, description?: ?string} $operation
     */
    private function apply(int $userId, string $idempotencyKey, array $operation): Response
    {
        $this->ensureAccount($userId);
        $requestHash = hash('sha256', json_encode($operation));
        $this->db->beginTransaction();
        try {
            // Trava a conta até o commit: outra requisição do mesmo usuário
            // espera aqui, e então já vê o saldo novo.
            $stmt = $this->db->prepare('SELECT balance_cents FROM accounts WHERE user_id = ? FOR UPDATE');
            $stmt->execute([$userId]);
            $balance = (int) $stmt->fetchColumn();

            // Com a conta travada, duas repetições ao mesmo tempo não passam
            // as duas por aqui.
            $previous = $this->findTransaction($userId, 'idempotency_key = ?', $idempotencyKey);
            if ($previous !== null) {
                $this->db->commit();
                if (!hash_equals($previous['request_hash'], $requestHash)) {
                    throw new HttpException(422, 'Idempotency-Key já usada em outra operação');
                }
                $replay = Response::json($this->toJson($previous), 201);
                $replay->headers['Idempotent-Replayed'] = 'true';
                return $replay;
            }

            $newBalance = $operation['type'] === 'deposit'
                ? $balance + $operation['amount']
                : $balance - $operation['amount'];
            if ($newBalance < 0) {
                throw new HttpException(422, 'Saldo insuficiente', ['amountCents' => 'Saldo insuficiente']);
            }

            $this->db->prepare('UPDATE accounts SET balance_cents = ? WHERE user_id = ?')
                ->execute([$newBalance, $userId]);
            $this->db->prepare(
                'INSERT INTO account_transactions
                    (user_id, type, amount_cents, balance_after_cents, pix_key, pix_key_type,
                     description, idempotency_key, request_hash, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            )->execute([
                $userId, $operation['type'], $operation['amount'], $newBalance,
                $operation['key'] ?? null, $operation['keyType'] ?? null, $operation['description'] ?? null,
                $idempotencyKey, $requestHash,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return Response::json($this->toJson($this->findTransaction($userId, 'id = ?', $id)), 201);
    }

    /**
     * DELETE /auth/me {password}: exclui a conta do usuário do app e todos
     * os dados dele (saldo, extrato com as chaves de idempotência, bloqueios
     * do Pix e sessões) numa transação só; 204.
     *
     * A senha é conferida como no Pix e divide o mesmo contador: errar dá
     * 403 e a 5ª errada seguida bloqueia Pix e exclusão por 15 minutos (429),
     * então um token roubado não ganha tentativas extras.
     */
    public function deleteUser(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        $password = $request->json()['password'] ?? null;
        if (!is_string($password) || $password === '') {
            throw new HttpException(422, 'Dados inválidos', ['password' => 'Informe a senha']);
        }
        $this->ensureAccount($user['id']);
        $this->verifyPassword($user['id'], $password);

        $this->db->beginTransaction();
        try {
            // Trava a conta: um Pix ou depósito em andamento termina antes.
            $this->db->prepare('SELECT user_id FROM accounts WHERE user_id = ? FOR UPDATE')
                ->execute([$user['id']]);
            // As chaves estrangeiras já apagam em cascata; aqui fica explícito.
            foreach (['account_transactions', 'accounts', 'app_user_tokens'] as $table) {
                $this->db->prepare("DELETE FROM $table WHERE user_id = ?")->execute([$user['id']]);
            }
            $this->db->prepare('DELETE FROM app_users WHERE id = ?')->execute([$user['id']]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return Response::noContent();
    }

    /** Cria a conta (saldo zero) se o usuário ainda não tem. */
    private function ensureAccount(int $userId): void
    {
        $this->db->prepare('INSERT IGNORE INTO accounts (user_id) VALUES (?)')->execute([$userId]);
    }

    /**
     * Confere a senha da conta para confirmar o Pix (ou a exclusão da conta).
     * Errar conta por usuário; a 5ª seguida bloqueia o Pix e a exclusão por
     * 15 minutos. Acertar zera o contador.
     */
    private function verifyPassword(int $userId, string $password): void
    {
        $stmt = $this->db->prepare(
            'SELECT u.password_hash, a.pix_locked_until > UTC_TIMESTAMP() AS locked
             FROM app_users u JOIN accounts a ON a.user_id = u.id WHERE u.id = ?',
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if ($row['locked']) {
            throw new HttpException(429, 'Muitas tentativas de senha. Tente novamente em '
                . self::PASSWORD_LOCK_MINUTES . ' minutos.');
        }
        if (!password_verify($password, $row['password_hash'])) {
            // Numa instrução só (atômica). O MySQL avalia o SET da esquerda
            // para a direita: o IF do bloqueio ainda vê o contador antigo.
            $max = self::MAX_PASSWORD_FAILURES;
            $this->db->prepare(
                "UPDATE accounts SET
                    pix_locked_until = IF(pix_failed_attempts + 1 >= $max,
                        UTC_TIMESTAMP() + INTERVAL " . self::PASSWORD_LOCK_MINUTES . " MINUTE, pix_locked_until),
                    pix_failed_attempts = IF(pix_failed_attempts + 1 >= $max, 0, pix_failed_attempts + 1)
                 WHERE user_id = ?",
            )->execute([$userId]);
            throw new HttpException(403, 'Senha incorreta', ['password' => 'Senha incorreta']);
        }
        $this->db->prepare('UPDATE accounts SET pix_failed_attempts = 0, pix_locked_until = NULL WHERE user_id = ?')
            ->execute([$userId]);
    }

    /** Header Idempotency-Key obrigatório: 1 a 64 letras, números, - ou _. */
    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->header('idempotency-key'));
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key)) {
            throw new HttpException(400, 'Envie o header Idempotency-Key (um UUID por operação)');
        }
        return $key;
    }

    /** Inteiro de centavos entre 1 e o limite. Não aceita float nem texto. */
    private function validAmount(array &$errors, mixed $amount): int
    {
        if (!is_int($amount) || $amount <= 0) {
            $errors['amountCents'] = 'Informe um valor maior que zero, em centavos';
            return 0;
        }
        if ($amount > self::MAX_AMOUNT_CENTS) {
            $errors['amountCents'] = 'O valor máximo por operação é R$ 10.000,00';
        }
        return $amount;
    }

    private function validDescription(array &$errors, mixed $description): ?string
    {
        if ($description === null) {
            return null;
        }
        $description = is_string($description) ? trim(preg_replace('/\s+/u', ' ', $description) ?? '') : null;
        if ($description === null || mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH
            || preg_match('/\p{C}/u', $description)) {
            $errors['description'] = 'A descrição deve ter no máximo ' . self::MAX_DESCRIPTION_LENGTH . ' caracteres';
            return null;
        }
        return $description === '' ? null : $description;
    }

    /** Parâmetro inteiro da query entre [min] e [max]; null se ausente. */
    private function queryInt(array &$errors, Request $request, string $name, int $min, int $max): ?int
    {
        $value = $request->query($name);
        if ($value === null) {
            return null;
        }
        if (!preg_match('/^\d{1,18}$/', $value) || (int) $value < $min || (int) $value > $max) {
            $errors[$name] = "Informe um número de $min a " . ($max === PHP_INT_MAX ? '...' : $max);
            return null;
        }
        return (int) $value;
    }

    /** @return array<string, mixed>|null */
    private function findTransaction(int $userId, string $where, int|string $value): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM account_transactions WHERE user_id = ? AND $where");
        $stmt->execute([$userId, $value]);
        return $stmt->fetch() ?: null;
    }

    /** @param array<string, mixed> $row */
    private function toJson(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'type' => $row['type'],
            'amountCents' => (int) $row['amount_cents'],
            'balanceAfterCents' => (int) $row['balance_after_cents'],
            'pixKey' => $row['pix_key'],
            'pixKeyType' => $row['pix_key_type'],
            'description' => $row['description'],
            // Gravado em UTC (a conexão usa +00:00).
            'createdAt' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
        ];
    }
}

/**
 * Validação e normalização das chaves Pix: CPF e CNPJ (com dígitos
 * verificadores), e-mail, celular brasileiro (+55) e chave aleatória (UUID).
 */
final class PixKeys
{
    public const TYPES = ['cpf', 'cnpj', 'email', 'phone', 'random'];
    /** Tamanho máximo de uma chave e-mail no Pix. */
    private const MAX_EMAIL_LENGTH = 77;

    /**
     * Valida [key]; sem [type], deduz pelo formato. Em caso de erro, preenche
     * `$errors['key']` (ou `keyType`).
     *
     * @return array{key: string, type: string}
     */
    public static function validate(array &$errors, mixed $key, mixed $type): array
    {
        if ($type !== null && !in_array($type, self::TYPES, true)) {
            $errors['keyType'] = 'Tipo de chave inválido (use cpf, cnpj, email, phone ou random)';
            return ['key' => '', 'type' => ''];
        }
        $key = is_string($key) ? trim($key) : '';
        if ($key === '') {
            $errors['key'] = 'Informe a chave Pix';
            return ['key' => '', 'type' => ''];
        }
        $type ??= self::detect($key);
        $normalized = $type === null ? null : self::normalize($key, $type);
        if ($normalized === null) {
            $errors['key'] = match ($type) {
                'cpf' => 'CPF inválido',
                'cnpj' => 'CNPJ inválido',
                'email' => 'E-mail inválido',
                'phone' => 'Celular inválido (use +55, DDD e o número)',
                'random' => 'Chave aleatória inválida',
                default => 'Chave Pix inválida',
            };
            return ['key' => '', 'type' => (string) $type];
        }
        return ['key' => $normalized, 'type' => $type];
    }

    /** Tipo pelo formato, quando o app não manda keyType. */
    private static function detect(string $key): ?string
    {
        $digits = preg_replace('/\D/', '', $key);
        return match (true) {
            str_contains($key, '@') => 'email',
            (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) => 'random',
            str_starts_with($key, '+') => 'phone',
            !preg_match('/^[\d.\-\/ ]+$/', $key) => null,
            strlen($digits) === 11 => 'cpf',
            strlen($digits) === 14 => 'cnpj',
            default => null,
        };
    }

    /** Chave normalizada (como fica no extrato) ou null se inválida. */
    private static function normalize(string $key, string $type): ?string
    {
        switch ($type) {
            case 'cpf':
            case 'cnpj':
                if (!preg_match('/^[\d.\-\/ ]+$/', $key)) {
                    return null;
                }
                $digits = preg_replace('/\D/', '', $key);
                $valid = $type === 'cpf' ? self::validCpf($digits) : self::validCnpj($digits);
                return $valid ? $digits : null;
            case 'email':
                $email = mb_strtolower($key);
                return strlen($email) <= self::MAX_EMAIL_LENGTH && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                    ? $email : null;
            case 'phone':
                // +55 (opcional se vier só DDD + número), DDD de 11 a 99 e
                // celular de 9 dígitos começando com 9.
                if (!preg_match('/^\+?[\d ()\-]+$/', $key)) {
                    return null;
                }
                $digits = preg_replace('/\D/', '', $key);
                if (strlen($digits) === 11 && !str_starts_with($key, '+')) {
                    $digits = '55' . $digits;
                }
                return preg_match('/^55[1-9][1-9]9\d{8}$/', $digits) ? '+' . $digits : null;
            case 'random':
                return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key)
                    ? strtolower($key) : null;
        }
        return null;
    }

    public static function validCpf(string $digits): bool
    {
        if (!preg_match('/^\d{11}$/', $digits) || preg_match('/^(\d)\1{10}$/', $digits)) {
            return false;
        }
        for ($length = 9; $length <= 10; $length++) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $digits[$i] * ($length + 1 - $i);
            }
            $check = ($sum * 10) % 11 % 10;
            if ($check !== (int) $digits[$length]) {
                return false;
            }
        }
        return true;
    }

    public static function validCnpj(string $digits): bool
    {
        if (!preg_match('/^\d{14}$/', $digits) || preg_match('/^(\d)\1{13}$/', $digits)) {
            return false;
        }
        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length - 7;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $digits[$i] * $weight;
                $weight = $weight === 2 ? 9 : $weight - 1;
            }
            $check = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ($check !== (int) $digits[$length]) {
                return false;
            }
        }
        return true;
    }
}
