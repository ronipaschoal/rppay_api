<?php

declare(strict_types=1);

namespace RpPay;

/**
 * Tokens de pré-visualização do simulador do admin: deixam o app ler a versão
 * em rascunho em `GET /menus?preview=<token>` e `GET /drawer-items?preview=...`.
 * Só leitura, válidos por 1 hora; o banco guarda só o SHA-256.
 */
final class PreviewTokens
{
    public const TTL_MINUTES = 60;

    public function __construct(private readonly \PDO $db)
    {
    }

    /** POST /admin/preview-token (admin): `{token, expiresAt}`. */
    public function create(Request $request, int $userId): Response
    {
        $this->db->exec('DELETE FROM preview_tokens WHERE expires_at <= UTC_TIMESTAMP()');
        $token = bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO preview_tokens (user_id, token_hash, expires_at)
             VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TTL_MINUTES . ' MINUTE)',
        )->execute([$userId, hash('sha256', $token)]);

        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + self::TTL_MINUTES * 60);
        return Response::json(['token' => $token, 'expiresAt' => $expiresAt], 201);
    }

    /** 401 se o token não existe ou venceu. */
    public function verify(string $token): void
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM preview_tokens WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP()',
        );
        $stmt->execute([hash('sha256', $token)]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException(401, 'Pré-visualização expirada');
        }
    }
}
