<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

final class AuthController extends Controller
{
    public function showLogin(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect('/');
        }
        return Response::html($this->app->view->render('auth/login', ['title' => 'Entrar'], 'layouts/guest'));
    }

    public function login(Request $request): Response
    {
        $email = $request->str('email');
        $password = (string) ($request->body['password'] ?? '');

        if ($locked = $this->auth->lockedFor()) {
            Session::flash('old', ['email' => $email]);
            return $this->redirect('/login', "Muitas tentativas. Tente de novo em {$locked} segundos.", 'danger');
        }
        if ($email === '' || $password === '' || !$this->auth->attempt($email, $password)) {
            Session::flash('old', ['email' => $email]);
            return $this->redirect('/login', 'E-mail ou senha não conferem.', 'danger');
        }

        $intended = (string) Session::get('intended', '/');
        Session::forget('intended');
        return Response::redirect($intended);
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        return Response::redirect('/login');
    }
}
