<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Core\Controller;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Sets a password from a one-time link (php erp user:invite). Used for the first admin in
 * production, so no password is ever chosen by someone other than its owner.
 */
final class PasswordSetupController extends Controller
{
    public const TTL_HOURS = 48;

    /** Creates a link for $userId and returns the raw token (shown once). */
    public static function issue(Database $db, int $userId): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db->delete('password_tokens', 'user_id = ?', [$userId]);
        $db->insert('password_tokens', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => date('Y-m-d H:i:s', time() + self::TTL_HOURS * 3600),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $token;
    }

    public function show(Request $request): Response
    {
        $user = $this->userForToken($request->str('token'));
        return Response::html($this->app->view->render('auth/password_setup', [
            'title' => 'Definir senha',
            'token' => $request->str('token'),
            'user' => $user,
        ], 'layouts/guest'));
    }

    public function store(Request $request): Response
    {
        $token = $request->str('token');
        $user = $this->userForToken($token);
        $back = '/password/setup?token=' . rawurlencode($token);
        $password = (string) $request->input('password', '');
        if (mb_strlen($password) < 10) {
            $this->fail(['password' => 'Use pelo menos 10 caracteres.'], $back);
        }
        if (!hash_equals($password, (string) $request->input('password_confirmation', ''))) {
            $this->fail(['password_confirmation' => 'As senhas não conferem.'], $back);
        }
        $this->db->transaction(function (Database $db) use ($user, $password): void {
            $db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'updated_at' => $this->now()], 'id = ?', [$user['id']]);
            $db->delete('password_tokens', 'user_id = ?', [$user['id']]);
        });
        return $this->redirect('/login', 'Senha definida. Entre com o seu e-mail e a nova senha.');
    }

    /** @return array<string, mixed> */
    private function userForToken(string $token): array
    {
        $row = $token === '' ? null : $this->db->one(
            'SELECT u.id, u.name, u.email FROM password_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.expires_at >= ? AND u.active = 1',
            [hash('sha256', $token), date('Y-m-d H:i:s')]
        );
        return $row ?? throw new HttpException(404, 'Este link é inválido ou expirou. Peça um novo ao administrador.');
    }
}
