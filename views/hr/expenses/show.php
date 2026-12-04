<?php
use App\Support\Labels;

/** @var array $report @var array $items @var bool $isOwner @var array $costs */
$r = $report;
$id = (int) $r['id'];
$editable = $isOwner && in_array($r['status'], ['draft', 'rejected'], true);
$canDecide = can('approve') && !$isOwner && $r['status'] === 'submitted';
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/hr/expenses"><?= icon('arrow-left') ?> Reembolsos</a>
        <div class="row">
            <h1><?= e($r['title']) ?></h1>
            <?= badge('expense_status', $r['status']) ?>
        </div>
        <p><?= e($r['user_name']) ?><?= $r['project_code'] ? ' · ' . e($r['project_code'] . ' ' . $r['project_name']) : ' · despesa interna' ?></p>
    </div>
    <div class="page-actions">
        <?php if ($editable): ?>
            <form method="post" action="/hr/expenses/<?= $id ?>/delete" class="inline-form" data-confirm="Excluir este relatório e os comprovantes?">
                <?= csrf_field() ?>
                <button class="btn btn-danger" type="submit"><?= icon('trash') ?> Excluir</button>
            </form>
            <form method="post" action="/hr/expenses/<?= $id ?>/submit" class="inline-form">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= icon('check') ?> Enviar para aprovação</button>
            </form>
        <?php endif; ?>
        <?php if ($r['status'] === 'approved' && can('finance')): ?>
            <form method="post" action="/hr/expenses/<?= $id ?>/reimburse" class="inline-form" data-confirm="Confirmar que o valor foi pago ao colaborador?">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= icon('cash') ?> Marcar como reembolsado</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($r['status'] === 'rejected' && $r['decision_note']): ?>
    <div class="alert alert-danger"><?= icon('alert') ?><div><strong>Recusado por <?= e($r['approver_name']) ?>:</strong> <?= e($r['decision_note']) ?><?= $isOwner ? ' Ajuste e envie de novo.' : '' ?></div></div>
<?php endif; ?>

<div class="grid grid-main">
    <div class="stack">
        <section class="card card-flush">
            <div class="card-header"><h3>Despesas</h3></div>
            <?php if (!$items): ?>
                <div class="empty">Nenhuma despesa neste relatório.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Data</th><th>Descrição</th><th>Categoria</th><th>Comprovante</th><th class="right">Valor</th><?php if ($editable): ?><th></th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td class="nowrap"><?= e(date_br($item['spent_on'])) ?></td>
                                <td><?= e($item['description']) ?></td>
                                <td><?= e(label('expense_category', $item['category'])) ?></td>
                                <td>
                                    <?php if ($item['receipt_path']): ?>
                                        <a href="/hr/expenses/items/<?= (int) $item['id'] ?>/receipt" target="_blank" rel="noopener" class="row"><?= icon('paperclip') ?><?= e(mb_strimwidth((string) $item['receipt_name'], 0, 28, '…')) ?></a>
                                    <?php else: ?><span class="muted">—</span><?php endif; ?>
                                </td>
                                <td class="right num"><?= e(money($item['amount'])) ?></td>
                                <?php if ($editable): ?>
                                    <td class="right">
                                        <form method="post" action="/hr/expenses/items/<?= (int) $item['id'] ?>/delete" class="inline-form" data-confirm="Remover esta despesa?">
                                            <?= csrf_field() ?>
                                            <button class="btn btn-ghost btn-sm" type="submit" aria-label="Remover despesa"><?= icon('trash') ?></button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td colspan="4" class="right">Total</td><td class="right num"><?= e(money($r['total'])) ?></td><?php if ($editable): ?><td></td><?php endif; ?></tr></tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($editable): ?>
            <section class="card">
                <div class="card-header"><h3>Adicionar despesa</h3></div>
                <form method="post" action="/hr/expenses/<?= $id ?>/items" enctype="multipart/form-data" novalidate>
                    <?= csrf_field() ?>
                    <div class="form-grid">
                        <div class="field">
                            <label for="n_date">Data</label>
                            <input class="input" type="date" id="n_date" name="spent_on" value="<?= e(old('spent_on', today())) ?>" max="<?= e(today()) ?>" required>
                        </div>
                        <div class="field">
                            <label for="n_cat">Categoria</label>
                            <select class="select" id="n_cat" name="category">
                                <?php foreach (Labels::options('expense_category') as $k => $l): ?>
                                    <option value="<?= e($k) ?>"<?= selected($k, old('category')) ?>><?= e($l) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="n_desc">Descrição</label>
                            <input class="input" id="n_desc" name="description" value="<?= e(old('description')) ?>" maxlength="255" required>
                        </div>
                        <div class="field">
                            <label for="n_amount">Valor</label>
                            <input class="input" id="n_amount" name="amount" inputmode="decimal" value="<?= e(old('amount')) ?>" placeholder="0,00" required>
                        </div>
                        <div class="field span-full">
                            <label for="n_receipt">Comprovante</label>
                            <input class="input" type="file" id="n_receipt" name="receipt" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp">
                            <span class="help">PDF, JPG, PNG ou WEBP, até 5 MB.</span>
                        </div>
                    </div>
                    <div class="row mt-4"><button class="btn btn-secondary" type="submit"><?= icon('plus') ?> Adicionar</button></div>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <div class="stack">
        <section class="card">
            <div class="card-header"><h3>Resumo</h3></div>
            <dl class="dl">
                <dt>Total</dt><dd class="num"><strong><?= e(money($r['total'])) ?></strong></dd>
                <dt>Criado em</dt><dd><?= e(datetime_br($r['created_at'])) ?></dd>
                <?php if ($r['submitted_at']): ?><dt>Enviado em</dt><dd><?= e(datetime_br($r['submitted_at'])) ?></dd><?php endif; ?>
                <?php if ($r['decided_at']): ?><dt>Decidido</dt><dd><?= e(datetime_br($r['decided_at'])) ?> por <?= e($r['approver_name']) ?></dd><?php endif; ?>
                <?php if ($r['reimbursed_at']): ?><dt>Reembolsado</dt><dd><?= e(date_br($r['reimbursed_at'])) ?></dd><?php endif; ?>
            </dl>
        </section>

        <?php if ($canDecide): ?>
            <section class="card">
                <div class="card-header"><h3>Decisão</h3></div>
                <form method="post" action="/hr/expenses/<?= $id ?>/decide" class="stack">
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="note">Observação</label>
                        <textarea class="textarea" id="note" name="note" rows="3" placeholder="Obrigatória para recusar"></textarea>
                    </div>
                    <div class="row">
                        <button class="btn btn-primary" type="submit" name="decision" value="approve"><?= icon('check') ?> Aprovar</button>
                        <button class="btn btn-danger" type="submit" name="decision" value="reject">Recusar</button>
                    </div>
                    <p class="help mb-0">Ao aprovar, cada despesa vira um custo<?= $r['project_code'] ? ' direto do projeto ' . e($r['project_code']) : ' indireto' ?>.</p>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($costs): ?>
            <section class="card">
                <div class="card-header"><h3>Lançado nos custos</h3></div>
                <ul class="list">
                    <?php foreach ($costs as $c): ?>
                        <li><a href="/finance/costs/<?= (int) $c['id'] ?>/edit"><?= e($c['description']) ?></a><span class="num"><?= e(money($c['amount'])) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div>
