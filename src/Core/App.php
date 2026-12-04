<?php

declare(strict_types=1);

namespace App\Core;

use PDOException;
use Throwable;

final class App
{
    private static ?App $instance = null;

    public readonly Database $db;
    public readonly View $view;
    public readonly Auth $auth;
    public readonly ModuleRegistry $modules;
    public readonly Router $router;

    /** @param array<string, mixed> $config */
    private function __construct(public readonly array $config)
    {
        $this->db = new Database($config['database']);
        $this->view = new View(BASE_PATH . '/views');
        $this->auth = new Auth($this->db);
        $this->modules = new ModuleRegistry($this->db, require BASE_PATH . '/config/modules.php', $config['modules_disabled']);
        $this->router = new Router();
        $this->modules->registerRoutes($this->router);
        $this->modules->registerListeners();
    }

    public static function boot(): self
    {
        return self::$instance ??= new self(require BASE_PATH . '/config/app.php');
    }

    public static function get(): self
    {
        return self::$instance ?? self::boot();
    }

    public function run(): void
    {
        $this->respond(Request::fromGlobals())->send();
    }

    /** Builds the response for a request (run() sends it; tests call this directly). */
    public function respond(Request $request): Response
    {
        $options = $this->router->optionsFor($request->path) ?? [];
        $stateless = (bool) ($options['stateless'] ?? false);

        if (!empty($options['integration'])) {
            // Signed server-to-server API (CRM integration): no session, no CORS, JSON errors only.
            $_SESSION = [];
            $response = $this->handleJson($request);
            $response->headers += ['Cache-Control' => 'no-store'];
        } elseif ($stateless) {
            // Machine-to-machine endpoints (OAuth, MCP): no cookie, no CSRF, CORS allowed.
            $_SESSION = [];
            $response = $request->method === 'OPTIONS' ? new Response('', 204) : $this->handle($request);
            $response->headers += [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, Mcp-Session-Id, MCP-Protocol-Version',
                'Access-Control-Expose-Headers' => 'WWW-Authenticate, Mcp-Session-Id',
                'Cache-Control' => 'no-store',
            ];
        } else {
            Session::start((bool) $this->config['secure_cookies']);
            $response = $this->handle($request);
        }
        $this->securityHeaders($response);
        return $response;
    }

    /** Like handle(), but errors become {"error":{"code":...}} instead of an HTML page. */
    private function handleJson(Request $request): Response
    {
        try {
            return $this->dispatch($request);
        } catch (HttpException $e) {
            $code = match ($e->status) {
                404 => 'not_found',
                405 => 'method_not_allowed',
                default => 'error',
            };
            return Response::json(['error' => ['code' => $code]], $e->status);
        } catch (Throwable $e) {
            error_log((string) $e);
            return Response::json(['error' => ['code' => 'server_error']], 500);
        }
    }

    /** Public base URL (issuer for OAuth), from APP_URL. */
    public function url(string $path = ''): string
    {
        return $this->config['url'] . $path;
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->dispatch($request);
        } catch (ValidationException $e) {
            Session::flash('errors', $e->errors);
            Session::flash('old', array_diff_key($request->body, array_flip(['password', 'password_confirmation', '_csrf'])));
            Session::flash('message', ['type' => 'danger', 'text' => $e->getMessage()]);
            return Response::redirect($e->redirectTo);
        } catch (HttpException $e) {
            return $this->errorPage($e->status, $e->getMessage());
        } catch (Throwable $e) {
            error_log((string) $e);
            $message = $this->config['debug']
                ? get_class($e) . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine()
                : ($e instanceof PDOException
                    ? 'Não conseguimos falar com o banco de dados agora. Tente de novo em alguns segundos.'
                    : 'Não conseguimos concluir agora. Tente de novo em alguns segundos.');
            return $this->errorPage(500, $message);
        }
    }

    private function dispatch(Request $request): Response
    {
        $methodNotAllowed = false;
        $route = $this->router->match($request->method, $request->path, $methodNotAllowed);
        if ($route === null) {
            throw new HttpException($methodNotAllowed ? 405 : 404, $methodNotAllowed ? 'Método não permitido.' : '');
        }

        $options = $route['options'];
        if (empty($options['stateless']) && $request->isPost() && !Session::checkCsrf($request->body['_csrf'] ?? null)) {
            throw new HttpException(419);
        }

        if (($options['auth'] ?? true) && !$this->auth->check()) {
            if ($request->method === 'GET') {
                Session::set('intended', $request->fullPath());
            }
            return Response::redirect('/login');
        }
        return $this->invoke($route, $request);
    }

    /**
     * Runs a matched route for the current user: module switch, ability and then the controller.
     * Also used by the MCP bridge, so tools obey exactly the same rules as the screens.
     *
     * @param array{handler: array{0: class-string, 1: string}, params: array<string, string>, options: array<string, mixed>} $route
     */
    public function invoke(array $route, Request $request): Response
    {
        $options = $route['options'];
        if (isset($options['module']) && !$this->modules->enabled($options['module'])) {
            throw new HttpException(404, 'Este módulo está desligado nesta instância.');
        }
        if (isset($options['can']) && !$this->auth->can($options['can'])) {
            throw new HttpException(403);
        }

        [$class, $method] = $route['handler'];
        $controller = new $class($this);
        $args = array_map(
            static fn (string $v) => ctype_digit($v) ? (int) $v : $v,
            array_values($route['params'])
        );
        return $controller->$method($request, ...$args);
    }

    private function errorPage(int $status, string $message): Response
    {
        $layout = $this->auth->check() ? 'layouts/app' : 'layouts/guest';
        try {
            $html = $this->view->render('errors/error', [
                'title' => $status === 404 ? 'Não encontrado' : 'Algo deu errado',
                'status' => $status,
                'message' => $message,
            ], $layout);
        } catch (Throwable) {
            $html = '<h1>' . $status . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        return Response::html($html, $status);
    }

    private function securityHeaders(Response $response): void
    {
        $response->headers += [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; "
                . "font-src https://fonts.gstatic.com; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'",
        ];
    }
}
