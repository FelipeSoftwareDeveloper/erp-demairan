<?php
use App\Support\Labels;

/** @var array $page @var array $stock @var string $direction */
?>
<div class="page-header">
    <div>
        <h1>Movimentações de estoque</h1>
        <p>Entradas, saídas e ajustes de licenças, equipamentos e itens controlados.</p>
    </div>
</div>

<div class="grid grid-main">
    <div>
        <form class="filters" method="get">
            <label class="sr-only" for="direction">Tipo</label>
            <select class="select" id="direction" name="direction" data-autosubmit>
                <option value="">Tipo: todos</option>
                <?php foreach (Labels::options('movement_direction') as $k => $l): ?>
                    <option value="<?= e($k) ?>"<?= selected($k, $direction) ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
            <noscript><button class="btn btn-secondary" type="submit">Filtrar</button></noscript>
        </form>
        <section class="card card-flush">
            <?php if (!$page['rows']): ?>
                <div class="empty"><strong>Nenhuma movimentação</strong>Registre entradas e saídas na página de cada item.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table-stack">
                        <thead><tr><th>Data</th><th>Item</th><th>Tipo</th><th>Motivo</th><th class="right">Qtd.</th><th class="right">Saldo</th></tr></thead>
                        <tbody>
                        <?php foreach ($page['rows'] as $m): ?>
                            <tr>
                                <td class="nowrap"><?= e(date_br($m['moved_at'])) ?></td>
                                <td><a class="table-link" href="/catalog/products/<?= (int) $m['product_id'] ?>"><?= e($m['product_name']) ?></a><span class="cell-sub"><?= e($m['sku']) ?></span></td>
                                <td><?= badge('movement_direction', $m['direction']) ?></td>
                                <td><?= e($m['reason']) ?><span class="cell-sub"><?= e($m['user_name'] ?? '') ?></span></td>
                                <td class="right num"><?= e(num($m['quantity'], 2)) ?></td>
                                <td class="right num"><?= e(num($m['balance_after'], 2)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?= $this->partial('partials/pagination', ['page' => $page]) ?>
            <?php endif; ?>
        </section>
    </div>

    <section class="card">
        <div class="card-header"><h3>Saldos atuais</h3></div>
        <?php if (!$stock): ?>
            <p class="muted small mb-0">Nenhum item com controle de estoque.</p>
        <?php else: ?>
            <ul class="list">
                <?php foreach ($stock as $s):
                    $low = (float) $s['stock_qty'] <= (float) $s['min_stock']; ?>
                    <li>
                        <div class="list-main">
                            <a class="list-title" href="/catalog/products/<?= (int) $s['id'] ?>"><?= e($s['name']) ?></a>
                            <div class="caption muted">Mínimo <?= e(num($s['min_stock'])) ?></div>
                        </div>
                        <span class="badge <?= $low ? 'badge-warning' : 'badge-neutral' ?> num"><?= e(num($s['stock_qty'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
