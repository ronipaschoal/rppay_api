<?php

declare(strict_types=1);

namespace RpPay;

final class App
{
    /**
     * Rotas:
     *
     * Públicas (lidas pelo app):
     *   GET  /menus                 menus ativos da barra inferior
     *   GET  /drawer-items          itens ativos do menu lateral
     *
     * Usuários do app (contas separadas dos admins):
     *   POST /auth/register        {name, email, password} -> {token, expiresAt, user}
     *   POST /auth/login           {email, password} -> {token, expiresAt, user}
     *   GET  /auth/me              {user} (token do app)
     *   POST /auth/logout
     *
     * Admin:
     *   POST /admin/setup           cria o primeiro admin (precisa do setup_token)
     *   POST /admin/migrate         aplica as migrações pendentes (precisa do
     *                               migration_token; chamada pelo deploy)
     *   POST /admin/login           {username, password} -> {token, expiresAt}
     *   POST /admin/logout
     *   GET|POST       /admin/menus            listar | criar
     *   PUT|DELETE     /admin/menus/{id}       editar | excluir
     *   PUT            /admin/menus/order      {ids: [...]} reordena
     *   (as mesmas rotas existem em /admin/drawer-items)
     */
    public static function router(\PDO $db, array $config): Router
    {
        $auth = new Auth($db, $config['setup_token'] ?? null);
        $appAuth = new AppAuth($db);
        $router = new Router();

        // Exige login antes de chamar o handler.
        $admin = fn (callable $handler) => function (Request $request, int ...$args) use ($auth, $handler) {
            $auth->requireUser($request);
            return $handler($request, ...$args);
        };

        $router->add('POST', '/auth/register', $appAuth->register(...));
        $router->add('POST', '/auth/login', $appAuth->login(...));
        $router->add('GET', '/auth/me', $appAuth->me(...));
        $router->add('POST', '/auth/logout', $appAuth->logout(...));

        $router->add('POST', '/admin/setup', $auth->setup(...));
        $router->add('POST', '/admin/login', $auth->login(...));
        $router->add('POST', '/admin/logout', $auth->logout(...));

        $migrations = new Migrations(
            // migrations_dir só existe para os testes.
            new Migrator($db, $config['migrations_dir'] ?? __DIR__ . '/../migrations'),
            $auth,
            $config['migration_token'] ?? null,
        );
        $router->add('POST', '/admin/migrate', $migrations->migrate(...));

        $resources = [
            'menus' => new NavigationMenus($db),
            'drawer-items' => new DrawerItems($db),
        ];
        foreach ($resources as $path => $resource) {
            $router->add('GET', "/$path", $resource->listPublic(...));
            $router->add('GET', "/admin/$path", $admin($resource->listAdmin(...)));
            $router->add('POST', "/admin/$path", $admin($resource->create(...)));
            // Antes de /{id}, que não casaria "order" mas fica mais claro assim.
            $router->add('PUT', "/admin/$path/order", $admin($resource->reorder(...)));
            $router->add('PUT', "/admin/$path/{id}", $admin($resource->update(...)));
            $router->add('DELETE', "/admin/$path/{id}", $admin($resource->delete(...)));
        }

        return $router;
    }

    /** Atende uma requisição e envia a resposta. */
    public static function run(array $config, Request $request): void
    {
        self::handle($config, $request, fn () => Database::connect($config['db']))->send();
    }

    /**
     * Atende uma requisição. [connect] abre o banco só quando a rota precisa
     * (preflight de CORS não precisa).
     */
    public static function handle(array $config, Request $request, callable $connect): Response
    {
        $cors = self::corsHeaders($config, $request);

        if ($request->method === 'OPTIONS') {
            $response = Response::noContent();
        } else {
            try {
                $response = self::router($connect(), $config)->dispatch($request);
            } catch (HttpException $e) {
                $body = ['error' => $e->getMessage()];
                if ($e->fields !== []) {
                    $body['fields'] = $e->fields;
                }
                $response = Response::json($body, $e->status);
            } catch (\Throwable $e) {
                // Detalhes só no log do servidor, nunca na resposta.
                error_log('[rppay_api] ' . $e);
                $response = Response::json(['error' => 'Erro interno'], 500);
            }
        }

        $response->headers += $cors + ['Cache-Control' => 'no-store'];
        // Ambiente de desenvolvimento (dev.api...): fora dos buscadores.
        if (($config['environment'] ?? 'production') !== 'production') {
            $response->headers['X-Robots-Tag'] = 'noindex, nofollow';
        }
        return $response;
    }

    /** Origem do app web, usada quando a configuração não tem `app_origins`. */
    private const DEFAULT_APP_ORIGINS = ['https://rppay.ronipaschoal.com.br'];

    /**
     * Rotas públicas aceitam qualquer origem (só leitura, dados públicos).
     * Rotas /admin só as origens de `allowed_origins` na configuração, e
     * rotas /auth (contas do app) só as de `app_origins`. O app no celular
     * não manda Origin e não depende de CORS.
     * /admin/migrate é chamada só de servidor a servidor: nunca tem CORS.
     *
     * @return array<string, string>
     */
    private static function corsHeaders(array $config, Request $request): array
    {
        $origin = $request->header('origin');
        $allowed = match (true) {
            str_starts_with($request->path, '/admin/') => $config['allowed_origins'] ?? [],
            str_starts_with($request->path, '/auth/') => $config['app_origins'] ?? self::DEFAULT_APP_ORIGINS,
            default => null,
        };
        $headers = [
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ];

        if ($allowed === null) {
            return ['Access-Control-Allow-Origin' => '*'] + $headers;
        }
        if ($request->path !== '/admin/migrate' && $origin !== null && in_array($origin, $allowed, true)) {
            return ['Access-Control-Allow-Origin' => $origin] + $headers;
        }
        return ['Vary' => 'Origin'];
    }
}
