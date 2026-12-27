-- Saldo, extrato, depósito e Pix das contas do app (rotas /account e /pix).
--
-- Valores sempre em centavos inteiros (BIGINT), nunca em ponto flutuante.
-- Só cria tabelas novas e é idempotente: rodar de novo não muda nada.

-- Uma linha por usuário do app, com o saldo. O saldo e o extrato mudam
-- juntos numa transação que trava esta linha (SELECT ... FOR UPDATE).
CREATE TABLE IF NOT EXISTS accounts (
    user_id INT UNSIGNED NOT NULL,
    balance_cents BIGINT NOT NULL DEFAULT 0,
    -- Senhas erradas seguidas na confirmação do Pix e o bloqueio que elas
    -- causam (separados do login: errar no Pix não bloqueia a entrada).
    pix_failed_attempts INT NOT NULL DEFAULT 0,
    pix_locked_until DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT accounts_user FOREIGN KEY (user_id)
        REFERENCES app_users (id) ON DELETE CASCADE,
    CONSTRAINT accounts_balance_not_negative CHECK (balance_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Contas que já existiam começam com R$ 0,00 (as novas são criadas na
-- primeira chamada a /account ou /pix).
INSERT IGNORE INTO accounts (user_id) SELECT id FROM app_users;

-- Extrato: cada depósito ou Pix enviado é uma linha.
CREATE TABLE IF NOT EXISTS account_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    type ENUM('deposit', 'pix_out') NOT NULL,
    -- Sempre positivo; o tipo diz se entrou ou saiu.
    amount_cents BIGINT NOT NULL,
    balance_after_cents BIGINT NOT NULL,
    -- Só no Pix: a chave já normalizada e o tipo dela.
    pix_key VARCHAR(77) NULL,
    pix_key_type ENUM('cpf', 'cnpj', 'email', 'phone', 'random') NULL,
    description VARCHAR(140) NULL,
    -- Header Idempotency-Key da requisição e o SHA-256 dos dados dela: uma
    -- repetição com a mesma chave devolve esta linha em vez de aplicar de novo.
    idempotency_key VARCHAR(64) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY account_transactions_idempotency (user_id, idempotency_key),
    KEY account_transactions_user (user_id, id),
    CONSTRAINT account_transactions_user FOREIGN KEY (user_id)
        REFERENCES app_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
