<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/** OAuth 2.1 endpoints: discovery, client registration, consent, token and revocation. */
final class OAuthController extends Controller
{
    private function server(): OAuthServer
    {
        return new OAuthServer($this->db);
    }

    /** The MCP endpoint URL, which is also the OAuth "resource" (audience) of the tokens. */
    private function resourceUrl(): string
    {
        return $this->app->url('/mcp');
    }

    public function serverMetadata(Request $request): Response
    {
        $base = $this->app->url();
        return Response::json([
            'issuer' => $base,
            'authorization_endpoint' => "$base/oauth/authorize",
            'token_endpoint' => "$base/oauth/token",
            'registration_endpoint' => "$base/oauth/register",
            'revocation_endpoint' => "$base/oauth/revoke",
            'scopes_supported' => [OAuthServer::SCOPE],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'service_documentation' => "$base/connections",
        ]);
    }

    public function resourceMetadata(Request $request): Response
    {
        return Response::json([
            'resource' => $this->resourceUrl(),
            'authorization_servers' => [$this->app->url()],
            'scopes_supported' => [OAuthServer::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'ERP',
            'resource_documentation' => $this->app->url('/connections'),
        ]);
    }

    public function register(Request $request): Response
    {
        $meta = json_decode($request->rawBody(), true);
        if (!is_array($meta)) {
            return self::oauthError('invalid_client_metadata', 'Envie os metadados do cliente em JSON.');
        }
        [$response, $error] = $this->server()->register($meta);
        if ($error !== null) {
            $code = str_starts_with($error, 'redirect_uri') ? 'invalid_redirect_uri' : 'invalid_client_metadata';
            return self::oauthError($code, $error);
        }
        return Response::json($response, 201);
    }

    /** GET /oauth/authorize: validates the request and shows the consent screen. */
    public function consent(Request $request): Response
    {
        $client = $this->server()->client($request->str('client_id'));
        $redirectUri = $request->str('redirect_uri');
        // Without a known client and a registered redirect URI we must not redirect anywhere.
        if (!$client) {
            throw new HttpException(400, 'Aplicativo desconhecido. Remova a conexão no Claude e adicione de novo.');
        }
        if ($redirectUri === '' && count($client['redirect_uris']) === 1) {
            $redirectUri = $client['redirect_uris'][0];
        }
        if (!in_array($redirectUri, $client['redirect_uris'], true)) {
            throw new HttpException(400, 'O endereço de retorno não corresponde ao cadastrado por este aplicativo.');
        }

        $state = $request->str('state');
        $back = fn (string $error, string $description) => self::redirectWith($redirectUri, [
            'error' => $error, 'error_description' => $description, 'state' => $state,
        ]);

        if ($request->str('response_type') !== 'code') {
            return $back('unsupported_response_type', 'Só response_type=code é suportado.');
        }
        $challenge = $request->str('code_challenge');
        if ($request->str('code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            return $back('invalid_request', 'PKCE com S256 é obrigatório.');
        }
        $resource = $request->str('resource');
        if ($resource !== '' && !$this->isOurResource($resource)) {
            return $back('invalid_target', 'Recurso desconhecido.');
        }

        // Keep the validated request on the server; the form only carries an opaque id.
        $requestId = bin2hex(random_bytes(16));
        $pending = Session::get('oauth_pending', []);
        $pending = array_slice($pending, -4, null, true); // keep a few tabs at most
        $pending[$requestId] = [
            'client_id' => $client['client_id'],
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'state' => $state,
            'resource' => $resource !== '' ? $this->resourceUrl() : null,
            'created' => time(),
        ];
        Session::set('oauth_pending', $pending);

        $user = $this->auth->user();
        // Modules where this user can actually do something (has at least one tool).
        $reachable = array_flip(array_column((new ToolRegistry($this->app))->available(), 'module'));
        $html = $this->app->view->render('mcp/authorize', [
            'title' => 'Autorizar acesso',
            'client' => $client,
            'redirectHost' => (string) parse_url($redirectUri, PHP_URL_HOST),
            'requestId' => $requestId,
            'user' => $user,
            'modules' => array_map(fn ($m) => $m->name(), array_filter(
                $this->app->modules->enabledModules(),
                fn ($m) => isset($reachable[$m->key()]) && $m->key() !== 'dashboard'
            )),
        ], 'layouts/guest');

        $response = Response::html($html);
        // The approval answers with a redirect to the client; browsers apply form-action to that redirect.
        $origin = self::origin($redirectUri);
        $response->headers['Content-Security-Policy'] = "default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; "
            . "font-src https://fonts.gstatic.com; img-src 'self' data:; form-action 'self' $origin; frame-ancestors 'none'; base-uri 'self'";
        return $response;
    }

    /** POST /oauth/authorize: the user approved or denied. */
    public function decide(Request $request): Response
    {
        $pending = Session::get('oauth_pending', []);
        $id = $request->str('request_id');
        $req = $pending[$id] ?? null;
        unset($pending[$id]);
        Session::set('oauth_pending', $pending);

        if (!$req || $req['created'] < time() - 600) {
            throw new HttpException(400, 'Esta solicitação expirou. Volte ao Claude e conecte de novo.');
        }
        $client = $this->server()->client($req['client_id']);
        if (!$client || !in_array($req['redirect_uri'], $client['redirect_uris'], true)) {
            throw new HttpException(400, 'Aplicativo desconhecido.');
        }

        if ($request->str('decision') !== 'approve') {
            return self::redirectWith($req['redirect_uri'], [
                'error' => 'access_denied', 'error_description' => 'O usuário não autorizou.', 'state' => $req['state'],
            ]);
        }

        $code = $this->server()->issueCode(
            $client,
            (int) $this->auth->id(),
            $req['redirect_uri'],
            $req['code_challenge'],
            OAuthServer::SCOPE,
            $req['resource']
        );
        return self::redirectWith($req['redirect_uri'], [
            'code' => $code, 'state' => $req['state'], 'iss' => $this->app->url(),
        ]);
    }

    public function token(Request $request): Response
    {
        [$client, $error] = $this->clientFromRequest($request);
        if ($client === null) {
            return $error;
        }

        $resource = $request->str('resource');
        if ($resource !== '' && !$this->isOurResource($resource)) {
            return self::oauthError('invalid_target', 'Recurso desconhecido.');
        }

        $grant = $request->str('grant_type');
        if ($grant === 'authorization_code') {
            [$tokens, $err] = $this->server()->exchangeCode(
                $client,
                $request->str('code'),
                $request->str('redirect_uri'),
                $request->str('code_verifier'),
                $resource !== '' ? $this->resourceUrl() : null
            );
        } elseif ($grant === 'refresh_token') {
            [$tokens, $err] = $this->server()->refresh($client, $request->str('refresh_token'));
        } else {
            return self::oauthError('unsupported_grant_type', 'Use authorization_code ou refresh_token.');
        }

        if ($tokens === null) {
            return self::oauthError($err ?? 'invalid_grant', 'Código ou token inválido, expirado ou já usado.');
        }
        return Response::json($tokens);
    }

    public function revoke(Request $request): Response
    {
        [$client, $error] = $this->clientFromRequest($request);
        if ($client === null) {
            return $error;
        }
        $this->server()->revokeToken($client, $request->str('token'));
        return new Response('', 200);
    }

    /**
     * Identifies the client by client_secret_basic, client_secret_post or (public) client_id.
     *
     * @return array{0: array<string, mixed>|null, 1: Response|null}
     */
    private function clientFromRequest(Request $request): array
    {
        $clientId = $request->str('client_id');
        $secret = $request->str('client_secret') ?: null;
        $basic = $request->header('Authorization');
        if ($basic !== null && stripos($basic, 'basic ') === 0) {
            $decoded = (string) base64_decode(substr($basic, 6), true);
            if (str_contains($decoded, ':')) {
                [$id, $pass] = explode(':', $decoded, 2);
                $clientId = rawurldecode($id);
                $secret = rawurldecode($pass);
            }
        }
        $client = $clientId !== '' ? $this->server()->client($clientId) : null;
        if (!$client || !$this->server()->authenticateClient($client, $secret)) {
            return [null, self::oauthError('invalid_client', 'Cliente não reconhecido.', 401)];
        }
        return [$client, null];
    }

    private function isOurResource(string $resource): bool
    {
        $resource = rtrim($resource, '/');
        return in_array($resource, [$this->resourceUrl(), $this->app->url()], true);
    }

    private static function oauthError(string $error, string $description, int $status = 400): Response
    {
        return Response::json(['error' => $error, 'error_description' => $description], $status);
    }

    /** @param array<string, string> $params */
    private static function redirectWith(string $uri, array $params): Response
    {
        $params = array_filter($params, static fn ($v) => $v !== '' && $v !== null);
        return Response::redirectExternal($uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params));
    }

    private static function origin(string $uri): string
    {
        $p = parse_url($uri);
        return strtolower($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    }
}
