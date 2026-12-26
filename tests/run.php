<?php

// Testes de integração: chamam App::handle contra um MySQL/MariaDB de teste,
// recriado do zero com database/schema.sql + seed.sql a cada execução.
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
];

$db = Database::connect($dbConfig);
$db->exec('DROP TABLE IF EXISTS app_auth_attempts, app_user_tokens, app_users, login_attempts, admin_tokens, admin_users, drawer_items, navigation_menus');
$db->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
$db->exec((string) file_get_contents(__DIR__ . '/../database/seed.sql'));

/** @return array{int, mixed, array<string, string>} status, corpo, headers */
function call(string $method, string $path, mixed $body = null, ?string $token = null, ?string $origin = null, string $ip = '192.0.2.1'): array
{
    global $config, $db;
    $headers = [];
    if ($token !== null) {
        $headers['authorization'] = "Bearer $token";
    }
    if ($origin !== null) {
        $headers['origin'] = $origin;
    }
    $raw = $body === null ? '' : (is_string($body) ? $body : json_encode($body));
    $response = App::handle($config, new Request($method, $path, $headers, $raw, $ip), fn () => $db);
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

echo "CRUD de menus\n";
[$status, $list] = call('GET', '/admin/menus', token: $token);
check('lista do admin tem id, position e active', $status === 200 && $list[0]['id'] === 1
    && $list[0]['position'] === 0 && $list[0]['active'] === true, $list[0] ?? $list);

[$status, $body] = call('POST', '/admin/menus', ['type' => 'webview', 'label' => 'Ajuda', 'icon' => 'web'], $token);
check('webview sem url dá 422 no campo url', $status === 422 && isset($body['fields']['url']), $body);
[$status, $body] = call('POST', '/admin/menus', ['type' => 'webview', 'label' => 'Ajuda', 'icon' => 'web', 'url' => 'javascript:alert(1)'], $token);
check('url javascript: é recusada', $status === 422, $body);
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
check('nova ordem vale na rota pública', $public[0]['label'] === 'Pix', $public);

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
check('seção guarda só o label', $status === 201 && $section === [
    'id' => $section['id'], 'kind' => 'section', 'label' => 'Conta', 'position' => 8, 'active' => true,
], $section);
[$status, $divider] = call('POST', '/admin/drawer-items', ['kind' => 'divider', 'label' => 'ignorado'], $token);
check('divisor não guarda label', $status === 201 && !isset($divider['label']), $divider);
[$status] = call('PUT', "/admin/drawer-items/{$item['id']}", ['kind' => 'item', 'label' => 'Site', 'icon' => 'public', 'action' => 'snackbar', 'actionValue' => 'Em breve'], $token);
check('edita a ação para snackbar', $status === 200);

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

echo "Logout\n";
[$status] = call('POST', '/admin/logout', token: $token);
check('logout dá 204', $status === 204);
[$status] = call('GET', '/admin/menus', token: $token);
check('token não vale mais após logout', $status === 401);

echo "\n" . ($count - $failures) . "/$count testes passaram\n";
exit($failures === 0 ? 0 : 1);
