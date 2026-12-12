-- Dados iniciais: os mesmos menus e itens de drawer que o app tinha fixos no
-- código. Rode uma vez, logo após o schema.sql, com as tabelas vazias.

INSERT INTO navigation_menus (type, label, icon, route, url, position) VALUES
    ('page', 'Home', 'home', 'home', NULL, 0),
    ('page', 'Pix', 'pix', 'pix', NULL, 1),
    ('webview', 'Card', 'credit_card', NULL,
        'https://webview.ronipaschoal.com.br/rppay/card?name={user.firstName}', 2),
    ('drawer', 'Menu', 'menu', NULL, NULL, 3);

INSERT INTO drawer_items (kind, label, icon, color, action, action_value, position) VALUES
    ('item', 'Início', 'home', NULL, 'tab', 'home', 0),
    ('item', 'Área Pix', 'pix', NULL, 'tab', 'pix', 1),
    ('item', 'Extrato e Comprovantes', 'receipt_long', NULL, 'snackbar',
        'Sessão Extrato em desenvolvimento', 2),
    ('item', 'Meus Cartões', 'credit_card', NULL, 'snackbar',
        'Sessão Cartões em desenvolvimento', 3),
    ('divider', NULL, NULL, NULL, NULL, NULL, 4),
    ('item', 'Configurações', 'settings', '#757575', 'snackbar',
        'Configurações em breve', 5),
    ('item', 'Sair da conta', 'logout', '#D32F2F', 'logout', NULL, 6);
