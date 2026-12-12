# RP Pay API

API em PHP + MySQL que guarda os itens da barra inferior e do menu lateral
(drawer) do app [RP Pay](https://github.com/ronipaschoal/rppay). O app lê as
rotas públicas; o app admin (`rppay_admin`) edita pelas rotas `/admin`.

Publicada em `https://api.rppay.ronipaschoal.com.br`.

Requisitos: PHP 8.1+ com `pdo_mysql`, MySQL 5.7+ ou MariaDB 10.3+, Apache com
`mod_rewrite`. Sem dependências externas (sem Composer).

## Rotas

| Método | Rota | Auth | Descrição |
| --- | --- | --- | --- |
| GET | `/menus` | – | Menus ativos da barra inferior, em ordem |
| GET | `/drawer-items` | – | Itens ativos do drawer, em ordem |
| POST | `/admin/setup` | setup token | Cria o primeiro admin |
| POST | `/admin/login` | – | `{username, password}` → `{token, expiresAt}` |
| POST | `/admin/logout` | token | Invalida o token |
| GET / POST | `/admin/menus` | token | Lista tudo / cria no fim |
| PUT / DELETE | `/admin/menus/{id}` | token | Edita (corpo completo) / exclui |
| PUT | `/admin/menus/order` | token | `{ids: [...]}` com todos os ids, na nova ordem |

As rotas `/admin/drawer-items...` são iguais às de `/admin/menus...`.

Rotas `/admin` exigem `Authorization: Bearer <token>`. O token vale 12 horas.
Cinco senhas erradas seguidas bloqueiam o login daquele usuário por 15
minutos. Erros vêm como `{"error": "...", "fields": {"campo": "..."}}`
(`fields` só em validação, status 422).

### Menu (`/menus`)

```json
{"type": "page", "label": "Home", "icon": "home", "route": "home"}
{"type": "webview", "label": "Card", "icon": "credit_card", "url": "https://...?name={user.firstName}"}
{"type": "drawer", "label": "Menu", "icon": "menu"}
```

### Item do drawer (`/drawer-items`)

```json
{"kind": "item", "label": "Início", "icon": "home", "action": "tab", "actionValue": "home"}
{"kind": "item", "label": "Sair da conta", "icon": "logout", "color": "#D32F2F", "action": "logout"}
{"kind": "section", "label": "Conta"}
{"kind": "divider"}
```

Ações: `tab` (rota de uma aba), `webview` (url aberta no app),
`external_link` (url aberta fora do app), `snackbar` (mensagem), `logout`.

No admin, cada item também tem `id`, `position` e `active`.

## Rodando localmente

```bash
brew install php mariadb && brew services start mariadb
mariadb -e "CREATE DATABASE rppay; CREATE DATABASE rppay_test;
  CREATE USER 'rppay'@'localhost' IDENTIFIED BY 'senha';
  GRANT ALL ON rppay.* TO 'rppay'@'localhost';
  GRANT ALL ON rppay_test.* TO 'rppay'@'localhost';"
mariadb rppay < database/schema.sql && mariadb rppay < database/seed.sql
cp api/config.example.php api/config.php   # e preencha
php -S 127.0.0.1:8000 -t api api/index.php
```

Testes (o banco `TEST_DB_NAME` é apagado e recriado; o nome deve terminar
em `_test`):

```bash
TEST_DB_PASSWORD=senha php tests/run.php
```

## Deploy

Push na `main` roda os testes e envia a pasta `api/` por FTP. O `config.php`
é gerado no workflow a partir dos secrets do repositório:

| Secret | Exemplo |
| --- | --- |
| `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD` | conta FTP da pasta do subdomínio `api.rppay` |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | banco MySQL da hospedagem (`DB_HOST` costuma ser `localhost`) |
| `ADMIN_ORIGINS` | `https://admin.rppay.ronipaschoal.com.br` (várias separadas por vírgula) |
| `SETUP_TOKEN` | texto aleatório longo, só para criar o primeiro admin |

### Primeira publicação

1. Na hospedagem, crie o subdomínio `api.rppay.ronipaschoal.com.br`, o banco
   MySQL e uma conta FTP apontando para a pasta do subdomínio.
2. No phpMyAdmin, rode `database/schema.sql` e depois `database/seed.sql`.
3. Cadastre os secrets acima e faça o push (ou rode o workflow manualmente).
4. Crie o admin:

   ```bash
   curl -X POST https://api.rppay.ronipaschoal.com.br/admin/setup \
     -H 'Content-Type: application/json' \
     -d '{"setupToken": "<SETUP_TOKEN>", "username": "roni", "password": "<senha com 10+ caracteres>"}'
   ```

5. Apague o secret `SETUP_TOKEN` e rode o deploy de novo: sem ele, a rota
   `/admin/setup` deixa de existir.
