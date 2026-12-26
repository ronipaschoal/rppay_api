-- Migração: contas dos usuários do app (POST /auth/register, /auth/login...).
-- Rode no banco de produção (phpMyAdmin > SQL) ANTES do deploy da versão
-- que usa as tabelas; sem elas as rotas /auth dão erro 500.
-- Pode ser executada mais de uma vez.

-- Contas dos usuários do app (clientes), separadas de admin_users.
CREATE TABLE IF NOT EXISTS app_users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    -- Sempre em minúsculas e sem espaços nas pontas (a API normaliza).
    email VARCHAR(191) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY app_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_user_tokens (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    -- SHA-256 do token: o token em si nunca fica no banco.
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY app_user_tokens_hash (token_hash),
    KEY app_user_tokens_expires (expires_at),
    CONSTRAINT app_user_tokens_user FOREIGN KEY (user_id)
        REFERENCES app_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tentativas por IP nas rotas /auth: falhas de login e cadastros.
-- Separada de login_attempts para o app e o admin não se bloquearem.
CREATE TABLE IF NOT EXISTS app_auth_attempts (
    -- REMOTE_ADDR; 45 cabe um IPv6 completo.
    ip VARCHAR(45) NOT NULL,
    action ENUM('login', 'register') NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    PRIMARY KEY (ip, action),
    KEY app_auth_attempts_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
