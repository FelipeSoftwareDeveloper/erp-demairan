<?php
use App\Support\Labels;

/** @var array $contact @var array $interactions */
$c = $contact;
$isSales = in_array($c['type'], ['lead', 'client'], true);
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/crm/contacts"><?= icon('arrow-left') ?> Contatos</a>
        <div class="row">
            <h1><?= e($c['trade_name'] ?: $c['name']) ?></h1>
            <?= badge('contact_type', $c['type']) ?>
            <?= badge('funnel_stage', $c['funnel_stage']) ?>
            <?= badge('contact_source', $c['source'] ?? null) ?>
        </div>
        <?php if ($c['trade_name']): ?><p><?= e($c['name']) ?></p><?php endif; ?>
    </div>
    <div class="page-actions">
        <?php if ($isSales && module_on('sales')): ?>
            <a class="btn btn-secondary" href="/sales/proposals/create?contact_id=<?= (int) $c['id'] ?>"><?= icon('plus') ?> Proposta</a>
        <?php endif; ?>
        <a class="btn btn-primary" href="/crm/contacts/<?= (int) $c['id'] ?>/edit"><?= icon('edit') ?> Editar</a>
    </div>
</div>

<?php if (!empty($c['archived_at'])): ?>
    <div class="alert alert-warning" role="note"><?= icon('alert') ?> <span>Contato arquivado em <?= e(datetime_br($c['archived_at'])) ?>: foi excluído no CRM. Pedidos e faturas continuam preservados.</span></div>
<?php elseif (($c['source'] ?? null) === 'crm'): ?>
    <div class="alert alert-info" role="note"><?= icon('info') ?> <span>Gerenciado no CRM: os dados cadastrais vêm de lá. Interações e propostas continuam sendo registradas aqui.</span></div>
<?php endif; ?>

