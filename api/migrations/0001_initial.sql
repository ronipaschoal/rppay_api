-- Estrutura inicial (MySQL 5.7+ / MariaDB 10.3+): as tabelas que já existiam
-- em produção antes das migrações automáticas. Com IF NOT EXISTS, em
-- produção ela só é marcada como aplicada; num banco novo cria tudo.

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
