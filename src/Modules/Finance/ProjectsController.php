<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\CrudController;
use App\Core\Request;
use App\Support\Labels;

final class ProjectsController extends CrudController
{
    protected function table(): string
    {
        return 'projects';
    }

    protected function basePath(): string
    {
        return '/finance/projects';
    }

    protected function titles(): array
    {
        return ['Projetos e centros de custo', 'Projeto'];
    }

    protected function description(): string
    {
        return 'Projetos de clientes e produtos próprios. Custos, pedidos e reembolsos são apurados por projeto.';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'code', 'label' => 'Código', 'required' => true, 'rules' => 'max:30', 'placeholder' => 'PRJ-ABC'],
            ['name' => 'name', 'label' => 'Nome', 'required' => true, 'rules' => 'max:150'],
            ['name' => 'client_id', 'label' => 'Cliente', 'type' => 'select', 'options' => fn () => $this->db->pairs("SELECT id, name FROM contacts WHERE type IN ('client', 'lead') AND archived_at IS NULL ORDER BY name"),
                'help' => 'Deixe vazio para produtos próprios ou projetos internos.'],
            ['name' => 'product_id', 'label' => 'Produto', 'type' => 'select', 'options' => fn () => $this->db->pairs("SELECT id, name FROM products WHERE type <> 'item' ORDER BY name")],
            ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => Labels::options('project_status'), 'default' => 'active'],
            ['name' => 'budget', 'label' => 'Orçamento de custos', 'type' => 'money', 'default' => '0'],
            ['name' => 'start_date', 'label' => 'Início', 'type' => 'date'],
            ['name' => 'end_date', 'label' => 'Término previsto', 'type' => 'date', 'rules' => 'after_or_equal:start_date'],
            ['name' => 'description', 'label' => 'Descrição', 'type' => 'textarea', 'span' => 'full'],
        ];
    }

    protected function columns(): array
    {
        return [
            'code' => ['Código'],
            'name' => ['Nome', 'link'],
            'client_name' => ['Cliente'],
            'status' => ['Status', 'badge:project_status'],
            'budget' => ['Orçamento', 'money'],
            'spent' => ['Custos lançados', 'money'],
            'end_date' => ['Término', 'date'],
        ];
    }

    protected function listSql(): string
    {
        return 'SELECT t.*, c.name AS client_name, (SELECT COALESCE(SUM(amount), 0) FROM costs k WHERE k.project_id = t.id) AS spent
                FROM projects t LEFT JOIN contacts c ON c.id = t.client_id';
    }

    protected function searchColumns(): array
    {
        return ['t.code', 't.name', 'c.name'];
    }

    protected function filters(): array
    {
        return ['status' => ['label' => 'Status', 'column' => 't.status', 'options' => Labels::options('project_status')]];
    }

    protected function orderBy(): string
    {
        return 't.code';
    }

    protected function beforeSave(array $data, ?array $existing, Request $request): array
    {
        $data['code'] = mb_strtoupper($data['code']);
        if ($this->db->value('SELECT id FROM projects WHERE code = ? AND id <> ?', [$data['code'], $existing['id'] ?? 0])) {
            $this->fail(['code' => 'Já existe um projeto com este código.'], $existing ? "/finance/projects/{$existing['id']}/edit" : '/finance/projects/create');
        }
        $data['budget'] ??= '0';
        return $data;
    }
}
