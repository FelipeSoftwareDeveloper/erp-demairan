<?php
use App\Support\Labels;

/** @var array $product @var array $movements @var array|null $sales */
$p = $product;
$tracked = (int) $p['track_stock'] === 1;
$low = $tracked && (float) $p['stock_qty'] <= (float) $p['min_stock'];
$margin = (float) $p['price'] > 0 ? ((float) $p['price'] - (float) $p['unit_cost']) / (float) $p['price'] * 100 : null;
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/catalog/products"><?= icon('arrow-left') ?> Catálogo</a>
        <div class="row">
            <h1><?= e($p['name']) ?></h1>
            <?= badge('product_type', $p['type']) ?>
            <?php if (!(int) $p['active']): ?><span class="badge badge-muted">Inativo</span><?php endif; ?>
        </div>
        <p><?= e($p['sku']) ?><?= $p['description'] ? ' · ' . e($p['description']) : '' ?></p>
    </div>
    <?php if (can('manage')): ?>
        <div class="page-actions">
            <a class="btn btn-primary" href="/catalog/products/<?= (int) $p['id'] ?>/edit"><?= icon('edit') ?> Editar</a>
        </div>
    <?php endif; ?>
</div>

<div class="grid grid-4">
    <div class="kpi">
        <div class="kpi-label">Preço</div>
        <div class="kpi-value"><?= e(money($p['price'])) ?></div>
        <div class="kpi-note"><?= e(label('billing_cycle', $p['billing_cycle'])) ?> · por <?= e(mb_strtolower(label('unit', $p['unit']))) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Custo unitário</div>
        <div class="kpi-value"><?= e(money($p['unit_cost'])) ?></div>
        <div class="kpi-note"><?= $margin === null ? 'Item de uso interno' : 'Margem bruta ' . e(pct($margin)) ?></div>
    </div>
    <div class="kpi<?= $tracked ? ' kpi-accent' : '' ?>">
        <div class="kpi-label">Saldo disponível</div>
        <div class="kpi-value"><?= $tracked ? e(num($p['stock_qty'])) : '—' ?></div>
        <div class="kpi-note"><?= $tracked ? 'Mínimo: ' . e(num($p['min_stock'])) . ($low ? ' · reponha' : '') : 'Sem controle de estoque' ?></div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Vendido em pedidos</div>
        <div class="kpi-value"><?= $sales ? e(money($sales['total'])) : '—' ?></div>
        <div class="kpi-note"><?= $sales ? e(num($sales['qty'])) . ' un. em ' . (int) $sales['orders'] . ' pedido(s)' : 'Módulo de vendas desligado' ?></div>
    </div>
</div>

<?php if ($tracked): ?>
<div class="grid grid-main mt-6" id="movements">
    <section class="card card-flush">
        <div class="card-header"><h3>Movimentações</h3></div>
        <?php if (!$movements): ?>
            <div class="empty">Nenhuma movimentação ainda.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Data</th><th>Tipo</th><th>Motivo</th><th class="right">Qtd.</th><th class="right">Saldo</th></tr></thead>
                    <tbody>
                    <?php foreach ($movements as $m): ?>
                        <tr>
                            <td class="nowrap"><?= e(date_br($m['moved_at'])) ?></td>
                            <td><?= badge('movement_direction', $m['direction']) ?></td>
                            <td><?= e($m['reason']) ?><span class="cell-sub"><?= e(trim(($m['reference'] ?? '') . ($m['user_name'] ? ' · ' . $m['user_name'] : ''), ' ·')) ?></span></td>
                            <td class="right num"><?= $m['direction'] === 'out' ? '−' : ($m['direction'] === 'in' ? '+' : '') ?><?= e(num(abs((float) $m['quantity']), 2)) ?></td>
                            <td class="right num"><?= e(num($m['balance_after'], 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header"><h3>Registrar movimentação</h3></div>
        <form method="post" action="/catalog/products/<?= (int) $p['id'] ?>/movements" class="stack" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label for="m_dir">Tipo</label>
                <select class="select" id="m_dir" name="direction">
                    <?php foreach (Labels::options('movement_direction') as $k => $l): ?>
                        <option value="<?= e($k) ?>"<?= selected($k, old('direction', 'in')) ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help">Ajuste define o saldo contado no inventário.</span>
            </div>
            <div class="field<?= field_error('quantity') ? ' has-error' : '' ?>">
                <label for="m_qty">Quantidade<span class="req" aria-hidden="true">*</span></label>
                <input class="input" id="m_qty" name="quantity" inputmode="decimal" value="<?= e(old('quantity')) ?>" required>
                <?php if ($err = field_error('quantity')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <div class="field<?= field_error('reason') ? ' has-error' : '' ?>">
                <label for="m_reason">Motivo<span class="req" aria-hidden="true">*</span></label>
                <input class="input" id="m_reason" name="reason" value="<?= e(old('reason')) ?>" placeholder="Compra, alocação a cliente, devolução…" required>
                <?php if ($err = field_error('reason')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label for="m_ref">Referência</label>
                <input class="input" id="m_ref" name="reference" value="<?= e(old('reference')) ?>" placeholder="NF, pedido, patrimônio">
            </div>
            <div class="field">
                <label for="m_date">Data</label>
                <input class="input" type="date" id="m_date" name="moved_at" value="<?= e(old('moved_at', today())) ?>" required>
            </div>
            <button class="btn btn-primary" type="submit"><?= icon('check') ?> Registrar</button>
        </form>
    </section>
</div>
<?php endif; ?>
