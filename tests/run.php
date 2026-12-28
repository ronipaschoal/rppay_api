<?php

// Testes de integração: chamam App::handle contra um MySQL/MariaDB de teste,
// recriado do zero com as migrações de api/migrations + database/seed.sql a
// cada execução.
//
//   TEST_DB_HOST=127.0.0.1 TEST_DB_NAME=rppay_test TEST_DB_USER=rppay \
//   TEST_DB_PASSWORD=... php tests/run.php
//
// O banco TEST_DB_NAME é APAGADO: nunca aponte para o de produção.

declare(strict_types=1);

namespace RpPay;

require __DIR__ . '/../api/src/Http.php';
require __DIR__ . '/../api/src/Auth.php';
require __DIR__ . '/../api/src/AppAuth.php';
require __DIR__ . '/../api/src/Account.php';
require __DIR__ . '/../api/src/Migrator.php';
require __DIR__ . '/../api/src/Preview.php';
require __DIR__ . '/../api/src/Resource.php';
require __DIR__ . '/../api/src/Resources.php';
require __DIR__ . '/../api/src/App.php';

$dbConfig = [
    'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
    'name' => getenv('TEST_DB_NAME') ?: 'rppay_test',
    'user' => getenv('TEST_DB_USER') ?: 'rppay',
    'password' => getenv('TEST_DB_PASSWORD') ?: '',
];
if (!str_ends_with($dbConfig['name'], '_test')) {
    fwrite(STDERR, "TEST_DB_NAME deve terminar em _test (o banco é apagado).\n");
    exit(1);
}
$config = [
    'db' => $dbConfig,
    'allowed_origins' => ['https://admin.example.com'],
    'app_origins' => ['https://app.example.com'],
    'setup_token' => 'setup-secret',
    'migration_token' => 'migration-secret',
];
$migrationsDir = __DIR__ . '/../api/migrations';

$db = Database::connect($dbConfig);
// Todas as tabelas do banco de teste, inclusive as de migrações novas.
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
    $db->exec("DROP TABLE `$table`");
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
$initialMigrations = (new Migrator($db, $migrationsDir))->migrate();
$db->exec((string) file_get_contents(__DIR__ . '/../database/seed.sql'));

/** @return array{int, mixed, array<string, string>} status, corpo, headers */
function call(string $method, string $path, mixed $body = null, ?string $token = null, ?string $origin = null, string $ip = '192.0.2.1', array $headers = []): array
{
    global $config, $db;
    if ($token !== null) {
        $headers['authorization'] = "Bearer $token";
    }
    if ($origin !== null) {
        $headers['origin'] = $origin;
    }
    $raw = $body === null ? '' : (is_string($body) ? $body : json_encode($body));
    // Query string separada do caminho, como faz Request::fromGlobals.
    parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
    $path = (string) parse_url($path, PHP_URL_PATH);
    $response = App::handle($config, new Request($method, $path, $headers, $raw, $ip, $query), fn () => $db);
    return [$response->status, json_decode(json_encode($response->body), true), $response->headers];
}

$failures = 0;
$count = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failures, $count;
    $count++;
    if ($ok) {
        echo "  ok  $name\n";
        return;
    }
    $failures++;
    echo "FAIL  $name\n";
    if ($detail !== null) {
        echo '      ' . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

echo "Rotas públicas\n";
[$status, $menus, $headers] = call('GET', '/menus');
check('GET /menus responde 200', $status === 200, $status);
check('menus no formato que o app já lia', $menus === [
    ['type' => 'page', 'label' => 'Home', 'icon' => 'home', 'route' => 'home'],
    ['type' => 'page', 'label' => 'Pix', 'icon' => 'pix', 'route' => 'pix'],
    ['type' => 'webview', 'label' => 'Card', 'icon' => 'credit_card',
        'url' => 'https://webview.ronipaschoal.com.br/rppay/card?name={user.firstName}'],
    ['type' => 'drawer', 'label' => 'Menu', 'icon' => 'menu'],
], $menus);
check('rota pública libera CORS para qualquer origem', ($headers['Access-Control-Allow-Origin'] ?? null) === '*');

[$status, $items] = call('GET', '/drawer-items');
check('GET /drawer-items responde 7 itens', $status === 200 && count($items) === 7, $items);
check('item com ação tab', $items[0] === [
    'kind' => 'item', 'label' => 'Início', 'icon' => 'home', 'action' => 'tab', 'actionValue' => 'home',
], $items[0]);
check('divisor só tem kind', $items[4] === ['kind' => 'divider'], $items[4]);
check('item com cor', ($items[6]['color'] ?? null) === '#D32F2F', $items[6]);

[$status] = call('GET', '/nada');
check('rota inexistente dá 404', $status === 404);
[$status] = call('DELETE', '/menus');
check('método errado dá 405', $status === 405);

echo "Autenticação\n";
[$status] = call('GET', '/admin/menus');
check('admin sem token dá 401', $status === 401);
[$status] = call('GET', '/admin/menus', token: 'inventado');
check('admin com token inválido dá 401', $status === 401);

[$status] = call('POST', '/admin/setup', ['setupToken' => 'errado', 'username' => 'roni', 'password' => 'senha-bem-longa']);
check('setup com token errado dá 403', $status === 403);
[$status, $body] = call('POST', '/admin/setup', ['setupToken' => 'setup-secret', 'username' => 'roni', 'password' => 'curta']);
check('setup com senha curta dá 422', $status === 422 && isset($body['fields']['password']), $body);
[$status] = call('POST', '/admin/setup', ['setupToken' => 'setup-secret', 'username' => 'roni', 'password' => 'senha-bem-longa']);
check('setup cria o primeiro admin', $status === 201);
[$status] = call('POST', '/admin/setup', ['setupToken' => 'setup-secret', 'username' => 'outro', 'password' => 'senha-bem-longa']);
check('setup não cria um segundo admin', $status === 409);

[$status] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'errada']);
check('login com senha errada dá 401', $status === 401);
[$status] = call('POST', '/admin/login', ['username' => 'ninguem', 'password' => 'errada']);
check('login com usuário inexistente dá o mesmo 401', $status === 401);
[$status, $body] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa']);
check('login correto devolve token', $status === 200 && strlen($body['token'] ?? '') === 64, $body);
$token = $body['token'];
check('token não fica em texto puro no banco',
    $db->query("SELECT COUNT(*) FROM admin_tokens WHERE token_hash = '$token'")->fetchColumn() == 0);

[$status, , $headers] = call('GET', '/admin/menus', token: $token, origin: 'https://admin.example.com');
check('origem permitida recebe CORS no admin', ($headers['Access-Control-Allow-Origin'] ?? null) === 'https://admin.example.com');
[, , $headers] = call('GET', '/admin/menus', token: $token, origin: 'https://evil.example.com');
check('origem desconhecida não recebe CORS no admin', !isset($headers['Access-Control-Allow-Origin']));
[$status, , $headers] = call('OPTIONS', '/admin/menus', origin: 'https://admin.example.com');
check('preflight OPTIONS dá 204 com CORS', $status === 204 && isset($headers['Access-Control-Allow-Origin']));

for ($i = 0; $i < 5; $i++) {
    call('POST', '/admin/login', ['username' => 'roni', 'password' => 'errada']);
}
[$status] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa']);
check('5 senhas erradas bloqueiam o login', $status === 429, $status);
$db->exec('UPDATE admin_users SET locked_until = NULL');

echo "Limite de login por IP\n";
$ip = '198.51.100.7';
for ($i = 1; $i <= 10; $i++) {
    // Um usuário diferente por vez: o bloqueio por usuário não pegaria.
    [$status] = call('POST', '/admin/login', ['username' => "spray$i", 'password' => 'errada'], ip: $ip);
}
check('10 falhas do mesmo IP ainda dão 401', $status === 401, $status);
[$status] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa'], ip: $ip);
check('na 11ª o IP leva 429, mesmo com a senha certa', $status === 429, $status);
[$status] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa'], ip: '198.51.100.8');
check('outro IP continua entrando', $status === 200, $status);
check('o bloqueio do IP não conta contra o usuário',
    (int) $db->query("SELECT failed_attempts FROM admin_users WHERE username = 'roni'")->fetchColumn() === 0);
check('payload inválido não conta como falha',
    call('POST', '/admin/login', ['username' => 1], ip: '198.51.100.9')[0] === 422
    && $db->query("SELECT COUNT(*) FROM login_attempts WHERE ip = '198.51.100.9'")->fetchColumn() == 0);
$db->exec("UPDATE login_attempts SET window_started_at = UTC_TIMESTAMP() - INTERVAL 16 MINUTE WHERE ip = '$ip'");
[$status] = call('POST', '/admin/login', ['username' => 'spray1', 'password' => 'errada'], ip: $ip);
check('vencida a janela de 15 min, o IP volta a tentar', $status === 401, $status);
check('e a contagem recomeça do 1',
    (int) $db->query("SELECT failed_attempts FROM login_attempts WHERE ip = '$ip'")->fetchColumn() === 1);
[$status] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa'], ip: $ip);
check('e entra com a senha certa', $status === 200, $status);

$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
check('Request usa o REMOTE_ADDR e ignora X-Forwarded-For', Request::fromGlobals()->ip === '203.0.113.5');
$_SERVER['REQUEST_URI'] = '/menus?preview=abc&lista[]=1';
$fromGlobals = Request::fromGlobals();
check('Request separa a query string do caminho', $fromGlobals->path === '/menus'
    && $fromGlobals->query('preview') === 'abc' && $fromGlobals->query('lista') === null);
