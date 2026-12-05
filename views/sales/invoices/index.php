<?php
use App\Support\Labels;

/** @var array $page @var string $q @var string $status @var array $summary */
?>
<div class="page-header">
    <div>
        <h1>Faturas</h1>
        <p>Cobranças emitidas a partir dos pedidos, com o que já foi recebido.</p>
    </div>
</div>

<div class="grid grid-3 mb-4">
    <div class="kpi"><div class="kpi-label">A vencer</div><div class="kpi-value"><?= e(money($summary['open_amount'])) ?></div></div>
    <div class="kpi"><div class="kpi-label"><span class="dot dot-dawn"></span> Em atraso</div><div class="kpi-value <?= (float) $summary['overdue_amount'] > 0 ? 'warning-text' : '' ?>"><?= e(money($summary['overdue_amount'])) ?></div></div>
    <div class="kpi kpi-accent"><div class="kpi-label">Recebido (total)</div><div class="kpi-value"><?= e(money($summary['received'])) ?></div></div>
</div>

<form class="filters" method="get" role="search">
    <div class="search">
        <?= icon('search') ?>
        <label class="sr-only" for="q">Buscar</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Número, cliente ou descrição">
    </div>
    <label class="sr-only" for="status">Status</label>
    <select class="select" id="status" name="status" data-autosubmit>
        <option value="">Status: todos</option>
        <option value="open"<?= selected('open', $status) ?>>Em aberto (pendente, parcial, atrasado)</option>
        <?php foreach (Labels::options('invoice_status') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $status) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>

<section class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>Nenhuma fatura</strong>Emita faturas a partir de um pedido.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead><tr><th>Fatura</th><th>Cliente</th><th>Vencimento</th><th>Status</th><th class="right">Pago</th><th class="right">Valor</th></tr></thead>
                <tbody>
                <?php foreach ($page['rows'] as $inv): ?>
                    <tr>
                        <td><a class="table-link" href="/sales/invoices/<?= (int) $inv['id'] ?>"><?= e($inv['number']) ?></a><span class="cell-sub"><?= e($inv['order_number']) ?></span></td>
                        <td><?= e($inv['contact_name']) ?></td>
                        <td class="nowrap"><?= e(date_br($inv['due_date'])) ?></td>
                        <td><?= badge('invoice_status', $inv['status']) ?></td>
                        <td class="right num"><?= e(money($inv['paid_amount'])) ?></td>
                        <td class="right num"><?= e(money($inv['amount'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</section>
