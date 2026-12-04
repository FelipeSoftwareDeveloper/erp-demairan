<?php
/** @var array $proposal @var array $items @var array|null $order @var bool $editable */
$p = $proposal;
$id = (int) $p['id'];
$statusForm = static function (string $status, string $label, string $class, ?string $confirm = null) use ($id): string {
    return '<form method="post" action="/sales/proposals/' . $id . '/status" class="inline-form"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="status" value="' . e($status) . '">'
        . '<button class="btn ' . $class . '" type="submit">' . e($label) . '</button></form>';
};
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/sales/proposals"><?= icon('arrow-left') ?> Propostas</a>
        <span class="eyebrow"><?= e($p['number']) ?></span>
        <div class="row">
            <h1><?= e($p['title']) ?></h1>
            <?= badge('proposal_status', $p['status']) ?>
        </div>
        <p><a href="/crm/contacts/<?= (int) $p['contact_id'] ?>"><?= e($p['contact_name']) ?></a><?= $p['project_code'] ? ' · ' . e($p['project_code'] . ' ' . $p['project_name']) : '' ?></p>
    </div>
    <div class="page-actions">
        <button type="button" class="btn btn-secondary" hidden data-print><?= icon('print') ?> Imprimir</button>
        <?php if ($editable): ?>
            <a class="btn btn-secondary" href="/sales/proposals/<?= $id ?>/edit"><?= icon('edit') ?> Editar</a>
        <?php endif; ?>
        <?php
        echo match ($p['status']) {
            'draft' => $statusForm('sent', 'Marcar como enviada', 'btn-primary'),
            'sent' => $statusForm('rejected', 'Cliente recusou', 'btn-danger', 'Marcar a proposta como recusada?') . $statusForm('approved', 'Cliente aprovou', 'btn-primary'),
            'approved' => $statusForm('sent', 'Voltar para enviada', 'btn-secondary'),
            'rejected' => $statusForm('draft', 'Reabrir como rascunho', 'btn-secondary'),
            default => '',
        };
        ?>
        <?php if ($p['status'] === 'approved'): ?>
            <form method="post" action="/sales/proposals/<?= $id ?>/convert" class="inline-form" data-confirm="Gerar o pedido do cliente a partir desta proposta?">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= icon('arrow-right') ?> Converter em pedido</button>
            </form>
        <?php endif; ?>
        <?php if ($order): ?>
            <a class="btn btn-primary" href="/sales/orders/<?= (int) $order['id'] ?>">Ver pedido <?= e($order['number']) ?></a>
        <?php endif; ?>
    </div>
</div>

<div class="grid grid-main">
    <div class="stack">
        <section class="card card-flush">
            <div class="card-header"><h3>Itens</h3></div>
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
                    <tfoot>
                    <tr><td colspan="4" class="right muted">Subtotal</td><td class="right num"><?= e(money($p['subtotal'])) ?></td></tr>
                    <?php if ((float) $p['discount'] > 0): ?>
                        <tr><td colspan="4" class="right muted">Desconto</td><td class="right num">− <?= e(money($p['discount'])) ?></td></tr>
                    <?php endif; ?>
                    <tr><td colspan="4" class="right">Total</td><td class="right num"><?= e(money($p['total'])) ?></td></tr>
                    </tfoot>
                </table>
            </div>
        </section>

        <?php if ($p['scope']): ?>
            <section class="card">
                <div class="card-header"><h3>Escopo</h3></div>
                <p class="timeline-body mb-0"><?= e($p['scope']) ?></p>
            </section>
        <?php endif; ?>
        <?php if ($p['terms']): ?>
            <section class="card">
                <div class="card-header"><h3>Condições comerciais</h3></div>
                <p class="timeline-body mb-0"><?= e($p['terms']) ?></p>
            </section>
        <?php endif; ?>
    </div>

    <section class="card">
        <div class="card-header"><h3>Resumo</h3></div>
        <dl class="dl">
            <dt>Total</dt><dd class="num"><strong><?= e(money($p['total'])) ?></strong></dd>
            <dt>Validade</dt><dd><?= e(date_br($p['valid_until']) ?: '—') ?></dd>
            <dt>Responsável</dt><dd><?= e($p['owner_name'] ?? '—') ?></dd>
            <dt>Criada em</dt><dd><?= e(datetime_br($p['created_at'])) ?></dd>
            <?php if ($p['sent_at']): ?><dt>Enviada em</dt><dd><?= e(datetime_br($p['sent_at'])) ?></dd><?php endif; ?>
            <?php if ($p['decided_at']): ?><dt>Decidida em</dt><dd><?= e(datetime_br($p['decided_at'])) ?></dd><?php endif; ?>
            <?php if ($p['contact_email']): ?><dt>E-mail</dt><dd><?= e($p['contact_email']) ?></dd><?php endif; ?>
        </dl>
        <?php if (in_array($p['status'], ['draft', 'rejected'], true)): ?>
            <form method="post" action="/sales/proposals/<?= $id ?>/delete" class="mt-6" data-confirm="Excluir esta proposta? Esta ação não pode ser desfeita.">
                <?= csrf_field() ?>
                <button class="btn btn-danger btn-sm" type="submit"><?= icon('trash') ?> Excluir proposta</button>
            </form>
        <?php endif; ?>
    </section>
</div>
