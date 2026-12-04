<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\Module as BaseModule;
use App\Core\Router;

/**
 * Connection for AI assistants (Claude Desktop, claude.ai, Claude Code) over MCP with OAuth 2.1.
 * The assistant acts as the user who authorized it, with the same permissions, minus
 * password and personal data changes (no tool touches the users table).
 */
final class Module extends BaseModule
{
    public function key(): string
    {
        return 'mcp';
    }

    public function name(): string
    {
        return 'Conexões com IA (MCP)';
    }

    public function description(): string
    {
        return 'Conecte o Claude (Desktop, claude.ai ou Claude Code) via OAuth. Ele age em seu nome, com as suas permissões, sem alterar senha nem dados pessoais.';
    }

    public function icon(): string
    {
        return 'plug';
    }

    public function nav(): array
    {
        return [['label' => 'Conexões com IA', 'url' => '/connections']];
    }

    public function routes(Router $router): void
    {
        // Discovery (RFC 8414 / RFC 9728). The path-suffixed variants are what MCP clients try first.
        $stateless = ['auth' => false, 'stateless' => true];
        $router->get('/.well-known/oauth-authorization-server', [OAuthController::class, 'serverMetadata'], $stateless);
        $router->get('/.well-known/oauth-authorization-server/mcp', [OAuthController::class, 'serverMetadata'], $stateless);
        $router->get('/.well-known/openid-configuration', [OAuthController::class, 'serverMetadata'], $stateless);
        $router->get('/.well-known/oauth-protected-resource', [OAuthController::class, 'resourceMetadata'], $stateless);
        $router->get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'resourceMetadata'], $stateless);

        $router->post('/oauth/register', [OAuthController::class, 'register'], $stateless);
        $router->post('/oauth/token', [OAuthController::class, 'token'], $stateless);
        $router->post('/oauth/revoke', [OAuthController::class, 'revoke'], $stateless);

        // Consent screen: needs the signed-in user (session + CSRF).
        $router->get('/oauth/authorize', [OAuthController::class, 'consent']);
        $router->post('/oauth/authorize', [OAuthController::class, 'decide']);

        // MCP Streamable HTTP endpoint.
        $router->post('/mcp', [McpController::class, 'handle'], $stateless);
        $router->get('/mcp', [McpController::class, 'stream'], $stateless);
        $router->delete('/mcp', [McpController::class, 'endSession'], $stateless);

        $router->get('/connections', [ConnectionsController::class, 'index']);
        $router->post('/connections/{id}/revoke', [ConnectionsController::class, 'revoke']);
    }
}
