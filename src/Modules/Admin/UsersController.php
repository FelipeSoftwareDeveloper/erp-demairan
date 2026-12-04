<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\CrudController;
use App\Core\Request;
use App\Support\Labels;

final class UsersController extends CrudController
{
    protected function table(): string
    {
        return 'users';
    }

    protected function basePath(): string
    {
        return '/admin/users';
    }

    protected function titles(): array
    {
        return ['Usuários', 'Usuário'];
    }

    protected function description(): string
    {
        return 'Quem acessa o ERP, com papel e custo mensal usado na folha.';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'name', 'label' => 'Nome', 'required' => true, 'rules' => 'max:150'],
            ['name' => 'email', 'label' => 'E-mail', 'type' => 'email', 'required' => true],
            ['name' => 'role', 'label' => 'Papel', 'type' => 'select', 'required' => true, 'options' => Labels::options('role'), 'default' => 'employee',
                'help' => 'Gestores aprovam férias e reembolsos e veem custos. Administradores também gerenciam usuários e módulos.'],
            ['name' => 'password', 'label' => 'Senha', 'type' => 'password', 'help' => 'Mínimo de 8 caracteres. Deixe em branco para manter a atual.'],
            ['name' => 'department', 'label' => 'Área', 'rules' => 'max:100'],
            ['name' => 'position', 'label' => 'Cargo', 'rules' => 'max:100'],
            ['name' => 'hire_date', 'label' => 'Admissão', 'type' => 'date'],
            ['name' => 'monthly_cost', 'label' => 'Custo mensal (salário + encargos)', 'type' => 'money', 'default' => '0'],
            ['name' => 'vacation_days_per_year', 'label' => 'Dias de férias por ano', 'type' => 'int', 'default' => 30, 'rules' => 'min:0|max:60'],
            ['name' => 'active', 'label' => 'Acesso ativo', 'type' => 'checkbox', 'default' => 1],
        ];
    }

    protected function columns(): array
    {
        return [
            'name' => ['Nome', 'link'],
            'email' => ['E-mail'],
            'role' => ['Papel', 'badge:role'],
            'department' => ['Área'],
            'position' => ['Cargo'],
            'active' => ['Ativo', 'bool'],
        ];
    }

    protected function searchColumns(): array
    {
        return ['t.name', 't.email', 't.department'];
    }

    protected function filters(): array
    {
        return ['role' => ['label' => 'Papel', 'column' => 't.role', 'options' => Labels::options('role')]];
    }

    protected function orderBy(): string
    {
        return 't.name';
    }

    protected function validated(Request $request, string $backTo): array
    {
        $data = parent::validated($request, $backTo);
        $password = (string) ($request->body['password'] ?? '');
        $creating = !preg_match('#/(\d+)/edit$#', $backTo, $m);
        $id = $creating ? 0 : (int) $m[1];

        $errors = [];
        if ($creating && $password === '') {
            $errors['password'] = 'Defina uma senha inicial.';
        } elseif ($password !== '' && mb_strlen($password) < 8) {
            $errors['password'] = 'A senha deve ter pelo menos 8 caracteres.';
        }
        if ($this->db->value('SELECT id FROM users WHERE LOWER(email) = ? AND id <> ?', [$data['email'], $id])) {
            $errors['email'] = 'Já existe um usuário com este e-mail.';
        }
        if (!$creating && $id === $this->auth->id() && ($data['role'] !== 'admin' || !$data['active'])) {
            $errors['role'] = 'Você não pode tirar o seu próprio acesso de administrador.';
        }
        if ($errors) {
            $this->fail($errors, $backTo);
        }

        unset($data['password']);
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $data['monthly_cost'] ??= '0';
        $data['vacation_days_per_year'] ??= 30;
        return $data;
    }

    protected function deleteBlocker(array $row): ?string
    {
        if ((int) $row['id'] === $this->auth->id()) {
            return 'Você não pode excluir o seu próprio usuário.';
        }
        return null;
    }
}
