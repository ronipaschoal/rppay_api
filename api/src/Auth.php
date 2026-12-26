<?php

declare(strict_types=1);

namespace RpPay;

/**
 * Login dos administradores. O login devolve um token aleatório; o banco
 * guarda só o SHA-256 dele, com validade.
 */
final class Auth
{
    private const TOKEN_TTL_HOURS = 12;
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;
    /** Falhas de login por IP, em qualquer usuário, dentro da janela. */
    private const MAX_FAILED_ATTEMPTS_PER_IP = 10;
    private const IP_WINDOW_MINUTES = 15;
    private const MIN_PASSWORD_LENGTH = 10;
    /** bcrypt de uma senha aleatória descartada; ver login(). */
    private const DUMMY_HASH = '$2y$12$TOgjqVsTNyycn8WDMz17wenmXB9soSebwueABWEwcAe1TiiKbTzm2';

    public function __construct(
        private readonly \PDO $db,
        private readonly ?string $setupToken,
    ) {
    }

    /**
     * Cria o primeiro administrador. Só funciona enquanto não houver nenhum,
     * e exige o setup_token da configuração.
     */
    public function setup(Request $request): Response
    {
        if ($this->setupToken === null || $this->setupToken === '') {
            throw new HttpException(404, 'Rota não encontrada');
        }
        $data = $request->json();
        if (!hash_equals($this->setupToken, (string) ($data['setupToken'] ?? ''))) {
            throw new HttpException(403, 'Token de setup inválido');
        }
        if ((int) $this->db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() > 0) {
            throw new HttpException(409, 'Já existe um administrador');
        }
        $username = $this->validUsername($data['username'] ?? null);
        $password = $data['password'] ?? null;
        if (!is_string($password) || mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new HttpException(422, 'Dados inválidos', [
                'password' => 'A senha deve ter ao menos ' . self::MIN_PASSWORD_LENGTH . ' caracteres',
            ]);
        }

        $this->db->prepare('INSERT INTO admin_users (username, password_hash) VALUES (?, ?)')
            ->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);

        return Response::json(['username' => $username], 201);
    }

    public function login(Request $request): Response
    {
        $data = $request->json();
        $username = $data['username'] ?? null;
        $password = $data['password'] ?? null;
        if (!is_string($username) || !is_string($password)) {
            throw new HttpException(422, 'Informe usuário e senha');
        }
        // Antes de olhar o usuário: vale igual para existentes ou não.
        if ($this->ipBlocked($request->ip)) {
            throw new HttpException(429, 'Muitas tentativas. Tente novamente mais tarde.');
        }

        $stmt = $this->db->prepare(
            'SELECT id, password_hash, failed_attempts, locked_until > UTC_TIMESTAMP() AS locked
             FROM admin_users WHERE username = ?',
        );
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user !== false && $user['locked']) {
            throw new HttpException(429, 'Muitas tentativas. Tente novamente mais tarde.');
        }
        // Verifica um hash mesmo sem usuário, para o tempo de resposta não
        // revelar quais usuários existem.
        $hash = $user === false ? self::DUMMY_HASH : $user['password_hash'];
        if (!password_verify($password, $hash) || $user === false) {
            if ($user !== false) {
                $this->registerFailure((int) $user['id'], (int) $user['failed_attempts'] + 1);
            }
            $this->registerIpFailure($request->ip);
            throw new HttpException(401, 'Usuário ou senha inválidos');
        }

        $this->db->prepare('UPDATE admin_users SET failed_attempts = 0, locked_until = NULL WHERE id = ?')
            ->execute([$user['id']]);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        // Aproveita o login para limpar tokens vencidos.
        $this->db->exec('DELETE FROM admin_tokens WHERE expires_at <= UTC_TIMESTAMP()');
        $this->db->exec(
            'DELETE FROM login_attempts
             WHERE window_started_at <= UTC_TIMESTAMP() - INTERVAL ' . self::IP_WINDOW_MINUTES . ' MINUTE',
        );

        $token = bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO admin_tokens (user_id, token_hash, expires_at)
             VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TOKEN_TTL_HOURS . ' HOUR)',
        )->execute([$user['id'], hash('sha256', $token)]);

        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + self::TOKEN_TTL_HOURS * 3600);
        return Response::json(['token' => $token, 'expiresAt' => $expiresAt]);
    }

    public function logout(Request $request): Response
    {
        $token = $request->bearerToken();
        if ($token !== null) {
            $this->db->prepare('DELETE FROM admin_tokens WHERE token_hash = ?')
                ->execute([hash('sha256', $token)]);
        }
        return Response::noContent();
    }

    /** Garante um token válido e devolve o id do admin; 401 caso contrário. */
    public function requireUser(Request $request): int
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw new HttpException(401, 'Não autenticado');
        }
        $stmt = $this->db->prepare(
            'SELECT user_id FROM admin_tokens WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP()',
        );
        $stmt->execute([hash('sha256', $token)]);
        $userId = $stmt->fetchColumn();
        if ($userId === false) {
            throw new HttpException(401, 'Sessão expirada. Entre novamente.');
        }
        return (int) $userId;
    }

    private function registerFailure(int $userId, int $attempts): void
    {
        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            $this->db->prepare(
                'UPDATE admin_users SET failed_attempts = 0,
                 locked_until = UTC_TIMESTAMP() + INTERVAL ' . self::LOCK_MINUTES . ' MINUTE
                 WHERE id = ?',
            )->execute([$userId]);
            return;
        }
        $this->db->prepare('UPDATE admin_users SET failed_attempts = ? WHERE id = ?')
            ->execute([$attempts, $userId]);
    }

    /**
     * Se o [ip] já errou demais na janela atual. Também usado pelo
     * POST /admin/migrate, que divide a mesma contagem.
     */
    public function ipBlocked(string $ip): bool
    {
        $stmt = $this->db->prepare(
            'SELECT failed_attempts FROM login_attempts
             WHERE ip = ? AND window_started_at > UTC_TIMESTAMP() - INTERVAL ' . self::IP_WINDOW_MINUTES . ' MINUTE',
        );
        $stmt->execute([$ip]);
        return (int) $stmt->fetchColumn() >= self::MAX_FAILED_ATTEMPTS_PER_IP;
    }

    /**
     * Conta uma falha do [ip]. Janela fixa: começa na primeira falha e,
     * vencida, a próxima falha recomeça a contagem. Um login certo não zera
     * o contador, senão quem tem uma conta poderia testar senhas de outras.
     */
    public function registerIpFailure(string $ip): void
    {
        $expired = 'window_started_at <= UTC_TIMESTAMP() - INTERVAL ' . self::IP_WINDOW_MINUTES . ' MINUTE';
        // failed_attempts vem antes: o segundo IF ainda vê a janela antiga.
        $this->db->prepare(
            "INSERT INTO login_attempts (ip, failed_attempts, window_started_at)
             VALUES (?, 1, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                 failed_attempts = IF($expired, 1, failed_attempts + 1),
                 window_started_at = IF($expired, UTC_TIMESTAMP(), window_started_at)",
        )->execute([$ip]);
    }

    private function validUsername(mixed $username): string
    {
        if (!is_string($username) || !preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', $username)) {
            throw new HttpException(422, 'Dados inválidos', [
                'username' => 'Use de 3 a 60 letras, números, ponto, hífen ou sublinhado',
            ]);
        }
        return $username;
    }
}