unset($_SERVER['REQUEST_URI']);

echo "CRUD de menus\n";
[$status, $list] = call('GET', '/admin/menus', token: $token);
check('lista do admin tem id, position e active', $status === 200 && $list[0]['id'] === 1
    && $list[0]['position'] === 0 && $list[0]['active'] === true, $list[0] ?? $list);

[$status, $body] = call('POST', '/admin/menus', ['type' => 'webview', 'label' => 'Ajuda', 'icon' => 'web'], $token);
check('webview sem url dá 422 no campo url', $status === 422 && isset($body['fields']['url']), $body);
[$status, $body] = call('POST', '/admin/menus', ['type' => 'webview', 'label' => 'Ajuda', 'icon' => 'web', 'url' => 'javascript:alert(1)'], $token);
check('url javascript: é recusada', $status === 422, $body);
$menuWebview = fn (string $url) => ['type' => 'webview', 'label' => 'Ajuda', 'icon' => 'web', 'url' => $url];
[$status, $body] = call('POST', '/admin/menus', $menuWebview('http://webview.ronipaschoal.com.br/ajuda'), $token);
check('webview com http (sem s) dá 422', $status === 422 && str_contains($body['fields']['url'] ?? '', 'webview.ronipaschoal.com.br'), $body);
[$status, $body] = call('POST', '/admin/menus', $menuWebview('https://example.com/ajuda'), $token);
check('webview de domínio fora da lista dá 422', $status === 422 && isset($body['fields']['url']), $body);
[$status, $body] = call('POST', '/admin/menus', $menuWebview('https://webview.ronipaschoal.com.br.evil.com/x'), $token);
check('webview com host que só começa igual dá 422', $status === 422, $body);
[$status, $body] = call('POST', '/admin/menus', $menuWebview('https://{user.firstName}.ronipaschoal.com.br/x'), $token);
check('webview com marcador no host dá 422', $status === 422, $body);
check('WebViewHosts aceita host exato sem diferenciar maiúsculas', WebViewHosts::allows('WebView.RoniPaschoal.com.br'));
[$status, $body] = call('POST', '/admin/menus', ['type' => 'nada', 'label' => '', 'icon' => 'Ícone'], $token);
check('vários erros voltam juntos', $status === 422 && count($body['fields']) === 3, $body);
[$status] = call('POST', '/admin/menus', '[1, 2]', $token);
check('corpo que não é objeto dá 400', $status === 400);

[$status, $created] = call('POST', '/admin/menus', [
    'type' => 'webview', 'label' => 'Ajuda', 'icon' => 'web',
    'url' => 'https://webview.ronipaschoal.com.br/ajuda?u={user.name}', 'route' => 'ignorada',
], $token);
check('cria webview no fim da lista', $status === 201 && $created['position'] === 4 && $created['active'] === true, $created);
check('campo de outro tipo é descartado', !isset($created['route']), $created);
$id = $created['id'];

[$status, $updated] = call('PUT', "/admin/menus/$id", ['type' => 'page', 'label' => 'Ajuda', 'icon' => 'web', 'route' => 'home', 'active' => false], $token);
check('edita: vira page e fica inativo', $status === 200 && $updated['type'] === 'page'
    && !isset($updated['url']) && $updated['active'] === false, $updated);
[, $public] = call('GET', '/menus');
check('item inativo some da rota pública', count($public) === 4, $public);
[$status] = call('PUT', '/admin/menus/999', ['type' => 'drawer', 'label' => 'X', 'icon' => 'menu'], $token);
check('editar inexistente dá 404', $status === 404);

[$status, $body] = call('PUT', '/admin/menus/order', ['ids' => [1, 2, 3]], $token);
check('reordenar sem todos os ids dá 422', $status === 422, $body);
[$status, $body] = call('PUT', '/admin/menus/order', ['ids' => [1, 1, 2, 3, $id]], $token);
check('reordenar com id repetido dá 422', $status === 422, $body);
[$status, $list] = call('PUT', '/admin/menus/order', ['ids' => [2, 1, 3, 4, $id]], $token);
check('reordena', $status === 200 && array_column($list, 'id') === [2, 1, 3, 4, $id], $list);
[, $public] = call('GET', '/menus');
check('nova ordem não vale na rota pública antes de publicar', $public[0]['label'] === 'Home', $public);
check('reordenar deixa só os itens que mudaram de posição como alterados',
    array_column($list, 'status') === ['modified', 'modified', 'published', 'published', 'new'], $list);
call('POST', '/admin/menus/2/publish', [], $token);
call('POST', '/admin/menus/1/publish', [], $token);
[, $public] = call('GET', '/menus');
check('nova ordem vale na rota pública depois de publicar', $public[0]['label'] === 'Pix', $public);

[$status] = call('DELETE', "/admin/menus/$id", token: $token);
check('exclui', $status === 204);
[$status] = call('DELETE', "/admin/menus/$id", token: $token);
check('excluir de novo dá 404', $status === 404);

echo "CRUD do drawer\n";
[$status, $body] = call('POST', '/admin/drawer-items', ['kind' => 'item', 'label' => 'Site', 'icon' => 'public', 'action' => 'external_link'], $token);
check('link externo sem url dá 422', $status === 422 && isset($body['fields']['actionValue']), $body);
[$status, $body] = call('POST', '/admin/drawer-items', ['kind' => 'item', 'label' => 'Site', 'icon' => 'public', 'color' => 'red', 'action' => 'logout'], $token);
check('cor fora do formato dá 422', $status === 422 && isset($body['fields']['color']), $body);
[$status, $item] = call('POST', '/admin/drawer-items', [
    'kind' => 'item', 'label' => 'Site', 'icon' => 'public', 'color' => '#1e88e5',
    'action' => 'external_link', 'actionValue' => 'https://ronipaschoal.com.br',
], $token);
check('cria item com link externo', $status === 201 && $item['color'] === '#1E88E5', $item);
[$status, $section] = call('POST', '/admin/drawer-items', ['kind' => 'section', 'label' => 'Conta', 'icon' => 'ignorado', 'action' => 'logout'], $token);
check('seção guarda só o label', $status === 201 && array_diff_key($section, array_flip(['status', 'published', 'draft'])) === [
    'id' => $section['id'], 'kind' => 'section', 'label' => 'Conta', 'position' => 8, 'active' => true,
], $section);
[$status, $divider] = call('POST', '/admin/drawer-items', ['kind' => 'divider', 'label' => 'ignorado'], $token);
check('divisor não guarda label', $status === 201 && !isset($divider['label']), $divider);
[$status] = call('PUT', "/admin/drawer-items/{$item['id']}", ['kind' => 'item', 'label' => 'Site', 'icon' => 'public', 'action' => 'snackbar', 'actionValue' => 'Em breve'], $token);
check('edita a ação para snackbar', $status === 200);
$drawerWebview = fn (string $url) => ['kind' => 'item', 'label' => 'Ajuda', 'icon' => 'web', 'action' => 'webview', 'actionValue' => $url];
[$status, $body] = call('POST', '/admin/drawer-items', $drawerWebview('https://ronipaschoal.com.br/ajuda'), $token);
check('item webview de domínio fora da lista dá 422', $status === 422 && isset($body['fields']['actionValue']), $body);
[$status, $body] = call('PUT', "/admin/drawer-items/{$item['id']}", $drawerWebview('http://webview.ronipaschoal.com.br/ajuda'), $token);
check('editar para webview com http dá 422', $status === 422 && isset($body['fields']['actionValue']), $body);
[$status, $body] = call('PUT', "/admin/drawer-items/{$item['id']}", $drawerWebview('https://webview.ronipaschoal.com.br/ajuda?u={user.name}'), $token);
check('edita para webview de domínio permitido', $status === 200 && $body['action'] === 'webview', $body);

echo "Rascunhos: migração\n";
// Banco com itens já publicados (produção antes da 0004).
$db->exec('DROP TABLE item_drafts, preview_tokens');
$db->exec("DELETE FROM schema_migrations WHERE version = '0004_drafts.sql'");
check('a 0004 aplica num banco com itens existentes',
    (new Migrator($db, $migrationsDir))->migrate() === ['0004_drafts.sql']);
[, $list] = call('GET', '/admin/menus', token: $token);
check('itens existentes continuam publicados, sem rascunho',
    array_unique(array_column($list, 'status')) === ['published']
    && array_unique(array_map(fn ($i) => $i['draft'], $list)) === [null]
    && $list[0]['published'] === ['type' => 'page', 'label' => 'Pix', 'icon' => 'pix', 'route' => 'pix', 'position' => 0, 'active' => true], $list);
[, $publicMenus] = call('GET', '/menus');
check('e a rota pública não muda', array_column($publicMenus, 'label') === ['Pix', 'Home', 'Card', 'Menu'], $publicMenus);
// Sem item_drafts, os itens novos do drawer criados no CRUD acima ficaram
// publicados nesta simulação: apagados para seguir com os 7 do seed.
$db->exec('DELETE FROM drawer_items WHERE id > 7');
[, $publicDrawer] = call('GET', '/drawer-items');
check('drawer com os 7 itens publicados', count($publicDrawer) === 7, $publicDrawer);

echo "Rascunhos: edição\n";
$menuBody = fn (string $label, array $extra = []) => ['type' => 'page', 'label' => $label, 'icon' => 'home', 'route' => 'home'] + $extra;
[$status, $item] = call('PUT', '/admin/menus/1', $menuBody('Início'), $token);
check('editar um publicado deixa o item alterado', $status === 200 && $item['status'] === 'modified'
    && $item['label'] === 'Início' && $item['published']['label'] === 'Home'
    && $item['draft']['label'] === 'Início' && $item['draft']['position'] === 1, $item);
