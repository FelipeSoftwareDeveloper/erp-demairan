<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\CrudController;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;
use RuntimeException;

final class ProductsController extends CrudController
{
    protected function table(): string
    {
        return 'products';
    }

    protected function basePath(): string
    {
        return '/catalog/products';
    }

    protected function titles(): array
    {
        return ['Catálogo', 'Item'];
    }

    protected function description(): string
    {
        return 'Produtos de software, planos SaaS, módulos, serviços e itens controlados.';
    }

    protected function writeAbility(): ?string
    {
        return 'manage';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'sku', 'label' => 'Código (SKU)', 'required' => true, 'rules' => 'max:50'],
            ['name' => 'name', 'label' => 'Nome', 'required' => true, 'rules' => 'max:150'],
            ['name' => 'type', 'label' => 'Tipo', 'type' => 'select', 'required' => true, 'options' => Labels::options('product_type'), 'default' => 'saas_plan'],
            ['name' => 'unit', 'label' => 'Unidade', 'type' => 'select', 'required' => true, 'options' => Labels::options('unit'), 'default' => 'month'],
            ['name' => 'billing_cycle', 'label' => 'Cobrança', 'type' => 'select', 'required' => true, 'options' => Labels::options('billing_cycle'), 'default' => 'monthly'],
            ['name' => 'price', 'label' => 'Preço de venda', 'type' => 'money', 'required' => true, 'default' => '0'],
            ['name' => 'unit_cost', 'label' => 'Custo unitário', 'type' => 'money', 'default' => '0', 'help' => 'Custo direto estimado por unidade (infraestrutura, APIs, licença de terceiros).'],
            ['name' => 'track_stock', 'label' => 'Controlar estoque / quantidade disponível', 'type' => 'checkbox',
                'help' => 'Para licenças limitadas, equipamentos e itens físicos ou digitais contados.'],
            ['name' => 'min_stock', 'label' => 'Estoque mínimo', 'type' => 'money', 'default' => '0', 'show_if' => 'track_stock:1'],
            ['name' => 'description', 'label' => 'Descrição', 'type' => 'textarea', 'span' => 'full'],
            ['name' => 'active', 'label' => 'Disponível para venda e uso', 'type' => 'checkbox', 'default' => 1],
        ];
    }

    protected function columns(): array
    {
        return [
            'sku' => ['SKU'],
            'name' => ['Nome', 'link'],
            'type' => ['Tipo', 'badge:product_type'],
            'billing_cycle' => ['Cobrança', 'label:billing_cycle'],
            'price' => ['Preço', 'money'],
            'stock' => ['Saldo', 'stock'],
            'active' => ['Ativo', 'bool'],
        ];
    }

    protected function searchColumns(): array
    {
        return ['t.sku', 't.name', 't.description'];
    }

    protected function filters(): array
    {
        return ['type' => ['label' => 'Tipo', 'column' => 't.type', 'options' => Labels::options('product_type')]];
    }

    protected function orderBy(): string
    {
        return 't.type, t.name';
    }

    protected function rowUrl(array $row): string
    {
        return '/catalog/products/' . $row['id'];
    }

    protected function afterSaveUrl(int $id): string
    {
        return '/catalog/products/' . $id;
    }

    protected function beforeSave(array $data, ?array $existing, Request $request): array
    {
        $data['sku'] = mb_strtoupper($data['sku']);
        $duplicate = $this->db->value('SELECT id FROM products WHERE sku = ? AND id <> ?', [$data['sku'], $existing['id'] ?? 0]);
        if ($duplicate) {
            $this->fail(['sku' => 'Já existe um item com este código.'], $existing ? "/catalog/products/{$existing['id']}/edit" : '/catalog/products/create');
        }
        $data['price'] ??= '0';
        $data['unit_cost'] ??= '0';
        $data['min_stock'] ??= '0';
        return $data;
    }

    public function show(Request $request, int $id): Response
    {
        $product = $this->findOrFail('products', $id);
        $movements = $this->db->all(
            'SELECT m.*, u.name AS user_name FROM stock_movements m LEFT JOIN users u ON u.id = m.user_id
             WHERE m.product_id = ? ORDER BY m.moved_at DESC, m.id DESC LIMIT 50',
            [$id]
        );
        $sales = null;
        if ($this->app->modules->enabled('sales')) {
            $sales = $this->db->one(
                "SELECT COALESCE(SUM(oi.quantity), 0) AS qty, COALESCE(SUM(oi.total), 0) AS total, COUNT(DISTINCT oi.order_id) AS orders
                 FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.product_id = ? AND o.status <> 'cancelled'",
                [$id]
            );
        }
        return $this->view('catalog/show', [
            'title' => $product['name'],
            'product' => $product,
            'movements' => $movements,
            'sales' => $sales,
        ]);
    }

    public function addMovement(Request $request, int $id): Response
    {
        $product = $this->findOrFail('products', $id);
        if (!(int) $product['track_stock']) {
            return $this->redirect("/catalog/products/$id", 'Este item não tem controle de estoque.', 'danger');
        }
        $data = $this->validate($request, [
            'direction' => 'required|' . Labels::in('movement_direction'),
            'quantity' => 'required|money',
            'reason' => 'required|max:190',
            'reference' => 'max:100',
            'moved_at' => 'required|date',
        ], ['direction' => 'Tipo', 'quantity' => 'Quantidade', 'reason' => 'Motivo', 'reference' => 'Referência', 'moved_at' => 'Data'], "/catalog/products/$id#movements");

        if ($data['direction'] !== 'adjust' && (float) $data['quantity'] <= 0) {
            $this->fail(['quantity' => 'A quantidade deve ser maior que zero.'], "/catalog/products/$id#movements");
        }

        try {
            $this->db->transaction(function (Database $db) use ($id, $data): void {
                // Re-read inside the transaction so concurrent movements do not overwrite each other.
                $current = (float) $db->value('SELECT stock_qty FROM products WHERE id = ?', [$id]);
                $qty = (float) $data['quantity'];
                $balance = match ($data['direction']) {
                    'in' => $current + $qty,
                    'out' => $current - $qty,
                    'adjust' => $qty, // adjust sets the counted balance
                };
                if ($balance < 0) {
                    throw new RuntimeException('Saldo insuficiente: há ' . num($current, 2) . ' disponíveis.');
                }
                $db->insert('stock_movements', [
                    'product_id' => $id,
                    'direction' => $data['direction'],
                    'quantity' => $data['direction'] === 'adjust' ? number_format($balance - $current, 2, '.', '') : $data['quantity'],
                    'balance_after' => number_format($balance, 2, '.', ''),
                    'reason' => $data['reason'],
                    'reference' => $data['reference'],
                    'user_id' => $this->auth->id(),
                    'moved_at' => $data['moved_at'] . ' ' . date('H:i:s'),
                ]);
                $db->update('products', ['stock_qty' => number_format($balance, 2, '.', ''), 'updated_at' => $this->now()], 'id = ?', [$id]);
            });
        } catch (RuntimeException $e) {
            $this->fail(['quantity' => $e->getMessage()], "/catalog/products/$id#movements", $e->getMessage());
        }
        return $this->redirect("/catalog/products/$id#movements", 'Movimentação registrada.');
    }

    public function movements(Request $request): Response
    {
        $where = [];
        $params = [];
        $direction = $request->str('direction');
        if (array_key_exists($direction, Labels::GROUPS['movement_direction'])) {
            $where[] = 'm.direction = ?';
            $params[] = $direction;
        }
        $sql = 'SELECT m.*, p.name AS product_name, p.sku, u.name AS user_name
                FROM stock_movements m JOIN products p ON p.id = m.product_id LEFT JOIN users u ON u.id = m.user_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $page = $this->db->paginate($sql, $params, 'm.moved_at DESC, m.id DESC', max(1, $request->int('page', 1)), 30);
        $stock = $this->db->all('SELECT id, sku, name, stock_qty, min_stock, unit FROM products WHERE track_stock = 1 ORDER BY name');
        return $this->view('catalog/movements', [
            'title' => 'Movimentações de estoque',
            'page' => $page,
            'stock' => $stock,
            'direction' => $direction,
        ]);
    }

    protected function deleteBlocker(array $row): ?string
    {
        $used = (int) $this->db->value('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$row['id']]);
        return $used > 0 ? 'Este item já foi vendido em pedidos. Desmarque "Disponível" em vez de excluir.' : null;
    }
}
