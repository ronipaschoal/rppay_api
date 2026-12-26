-- Rascunhos do admin e tokens de pré-visualização.
--
-- As colunas de navigation_menus e drawer_items continuam sendo a versão
-- PUBLICADA (a que o app lê). O que o admin muda fica em item_drafts até ser
-- publicado item a item. Só cria tabelas novas: as linhas que já existem
-- continuam publicadas e o app não percebe nada. Tabela separada (e não
-- colunas novas) porque o MySQL 8 não tem ADD COLUMN IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS item_drafts (
    -- Tabela do item: navigation_menus ou drawer_items.
    resource VARCHAR(40) NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    -- new: criado no admin, ainda não publicado (o app não vê);
    -- modified: publicado com alterações pendentes;
    -- deleted: exclusão pendente (o app ainda vê o publicado).
    status ENUM('new', 'modified', 'deleted') NOT NULL,
    -- Colunas do item no rascunho, em JSON (inclui position e active);
    -- NULL quando status = deleted.
    data LONGTEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (resource, item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tokens de pré-visualização do simulador do admin (só leitura, 1 hora).
CREATE TABLE IF NOT EXISTS preview_tokens (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    -- SHA-256 do token: o token em si nunca fica no banco.
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY preview_tokens_hash (token_hash),
    KEY preview_tokens_expires (expires_at),
    CONSTRAINT preview_tokens_user FOREIGN KEY (user_id)
        REFERENCES admin_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
