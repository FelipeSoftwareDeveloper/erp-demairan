<?php
use App\Support\Labels;

$user = auth_user();
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Bom dia' : ($hour < 18 ? 'Boa tarde' : 'Boa noite');
$monthName = MONTHS_PT[(int) date('n')];
?>
<div class="page-header">
    <div>
        <h1><?= e($greeting . ', ' . explode(' ', (string) $user['name'])[0]) ?></h1>
        <p>O que pede a sua atenção hoje.</p>
    </div>
    <div class="page-actions">
        <?php if (module_on('sales')): ?><a class="btn btn-secondary" href="/sales/proposals/create"><?= icon('plus') ?> Proposta</a><?php endif; ?>
        <?php if (module_on('hr')): ?><a class="btn btn-secondary" href="/hr/leaves/create"><?= icon('plus') ?> Ausência</a><?php endif; ?>
        <?php if (module_on('crm')): ?><a class="btn btn-primary" href="/crm/contacts/create"><?= icon('plus') ?> Contato</a><?php endif; ?>
    </div>
</div>

<?php if (isset($summary)): ?>
    <?php
    $overdueCount = count($overdue ?? []);
    $marginPct = $summary['margin_pct'] === null ? null : (float) $summary['margin_pct'];
    // Optional goal for the month's margin, in % of what was received (MARGIN_TARGET in .env).
    $targetRaw = \App\Core\Env::get('MARGIN_TARGET');
    $target = $targetRaw !== null && is_numeric($targetRaw) ? max(0.0, min(100.0, (float) $targetRaw)) : null;
    $ringLabel = 'Margem de ' . ($marginPct === null ? 'zero, sem recebimentos no mês' : pct($marginPct) . ' do recebido')
        . ($target !== null ? ', meta de ' . pct($target) : '');
    ?>
    <div class="grid grid-hero">
        <section class="kpi-hero" aria-labelledby="margin-label">
            <div class="ring-wrap">
                <?= $this->partial('partials/ring', ['value' => max(0.0, (float) $marginPct), 'target' => $target, 'label' => $ringLabel]) ?>
                <div class="ring-center">
                    <span class="kpi-label" id="margin-label">Margem de <?= e($monthName) ?></span>
                    <span class="kpi-value<?= $summary['margin'] < 0 ? ' is-negative' : '' ?>"><?= e(money($summary['margin'])) ?></span>
                    <span class="kpi-note"><?= $marginPct === null ? 'Sem recebimentos no mês' : e(pct($marginPct)) . ' do recebido' ?></span>
                </div>
            </div>
            <dl class="hero-split">
                <div><dt>Recebido</dt><dd><?= e(money($summary['received'])) ?></dd></div>
                <div><dt>Faturado</dt><dd><?= e(money($summary['invoiced'])) ?></dd></div>
                <div>
                    <dt>Custos</dt>
                    <dd><?= e(money($summary['costs'])) ?><span class="cell-sub">diretos <?= e(money($summary['direct'])) ?> · indiretos <?= e(money($summary['indirect'])) ?></span></dd>
                </div>
                <div>
                    <dt>A receber</dt>
                    <dd><?= e(money($summary['receivable'])) ?>
                        <span class="cell-sub"><?= $overdueCount ? '<a href="/sales/invoices?status=overdue">' . $overdueCount . ' em atraso</a>' : 'nenhuma em atraso' ?></span>
                    </dd>
                </div>
            </dl>
            <?php if ($target !== null && $marginPct !== null): ?>
                <?php $gap = $target / 100 * (float) $summary['received'] - (float) $summary['margin']; ?>
                <p class="hero-goal"><?= $gap > 0 ? 'O ponto Dawn marca a meta de ' . e(pct($target)) . '. Faltam ' . e(money($gap)) . ' de margem para chegar nela.' : 'Meta de ' . e(pct($target)) . ' atingida neste mês.' ?></p>
            <?php endif; ?>
        </section>
        <?php if (isset($monthly)): ?>
            <section class="card">
                <div class="card-header">
                    <h3>Receita recebida x custos</h3>
                    <a class="btn btn-ghost btn-sm" href="/finance">Visão financeira <?= icon('arrow-right') ?></a>
                </div>
                <?= $this->partial('partials/chart_bars', ['series' => $monthly]) ?>
            </section>
        <?php endif; ?>
    </div>
<?php elseif (isset($receivable)): ?>
    <div class="grid grid-4">
        <div class="kpi kpi-accent">
            <div class="kpi-label">A receber</div>
            <div class="kpi-value"><?= e(money($receivable)) ?></div>
        </div>
    </div>
<?php endif; ?>

