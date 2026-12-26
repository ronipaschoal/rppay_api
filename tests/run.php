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
require __DIR__ . '/../api/src/Migrator.php';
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
$drawerWebview = fn (string $url) => ['kind' => 'item', 'label' => 'Ajuda', 'icon' => 'web', 'action' => 'webview', 'actionValue' => $url];
[$status, $body] = call('POST', '/admin/drawer-items', $drawerWebview('https://ronipaschoal.com.br/ajuda'), $token);
check('item webview de domínio fora da lista dá 422', $status === 422 && isset($body['fields']['actionValue']), $body);
[$status, $body] = call('PUT', "/admin/drawer-items/{$item['id']}", $drawerWebview('http://webview.ronipaschoal.com.br/ajuda'), $token);
check('editar para webview com http dá 422', $status === 422 && isset($body['fields']['actionValue']), $body);
[$status, $body] = call('PUT', "/admin/drawer-items/{$item['id']}", $drawerWebview('https://webview.ronipaschoal.com.br/ajuda?u={user.name}'), $token);
check('edita para webview de domínio permitido', $status === 200 && $body['action'] === 'webview', $body);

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