check('e grava só o rascunho', $db->query('SELECT label FROM navigation_menus WHERE id = 1')->fetchColumn() === 'Home');
[, $public] = call('GET', '/menus');
check('rota pública continua com o publicado', $public === $publicMenus, $public);
[$status, $item] = call('PUT', '/admin/menus/1', $menuBody('Home'), $token);
check('voltar aos valores publicados descarta o rascunho', $status === 200
    && $item['status'] === 'published' && $item['draft'] === null, $item);
check('sem linha em item_drafts', $db->query('SELECT COUNT(*) FROM item_drafts')->fetchColumn() == 0);
[$status, $item] = call('PUT', '/admin/menus/1', $menuBody('Home', ['active' => false]), $token);
check('desativar também é rascunho', $item['status'] === 'modified' && $item['draft']['active'] === false
    && $item['published']['active'] === true && count(call('GET', '/menus')[1]) === 4, $item);
[$status, $body] = call('PUT', '/admin/menus/1', ['type' => 'webview', 'label' => 'X', 'icon' => 'web', 'url' => 'https://example.com'], $token);
check('rascunho passa pela mesma validação (allowlist)', $status === 422 && isset($body['fields']['url']), $body);

echo "Rascunhos: criação e exclusão\n";
[$status, $new] = call('POST', '/admin/menus', ['type' => 'drawer', 'label' => 'Mais', 'icon' => 'menu'], $token);
check('criar gera um item novo, sem publicado', $status === 201 && $new['status'] === 'new'
    && $new['published'] === null && $new['draft']['label'] === 'Mais' && $new['position'] === 4, $new);
check('item novo não aparece na rota pública', count(call('GET', '/menus')[1]) === 4);
[$status, $item] = call('PUT', "/admin/menus/{$new['id']}", ['type' => 'drawer', 'label' => 'Mais opções', 'icon' => 'menu'], $token);
check('editar um novo continua novo', $item['status'] === 'new' && $item['draft']['label'] === 'Mais opções', $item);

[$status] = call('DELETE', '/admin/menus/3', token: $token);
check('excluir um publicado dá 204', $status === 204);
[, $list] = call('GET', '/admin/menus', token: $token);
$card = array_values(array_filter($list, fn ($i) => $i['id'] === 3))[0] ?? null;
check('e deixa a exclusão pendente, com o publicado no topo', $card !== null && $card['status'] === 'deleted'
    && $card['draft'] === null && $card['label'] === 'Card' && $card['published']['label'] === 'Card', $card);
check('o app ainda vê o item', in_array('Card', array_column(call('GET', '/menus')[1], 'label'), true));
[$status] = call('DELETE', '/admin/menus/3', token: $token);
check('excluir de novo é inofensivo', $status === 204);
[$status] = call('PUT', '/admin/menus/3', ['type' => 'drawer', 'label' => 'X', 'icon' => 'menu'], $token);
check('editar um item com exclusão pendente dá 409', $status === 409, $status);

echo "Rascunhos: pré-visualização\n";
[$status] = call('POST', '/admin/preview-token', []);
check('token de pré-visualização exige login', $status === 401, $status);
[$status] = call('POST', '/admin/preview-token', [], 'inventado');
check('e não aceita token inválido', $status === 401, $status);
[$status, $body] = call('POST', '/admin/preview-token', [], $token);
check('admin gera token de pré-visualização', $status === 201 && strlen($body['token'] ?? '') === 64, $body);
check('válido por 1 hora', abs(strtotime($body['expiresAt'] ?? '') - (time() + 3600)) < 60, $body);
$preview = $body['token'];
check('token de pré-visualização não fica em texto puro',
    $db->query("SELECT COUNT(*) FROM preview_tokens WHERE token_hash = '$preview'")->fetchColumn() == 0
    && $db->query("SELECT COUNT(*) FROM preview_tokens WHERE token_hash = '" . hash('sha256', $preview) . "'")->fetchColumn() == 1);
[$status, $draftMenus, $headers] = call('GET', "/menus?preview=$preview");
check('GET /menus?preview mostra o rascunho: inativo e excluído fora, novo dentro', $status === 200
    && array_column($draftMenus, 'label') === ['Pix', 'Menu', 'Mais opções'], $draftMenus);
check('pré-visualização mantém CORS público', ($headers['Access-Control-Allow-Origin'] ?? null) === '*');
[$status, $draftDrawer] = call('GET', "/drawer-items?preview=$preview");
check('GET /drawer-items?preview também', $status === 200 && $draftDrawer === $publicDrawer, $draftDrawer);
[$status, $body] = call('GET', '/menus?preview=inventado');
check('token inválido dá 401 (não cai no publicado)', $status === 401, $body);
[$status] = call('GET', '/drawer-items?preview=');
check('token vazio dá 401', $status === 401, $status);
[$status] = call('GET', "/menus?preview=$token");
check('token de login do admin não vale como pré-visualização', $status === 401, $status);
[, $body] = call('POST', '/admin/preview-token', [], $token);
$expired = $body['token'];
$db->exec("UPDATE preview_tokens SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE token_hash = '" . hash('sha256', $expired) . "'");
[$status] = call('GET', "/menus?preview=$expired");
check('token vencido dá 401', $status === 401, $status);
check('rota pública sem preview segue igual', call('GET', '/menus')[1] === $publicMenus);

echo "Rascunhos: publicar e descartar\n";
foreach (['publish', 'discard'] as $action) {
    [$status] = call('POST', "/admin/menus/1/$action", []);
    check("$action exige login", $status === 401, $status);
    [$status] = call('POST', "/admin/menus/999/$action", [], $token);
    check("$action de inexistente dá 404", $status === 404, $status);
}
[$status, $item] = call('POST', '/admin/menus/1/publish', [], $token);
check('publicar um alterado aplica o rascunho', $status === 200 && $item['status'] === 'published'
    && $item['draft'] === null && $item['published']['active'] === false, $item);
check('e o app deixa de ver o item inativo', !in_array('Home', array_column(call('GET', '/menus')[1], 'label'), true));
[$status] = call('POST', '/admin/menus/1/publish', [], $token);
check('publicar sem rascunho dá 409', $status === 409, $status);
[$status] = call('POST', '/admin/menus/1/discard', [], $token);
check('descartar sem rascunho dá 409', $status === 409, $status);

[$status, $item] = call('POST', "/admin/menus/{$new['id']}/publish", [], $token);
check('publicar um novo o mostra no app', $status === 200 && $item['status'] === 'published'
    && $item['published']['label'] === 'Mais opções'
    && in_array('Mais opções', array_column(call('GET', '/menus')[1], 'label'), true), $item);

[$status] = call('POST', '/admin/menus/3/publish', [], $token);
check('publicar uma exclusão dá 204 e apaga a linha', $status === 204
    && $db->query('SELECT COUNT(*) FROM navigation_menus WHERE id = 3')->fetchColumn() == 0
    && $db->query('SELECT COUNT(*) FROM item_drafts')->fetchColumn() == 0);
check('o app deixa de ver o item excluído', !in_array('Card', array_column(call('GET', '/menus')[1], 'label'), true));

call('PUT', '/admin/menus/2', ['type' => 'page', 'label' => 'Pix novo', 'icon' => 'pix', 'route' => 'pix'], $token);
[$status, $item] = call('POST', '/admin/menus/2/discard', [], $token);
check('descartar um alterado volta ao publicado', $status === 200 && $item['status'] === 'published'
    && $item['label'] === 'Pix' && $item['draft'] === null, $item);
[, $temp] = call('POST', '/admin/menus', ['type' => 'drawer', 'label' => 'Temp', 'icon' => 'menu'], $token);
[$status] = call('POST', "/admin/menus/{$temp['id']}/discard", [], $token);
check('descartar um novo o apaga', $status === 204
    && $db->query("SELECT COUNT(*) FROM navigation_menus WHERE id = {$temp['id']}")->fetchColumn() == 0);
call('DELETE', '/admin/menus/4', token: $token);
[$status, $item] = call('POST', '/admin/menus/4/discard', [], $token);
check('descartar uma exclusão (Desfazer) volta ao publicado', $status === 200 && $item['status'] === 'published', $item);
[$status] = call('DELETE', "/admin/menus/{$temp['id']}", token: $token);
check('excluir um novo que já foi descartado dá 404', $status === 404, $status);

[, $new] = call('POST', '/admin/drawer-items', ['kind' => 'section', 'label' => 'Ajuda'], $token);
[$status, $item] = call('POST', "/admin/drawer-items/{$new['id']}/publish", [], $token);
$publicDrawer = call('GET', '/drawer-items')[1];
check('publicar no drawer também', $status === 200 && $item['status'] === 'published'
    && end($publicDrawer) === ['kind' => 'section', 'label' => 'Ajuda'], $item);

echo "Rascunhos: ordem\n";
[, $list] = call('GET', '/admin/menus', token: $token);
$ids = array_column($list, 'id'); // [2, 1, 4, novo]
[$status, $same] = call('PUT', '/admin/menus/order', ['ids' => $ids], $token);
check('reordenar na mesma ordem não cria rascunhos', $status === 200
    && array_unique(array_column($same, 'status')) === ['published'], $same);