<div class="grid grid-main">
    <div class="stack">
        <section class="card" id="interactions">
            <div class="card-header"><h3>Histórico de interações</h3></div>
            <form method="post" action="/crm/contacts/<?= (int) $c['id'] ?>/interactions" class="card card-tint mb-4" novalidate>
                <?= csrf_field() ?>
                <div class="form-grid">
                    <div class="field<?= field_error('subject') ? ' has-error' : '' ?>">
                        <label for="i_subject">Assunto<span class="req" aria-hidden="true">*</span></label>
                        <input class="input" id="i_subject" name="subject" value="<?= e(old('subject')) ?>" required maxlength="190">
                        <?php if ($err = field_error('subject')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
                    </div>
                    <div class="row">
                        <div class="field">
                            <label for="i_kind">Tipo</label>
                            <select class="select" id="i_kind" name="kind">
                                <?php foreach (Labels::options('interaction_kind') as $k => $l): ?>
                                    <option value="<?= e($k) ?>"<?= selected($k, old('kind', 'call')) ?>><?= e($l) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="i_when">Quando</label>
                            <input class="input" type="datetime-local" id="i_when" name="occurred_at" value="<?= e(old('occurred_at', date('Y-m-d\TH:i'))) ?>" required>
                        </div>
                    </div>
                    <div class="field span-full">
                        <label for="i_body">Detalhes</label>
                        <textarea class="textarea" id="i_body" name="body" rows="2" placeholder="O que foi combinado, próximos passos…"><?= e(old('body')) ?></textarea>
                    </div>
                </div>
                <div class="row mt-4"><button class="btn btn-primary btn-sm" type="submit"><?= icon('plus') ?> Registrar interação</button></div>
            </form>

            <?php if (!$interactions): ?>
                <p class="muted small mb-0">Nenhuma interação registrada ainda.</p>
            <?php else: ?>
                <ul class="timeline">
                    <?php foreach ($interactions as $i): ?>
                        <li>
                            <div class="timeline-head">
                                <strong><?= e($i['subject']) ?></strong>
                                <?= badge('interaction_kind', $i['kind']) ?>
                                <span class="muted caption"><?= e(datetime_br($i['occurred_at'])) ?><?= $i['user_name'] ? ' · ' . e($i['user_name']) : '' ?></span>
                                <?php if ((int) $i['user_id'] === (int) auth_user()['id'] || can('manage')): ?>
                                    <form method="post" action="/crm/interactions/<?= (int) $i['id'] ?>/delete" class="inline-form" data-confirm="Excluir esta interação?">
                                        <?= csrf_field() ?>
                                        <button class="btn btn-ghost btn-sm" type="submit" aria-label="Excluir interação"><?= icon('trash', ) ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php if ($i['body']): ?><div class="timeline-body"><?= e($i['body']) ?></div><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <?php if (isset($proposals) && ($proposals || $orders || $invoices)): ?>
            <section class="card card-flush">
                <div class="card-header"><h3>Comercial</h3></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Documento</th><th>Descrição</th><th>Status</th><th class="right">Valor</th></tr></thead>
                        <tbody>
                        <?php foreach ($proposals as $p): ?>
                            <tr><td><a class="table-link" href="/sales/proposals/<?= (int) $p['id'] ?>"><?= e($p['number']) ?></a><span class="cell-sub">Proposta</span></td><td><?= e($p['title']) ?></td><td><?= badge('proposal_status', $p['status']) ?></td><td class="right num"><?= e(money($p['total'])) ?></td></tr>
                        <?php endforeach; ?>
                        <?php foreach ($orders as $o): ?>
                            <tr><td><a class="table-link" href="/sales/orders/<?= (int) $o['id'] ?>"><?= e($o['number']) ?></a><span class="cell-sub">Pedido</span></td><td><?= e($o['title']) ?></td><td><?= badge('order_status', $o['status']) ?></td><td class="right num"><?= e(money($o['total'])) ?></td></tr>
                        <?php endforeach; ?>
                        <?php foreach ($invoices as $inv): ?>
                            <tr><td><a class="table-link" href="/sales/invoices/<?= (int) $inv['id'] ?>"><?= e($inv['number']) ?></a><span class="cell-sub">Fatura</span></td><td>Vence em <?= e(date_br($inv['due_date'])) ?></td><td><?= badge('invoice_status', $inv['status']) ?></td><td class="right num"><?= e(money($inv['amount'])) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!empty($costs)): ?>
            <section class="card card-flush">
                <div class="card-header"><h3>Custos ligados</h3><span class="muted small">Total: <strong class="num"><?= e(money($costTotal)) ?></strong></span></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Data</th><th>Descrição</th><th>Categoria</th><th class="right">Valor</th></tr></thead>
                        <tbody>
                        <?php foreach ($costs as $k): ?>
                            <tr><td class="nowrap"><?= e(date_br($k['incurred_on'])) ?></td><td><a class="table-link" href="/finance/costs/<?= (int) $k['id'] ?>/edit"><?= e($k['description']) ?></a></td><td><?= e(label('cost_category', $k['category'])) ?></td><td class="right num"><?= e(money($k['amount'])) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </div>

    <div class="stack">
        <section class="card">
            <div class="card-header"><h3>Dados</h3></div>
            <dl class="dl">
                <?php if ($c['document']): ?><dt>CNPJ / CPF</dt><dd><?= e($c['document']) ?></dd><?php endif; ?>
                <?php if ($c['contact_person']): ?><dt>Contato</dt><dd><?= e($c['contact_person']) ?></dd><?php endif; ?>
                <?php if ($c['email']): ?><dt>E-mail</dt><dd><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></dd><?php endif; ?>
                <?php if ($c['phone']): ?><dt>Telefone</dt><dd><?= e($c['phone']) ?></dd><?php endif; ?>
                <?php if ($c['website']): ?><dt>Site</dt><dd><a href="<?= e($c['website']) ?>" rel="noopener noreferrer" target="_blank"><?= e($c['website']) ?></a></dd><?php endif; ?>
                <?php if ($c['city']): ?><dt>Cidade</dt><dd><?= e($c['city'] . ($c['state'] ? '/' . $c['state'] : '')) ?></dd><?php endif; ?>
                <?php if ($c['lead_source']): ?><dt>Origem</dt><dd><?= e(label('lead_source', $c['lead_source'])) ?></dd><?php endif; ?>
                <?php if ($c['expected_value']): ?><dt>Potencial</dt><dd class="num"><?= e(money($c['expected_value'])) ?></dd><?php endif; ?>
                <?php if ($c['supplier_category']): ?><dt>Fornece</dt><dd><?= e(label('supplier_category', $c['supplier_category'])) ?></dd><?php endif; ?>
                <dt>Responsável</dt><dd><?= e($c['owner_name'] ?: '—') ?></dd>
                <dt>Atualizado</dt><dd><?= e(datetime_br($c['updated_at'])) ?></dd>
            </dl>
            <?php if ($c['notes']): ?><p class="timeline-body mt-4 mb-0"><?= e($c['notes']) ?></p><?php endif; ?>
        </section>

        <?php if ($isSales): ?>
            <section class="card">
                <div class="card-header"><h3>Etapa do funil</h3></div>
                <?php if (($c['source'] ?? null) === 'crm'): ?>
                    <p class="mb-0"><?= badge('funnel_stage', $c['funnel_stage']) ?> <span class="muted">Gerenciada no CRM.</span></p>
                <?php else: ?>
                <form method="post" action="/crm/contacts/<?= (int) $c['id'] ?>/stage" class="row">
                    <?= csrf_field() ?>
                    <input type="hidden" name="back" value="contact">
                    <label class="sr-only" for="stage">Etapa</label>
                    <select class="select" id="stage" name="stage">
                        <?php foreach (Labels::options('funnel_stage') as $k => $l): ?>
                            <option value="<?= e($k) ?>"<?= selected($k, $c['funnel_stage']) ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-secondary" type="submit">Mover</button>
                </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if (!empty($projects)): ?>
            <section class="card">
                <div class="card-header"><h3>Projetos</h3></div>
                <ul class="list">
                    <?php foreach ($projects as $p): ?>
                        <li><a href="/finance/projects/<?= (int) $p['id'] ?>/edit"><?= e($p['code'] . ' · ' . $p['name']) ?></a><?= badge('project_status', $p['status']) ?></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div>
