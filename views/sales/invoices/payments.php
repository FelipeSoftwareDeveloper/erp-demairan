<?php
use App\Support\Labels;

/** @var array $page @var string $method @var string $from @var string $to @var float $total */
?>
<div class="page-header">
    <div>
        <h1>Pagamentos recebidos</h1>
        <p>Tudo o que entrou, com data e meio de pagamento.</p>
    </div>
</div>

<form class="filters" method="get">
    <label class="sr-only" for="method">Meio</label>
    <select class="select" id="method" name="method">
        <option value="">Meio: todos</option>
        <?php foreach (Labels::options('payment_method') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $method) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <label class="sr-only" for="from">De</label>
    <input class="input" type="date" id="from" name="from" value="<?= e($from) ?>" aria-label="De">
    <label class="sr-only" for="to">Até</label>
    <input class="input" type="date" id="to" name="to" value="<?= e($to) ?>" aria-label="Até">
    <button class="btn btn-secondary" type="submit">Filtrar</button>
    <span class="muted small">Total no filtro: <strong class="num"><?= e(money($total)) ?></strong></span>
</form>

<section class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>Nenhum pagamento</strong>Registre pagamentos na página de cada fatura.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead><tr><th>Data</th><th>Cliente</th><th>Fatura</th><th>Meio</th><th>Referência</th><th class="right">Valor</th></tr></thead>
                <tbody>
                <?php foreach ($page['rows'] as $p): ?>
                    <tr>
                        <td class="nowrap"><?= e(date_br($p['paid_at'])) ?></td>
                        <td><?= e($p['contact_name']) ?></td>
                        <td><a class="table-link" href="/sales/invoices/<?= (int) $p['invoice_id'] ?>"><?= e($p['invoice_number']) ?></a></td>
                        <td><?= e(label('payment_method', $p['method'])) ?></td>
                        <td><?= e($p['reference'] ?: '—') ?></td>
                        <td class="right num"><?= e(money($p['amount'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</section>
