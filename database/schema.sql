-- Estrutura do banco da API do RP Pay (MySQL 5.7+ / MariaDB 10.3+).
-- Pode ser executado mais de uma vez: só cria o que ainda não existe.

CREATE TABLE IF NOT EXISTS navigation_menus (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- page: página nativa (route); webview: página web (url);
    -- drawer: abre o menu lateral.
    type ENUM('page', 'webview', 'drawer') NOT NULL,
    label VARCHAR(40) NOT NULL,
    icon VARCHAR(40) NOT NULL,
    route VARCHAR(60) NULL,
    url VARCHAR(500) NULL,
    position INT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY navigation_menus_position (active, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS drawer_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- item: linha clicável; section: título de grupo; divider: linha divisória.
    kind ENUM('item', 'section', 'divider') NOT NULL,
    label VARCHAR(60) NULL,
    icon VARCHAR(40) NULL,
    -- Cor do ícone e do texto em #RRGGBB; NULL usa a cor padrão do app.
    color CHAR(7) NULL,
    -- tab: troca para a aba de rota action_value; webview: abre a url
    -- action_value; external_link: abre a url fora do app; snackbar: mostra a
    -- mensagem action_value; logout: sai da conta.
    action ENUM('tab', 'webview', 'external_link', 'snackbar', 'logout') NULL,
    action_value VARCHAR(500) NULL,
    position INT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY drawer_items_position (active, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(60) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY admin_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_tokens (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    -- SHA-256 do token: o token em si nunca fica no banco.
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY admin_tokens_hash (token_hash),
    CONSTRAINT admin_tokens_user FOREIGN KEY (user_id)
        REFERENCES admin_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Falhas de login por IP (qualquer usuário), para limitar tentativas.
CREATE TABLE IF NOT EXISTS login_attempts (
    -- REMOTE_ADDR; 45 cabe um IPv6 completo.
    ip VARCHAR(45) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    PRIMARY KEY (ip),
    KEY login_attempts_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
