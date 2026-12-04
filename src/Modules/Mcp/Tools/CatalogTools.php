<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Catalog\ProductsController;
use App\Modules\Mcp\ToolKit as K;

final class CatalogTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        [$fields, $required] = $k->crudSchema(ProductsController::class);
        $write = $k->crud(ProductsController::class)->writeAbilityName();

        return [
            $k->tool('catalog_search_products', 'Buscar produtos', 'Lista softwares, planos SaaS, módulos, serviços e itens do catálogo, com preço e saldo em estoque.', 'catalog',
                ['q' => K::str('Texto para buscar (nome ou SKU)'), 'type' => K::enum('product_type', 'Tipo'), 'active' => K::bool('Só ativos (true) ou só inativos (false)'), 'low_stock' => K::bool('Só itens com estoque abaixo do mínimo')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['name', 'sku']);
                    $k->filter($where, $params, $a, 'type', 'type', 'product_type');
                    if (isset($a['active'])) {
                        $where[] = 'active = ?';
                        $params[] = $a['active'] ? 1 : 0;
                    }
                    if (!empty($a['low_stock'])) {
                        $where[] = 'track_stock = 1 AND stock_qty < min_stock';
                    }
                    return $k->page(
                        'SELECT id, sku, name, type, unit, billing_cycle, price, unit_cost, track_stock, stock_qty, min_stock, active FROM products' . K::where($where),
                        $params, 'name', $a
                    );
                }),

            $k->tool('catalog_get_product', 'Ver produto', 'Dados de um produto com as últimas movimentações de estoque.', 'catalog',
                ['id' => K::int('Id do produto')], ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $product = $k->findOr404('SELECT * FROM products WHERE id = ?', [$id]);
                    $product['movements'] = $k->db->all(
                        'SELECT m.id, m.direction, m.quantity, m.balance_after, m.reason, m.reference, m.moved_at, u.name AS user_name
                         FROM stock_movements m LEFT JOIN users u ON u.id = m.user_id WHERE m.product_id = ? ORDER BY m.moved_at DESC, m.id DESC LIMIT 30',
                        [$id]
                    );
                    return $product;
                }),

            $k->tool('catalog_list_movements', 'Movimentações de estoque', 'Entradas, saídas e ajustes de estoque de todos os produtos.', 'catalog',
                ['product_id' => K::int('Filtrar por produto (id)'), 'direction' => K::enum('movement_direction', 'Tipo'), 'from' => K::date('Desde'), 'to' => K::date('Até')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->filter($where, $params, $a, 'product_id', 'm.product_id');
                    $k->filter($where, $params, $a, 'direction', 'm.direction', 'movement_direction');
                    if ($from = K::validDate($a['from'] ?? null)) {
                        $where[] = 'm.moved_at >= ?';
                        $params[] = "$from 00:00:00";
                    }
                    if ($to = K::validDate($a['to'] ?? null)) {
                        $where[] = 'm.moved_at <= ?';
                        $params[] = "$to 23:59:59";
                    }
                    return $k->page(
                        'SELECT m.id, m.product_id, p.sku, p.name AS product_name, m.direction, m.quantity, m.balance_after, m.reason, m.reference, m.moved_at, u.name AS user_name
                         FROM stock_movements m JOIN products p ON p.id = m.product_id LEFT JOIN users u ON u.id = m.user_id' . K::where($where),
                        $params, 'm.moved_at DESC, m.id DESC', $a
                    );
                }),

            $k->tool('catalog_create_product', 'Cadastrar produto', 'Cadastra um produto, plano, serviço ou item no catálogo.', 'catalog',
                $fields, $required,
                fn (array $a) => $k->bridge('POST', '/catalog/products', $a, 'products'), 'write', $write),

            $k->tool('catalog_update_product', 'Alterar produto', 'Altera um produto. Envie só os campos que mudam. O saldo de estoque muda só por movimentação.', 'catalog',
                ['id' => K::int('Id do produto')] + $fields, ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $row = $k->findOr404('SELECT * FROM products WHERE id = ?', [$id]);
                    return $k->bridge('POST', "/catalog/products/$id", $k->mergeForm(ProductsController::class, $row, $a));
                }, 'write', $write),

            $k->tool('catalog_delete_product', 'Excluir produto', 'Exclui um produto sem vínculos. Se houver vínculos, prefira desativar.', 'catalog',
                ['id' => K::int('Id do produto')], ['id'],
                fn (array $a) => $k->bridge('POST', '/catalog/products/' . K::id($a) . '/delete'), 'delete', $write),

            $k->tool('catalog_add_movement', 'Movimentar estoque', 'Registra entrada, saída ou ajuste de inventário (o ajuste informa o saldo contado).', 'catalog',
                [
                    'product_id' => K::int('Id do produto'),
                    'direction' => K::enum('movement_direction', 'Tipo'),
                    'quantity' => ['type' => 'number', 'description' => 'Quantidade (no ajuste, o saldo contado).'],
                    'reason' => K::str('Motivo', 190),
                    'reference' => K::str('Documento ou referência', 100),
                    'moved_at' => K::date('Data; padrão hoje'),
                ], ['product_id', 'direction', 'quantity', 'reason'],
                function (array $a) use ($k) {
                    $a['moved_at'] ??= date('Y-m-d');
                    return $k->bridge('POST', '/catalog/products/' . K::id($a, 'product_id') . '/movements', $a, 'stock_movements');
                }, 'write'),
        ];
    }
}
