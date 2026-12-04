<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database;
use App\Core\Hooks;
use RuntimeException;

/** Stock movements. The single place that changes products.stock_qty. */
final class StockService
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Records a movement and updates the balance, in one transaction.
     * "adjust" sets the counted balance ($quantity is the new balance).
     *
     * @param 'in'|'out'|'adjust' $direction
     * @param string $movedAt date (Y-m-d) or datetime
     * @return int movement id
     * @throws RuntimeException when the product does not track stock or the balance would go negative
     */
    public function move(int $productId, string $direction, string $quantity, string $reason, ?string $reference, ?int $userId, string $movedAt): int
    {
        return $this->db->transaction(function (Database $db) use ($productId, $direction, $quantity, $reason, $reference, $userId, $movedAt): int {
            // Re-read inside the transaction so concurrent movements do not overwrite each other.
            $product = $db->one('SELECT id, track_stock, stock_qty FROM products WHERE id = ?', [$productId])
                ?? throw new RuntimeException('Item não encontrado.');
            if (!(int) $product['track_stock']) {
                throw new RuntimeException('Este item não tem controle de estoque.');
            }
            $current = (float) $product['stock_qty'];
            $qty = (float) $quantity;
            $balance = match ($direction) {
                'in' => $current + $qty,
                'out' => $current - $qty,
                'adjust' => $qty,
                default => throw new RuntimeException('Tipo de movimentação inválido.'),
            };
            if ($balance < 0) {
                throw new RuntimeException('Saldo insuficiente: há ' . num($current, 2) . ' disponíveis.');
            }
            $id = $db->insert('stock_movements', [
                'product_id' => $productId,
                'direction' => $direction,
                'quantity' => $direction === 'adjust' ? number_format($balance - $current, 2, '.', '') : $quantity,
                'balance_after' => number_format($balance, 2, '.', ''),
                'reason' => $reason,
                'reference' => $reference,
                'user_id' => $userId,
                'moved_at' => strlen($movedAt) === 10 ? $movedAt . ' ' . date('H:i:s') : $movedAt,
            ]);
            $db->update('products', ['stock_qty' => number_format($balance, 2, '.', ''), 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$productId]);
            Hooks::fire('catalog.stock.changed', $db, $productId);
            return $id;
        });
    }
}