$last = end($ids);
[$status, $list] = call('PUT', '/admin/menus/order', ['ids' => [$last, ...array_slice($ids, 0, -1)]], $token);
check('mover o último para o início altera as posições do rascunho', array_column($list, 'id') === [$last, 2, 1, 4]
    && array_column($list, 'position') === [0, 1, 2, 3]
    // O 4 já estava na posição 3 (publicada): não muda.
    && array_column($list, 'status') === ['modified', 'modified', 'modified', 'published'], $list);
check('com a posição publicada e a do rascunho no diff', $list[0]['published']['position'] === 4 && $list[0]['draft']['position'] === 0, $list[0]);
call('POST', "/admin/menus/$last/publish", [], $token);
[, $public] = call('GET', '/menus');
check('publicar só um item aplica só a posição dele (empate de posição: vence o menor id)',
    array_column($public, 'label') === ['Pix', 'Mais opções', 'Menu'], $public);
[, $list] = call('GET', '/admin/menus', token: $token);
check('os outros continuam com a posição no rascunho', array_column($list, 'status') === ['published', 'modified', 'modified', 'published'], $list);
foreach ([2, 1] as $menuId) {
    call('POST', "/admin/menus/$menuId/publish", [], $token);
}
[, $public] = call('GET', '/menus');
check('publicados todos, vale a ordem nova', array_column($public, 'label') === ['Mais opções', 'Pix', 'Menu'], $public);
check('reordenar exige login', call('PUT', '/admin/menus/order', ['ids' => $ids])[0] === 401);

echo "Contas do app: cadastro\n";
$ip = '203.0.113.10';
[$status, $body] = call('POST', '/auth/register', ['name' => ' ', 'email' => 'nao-e-email', 'password' => 'curta'], ip: $ip);
check('cadastro inválido dá 422 com os 3 campos', $status === 422 && $body['error'] === 'Dados inválidos'
    && array_keys($body['fields']) === ['name', 'email', 'password'], $body);
check('mensagens de validação em português',
    ($body['fields']['password'] ?? null) === 'A senha deve ter ao menos 10 caracteres'
    && ($body['fields']['email'] ?? null) === 'Informe um e-mail válido', $body);
[$status, $body] = call('POST', '/auth/register', ['name' => str_repeat('a', 101), 'email' => 'a@b.co', 'password' => str_repeat('x', 73)], ip: $ip);
check('nome com 101 caracteres e senha com 73 dão 422', $status === 422
    && isset($body['fields']['name'], $body['fields']['password']) && !isset($body['fields']['email']), $body);
[$status, $body] = call('POST', '/auth/register', ['name' => 'Maria', 'email' => str_repeat('a', 180) . '@example.com', 'password' => 'senha-bem-longa'], ip: $ip);
check('e-mail longo demais dá 422', $status === 422 && isset($body['fields']['email']), $body);
[$status] = call('POST', '/auth/register', '[1]', ip: $ip);
check('cadastro com corpo que não é objeto dá 400', $status === 400);
check('erro de validação não gasta o limite de cadastros',
    $db->query("SELECT COUNT(*) FROM app_auth_attempts WHERE ip = '$ip'")->fetchColumn() == 0);

[$status, $body] = call('POST', '/auth/register', ['name' => '  Maria   da Silva ', 'email' => ' Maria@Example.COM ', 'password' => 'senha-do-app-1'], ip: $ip);
check('cadastro dá 201 com token e usuário', $status === 201 && strlen($body['token'] ?? '') === 64
    && $body['user'] === ['id' => $body['user']['id'] ?? null, 'name' => 'Maria da Silva', 'email' => 'maria@example.com']
    && is_int($body['user']['id']), $body);
check('expiresAt em 30 dias', abs(strtotime($body['expiresAt'] ?? '') - (time() + 30 * 86400)) < 60, $body);
$appToken = $body['token'];
$appUserId = $body['user']['id'];
check('token do app não fica em texto puro no banco',
    $db->query("SELECT COUNT(*) FROM app_user_tokens WHERE token_hash = '$appToken'")->fetchColumn() == 0
    && $db->query("SELECT COUNT(*) FROM app_user_tokens WHERE token_hash = '" . hash('sha256', $appToken) . "'")->fetchColumn() == 1);
check('senha guardada com bcrypt', password_verify('senha-do-app-1',
    (string) $db->query("SELECT password_hash FROM app_users WHERE id = $appUserId")->fetchColumn()));
check('conta do app não vira admin',
    $db->query("SELECT COUNT(*) FROM admin_users WHERE username LIKE '%maria%'")->fetchColumn() == 0);

[$status, $body] = call('POST', '/auth/register', ['name' => 'Outra Maria', 'email' => 'MARIA@example.com', 'password' => 'outra-senha-longa'], ip: $ip);
check('e-mail já cadastrado (sem diferenciar maiúsculas) dá 409', $status === 409
    && isset($body['fields']['email']), $body);

echo "Contas do app: login\n";
[$status, $body] = call('POST', '/auth/login', ['email' => 'MARIA@example.com ', 'password' => 'senha-do-app-1'], ip: $ip);
check('login dá 200 com token e usuário', $status === 200 && strlen($body['token'] ?? '') === 64
    && $body['user'] === ['id' => $appUserId, 'name' => 'Maria da Silva', 'email' => 'maria@example.com']
    && isset($body['expiresAt']), $body);
$appToken2 = $body['token'];
check('cada login gera um token novo', $appToken2 !== $appToken);
[$status, $body] = call('POST', '/auth/login', ['email' => 'maria@example.com', 'password' => 'errada'], ip: $ip);
check('senha errada dá 401 genérico', $status === 401 && $body === ['error' => 'E-mail ou senha inválidos'], $body);
[$status, $body2] = call('POST', '/auth/login', ['email' => 'ninguem@example.com', 'password' => 'errada'], ip: $ip);
check('e-mail inexistente dá o mesmo 401', $status === 401 && $body2 === $body, $body2);
[$status] = call('POST', '/auth/login', ['email' => 'maria@example.com'], ip: $ip);
check('login sem senha dá 422', $status === 422);
check('admin não entra pelo login do app',
    call('POST', '/auth/login', ['email' => 'roni', 'password' => 'senha-bem-longa'], ip: '203.0.113.11')[0] === 401);

echo "Contas do app: sessão\n";
[$status, $body] = call('GET', '/auth/me', token: $appToken);
check('GET /auth/me devolve o usuário', $status === 200
    && $body === ['user' => ['id' => $appUserId, 'name' => 'Maria da Silva', 'email' => 'maria@example.com']], $body);
[$status] = call('GET', '/auth/me');
check('/auth/me sem token dá 401', $status === 401);
[$status] = call('GET', '/auth/me', token: 'inventado');
check('/auth/me com token inválido dá 401', $status === 401);
[$status] = call('GET', '/auth/me', token: $token);
check('token de admin não vale em /auth/me', $status === 401, $status);
[$status] = call('GET', '/admin/menus', token: $appToken);
check('token do app não vale em /admin', $status === 401, $status);
[$status] = call('POST', '/auth/logout', token: $token);
check('logout do app com token de admin não derruba o admin',
    $status === 204 && call('GET', '/admin/menus', token: $token)[0] === 200);

$db->exec("UPDATE app_user_tokens SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE token_hash = '" . hash('sha256', $appToken2) . "'");
[$status] = call('GET', '/auth/me', token: $appToken2);
check('token vencido dá 401', $status === 401, $status);

[$status] = call('POST', '/auth/logout', token: $appToken);
check('logout do app dá 204', $status === 204);
[$status] = call('GET', '/auth/me', token: $appToken);
check('token do app não vale mais após logout', $status === 401, $status);
[$status] = call('POST', '/auth/logout');
check('logout sem token também dá 204', $status === 204);

echo "Contas do app: CORS\n";
[, , $headers] = call('POST', '/auth/login', ['email' => 'x@example.com', 'password' => 'y'], origin: 'https://app.example.com', ip: '203.0.113.12');
check('origem do app recebe CORS em /auth', ($headers['Access-Control-Allow-Origin'] ?? null) === 'https://app.example.com'
    && str_contains($headers['Access-Control-Allow-Headers'] ?? '', 'Authorization'), $headers);
[$status, , $headers] = call('OPTIONS', '/auth/me', origin: 'https://app.example.com');
check('preflight de /auth/me dá 204 com CORS', $status === 204 && isset($headers['Access-Control-Allow-Origin']));
[, , $headers] = call('GET', '/auth/me', origin: 'https://evil.example.com');
check('origem desconhecida não recebe CORS em /auth', !isset($headers['Access-Control-Allow-Origin']), $headers);
[, , $headers] = call('GET', '/auth/me', origin: 'https://admin.example.com');
check('origem do admin não recebe CORS em /auth', !isset($headers['Access-Control-Allow-Origin']), $headers);
[, , $headers] = call('GET', '/admin/menus', origin: 'https://app.example.com');
check('origem do app não recebe CORS em /admin', !isset($headers['Access-Control-Allow-Origin']), $headers);
$noAppOrigins = $config;
unset($noAppOrigins['app_origins']);
$response = App::handle($noAppOrigins, new Request('OPTIONS', '/auth/login', ['origin' => 'https://rppay.ronipaschoal.com.br'], ''), fn () => $db);
check('sem app_origins na configuração, vale a origem de produção do app',
    ($response->headers['Access-Control-Allow-Origin'] ?? null) === 'https://rppay.ronipaschoal.com.br');

