<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\CrudController;
use App\Core\Request;
use App\Support\Labels;

final class CostsController extends CrudController
{
    protected function table(): string
    {
        return 'costs';
    }

    protected function basePath(): string
    {
        return '/finance/costs';
    }

    protected function titles(): array
    {
        return ['Custos', 'Custo'];
    }

    protected function description(): string
    {
        return 'Cada custo pode ser ligado a um projeto, produto, cliente e fornecedor para apurar a margem.';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'description', 'label' => 'Descrição', 'required' => true, 'rules' => 'max:190', 'span' => 'full'],
            ['name' => 'category', 'label' => 'Categoria', 'type' => 'select', 'required' => true, 'options' => Labels::options('cost_category'), 'default' => 'cloud'],
            ['name' => 'nature', 'label' => 'Natureza', 'type' => 'select', 'required' => true, 'options' => Labels::options('cost_nature'), 'default' => 'direct',
                'help' => 'Direto: atribuível a um projeto, produto ou cliente. Indireto: estrutura da empresa.'],
            ['name' => 'amount', 'label' => 'Valor', 'type' => 'money', 'required' => true, 'rules' => 'min:0.01'],
            ['name' => 'incurred_on', 'label' => 'Competência', 'type' => 'date', 'required' => true, 'default' => date('Y-m-d')],
            ['name' => 'project_id', 'label' => 'Projeto / centro de custo', 'type' => 'select', 'options' => fn () => $this->projectOptions(false)],
            ['name' => 'product_id', 'label' => 'Produto', 'type' => 'select', 'options' => fn () => $this->db->pairs("SELECT id, name FROM products WHERE type <> 'item' ORDER BY name")],
            ['name' => 'client_id', 'label' => 'Cliente', 'type' => 'select', 'options' => fn () => $this->db->pairs("SELECT id, name FROM contacts WHERE type = 'client' AND archived_at IS NULL ORDER BY name")],
            ['name' => 'supplier_id', 'label' => 'Fornecedor', 'type' => 'select', 'options' => fn () => $this->db->pairs("SELECT id, name FROM contacts WHERE type IN ('supplier', 'partner') ORDER BY name")],
            ['name' => 'reference', 'label' => 'Documento / referência', 'rules' => 'max:100', 'placeholder' => 'NF, fatura do fornecedor…'],
            ['name' => 'recurring', 'label' => 'Custo recorrente (todo mês)', 'type' => 'checkbox'],
            ['name' => 'notes', 'label' => 'Observações', 'type' => 'textarea', 'span' => 'full'],
        ];
    }

    protected function columns(): array
    {
        return [
            'incurred_on' => ['Competência', 'date'],
            'description' => ['Descrição', 'link'],
            'category' => ['Categoria', 'label:cost_category'],
            'nature' => ['Natureza', 'badge:cost_nature'],
            'project_code' => ['Projeto'],
            'supplier_name' => ['Fornecedor'],
            'amount' => ['Valor', 'money'],
        ];
    }

    protected function listSql(): string
    {
        return 'SELECT t.*, p.code AS project_code, s.name AS supplier_name
                FROM costs t LEFT JOIN projects p ON p.id = t.project_id LEFT JOIN contacts s ON s.id = t.supplier_id';
    }

    protected function searchColumns(): array
    {
        return ['t.description', 't.reference', 's.name', 'p.code'];
    }

    protected function filters(): array
    {
        return [
            'category' => ['label' => 'Categoria', 'column' => 't.category', 'options' => Labels::options('cost_category')],
            'nature' => ['label' => 'Natureza', 'column' => 't.nature', 'options' => Labels::options('cost_nature')],
            'project_id' => ['label' => 'Projeto', 'column' => 't.project_id', 'options' => array_map('strval', $this->projectOptions(false))],
            'source' => ['label' => 'Origem', 'column' => 't.source', 'options' => Labels::options('cost_source')],
        ];
    }

    protected function orderBy(): string
    {
        return 't.incurred_on DESC, t.id DESC';
    }

    protected function beforeSave(array $data, ?array $existing, Request $request): array
    {
        $data['source'] = $existing['source'] ?? 'manual';
        if ($data['project_id'] && !$data['client_id']) {
            $data['client_id'] = $this->db->value('SELECT client_id FROM projects WHERE id = ?', [$data['project_id']]);
        }
        return $data;
    }
}
