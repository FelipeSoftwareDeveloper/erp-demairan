<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use Throwable;

/**
 * MCP server over Streamable HTTP (JSON responses, no server-initiated stream).
 * Every request must carry an OAuth bearer token; the server then acts as that token's user.
 */
final class McpController extends Controller
{
    private const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function handle(Request $request): Response
    {
        $user = $this->authenticate($request);
        if ($user instanceof Response) {
            return $user;
        }
        $this->auth->actAs($user);

        $version = $request->header('MCP-Protocol-Version');
        if ($version !== null && !in_array($version, self::PROTOCOL_VERSIONS, true)) {
            return Response::json(self::error(null, -32600, "Versão do protocolo não suportada: $version"), 400);
        }

        $payload = json_decode($request->rawBody(), true);
        if (!is_array($payload)) {
            return Response::json(self::error(null, -32700, 'JSON inválido.'), 400);
        }

        $batch = array_is_list($payload) && $payload !== [];
        $messages = $batch ? $payload : [$payload];
        $responses = [];
        foreach ($messages as $message) {
            $reply = is_array($message) ? $this->message($message) : self::error(null, -32600, 'Mensagem inválida.');
            if ($reply !== null) {
                $responses[] = $reply;
            }
        }

        if (!$responses) {
            return new Response('', 202); // only notifications or client responses
        }
        return Response::json($batch ? $responses : $responses[0]);
    }

    /** No server-to-client stream is offered. */
    public function stream(Request $request): Response
    {
        return new Response('', 405, ['Allow' => 'POST']);
    }

    /** No MCP sessions are issued, so there is nothing to end. */
    public function endSession(Request $request): Response
    {
        return new Response('', 405, ['Allow' => 'POST']);
    }

    /** @return array<string, mixed>|null JSON-RPC response, or null for notifications */
    private function message(array $msg): ?array
    {
        $isRequest = isset($msg['method']) && array_key_exists('id', $msg);
        if (!isset($msg['method'])) {
            return null; // a response from the client (we never ask anything)
        }
        if (!$isRequest) {
            return null; // notification, e.g. notifications/initialized
        }
        $id = $msg['id'];
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

        try {
            return match ($msg['method']) {
                'initialize' => self::result($id, $this->initialize($params)),
                'ping' => self::result($id, new \stdClass()),
                'tools/list' => self::result($id, ['tools' => (new ToolRegistry($this->app))->describe()]),
                'tools/call' => $this->callTool($id, $params),
                'resources/list' => self::result($id, ['resources' => []]),
                'resources/templates/list' => self::result($id, ['resourceTemplates' => []]),
                'prompts/list' => self::result($id, ['prompts' => []]),
                default => self::error($id, -32601, 'Método não encontrado: ' . (string) $msg['method']),
            };
        } catch (Throwable $e) {
            error_log('[mcp] ' . $e);
            return self::error($id, -32603, 'Erro interno.');
        }
    }

    /** @return array<string, mixed> */
    private function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');
        $user = $this->auth->user();
        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'erp', 'title' => 'ERP', 'version' => '1.0.0'],
            'instructions' => 'ERP de uma empresa de software (CRM, vendas e faturamento, catálogo e estoque, custos, RH e agenda). '
                . 'Você age como ' . $user['name'] . ' (' . $user['role'] . '), com as permissões desse usuário; não é possível alterar senhas, dados pessoais ou usuários. '
                . 'Valores em reais (BRL), datas AAAA-MM-DD, horário de Brasília. Comece por erp_whoami. '
                . 'Antes de excluir, cancelar, estornar ou aprovar, confirme com a pessoa.',
        ];
    }

    private function callTool(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name)) {
            return self::error($id, -32602, 'Informe o nome da ferramenta.');
        }
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            return self::error($id, -32602, 'arguments deve ser um objeto.');
        }
        return self::result($id, (new ToolRegistry($this->app))->call($name, $args));
    }

    /** @return array<string, mixed>|Response the token's user, or a 401 that points to the OAuth metadata */
    private function authenticate(Request $request): array|Response
    {
        $header = (string) $request->header('Authorization');
        $metadata = $this->app->url('/.well-known/oauth-protected-resource/mcp');
        if (!preg_match('/^Bearer\s+([A-Za-z0-9._~+\/=-]+)$/i', trim($header), $m)) {
            return self::unauthorized("Bearer resource_metadata=\"$metadata\", scope=\"" . OAuthServer::SCOPE . '"');
        }
        $found = (new OAuthServer($this->db))->validateAccessToken($m[1], $this->app->url('/mcp'));
        if ($found === null) {
            return self::unauthorized("Bearer resource_metadata=\"$metadata\", error=\"invalid_token\", error_description=\"Invalid or expired token\"");
        }
        return $found['user'];
    }

    private static function unauthorized(string $challenge): Response
    {
        return new Response(
            (string) json_encode(self::error(null, -32001, 'Autorização necessária.'), JSON_UNESCAPED_UNICODE),
            401,
            ['Content-Type' => 'application/json', 'WWW-Authenticate' => $challenge]
        );
    }

    /** @return array<string, mixed> */
    private static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
