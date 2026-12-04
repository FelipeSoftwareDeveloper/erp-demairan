<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;

/** "Conexões com IA": how to connect Claude and the list of the user's active connections. */
final class ConnectionsController extends Controller
{
    public function index(Request $request): Response
    {
        $connections = $this->db->all(
            'SELECT t.id, t.created_at, t.last_used_at, t.refresh_expires_at, c.name AS client_name
             FROM oauth_tokens t JOIN oauth_clients c ON c.id = t.client_id
             WHERE t.user_id = ? AND t.revoked_at IS NULL AND t.refresh_expires_at >= ?
             ORDER BY t.created_at DESC',
            [$this->auth->id(), date('Y-m-d H:i:s')]
        );
        $url = $this->app->url('/mcp');
        return $this->view('mcp/connections', [
            'title' => 'Conexões com IA',
            'connections' => $connections,
            'mcpUrl' => $url,
            'isPublic' => str_starts_with($url, 'https://'),
            'toolCount' => count((new ToolRegistry($this->app))->available()),
        ]);
    }

    public function revoke(Request $request, int $id): Response
    {
        $ok = (new OAuthServer($this->db))->revokeForUser($id, (int) $this->auth->id());
        return $this->redirect('/connections', $ok ? 'Conexão removida. O aplicativo perdeu o acesso.' : 'Conexão não encontrada.', $ok ? 'success' : 'danger');
    }
}
