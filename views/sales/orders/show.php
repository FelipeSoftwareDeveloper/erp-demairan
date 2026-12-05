<?php
use App\Support\Labels;

/** @var array $order @var array $items @var array $invoices @var float $remaining */
$o = $order;
$id = (int) $o['id'];
$transitions = [
    'open' => ['in_progress' => 'Iniciar execução', 'cancelled' => 'Cancelar pedido'],
    'in_progress' => ['delivered' => 'Marcar como entregue', 'cancelled' => 'Cancelar pedido'],
    'delivered' => ['in_progress' => 'Reabrir execução'],
    'cancelled' => ['open' => 'Reabrir pedido'],
];
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/sales/orders"><?= icon('arrow-left') ?> Pedidos</a>
        <span class="eyebrow"><?= e($o['number']) ?></span>
        <div class="row">
            <h1><?= e($o['title']) ?></h1>
            <?= badge('order_status', $o['status']) ?>
            <?php if ((int) $o['review_required']): ?><span class="badge badge-warning">Revisar</span><?php endif; ?>
        </div>
        <p>
            <a href="/crm/contacts/<?= (int) $o['contact_id'] ?>"><?= e($o['contact_name']) ?></a>
            <?php if ($o['proposal_id']): ?> · da proposta <a href="/sales/proposals/<?= (int) $o['proposal_id'] ?>"><?= e($o['proposal_number']) ?></a><?php endif; ?>
            <?= $o['project_code'] ? ' · ' . e($o['project_code']) : '' ?>
        </p>
    </div>
    <div class="page-actions">
        <?php foreach ($transitions[$o['status']] ?? [] as $target => $label): ?>
            <form method="post" action="/sales/orders/<?= $id ?>/status" class="inline-form"<?= $target === 'cancelled' ? ' data-confirm="Cancelar o pedido? Faturas em aberto também serão canceladas."' : '' ?>>
                <?= csrf_field() ?>
                <input type="hidden" name="status" value="<?= e($target) ?>">
                <button class="btn <?= $target === 'cancelled' ? 'btn-danger' : 'btn-secondary' ?>" type="submit"><?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
</div>

<?php if ((int) $o['review_required'] || $o['review_notes']): ?>
    <div class="alert <?= (int) $o['review_required'] ? 'alert-warning' : 'alert-info' ?>" role="note">
        <?= icon((int) $o['review_required'] ? 'alert' : 'info') ?>
        <div>
            <strong><?= (int) $o['review_required'] ? 'Este pedido precisa de revisão' : 'Histórico de revisão' ?></strong>
            <p class="mb-0"><?= nl2br(e((string) $o['review_notes'])) ?></p>
            <?php if ((int) $o['review_required'] && can('manage')): ?>
                <form method="post" action="/sales/orders/<?= $id ?>/reviewed" class="mt-2">
                    <?= csrf_field() ?>
                    <button class="btn btn-secondary btn-sm" type="submit"><?= icon('check') ?> Marcar como revisado</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="grid grid-main">
    <div class="stack">
        <section class="card card-flush">
            <div class="card-header"><h3>Itens do pedido</h3></div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Descrição</th><th>Tipo</th><th class="right">Qtd.</th><th class="right">Preço unit.</th><th class="right">Total</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td><?= e($item['description']) ?></td>
                            <td><?= e(label('item_kind', $item['kind'])) ?></td>
                            <td class="right num"><?= e(num($item['quantity'], fmod((float) $item['quantity'], 1) ? 2 : 0)) ?></td>
                            <td class="right num"><?= e(money($item['unit_price'])) ?></td>
                            <td class="right num"><?= e(money($item['total'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><td colspan="4" class="right">Total</td><td class="right num"><?= e(money($o['total'])) ?></td></tr></tfoot>
                </table>
            </div>
        </section>

        <section class="card card-flush" id="invoices">
            <div class="card-header"><h3>Faturas</h3></div>
            <?php if (!$invoices): ?>
                <div class="empty">Nenhuma fatura emitida para este pedido.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Fatura</th><th>Emissão</th><th>Vencimento</th><th>Status</th><th class="right">Pago</th><th class="right">Valor</th></tr></thead>
                        <tbody>
                        <?php foreach ($invoices as $inv): ?>
                            <tr>
                                <td><a class="table-link" href="/sales/invoices/<?= (int) $inv['id'] ?>"><?= e($inv['number']) ?></a><span class="cell-sub"><?= e($inv['description']) ?></span></td>
                                <td class="nowrap"><?= e(date_br($inv['issue_date'])) ?></td>
                                <td class="nowrap"><?= e(date_br($inv['due_date'])) ?></td>
                                <td><?= badge('invoice_status', $inv['status']) ?></td>
                                <td class="right num"><?= e(money($inv['paid_amount'])) ?></td>
                                <td class="right num"><?= e(money($inv['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="stack">
        <section class="card">
            <div class="card-header"><h3>Faturamento</h3></div>
            <?php $invoiced = (float) $o['total'] - $remaining; ?>
            <dl class="dl">
                <dt>Total do pedido</dt><dd class="num"><?= e(money($o['total'])) ?></dd>
                <dt>Já faturado</dt><dd class="num"><?= e(money($invoiced)) ?></dd>
                <dt>Saldo a faturar</dt><dd class="num"><strong><?= e(money($remaining)) ?></strong></dd>
            </dl>
            <div class="mt-4"><?= $this->partial('partials/meter', ['value' => (float) $o['total'] > 0 ? $invoiced / (float) $o['total'] * 100 : 0]) ?></div>
        </section>

        <?php if ($o['status'] !== 'cancelled' && $remaining > 0.009): ?>
            <section class="card">
                <div class="card-header"><h3>Emitir fatura</h3></div>
                <form method="post" action="/sales/orders/<?= $id ?>/invoices" class="stack" novalidate>
                    <?= csrf_field() ?>
                    <div class="field<?= field_error('amount') ? ' has-error' : '' ?>">
                        <label for="inv_amount">Valor<span class="req" aria-hidden="true">*</span></label>
                        <input class="input" id="inv_amount" name="amount" inputmode="decimal" value="<?= e(old('amount', number_format($remaining, 2, ',', '.'))) ?>" required>
                        <?php if ($err = field_error('amount')): ?><span class="error"><?= e($err) ?></span><?php else: ?><span class="help">Para parcelar, emita uma fatura por parcela.</span><?php endif; ?>
                    </div>
                    <div class="row">
                        <div class="field">
                            <label for="inv_issue">Emissão</label>
                            <input class="input" type="date" id="inv_issue" name="issue_date" value="<?= e(old('issue_date', today())) ?>" required>
                        </div>
                        <div class="field<?= field_error('due_date') ? ' has-error' : '' ?>">
                            <label for="inv_due">Vencimento</label>
                            <input class="input" type="date" id="inv_due" name="due_date" value="<?= e(old('due_date', date('Y-m-d', strtotime('+15 days')))) ?>" required>
                        </div>
                    </div>
                    <?php if ($err = field_error('due_date')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
                    <div class="field">
                        <label for="inv_desc">Descrição</label>
                        <input class="input" id="inv_desc" name="description" value="<?= e(old('description')) ?>" placeholder="Ex.: parcela 2 de 3" maxlength="190">
                    </div>
                    <button class="btn btn-primary" type="submit"><?= icon('file') ?> Emitir fatura</button>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($o['notes']): ?>
            <section class="card"><div class="card-header"><h3>Observações</h3></div><p class="timeline-body mb-0"><?= e($o['notes']) ?></p></section>
        <?php endif; ?>
    </div>
</div>
