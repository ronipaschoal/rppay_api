<?php

declare(strict_types=1);

namespace RpPay;

/** Erro que vira uma resposta JSON `{"error": message}` com [status]. */
final class HttpException extends \RuntimeException
{
    /** @param array<string, string> $fields erros por campo, em validações. */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }
}

final class Request
{
    /**
     * @param array<string, string> $headers nomes em minúsculas.
     * @param string $ip IP de quem conectou (REMOTE_ADDR).
     * @param array<string, string> $query parâmetros da query string.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        private readonly string $body,
        public readonly string $ip = '',
        public readonly array $query = [],
    ) {
    }

    /** Monta a requisição a partir das superglobais do PHP. */
    public static function fromGlobals(): self
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        // Funciona também com a API publicada numa subpasta.
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }

        $headers = [];
        foreach (function_exists('getallheaders') ? getallheaders() : [] as $name => $value) {
            $headers[strtolower($name)] = $value;
        }
        // Alguns servidores (PHP-FPM/CGI) só repassam o Authorization assim;
        // ver o .htaccess.
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($auth !== null && !isset($headers['authorization'])) {
            $headers['authorization'] = $auth;
        }
        if (isset($_SERVER['HTTP_ORIGIN']) && !isset($headers['origin'])) {
            $headers['origin'] = $_SERVER['HTTP_ORIGIN'];
        }

        parse_str((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY), $query);

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            rtrim($path, '/') ?: '/',
            $headers,
            (string) file_get_contents('php://input'),
            // Só o REMOTE_ADDR: não há proxy na frente, e X-Forwarded-For é
            // escolhido pelo cliente (burlaria o limite de login por IP).
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            // Só valores simples (?a[]=x vira lista e é ignorado).
            array_filter($query, 'is_string'),
        );
    }

    /** Parâmetro da query string, ou null se ausente. */
    public function query(string $name): ?string
    {
        return $this->query[$name] ?? null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** Token enviado como `Authorization: Bearer <token>`, ou null. */
    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization') ?? '';
        return preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
    }

    /** Corpo JSON como objeto; 400 se não for um objeto JSON. */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw new HttpException(400, 'O corpo deve ser um objeto JSON');
        }
        return $data;
    }
}

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly mixed $body = null,
        public array $headers = [],
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, $data);
    }

    public static function noContent(): self
    {
        return new self(204);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        if ($this->status === 204) {
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

final class Router
{
    /** @var list<array{string, string, callable}> */
    private array $routes = [];

    /**
     * [pattern] é um caminho como `/admin/menus/{id}`; cada `{nome}` casa um
     * id numérico e é passado ao [handler] como inteiro, depois da Request.
     */
    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{\w+\}#', '([1-9]\d{0,9})', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;
        foreach ($this->routes as [$method, $regex, $handler]) {
            if (!preg_match($regex, $request->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($method === $request->method) {
                return $handler($request, ...array_map('intval', array_slice($m, 1)));
            }
        }
        throw $pathMatched
            ? new HttpException(405, 'Método não permitido')
            : new HttpException(404, 'Rota não encontrada');
    }
}

final class Database
{
    /** @param array{host: string, port?: int, name: string, user: string, password: string} $config */
    public static function connect(array $config): \PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['host'],
            $config['port'] ?? 3306,
            $config['name'],
        );
        $pdo = new \PDO($dsn, $config['user'], $config['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Datas gravadas e comparadas sempre em UTC.
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
}
