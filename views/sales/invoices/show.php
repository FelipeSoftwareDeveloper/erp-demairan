<?php
use App\Support\Labels;

/** @var array $invoice @var array $payments @var float $balance */
$inv = $invoice;
$id = (int) $inv['id'];
$open = !in_array($inv['status'], ['paid', 'cancelled'], true);
$paidPct = (float) $inv['amount'] > 0 ? (float) $inv['paid_amount'] / (float) $inv['amount'] * 100 : 0;
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/sales/invoices"><?= icon('arrow-left') ?> Faturas</a>
        <div class="row">
            <h1>Fatura <?= e($inv['number']) ?></h1>
            <?= badge('invoice_status', $inv['status']) ?>
        </div>
        <p><a href="/crm/contacts/<?= (int) $inv['contact_id'] ?>"><?= e($inv['contact_name']) ?></a> · pedido <a href="/sales/orders/<?= (int) $inv['order_id'] ?>"><?= e($inv['order_number']) ?></a></p>
    </div>
    <div class="page-actions">
        <button type="button" class="btn btn-secondary" hidden data-print><?= icon('print') ?> Imprimir</button>
        <?php if ($inv['status'] !== 'cancelled' && (float) $inv['paid_amount'] == 0.0 && can('manage')): ?>
            <form method="post" action="/sales/invoices/<?= $id ?>/cancel" class="inline-form" data-confirm="Cancelar esta fatura? O valor volta para o saldo a faturar do pedido.">
                <?= csrf_field() ?>
                <button class="btn btn-danger" type="submit">Cancelar fatura</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="grid grid-4">
    <div class="kpi"><div class="kpi-label">Valor</div><div class="kpi-value"><?= e(money($inv['amount'])) ?></div><div class="kpi-note"><?= e($inv['description']) ?></div></div>
    <div class="kpi"><div class="kpi-label">Recebido</div><div class="kpi-value success-text"><?= e(money($inv['paid_amount'])) ?></div><div class="kpi-note"><?= e(pct($paidPct)) ?></div></div>
    <div class="kpi<?= $balance > 0 && $inv['status'] !== 'cancelled' ? ' kpi-accent' : '' ?>"><div class="kpi-label">Em aberto</div><div class="kpi-value"><?= e(money($inv['status'] === 'cancelled' ? 0 : $balance)) ?></div></div>
    <div class="kpi">
        <div class="kpi-label">Vencimento</div>
        <div class="kpi-value <?= $inv['status'] === 'overdue' ? 'warning-text' : '' ?>"><?= e(date_br($inv['due_date'])) ?></div>
        <div class="kpi-note">Emitida em <?= e(date_br($inv['issue_date'])) ?></div>
    </div>
</div>

<div class="grid grid-main mt-6">
    <section class="card card-flush" id="payments">
        <div class="card-header"><h3>Pagamentos recebidos</h3></div>
        <?php if (!$payments): ?>
            <div class="empty">Nenhum pagamento registrado.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Data</th><th>Meio</th><th>Referência</th><th class="right">Valor</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($payments as $pay): ?>
                        <tr>
                            <td class="nowrap"><?= e(date_br($pay['paid_at'])) ?></td>
                            <td><?= e(label('payment_method', $pay['method'])) ?></td>
                            <td><?= e($pay['reference'] ?: '—') ?><span class="cell-sub"><?= e($pay['user_name'] ?? '') ?></span></td>
                            <td class="right num"><?= e(money($pay['amount'])) ?></td>
                            <td class="right">
                                <?php if (can('manage')): ?>
                                    <form method="post" action="/sales/payments/<?= (int) $pay['id'] ?>/delete" class="inline-form" data-confirm="Estornar este pagamento? O status da fatura será recalculado.">
                                        <?= csrf_field() ?>
                                        <button class="btn btn-ghost btn-sm" type="submit" aria-label="Estornar pagamento"><?= icon('trash') ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($open): ?>
        <section class="card">
            <div class="card-header"><h3>Registrar pagamento</h3></div>
            <form method="post" action="/sales/invoices/<?= $id ?>/payments" class="stack" novalidate>
                <?= csrf_field() ?>
                <div class="field<?= field_error('amount') ? ' has-error' : '' ?>">
                    <label for="p_amount">Valor<span class="req" aria-hidden="true">*</span></label>
                    <input class="input" id="p_amount" name="amount" inputmode="decimal" value="<?= e(old('amount', number_format($balance, 2, ',', '.'))) ?>" required>
                    <?php if ($err = field_error('amount')): ?><span class="error"><?= e($err) ?></span><?php else: ?><span class="help">Pagamento parcial deixa a fatura como parcial.</span><?php endif; ?>
                </div>
                <div class="field<?= field_error('paid_at') ? ' has-error' : '' ?>">
                    <label for="p_date">Data do pagamento</label>
                    <input class="input" type="date" id="p_date" name="paid_at" value="<?= e(old('paid_at', today())) ?>" max="<?= e(today()) ?>" required>
                    <?php if ($err = field_error('paid_at')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
                </div>
                <div class="field">
                    <label for="p_method">Meio</label>
                    <select class="select" id="p_method" name="method">
                        <?php foreach (Labels::options('payment_method') as $k => $l): ?>
                            <option value="<?= e($k) ?>"<?= selected($k, old('method', 'pix')) ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="p_ref">Referência</label>
                    <input class="input" id="p_ref" name="reference" value="<?= e(old('reference')) ?>" placeholder="ID do Pix, número do boleto…" maxlength="100">
                </div>
                <button class="btn btn-primary" type="submit"><?= icon('cash') ?> Registrar pagamento</button>
            </form>
        </section>
    <?php else: ?>
        <section class="card card-tint">
            <p class="mb-0 small"><?= $inv['status'] === 'paid' ? 'Fatura quitada.' : 'Fatura cancelada.' ?></p>
        </section>
    <?php endif; ?>
</div>