echo "Contas do app: bloqueios\n";
for ($i = 0; $i < 5; $i++) {
    call('POST', '/auth/login', ['email' => 'maria@example.com', 'password' => 'errada'], ip: "203.0.113.2$i");
}
[$status] = call('POST', '/auth/login', ['email' => 'maria@example.com', 'password' => 'senha-do-app-1'], ip: '203.0.113.30');
check('5 senhas erradas bloqueiam a conta, mesmo de outros IPs', $status === 429, $status);
$db->exec("UPDATE app_users SET locked_until = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = $appUserId");
[$status] = call('POST', '/auth/login', ['email' => 'maria@example.com', 'password' => 'senha-do-app-1'], ip: '203.0.113.30');
check('vencido o bloqueio, a conta volta a entrar', $status === 200, $status);
check('e o contador de falhas da conta zera',
    (int) $db->query("SELECT failed_attempts FROM app_users WHERE id = $appUserId")->fetchColumn() === 0);

$ip = '198.51.100.50';
for ($i = 1; $i <= 10; $i++) {
    [$status] = call('POST', '/auth/login', ['email' => "spray$i@example.com", 'password' => 'errada'], ip: $ip);
}
check('10 falhas de login do mesmo IP ainda dão 401', $status === 401, $status);
[$status] = call('POST', '/auth/login', ['email' => 'maria@example.com', 'password' => 'senha-do-app-1'], ip: $ip);
check('na 11ª o IP leva 429, mesmo com a senha certa', $status === 429, $status);
check('o limite do app não bloqueia o login do admin no mesmo IP',
    call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa'], ip: $ip)[0] === 200);
$db->exec("UPDATE app_auth_attempts SET window_started_at = UTC_TIMESTAMP() - INTERVAL 16 MINUTE WHERE ip = '$ip' AND action = 'login'");
[$status] = call('POST', '/auth/login', ['email' => 'maria@example.com', 'password' => 'senha-do-app-1'], ip: $ip);
check('vencida a janela de 15 min, o IP volta a entrar', $status === 200, $status);

$ip = '198.51.100.60';
for ($i = 1; $i <= 10; $i++) {
    [$status] = call('POST', '/auth/register', ['name' => "Pessoa $i", 'email' => "pessoa$i@example.com", 'password' => 'senha-bem-longa'], ip: $ip);
}
check('10 cadastros do mesmo IP são aceitos', $status === 201, $status);
[$status, $body] = call('POST', '/auth/register', ['name' => 'Pessoa 11', 'email' => 'pessoa11@example.com', 'password' => 'senha-bem-longa'], ip: $ip);
check('o 11º cadastro do mesmo IP leva 429', $status === 429, $body);
check('e a conta não é criada',
    $db->query("SELECT COUNT(*) FROM app_users WHERE email = 'pessoa11@example.com'")->fetchColumn() == 0);
[$status] = call('POST', '/auth/register', ['name' => 'Pessoa 11', 'email' => 'pessoa11@example.com', 'password' => 'senha-bem-longa'], ip: '198.51.100.61');
check('outro IP continua cadastrando', $status === 201, $status);
$db->exec("UPDATE app_auth_attempts SET window_started_at = UTC_TIMESTAMP() - INTERVAL 61 MINUTE WHERE ip = '$ip' AND action = 'register'");
[$status] = call('POST', '/auth/register', ['name' => 'Pessoa 12', 'email' => 'pessoa12@example.com', 'password' => 'senha-bem-longa'], ip: $ip);
check('vencida a janela de 1 hora, o IP volta a cadastrar', $status === 201, $status);
$ip = '198.51.100.70';
for ($i = 1; $i <= 10; $i++) {
    call('POST', '/auth/register', ['name' => 'Maria', 'email' => 'maria@example.com', 'password' => 'senha-bem-longa'], ip: $ip);
}
[$status] = call('POST', '/auth/register', ['name' => 'Maria', 'email' => 'maria@example.com', 'password' => 'senha-bem-longa'], ip: $ip);
check('e-mails repetidos também gastam o limite (409 vira 429)', $status === 429, $status);

$db->exec("DELETE FROM app_users WHERE id = $appUserId");
check('excluir a conta apaga os tokens dela',
    $db->query("SELECT COUNT(*) FROM app_user_tokens WHERE user_id = $appUserId")->fetchColumn() == 0);

echo "Conta do app: saldo e depósito\n";
[, $body] = call('POST', '/auth/register', ['name' => 'Ana Conta', 'email' => 'ana@example.com', 'password' => 'senha-da-ana-1'], ip: '203.0.113.80');
$anaToken = $body['token'];
$anaId = $body['user']['id'];
[, $body] = call('POST', '/auth/register', ['name' => 'Beto Conta', 'email' => 'beto@example.com', 'password' => 'senha-do-beto-1'], ip: '203.0.113.81');
$betoToken = $body['token'];
$betoId = $body['user']['id'];
$keyN = 0;
/** Chama com o token e uma Idempotency-Key nova (ou a dada). */
function money(string $method, string $path, string $token, mixed $body = null, ?string $key = null): array
{
    global $keyN;
    $key ??= 'teste-' . (++$keyN);
    return call($method, $path, $body, $token, headers: ['idempotency-key' => $key]);
}

foreach ([['GET', '/account'], ['GET', '/account/transactions'], ['GET', '/account/transactions/1'],
    ['POST', '/account/deposits'], ['POST', '/pix/payments']] as [$method, $path]) {
    [$status] = call($method, $path, ['amountCents' => 100], headers: ['idempotency-key' => 'x']);
    check("$method $path sem token dá 401", $status === 401, $status);
}
[$status] = call('GET', '/account', token: $token);
check('token de admin não vale em /account', $status === 401, $status);

[$status, $body] = call('GET', '/account', token: $anaToken);
check('conta nova começa com R$ 0,00', $status === 200 && $body === ['balanceCents' => 0], $body);
// Contas criadas antes da 0005 não têm linha em accounts: a migração cria.
$db->exec("INSERT INTO app_users (name, email, password_hash) VALUES ('Antiga', 'antiga@example.com', 'x')");
$oldUserId = (int) $db->lastInsertId();
$db->exec("DELETE FROM schema_migrations WHERE version = '0005_accounts.sql'");
$applied = (new Migrator($db, $migrationsDir))->migrate();
check('a 0005 roda de novo sem erro e cria a conta das contas que já existiam', $applied === ['0005_accounts.sql']
    && $db->query("SELECT balance_cents FROM accounts WHERE user_id = $oldUserId")->fetchColumn() == 0
    && $db->query("SELECT COUNT(*) FROM app_users u LEFT JOIN accounts a ON a.user_id = u.id WHERE a.user_id IS NULL")->fetchColumn() == 0, $applied);
$db->exec("DELETE FROM app_users WHERE id = $oldUserId");
[$status, $body] = call('GET', '/account/transactions', token: $anaToken);
check('extrato vazio', $status === 200 && $body === ['items' => [], 'nextBefore' => null], $body);

[$status, $body] = call('POST', '/account/deposits', ['amountCents' => 100], $anaToken);
check('depósito sem Idempotency-Key dá 400', $status === 400 && str_contains($body['error'], 'Idempotency-Key'), $body);
[$status] = call('POST', '/account/deposits', ['amountCents' => 100], $anaToken, headers: ['idempotency-key' => str_repeat('a', 65)]);
check('Idempotency-Key longa demais dá 400', $status === 400, $status);
foreach ([0, -100, 10.5, '100', null, 1_000_001] as $amount) {
    [$status, $body] = money('POST', '/account/deposits', $anaToken, ['amountCents' => $amount]);
    check('depósito de ' . json_encode($amount) . ' dá 422', $status === 422 && isset($body['fields']['amountCents']), $body);
}
check('limite do depósito em português', $body['fields']['amountCents'] === 'O valor máximo por operação é R$ 10.000,00', $body);
check('depósitos inválidos não mexem no saldo',
    call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 0]);

[$status, $deposit] = money('POST', '/account/deposits', $anaToken, ['amountCents' => 1_000_000], 'dep-1');
check('depósito de R$ 10.000,00 (o limite) dá 201', $status === 201 && $deposit['type'] === 'deposit'
    && $deposit['amountCents'] === 1_000_000 && $deposit['balanceAfterCents'] === 1_000_000
    && $deposit['pixKey'] === null && is_int($deposit['id'])
    && abs(strtotime($deposit['createdAt']) - time()) < 60 && str_ends_with($deposit['createdAt'], 'Z'), $deposit);
check('o saldo aumenta na hora', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 1_000_000]);

[$status, $body, $headers] = money('POST', '/account/deposits', $anaToken, ['amountCents' => 1_000_000], 'dep-1');
check('repetir com a mesma Idempotency-Key devolve a transação original', $status === 201 && $body === $deposit
    && ($headers['Idempotent-Replayed'] ?? null) === 'true', $body);
check('e não deposita de novo', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 1_000_000]
    && $db->query("SELECT COUNT(*) FROM account_transactions WHERE user_id = $anaId")->fetchColumn() == 1);
[$status, $body] = money('POST', '/account/deposits', $anaToken, ['amountCents' => 500], 'dep-1');
check('mesma chave com outro valor dá 422', $status === 422
    && $body['error'] === 'Idempotency-Key já usada em outra operação', $body);
[$status, $body] = money('POST', '/account/deposits', $betoToken, ['amountCents' => 2_500], 'dep-1');
check('a mesma chave vale à parte para cada usuário', $status === 201 && $body['balanceAfterCents'] === 2_500, $body);
check('o saldo é de cada usuário', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 1_000_000]
    && call('GET', '/account', token: $betoToken)[1] === ['balanceCents' => 2_500]);