<div class="grid grid-main mt-6">
    <div class="stack">
        <?php if (isset($overdue)): ?>
            <section class="card card-flush">
                <div class="card-header">
                    <h3>Faturas em atraso</h3>
                    <a class="btn btn-ghost btn-sm" href="/sales/invoices?status=overdue">Ver todas</a>
                </div>
                <?php if (!$overdue): ?>
                    <div class="empty">Tudo em dia. Nenhuma fatura vencida.</div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table table-stack">
                            <thead><tr><th>Fatura</th><th>Cliente</th><th>Vencimento</th><th class="right">Em aberto</th></tr></thead>
                            <tbody>
                            <?php foreach ($overdue as $inv): ?>
                                <tr>
                                    <td><a class="table-link" href="/sales/invoices/<?= (int) $inv['id'] ?>"><?= e($inv['number']) ?></a></td>
                                    <td><?= e($inv['contact_name']) ?></td>
                                    <td><span class="badge badge-warning"><?= e(date_br($inv['due_date'])) ?></span></td>
                                    <td class="right num"><?= e(money((float) $inv['amount'] - (float) $inv['paid_amount'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if (isset($openProposals)): ?>
            <section class="card card-flush">
                <div class="card-header">
                    <h3>Propostas em andamento</h3>
                    <a class="btn btn-ghost btn-sm" href="/sales/proposals">Ver todas</a>
                </div>
                <?php if (!$openProposals): ?>
                    <div class="empty">Nenhuma proposta aberta.</div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table table-stack">
                            <thead><tr><th>Proposta</th><th>Cliente</th><th>Status</th><th class="right">Total</th></tr></thead>
                            <tbody>
                            <?php foreach ($openProposals as $p): ?>
                                <tr>
                                    <td><a class="table-link" href="/sales/proposals/<?= (int) $p['id'] ?>"><?= e($p['title']) ?></a><span class="cell-sub"><?= e($p['number']) ?></span></td>
                                    <td><?= e($p['contact_name']) ?></td>
                                    <td><?= badge('proposal_status', $p['status']) ?></td>
                                    <td class="right num"><?= e(money($p['total'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>

    <div class="stack">
        <?php if (!empty($pendingLeaves) || !empty($pendingExpenses)): ?>
            <section class="card">
                <div class="card-header"><h3>Aguardando sua aprovação</h3></div>
                <ul class="list">
                    <?php if (!empty($pendingLeaves)): ?>
                        <li><span class="row"><span class="dot dot-dawn"></span> <?= (int) $pendingLeaves ?> solicitação(ões) de ausência</span><a href="/hr/leaves?status=pending">Revisar</a></li>
                    <?php endif; ?>
                    <?php if (!empty($pendingExpenses)): ?>
                        <li><span class="row"><span class="dot dot-dawn"></span> <?= (int) $pendingExpenses ?> relatório(s) de reembolso</span><a href="/hr/expenses?status=submitted">Revisar</a></li>
                    <?php endif; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if (isset($upcoming)): ?>
            <section class="card">
                <div class="card-header">
                    <h3>Próximos 14 dias</h3>
                    <a class="btn btn-ghost btn-sm" href="/calendar">Agenda</a>
                </div>
                <?php if (!$upcoming): ?>
                    <p class="muted small mb-0">Nada agendado.</p>
                <?php else: ?>
                    <ul class="list">
                        <?php foreach ($upcoming as $ev): ?>
                            <li>
                                <div class="list-main">
                                    <div class="list-title"><?= e($ev['title']) ?></div>
                                    <div class="muted caption"><?= e((int) $ev['all_day'] ? date_br($ev['starts_at']) . ' · dia todo' : datetime_br($ev['starts_at'])) ?></div>
                                </div>
                                <?= badge('event_kind', $ev['kind']) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if (isset($funnel)): ?>
            <section class="card">
                <div class="card-header">
                    <h3>Funil de leads</h3>
                    <a class="btn btn-ghost btn-sm" href="/crm/pipeline">Abrir funil</a>
                </div>
                <?php $maxFunnel = max([1, ...array_map('intval', array_values($funnel))]); ?>
                <ul class="list">
                    <?php foreach (Labels::options('funnel_stage') as $stage => $label):
                        if ($stage === 'won') { continue; }
                        $count = (int) ($funnel[$stage] ?? 0); ?>
                        <li>
                            <div class="list-main w-full">
                                <div class="spread small"><span><?= e($label) ?></span><span class="num"><?= $count ?></span></div>
                                <?= $this->partial('partials/meter', ['value' => $count / $maxFunnel * 100, 'tone' => $stage === 'lost' ? 'ink' : 'ok']) ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="muted small mt-4 mb-0">Potencial em aberto: <strong class="num"><?= e(money($pipelineValue)) ?></strong></p>
            </section>
        <?php endif; ?>

        <?php if (!empty($awayToday)): ?>
            <section class="card">
                <div class="card-header"><h3>Ausentes hoje</h3></div>
                <ul class="list">
                    <?php foreach ($awayToday as $a): ?>
                        <li><span><?= e($a['name']) ?></span><span class="muted caption"><?= e(label('leave_type', $a['type'])) ?> até <?= e(date_br($a['end_date'])) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if (!empty($lowStock)): ?>
            <section class="card">
                <div class="card-header"><h3>Estoque abaixo do mínimo</h3></div>
                <ul class="list">
                    <?php foreach ($lowStock as $p): ?>
                        <?php $stockPct = (float) $p['min_stock'] > 0 ? (float) $p['stock_qty'] / (float) $p['min_stock'] * 100 : 0.0; ?>
                        <li>
                            <span class="row">
                                <span class="ring-inline"><?= $this->partial('partials/ring', ['size' => 'sm', 'value' => min(100.0, $stockPct), 'label' => 'Estoque em ' . num($stockPct, 0) . '% do mínimo']) ?></span>
                                <a href="/catalog/products/<?= (int) $p['id'] ?>"><?= e($p['name']) ?></a>
                            </span>
                            <span class="muted caption num"><?= e(num($p['stock_qty'])) ?> de <?= e(num($p['min_stock'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div>
