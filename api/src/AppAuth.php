<?php

declare(strict_types=1);

namespace RpPay;

/**
 * Cadastro e login dos usuários do app (clientes), separados dos
 * administradores: outras tabelas e outros tokens, então um token de admin
 * não vale em /auth e um token do app não vale em /admin.
 *
 * Segue o mesmo esquema do Auth: bcrypt, token aleatório guardado só como
 * SHA-256, bloqueio por conta e limite por IP.
 */
final class AppAuth
{
    private const TOKEN_TTL_DAYS = 30;
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;
    /** Falhas de login por IP, em qualquer conta, dentro da janela. */
    private const MAX_LOGIN_FAILURES_PER_IP = 10;
    private const LOGIN_WINDOW_MINUTES = 15;
    /** Cadastros (aceitos ou com e-mail repetido) por IP, dentro da janela. */
    private const MAX_REGISTRATIONS_PER_IP = 10;
    private const REGISTER_WINDOW_MINUTES = 60;
    private const MIN_PASSWORD_LENGTH = 10;
    /** O bcrypt ignora o que passa de 72 bytes. */
    private const MAX_PASSWORD_BYTES = 72;
    private const MIN_NAME_LENGTH = 2;
    private const MAX_NAME_LENGTH = 100;
    private const MAX_EMAIL_LENGTH = 191;
    /**
     * Custo fixo, igual ao do DUMMY_HASH: assim verificar uma conta que não
     * existe leva o mesmo tempo que uma que existe.
     */
    private const HASH_OPTIONS = ['cost' => 12];
    /** bcrypt (custo 12) de uma senha aleatória descartada; ver login(). */
    private const DUMMY_HASH = '$2y$12$5hBhDPuBAQChMcv/sPbQXOBe5LUf/RO2YVa8.CWnzx2KTdbwLyJU2';

    public function __construct(private readonly \PDO $db)
    {
    }

    public function register(Request $request): Response
    {
        $data = $request->json();
        $errors = [];
        $name = $this->validName($errors, $data['name'] ?? null);
        $email = $this->validEmail($errors, $data['email'] ?? null);
        $password = $this->validPassword($errors, $data['password'] ?? null);
        if ($errors !== []) {
            throw new HttpException(422, 'Dados inválidos', $errors);
        }

        // Conta depois da validação (erro de digitação não gasta o limite),
        // mas antes de olhar o e-mail: o 409 também conta, para o cadastro
        // não servir para descobrir em massa quais e-mails têm conta.
        if ($this->hitLimit($request->ip, 'register', self::MAX_REGISTRATIONS_PER_IP, self::REGISTER_WINDOW_MINUTES)) {
            throw new HttpException(429, 'Muitas tentativas. Tente novamente mais tarde.');
        }
        $this->countAttempt($request->ip, 'register', self::REGISTER_WINDOW_MINUTES);

        try {
            $this->db->prepare('INSERT INTO app_users (name, email, password_hash) VALUES (?, ?, ?)')
                ->execute([$name, $email, password_hash($password, PASSWORD_BCRYPT, self::HASH_OPTIONS)]);
        } catch (\PDOException $e) {
            // 23000 + 1062: chave única repetida (o e-mail).
            if ($e->getCode() === '23000' && ($e->errorInfo[1] ?? null) === 1062) {
                throw new HttpException(409, 'Já existe uma conta com este e-mail', [
                    'email' => 'Já existe uma conta com este e-mail',
                ]);
            }
            throw $e;
        }
        $id = (int) $this->db->lastInsertId();

        return Response::json($this->session($id, $name, $email), 201);
    }