echo "Conta do app: Pix\n";
$pix = fn (array $data, ?string $key = null, ?string $tok = null) => money('POST', '/pix/payments', $tok ?? $anaToken,
    $data + ['amountCents' => 1_000, 'key' => 'maria@example.com', 'password' => 'senha-da-ana-1'], $key);

[$status, $body] = $pix(['key' => '529.982.247-25', 'keyType' => 'cpf', 'description' => '  Almoço  de   sexta ', 'amountCents' => 12_345], 'pix-1');
check('Pix com CPF dá 201 e debita', $status === 201 && $body['type'] === 'pix_out'
    && $body['amountCents'] === 12_345 && $body['balanceAfterCents'] === 1_000_000 - 12_345
    && $body['pixKey'] === '52998224725' && $body['pixKeyType'] === 'cpf'
    && $body['description'] === 'Almoço de sexta', $body);
$pix1 = $body;
check('saldo depois do Pix', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 987_655]);
[$status, $body] = $pix(['key' => '529.982.247-25', 'keyType' => 'cpf', 'description' => '  Almoço  de   sexta ', 'amountCents' => 12_345], 'pix-1');
check('Pix repetido com a mesma chave não debita de novo', $status === 201 && $body === $pix1
    && call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 987_655], $body);

$validKeys = [
    [['key' => '11.222.333/0001-81', 'keyType' => 'cnpj'], '11222333000181', 'cnpj'],
    [['key' => ' Fulano@Example.COM ', 'keyType' => 'email'], 'fulano@example.com', 'email'],
    [['key' => '+55 (11) 98765-4321', 'keyType' => 'phone'], '+5511987654321', 'phone'],
    [['key' => '21987654321', 'keyType' => 'phone'], '+5521987654321', 'phone'],
    [['key' => '123E4567-E89B-12D3-A456-426614174000', 'keyType' => 'random'], '123e4567-e89b-12d3-a456-426614174000', 'random'],
    [['key' => '529.982.247-25'], '52998224725', 'cpf'],
    [['key' => 'ana.paula@example.com'], 'ana.paula@example.com', 'email'],
    [['key' => '+5511987654321'], '+5511987654321', 'phone'],
    [['key' => '11222333000181'], '11222333000181', 'cnpj'],
];
foreach ($validKeys as [$data, $normalized, $type]) {
    [$status, $body] = $pix($data + ['amountCents' => 1]);
    check('chave ' . $data['key'] . ' (' . ($data['keyType'] ?? 'sem tipo') . ") vale como $type",
        $status === 201 && $body['pixKey'] === $normalized && $body['pixKeyType'] === $type, $body);
}
$invalidKeys = [
    [['key' => '529.982.247-24', 'keyType' => 'cpf'], 'CPF inválido'],
    [['key' => '111.111.111-11', 'keyType' => 'cpf'], 'CPF inválido'],
    [['key' => '5299822472', 'keyType' => 'cpf'], 'CPF inválido'],
    [['key' => '11.222.333/0001-80', 'keyType' => 'cnpj'], 'CNPJ inválido'],
    [['key' => 'nao-e-email', 'keyType' => 'email'], 'E-mail inválido'],
    [['key' => str_repeat('a', 70) . '@example.com', 'keyType' => 'email'], 'E-mail inválido'],
    [['key' => '+1 555 123 4567', 'keyType' => 'phone'], 'Celular inválido (use +55, DDD e o número)'],
    [['key' => '+55 11 3456-7890', 'keyType' => 'phone'], 'Celular inválido (use +55, DDD e o número)'],
    [['key' => '123e4567-e89b-12d3-a456', 'keyType' => 'random'], 'Chave aleatória inválida'],
    [['key' => '529.982.247-24'], 'CPF inválido'],
    [['key' => 'qualquer coisa'], 'Chave Pix inválida'],
    [['key' => '  '], 'Informe a chave Pix'],
];
foreach ($invalidKeys as [$data, $message]) {
    [$status, $body] = $pix($data);
    check('chave ' . json_encode($data['key']) . " dá 422: $message", $status === 422
        && ($body['fields']['key'] ?? null) === $message, $body);
}
[$status, $body] = $pix(['keyType' => 'banco']);
check('tipo de chave desconhecido dá 422', $status === 422 && isset($body['fields']['keyType']), $body);
[$status, $body] = $pix(['description' => str_repeat('x', 141)]);
check('descrição com mais de 140 caracteres dá 422', $status === 422 && isset($body['fields']['description']), $body);
foreach ([0, -1, 1_000_001, 99.9] as $amount) {
    [$status, $body] = $pix(['amountCents' => $amount]);
    check('Pix de ' . json_encode($amount) . ' dá 422', $status === 422 && isset($body['fields']['amountCents']), $body);
}
[$status, $body] = money('POST', '/pix/payments', $anaToken, ['amountCents' => 100, 'key' => 'maria@example.com']);
check('Pix sem senha dá 422', $status === 422 && ($body['fields']['password'] ?? null) === 'Informe a senha', $body);
$balance = call('GET', '/account', token: $anaToken)[1]['balanceCents'];
check('Pix recusados não mexem no saldo', $balance === 987_655 - 9, $balance);

[$status, $body] = $pix(['amountCents' => 1_000_000]);
check('Pix de R$ 10.000,00 com saldo menor dá 422 Saldo insuficiente', $status === 422
    && $body['error'] === 'Saldo insuficiente', $body);
[$status, $body] = $pix(['amountCents' => $balance]);
check('Pix de todo o saldo deixa R$ 0,00', $status === 201 && $body['balanceAfterCents'] === 0, $body);
[$status, $body] = $pix(['amountCents' => 1]);
check('com saldo zero, até R$ 0,01 dá Saldo insuficiente', $status === 422 && $body['error'] === 'Saldo insuficiente', $body);
check('o saldo nunca fica negativo', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 0]);
[$status] = $pix(['amountCents' => 2_500, 'password' => 'senha-do-beto-1'], tok: $betoToken);
check('Pix para a chave de outro usuário só debita quem envia', $status === 201
    && call('GET', '/account', token: $betoToken)[1] === ['balanceCents' => 0]
    && call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 0]);

echo "Conta do app: senha do Pix\n";
money('POST', '/account/deposits', $anaToken, ['amountCents' => 50_000]);
[$status, $body] = $pix(['password' => 'senha-errada']);
check('senha errada dá 403 Senha incorreta (não 401: a sessão continua)', $status === 403
    && $body['error'] === 'Senha incorreta', $body);
check('e não debita', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 50_000]);
[$status] = $pix([]);
check('senha certa depois de uma errada funciona e zera o contador', $status === 201
    && (int) $db->query("SELECT pix_failed_attempts FROM accounts WHERE user_id = $anaId")->fetchColumn() === 0, $status);
for ($i = 1; $i <= 5; $i++) {
    [$status] = $pix(['password' => "errada-$i"]);
}
check('a 5ª senha errada seguida ainda dá 403', $status === 403, $status);
[$status, $body] = $pix([]);
check('depois disso o Pix fica bloqueado (429), mesmo com a senha certa', $status === 429
    && str_contains($body['error'], 'Muitas tentativas'), $body);
check('o bloqueio do Pix não bloqueia o login',
    call('POST', '/auth/login', ['email' => 'ana@example.com', 'password' => 'senha-da-ana-1'], ip: '203.0.113.82')[0] === 200);
check('nem o Pix dos outros usuários', $pix(['amountCents' => 1, 'password' => 'senha-do-beto-1'], tok: $betoToken)[1]['error'] === 'Saldo insuficiente');
$db->exec("UPDATE accounts SET pix_locked_until = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE user_id = $anaId");
[$status] = $pix([]);
check('vencidos os 15 minutos, o Pix volta a funcionar', $status === 201, $status);
check('saldo final da Ana', call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 48_000]);

echo "Conta do app: extrato\n";
[$status, $page] = call('GET', '/account/transactions?limit=3', token: $anaToken);
$total = (int) $db->query("SELECT COUNT(*) FROM account_transactions WHERE user_id = $anaId")->fetchColumn();
check('extrato com as mais novas primeiro', $status === 200 && count($page['items']) === 3
    && $page['items'][0]['id'] > $page['items'][1]['id'] && $page['items'][0]['balanceAfterCents'] === 48_000
    && $page['nextBefore'] === $page['items'][2]['id'], $page);
$seen = array_column($page['items'], 'id');
while ($page['nextBefore'] !== null) {
    [, $page] = call('GET', '/account/transactions?limit=3&before=' . $page['nextBefore'], token: $anaToken);
    $seen = array_merge($seen, array_column($page['items'], 'id'));
}
$sorted = $seen;
rsort($sorted);
check('páginas com before cobrem todo o extrato, em ordem e sem repetir', count($seen) === $total
    && count(array_unique($seen)) === $total && $seen === $sorted, $seen);
[, $page] = call('GET', '/account/transactions', token: $anaToken);
check('sem limit, até 20 itens', count($page['items']) === min(20, $total), count($page['items']));
foreach (['limit=0', 'limit=51', 'limit=abc', 'before=-1', 'before=0'] as $query) {
    [$status] = call('GET', "/account/transactions?$query", token: $anaToken);
    check("?$query dá 422", $status === 422, $status);
}
[, $page] = call('GET', '/account/transactions', token: $betoToken);
check('o extrato só tem as transações do usuário', count($page['items']) === 2
    && array_column($page['items'], 'type') === ['pix_out', 'deposit'], $page);

