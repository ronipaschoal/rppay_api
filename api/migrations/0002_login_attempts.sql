-- Limite de tentativas de login por IP (já aplicada à mão em produção; aqui
-- é só marcada como aplicada).

CREATE TABLE IF NOT EXISTS login_attempts (
    -- REMOTE_ADDR; 45 cabe um IPv6 completo.
    ip VARCHAR(45) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    PRIMARY KEY (ip),
    KEY login_attempts_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
