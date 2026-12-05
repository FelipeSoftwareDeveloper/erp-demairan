<?php
use App\Support\Labels;

/** @var array $page @var string $q @var string $status */
?>
<div class="page-header">
    <div>
        <h1>Pedidos</h1>
        <p>Pedidos nascem de propostas aprovadas. Daqui saem as faturas.</p>
    </div>
</div>

<form class="filters" method="get" role="search">
    <div class="search">
        <?= icon('search') ?>
        <label class="sr-only" for="q">Buscar</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Número, título ou cliente">
    </div>
    <label class="sr-only" for="status">Status</label>
    <select class="select" id="status" name="status" data-autosubmit>
        <option value="">Status: todos</option>
        <?php foreach (Labels::options('order_status') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $status) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <label class="check">
        <input type="checkbox" name="review" value="1"<?= checked($review ?? false) ?> data-autosubmit>
        <span>Só para revisar</span>
    </label>
    <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>

<section class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>Nenhum pedido</strong>Aprove uma proposta e converta em pedido.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead><tr><th>Pedido</th><th>Cliente</th><th>Status</th><th>Data</th><th>Faturado</th><th class="right">Total</th></tr></thead>
                <tbody>
                <?php foreach ($page['rows'] as $o):
                    $pctInvoiced = (float) $o['total'] > 0 ? (float) $o['invoiced'] / (float) $o['total'] * 100 : 0; ?>
                    <tr>
                        <td><a class="table-link" href="/sales/orders/<?= (int) $o['id'] ?>"><?= e($o['title']) ?></a><span class="cell-sub"><?= e($o['number']) ?></span></td>
                        <td><?= e($o['contact_name']) ?></td>
                        <td><?= badge('order_status', $o['status']) ?><?php if ((int) $o['review_required']): ?> <span class="badge badge-warning">Revisar</span><?php endif; ?></td>
                        <td class="nowrap"><?= e(date_br($o['order_date'])) ?></td>
                        <td>
                            <span class="caption muted num"><?= e(pct($pctInvoiced)) ?></span>
                            <?= $this->partial('partials/meter', ['value' => $pctInvoiced, 'tone' => 'ok']) ?>
                        </td>
                        <td class="right num"><?= e(money($o['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</section>