[$status, $body] = call('GET', "/account/transactions/{$pix1['id']}", token: $anaToken);
check('GET /account/transactions/{id} devolve o comprovante', $status === 200 && $body === $pix1, $body);
[$status, $body] = call('GET', "/account/transactions/{$pix1['id']}", token: $betoToken);
check('transação de outro usuário dá 404', $status === 404 && $body['error'] === 'Transação não encontrada', $body);
[$status] = call('GET', '/account/transactions/999999', token: $anaToken);
check('transação inexistente dá 404', $status === 404, $status);

echo "Conta do app: concorrência\n";
// Outra conexão segura a linha da conta (como uma requisição no meio do
// débito): a requisição espera a trava, e aqui a espera é de 1 segundo.
$other = Database::connect($dbConfig);
$other->beginTransaction();
$other->query("SELECT balance_cents FROM accounts WHERE user_id = $anaId FOR UPDATE");
$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
$logFile = sys_get_temp_dir() . '/rppay_lock_' . bin2hex(random_bytes(4)) . '.log';
$previousLog = ini_set('error_log', $logFile);
[$status] = $pix(['amountCents' => 48_000], 'lock-1');
ini_set('error_log', (string) $previousLog);
@unlink($logFile);
check('com a conta travada por outra transação, o Pix espera (e aqui desiste)', $status === 500, $status);
$other->rollBack();
$db->exec('SET SESSION innodb_lock_wait_timeout = 50');
check('nada foi gravado na tentativa que esperou',
    call('GET', '/account', token: $anaToken)[1] === ['balanceCents' => 48_000]
    && $db->query("SELECT COUNT(*) FROM account_transactions WHERE idempotency_key = 'lock-1'")->fetchColumn() == 0);
[$status] = $pix(['amountCents' => 48_000], 'lock-1');
[$status2, $body] = $pix(['amountCents' => 48_000], 'lock-2');
check('solta a trava, o primeiro débito passa e o segundo vê o saldo novo', $status === 201
    && $status2 === 422 && $body['error'] === 'Saldo insuficiente', [$status, $body]);
$db->beginTransaction();
$error = null;
try {
    $db->exec("UPDATE accounts SET balance_cents = -1 WHERE user_id = $anaId");
} catch (\PDOException $e) {
    $error = $e->getCode();
}
$db->rollBack();
check('o banco também recusa saldo negativo (CHECK)', $error !== null, $error);

echo "Conta do app: CORS\n";
[, , $headers] = call('GET', '/account', token: $anaToken, origin: 'https://app.example.com');
check('origem do app recebe CORS em /account', ($headers['Access-Control-Allow-Origin'] ?? null) === 'https://app.example.com'
    && str_contains($headers['Access-Control-Allow-Headers'] ?? '', 'Idempotency-Key'), $headers);
[$status, , $headers] = call('OPTIONS', '/pix/payments', origin: 'https://app.example.com');
check('preflight de /pix/payments dá 204 com CORS', $status === 204 && isset($headers['Access-Control-Allow-Origin']));
[, , $headers] = call('GET', '/account/transactions', token: $anaToken, origin: 'https://evil.example.com');
check('origem desconhecida não recebe CORS em /account', !isset($headers['Access-Control-Allow-Origin']), $headers);

$db->exec("DELETE FROM app_users WHERE id = $betoId");
check('excluir o usuário apaga a conta e o extrato dele',
    $db->query("SELECT COUNT(*) FROM accounts WHERE user_id = $betoId")->fetchColumn() == 0
    && $db->query("SELECT COUNT(*) FROM account_transactions WHERE user_id = $betoId")->fetchColumn() == 0);

echo "Conta do app: exclusão\n";
[, $body] = call('POST', '/auth/register', ['name' => 'Caio Exclui', 'email' => 'caio@example.com', 'password' => 'senha-do-caio-1'], ip: '203.0.113.90');
$caioToken = $body['token'];
$caioId = $body['user']['id'];
$caioToken2 = call('POST', '/auth/login', ['email' => 'caio@example.com', 'password' => 'senha-do-caio-1'], ip: '203.0.113.90')[1]['token'];
money('POST', '/account/deposits', $caioToken, ['amountCents' => 10_000], 'caio-dep-1');
money('POST', '/pix/payments', $caioToken, ['amountCents' => 1_000, 'key' => 'ana@example.com', 'password' => 'senha-do-caio-1'], 'caio-pix-1');
check('o usuário a excluir tem saldo e extrato', call('GET', '/account', token: $caioToken)[1] === ['balanceCents' => 9_000]
    && $db->query("SELECT COUNT(*) FROM account_transactions WHERE user_id = $caioId")->fetchColumn() == 2);
[$status] = call('DELETE', '/auth/me', ['password' => 'senha-do-caio-1']);
check('DELETE /auth/me sem token dá 401', $status === 401, $status);
[$status] = call('DELETE', '/auth/me', ['password' => 'senha-bem-longa'], token: $token);
check('token de admin não exclui conta do app', $status === 401, $status);
[$status, $body] = call('DELETE', '/auth/me', [], token: $caioToken);
check('sem senha dá 422 no campo password', $status === 422 && isset($body['fields']['password']), $body);
[$status] = call('DELETE', '/auth/me', '[1]', token: $caioToken);
check('corpo que não é objeto dá 400', $status === 400, $status);
[$status, $body] = call('DELETE', '/auth/me', ['password' => 'errada'], token: $caioToken);
check('senha errada dá 403 Senha incorreta', $status === 403 && $body['error'] === 'Senha incorreta', $body);
check('e não apaga nada', $db->query("SELECT COUNT(*) FROM app_users WHERE id = $caioId")->fetchColumn() == 1
    && call('GET', '/auth/me', token: $caioToken)[0] === 200);
for ($i = 2; $i <= 5; $i++) {
    [$status] = call('DELETE', '/auth/me', ['password' => "errada-$i"], token: $caioToken);
}
check('a 5ª senha errada seguida ainda dá 403', $status === 403, $status);
[$status, $body] = call('DELETE', '/auth/me', ['password' => 'senha-do-caio-1'], token: $caioToken);
check('depois disso a exclusão fica bloqueada (429), mesmo com a senha certa', $status === 429
    && str_contains($body['error'], 'Muitas tentativas'), $body);
[$status] = money('POST', '/pix/payments', $caioToken, ['amountCents' => 1, 'key' => 'ana@example.com', 'password' => 'senha-do-caio-1']);
check('o bloqueio vale também para o Pix (mesmo contador)', $status === 429, $status);
$db->exec("UPDATE accounts SET pix_locked_until = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE user_id = $caioId");
[, , $headers] = call('OPTIONS', '/auth/me', origin: 'https://app.example.com');
check('preflight libera DELETE para a origem do app', str_contains($headers['Access-Control-Allow-Methods'] ?? '', 'DELETE')
    && ($headers['Access-Control-Allow-Origin'] ?? null) === 'https://app.example.com', $headers);
$anaBefore = call('GET', '/account', token: $anaToken)[1];
[$status, $body, $headers] = call('DELETE', '/auth/me', ['password' => 'senha-do-caio-1'], token: $caioToken, origin: 'https://app.example.com');
check('senha certa exclui a conta: 204 sem corpo, com CORS', $status === 204 && $body === null
    && ($headers['Access-Control-Allow-Origin'] ?? null) === 'https://app.example.com', [$status, $body, $headers]);
$left = [];
foreach (['app_users' => 'id', 'app_user_tokens' => 'user_id', 'accounts' => 'user_id', 'account_transactions' => 'user_id'] as $table => $column) {
    $left[$table] = (int) $db->query("SELECT COUNT(*) FROM $table WHERE $column = $caioId")->fetchColumn();
}
check('usuário, sessões, conta e extrato (com as chaves de idempotência) foram apagados',
    $left === ['app_users' => 0, 'app_user_tokens' => 0, 'accounts' => 0, 'account_transactions' => 0], $left);
check('nenhuma sessão do usuário vale mais', call('GET', '/auth/me', token: $caioToken)[0] === 401
    && call('GET', '/account', token: $caioToken2)[0] === 401);
check('o login com a conta excluída falha',
    call('POST', '/auth/login', ['email' => 'caio@example.com', 'password' => 'senha-do-caio-1'], ip: '203.0.113.91')[0] === 401);
check('os outros usuários não mudam', call('GET', '/account', token: $anaToken)[1] === $anaBefore
    && call('GET', '/auth/me', token: $anaToken)[0] === 200);
[$status] = call('POST', '/auth/register', ['name' => 'Caio de Novo', 'email' => 'caio@example.com', 'password' => 'senha-do-caio-2'], ip: '203.0.113.91');
check('o e-mail fica livre para um novo cadastro', $status === 201, $status);

echo "Migrações\n";
$realFiles = array_map('basename', glob("$migrationsDir/*.sql"));
sort($realFiles);
check('banco vazio recebe todas as migrações, em ordem', $initialMigrations === $realFiles
    && array_slice($realFiles, 0, 2) === ['0001_initial.sql', '0002_login_attempts.sql'], $initialMigrations);
check('cada uma fica registrada em schema_migrations',
    $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(\PDO::FETCH_COLUMN) === $realFiles);
check('rodar de novo não aplica nada', (new Migrator($db, $migrationsDir))->migrate() === []);
// Produção: as tabelas já existem, mas schema_migrations ainda não.
$menusBefore = $db->query('SELECT COUNT(*) FROM navigation_menus')->fetchColumn();
$db->exec('DROP TABLE schema_migrations');
check('com as tabelas já criadas (produção), só marca como aplicadas',
    (new Migrator($db, $migrationsDir))->migrate() === $realFiles
    && $db->query('SELECT COUNT(*) FROM navigation_menus')->fetchColumn() === $menusBefore);