    public function login(Request $request): Response
    {
        $data = $request->json();
        $email = $data['email'] ?? null;
        $password = $data['password'] ?? null;
        if (!is_string($email) || !is_string($password)) {
            throw new HttpException(422, 'Informe e-mail e senha');
        }
        // Antes de olhar a conta: vale igual para existentes ou não.
        if ($this->hitLimit($request->ip, 'login', self::MAX_LOGIN_FAILURES_PER_IP, self::LOGIN_WINDOW_MINUTES)) {
            throw new HttpException(429, 'Muitas tentativas. Tente novamente mais tarde.');
        }

        $stmt = $this->db->prepare(
            'SELECT id, name, email, password_hash, failed_attempts, locked_until > UTC_TIMESTAMP() AS locked
             FROM app_users WHERE email = ?',
        );
        $stmt->execute([$this->normalizeEmail($email)]);
        $user = $stmt->fetch();

        if ($user !== false && $user['locked']) {
            throw new HttpException(429, 'Muitas tentativas. Tente novamente mais tarde.');
        }
        // Verifica um hash mesmo sem conta, para o tempo de resposta não
        // revelar quais e-mails estão cadastrados.
        $hash = $user === false ? self::DUMMY_HASH : $user['password_hash'];
        if (!password_verify($password, $hash) || $user === false) {
            if ($user !== false) {
                $this->registerFailure((int) $user['id'], (int) $user['failed_attempts'] + 1);
            }
            $this->countAttempt($request->ip, 'login', self::LOGIN_WINDOW_MINUTES);
            throw new HttpException(401, 'E-mail ou senha inválidos');
        }

        $this->db->prepare('UPDATE app_users SET failed_attempts = 0, locked_until = NULL WHERE id = ?')
            ->execute([$user['id']]);
        if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, self::HASH_OPTIONS)) {
            $this->db->prepare('UPDATE app_users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_BCRYPT, self::HASH_OPTIONS), $user['id']]);
        }
        // Aproveita o login para limpar tokens e contagens vencidos.
        $this->db->exec('DELETE FROM app_user_tokens WHERE expires_at <= UTC_TIMESTAMP()');
        $this->db->exec(
            'DELETE FROM app_auth_attempts
             WHERE window_started_at <= UTC_TIMESTAMP() - INTERVAL '
                . max(self::LOGIN_WINDOW_MINUTES, self::REGISTER_WINDOW_MINUTES) . ' MINUTE',
        );

        return Response::json($this->session((int) $user['id'], $user['name'], $user['email']));
    }

    public function me(Request $request): Response
    {
        return Response::json(['user' => $this->requireUser($request)]);
    }

    public function logout(Request $request): Response
    {
        $token = $request->bearerToken();
        if ($token !== null) {
            $this->db->prepare('DELETE FROM app_user_tokens WHERE token_hash = ?')
                ->execute([hash('sha256', $token)]);
        }
        return Response::noContent();
    }

    /**
     * Garante um token do app válido; 401 caso contrário.
     *
     * @return array{id: int, name: string, email: string}
     */
    public function requireUser(Request $request): array
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw new HttpException(401, 'Não autenticado');
        }
        $stmt = $this->db->prepare(
            'SELECT u.id, u.name, u.email FROM app_user_tokens t
             JOIN app_users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.expires_at > UTC_TIMESTAMP()',
        );
        $stmt->execute([hash('sha256', $token)]);
        $user = $stmt->fetch();
        if ($user === false) {
            throw new HttpException(401, 'Sessão expirada. Entre novamente.');
        }
        return ['id' => (int) $user['id'], 'name' => $user['name'], 'email' => $user['email']];
    }

    /** Cria um token para a conta e monta a resposta de login/cadastro. */
    private function session(int $userId, string $name, string $email): array
    {
        $token = bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO app_user_tokens (user_id, token_hash, expires_at)
             VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TOKEN_TTL_DAYS . ' DAY)',
        )->execute([$userId, hash('sha256', $token)]);

        return [
            'token' => $token,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + self::TOKEN_TTL_DAYS * 86400),
            'user' => ['id' => $userId, 'name' => $name, 'email' => $email],
        ];
    }

    private function registerFailure(int $userId, int $attempts): void
    {
        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            $this->db->prepare(
                'UPDATE app_users SET failed_attempts = 0,
                 locked_until = UTC_TIMESTAMP() + INTERVAL ' . self::LOCK_MINUTES . ' MINUTE
                 WHERE id = ?',
            )->execute([$userId]);
            return;
        }
        $this->db->prepare('UPDATE app_users SET failed_attempts = ? WHERE id = ?')
            ->execute([$attempts, $userId]);
    }

    /** Se o [ip] já chegou a [max] tentativas de [action] na janela atual. */
    private function hitLimit(string $ip, string $action, int $max, int $windowMinutes): bool
    {
        $stmt = $this->db->prepare(
            'SELECT attempts FROM app_auth_attempts
             WHERE ip = ? AND action = ?
               AND window_started_at > UTC_TIMESTAMP() - INTERVAL ' . $windowMinutes . ' MINUTE',
        );
        $stmt->execute([$ip, $action]);
        return (int) $stmt->fetchColumn() >= $max;
    }

    /**
     * Conta uma tentativa de [action] do [ip]. Janela fixa, como no Auth:
     * começa na primeira tentativa e, vencida, a próxima recomeça do 1.
     * No login só as falhas contam, e um login certo não zera o contador.
     */
    private function countAttempt(string $ip, string $action, int $windowMinutes): void
    {
        $expired = 'window_started_at <= UTC_TIMESTAMP() - INTERVAL ' . $windowMinutes . ' MINUTE';
        // attempts vem antes: o segundo IF ainda vê a janela antiga.
        $this->db->prepare(
            "INSERT INTO app_auth_attempts (ip, action, attempts, window_started_at)
             VALUES (?, ?, 1, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                 attempts = IF($expired, 1, attempts + 1),
                 window_started_at = IF($expired, UTC_TIMESTAMP(), window_started_at)",
        )->execute([$ip, $action]);
    }

    private function validName(array &$errors, mixed $name): string
    {
        $name = is_string($name) ? trim(preg_replace('/\s+/u', ' ', $name) ?? '') : '';
        $length = mb_strlen($name);
        if ($length < self::MIN_NAME_LENGTH || $length > self::MAX_NAME_LENGTH
            || preg_match('/\p{C}/u', $name)) {
            $errors['name'] = 'Informe um nome de ' . self::MIN_NAME_LENGTH . ' a '
                . self::MAX_NAME_LENGTH . ' caracteres';
        }
        return $name;
    }

    private function validEmail(array &$errors, mixed $email): string
    {
        $email = is_string($email) ? $this->normalizeEmail($email) : '';
        if (strlen($email) > self::MAX_EMAIL_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Informe um e-mail válido';
        }
        return $email;
    }

    private function validPassword(array &$errors, mixed $password): string
    {
        if (!is_string($password) || mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $errors['password'] = 'A senha deve ter ao menos ' . self::MIN_PASSWORD_LENGTH . ' caracteres';
            return '';
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            $errors['password'] = 'A senha deve ter no máximo ' . self::MAX_PASSWORD_BYTES . ' caracteres';
        }
        return $password;
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