check('divide comandos fora de strings e comentários', Migrator::statements(
    "-- comentário; com ponto e vírgula\nCREATE TABLE a (x TEXT DEFAULT 'a;b'); # outro; comentário\n"
    . "INSERT INTO a VALUES ('it''s; \\' ok'), (\"c;d\") /* bloco; */ ;\n;\n-- fim sem comando"
) === [
    // Os comentários ficam no comando; o que importa é onde ele é dividido.
    "-- comentário; com ponto e vírgula\nCREATE TABLE a (x TEXT DEFAULT 'a;b')",
    "# outro; comentário\nINSERT INTO a VALUES ('it''s; \\' ok'), (\"c;d\") /* bloco; */",
]);
check('último comando sem ; também vale', Migrator::statements("SELECT 1;\nSELECT 2\n") === ['SELECT 1', 'SELECT 2']);

// Um diretório de mentira: as reais + 0090 (vários comandos), 0091 (quebra
// no 2º comando) e 0092 (não pode rodar).
$fakeDir = sys_get_temp_dir() . '/rppay_migrations_' . bin2hex(random_bytes(4));
mkdir($fakeDir);
foreach ($realFiles as $file) {
    copy("$migrationsDir/$file", "$fakeDir/$file");
}
$db->exec('DROP TABLE IF EXISTS test_mig_a, test_mig_b, test_mig_c');
file_put_contents("$fakeDir/0090_multi.sql", "-- vários comandos\nCREATE TABLE IF NOT EXISTS test_mig_a (v VARCHAR(20));\nINSERT INTO test_mig_a VALUES ('x;y');\nINSERT INTO test_mig_a VALUES ('z');\n");
file_put_contents("$fakeDir/0091_broken.sql", "CREATE TABLE IF NOT EXISTS test_mig_b (v INT);\nINSERT INTO tabela_que_nao_existe VALUES (1);\n");
file_put_contents("$fakeDir/0092_after.sql", "CREATE TABLE IF NOT EXISTS test_mig_c (v INT);\n");
$fakeConfig = ['migrations_dir' => $fakeDir] + $config;
$callFake = function (string $token = 'migration-secret') use ($fakeConfig, $db): array {
    $response = App::handle($fakeConfig, new Request('POST', '/admin/migrate', ['authorization' => "Bearer $token"], '', '192.0.2.50'), fn () => $db);
    return [$response->status, json_decode(json_encode($response->body), true)];
};

$logFile = "$fakeDir/error.log";
$previousLog = ini_set('error_log', $logFile);
[$status, $body] = $callFake();
ini_set('error_log', (string) $previousLog);
check('para na primeira que falha e diz qual foi', $status === 500 && $body === [
    'error' => 'Falha ao aplicar a migração', 'failed' => '0091_broken.sql', 'applied' => ['0090_multi.sql'],
], $body);
check('a resposta não vaza o SQL nem o erro do banco', !str_contains(json_encode($body), 'tabela_que_nao_existe'));
check('o erro do banco vai para o log', str_contains((string) @file_get_contents($logFile), 'tabela_que_nao_existe'));
check('arquivo com vários comandos roda inteiro',
    $db->query('SELECT GROUP_CONCAT(v ORDER BY v) FROM test_mig_a')->fetchColumn() === 'x;y,z');
$versions = $db->query('SELECT version FROM schema_migrations')->fetchAll(\PDO::FETCH_COLUMN);
check('a que falhou e as seguintes não ficam registradas',
    in_array('0090_multi.sql', $versions, true) && !in_array('0091_broken.sql', $versions, true)
    && !in_array('0092_after.sql', $versions, true), $versions);
check('a seguinte não roda', $db->query("SHOW TABLES LIKE 'test_mig_c'")->fetchColumn() === false);

file_put_contents("$fakeDir/0091_broken.sql", "CREATE TABLE IF NOT EXISTS test_mig_b (v INT);\nINSERT INTO test_mig_b VALUES (1);\n");
[$status, $body] = $callFake();
check('corrigida, roda dali em diante', $status === 200
    && $body === ['applied' => ['0091_broken.sql', '0092_after.sql'], 'pending' => []], $body);
[$status, $body] = $callFake();
check('e na próxima chamada não há nada pendente', $status === 200 && $body === ['applied' => [], 'pending' => []], $body);

file_put_contents("$fakeDir/0092_duplicado.sql", "SELECT 1;\n");
$error = null;
try {
    (new Migrator($db, $fakeDir))->files();
} catch (\RuntimeException $e) {
    $error = $e->getMessage();
}
check('dois arquivos com o mesmo número são recusados', $error === 'Duas migrações com o número 0092', $error);
unlink("$fakeDir/0092_duplicado.sql");

$other = Database::connect($dbConfig);
$other->query("SELECT GET_LOCK('rppay_migrations', 0)");
$error = null;
try {
    (new Migrator($db, $fakeDir, 0))->migrate();
} catch (HttpException $e) {
    $error = $e->status;
}
check('duas execuções ao mesmo tempo: a segunda leva 409', $error === 409, $error);
$other->query("SELECT RELEASE_LOCK('rppay_migrations')");

$db->exec('DROP TABLE test_mig_a, test_mig_b, test_mig_c');
$db->exec("DELETE FROM schema_migrations WHERE version LIKE '009%'");
array_map('unlink', glob("$fakeDir/*"));
rmdir($fakeDir);

echo "Rota /admin/migrate\n";
$ip = '198.51.100.90';
[$status, $body] = call('POST', '/admin/migrate', ip: $ip);
check('sem token dá 401', $status === 401, $body);
[$status] = call('POST', '/admin/migrate', token: 'errado', ip: $ip);
check('token errado dá 401', $status === 401);
[$status] = call('POST', '/admin/migrate', token: $token, ip: $ip);
check('token de admin não serve', $status === 401);
[$status, $body, $headers] = call('POST', '/admin/migrate', token: 'migration-secret', origin: 'https://admin.example.com', ip: $ip);
check('token certo dá 200 sem nada pendente', $status === 200 && $body === ['applied' => [], 'pending' => []], $body);
check('nem a origem do admin recebe CORS', !isset($headers['Access-Control-Allow-Origin']), $headers);
[$status, , $headers] = call('OPTIONS', '/admin/migrate', origin: 'https://admin.example.com');
check('preflight também não', !isset($headers['Access-Control-Allow-Origin']), $headers);
[$status] = call('GET', '/admin/migrate', token: 'migration-secret');
check('GET dá 405', $status === 405);
foreach (['', null] as $value) {
    $response = App::handle(['migration_token' => $value] + $config, new Request('POST', '/admin/migrate', ['authorization' => 'Bearer '], '', $ip), fn () => $db);
    check('sem migration_token configurado, a rota dá 404 (' . var_export($value, true) . ')', $response->status === 404);
}
$noToken = $config;
unset($noToken['migration_token']);
check('e sem a chave também', App::handle($noToken, new Request('POST', '/admin/migrate', [], '', $ip), fn () => $db)->status === 404);

$ip = '198.51.100.91';
for ($i = 0; $i < 10; $i++) {
    [$status] = call('POST', '/admin/migrate', token: "errado$i", ip: $ip);
}
check('10 tokens errados do mesmo IP ainda dão 401', $status === 401, $status);
[$status] = call('POST', '/admin/migrate', token: 'migration-secret', ip: $ip);
check('no 11º o IP leva 429, mesmo com o token certo', $status === 429, $status);
[$status] = call('POST', '/admin/login', ['username' => 'roni', 'password' => 'senha-bem-longa'], ip: $ip);
check('o limite é o mesmo do login do admin', $status === 429, $status);
[$status] = call('POST', '/admin/migrate', token: 'migration-secret', ip: '198.51.100.92');
check('outro IP continua migrando', $status === 200, $status);

// Banco vazio: login_attempts ainda não existe e a rota precisa funcionar.
$db->exec('RENAME TABLE login_attempts TO login_attempts_backup');
$db->exec("DELETE FROM schema_migrations WHERE version = '0002_login_attempts.sql'");
[$status] = call('POST', '/admin/migrate', token: 'errado', ip: $ip);
check('sem login_attempts (banco novo), token errado ainda dá 401', $status === 401, $status);
[$status, $body] = call('POST', '/admin/migrate', token: 'migration-secret', ip: $ip);
check('e o token certo cria a tabela', $status === 200 && $body['applied'] === ['0002_login_attempts.sql']
    && $db->query("SHOW TABLES LIKE 'login_attempts'")->fetchColumn() === 'login_attempts', $body);
$db->exec('DROP TABLE login_attempts');
$db->exec('RENAME TABLE login_attempts_backup TO login_attempts');
$db->exec("DELETE FROM login_attempts WHERE ip = '$ip'");

echo "Ambientes\n";
[, , $headers] = call('GET', '/menus');
check('produção não manda X-Robots-Tag', !isset($headers['X-Robots-Tag']), $headers);
$response = App::handle(['environment' => 'development'] + $config, new Request('GET', '/menus', [], ''), fn () => $db);
check('desenvolvimento manda X-Robots-Tag: noindex', $response->status === 200
    && ($response->headers['X-Robots-Tag'] ?? null) === 'noindex, nofollow', $response->headers);

echo "Logout\n";
[$status] = call('POST', '/admin/logout', token: $token);
check('logout dá 204', $status === 204);
[$status] = call('GET', '/admin/menus', token: $token);
check('token não vale mais após logout', $status === 401);

echo "\n" . ($count - $failures) . "/$count testes passaram\n";
exit($failures === 0 ? 0 : 1);
