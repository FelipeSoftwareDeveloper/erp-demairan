<?php
use App\Support\Labels;

/** @var array $page @var string $status @var string $scope @var bool $isApprover @var int $usedDays @var int $allowance */
$me = (int) auth_user()['id'];
?>
<div class="page-header">
    <div>
        <h1>Férias e ausências</h1>
        <p><?= $isApprover ? 'Solicitações da equipe. Aprovadas entram automaticamente na agenda.' : 'Suas solicitações. Quando aprovadas, entram na agenda da equipe.' ?></p>
    </div>
    <div class="page-actions">
        <a class="btn btn-secondary" href="/hr/team"><?= icon('users') ?> Disponibilidade</a>
        <a class="btn btn-primary" href="/hr/leaves/create"><?= icon('plus') ?> Solicitar ausência</a>
    </div>
</div>

<div class="grid grid-3 mb-4">
    <div class="kpi kpi-accent">
        <div class="kpi-label">Seus dias de férias em <?= date('Y') ?></div>
        <div class="kpi-value"><?= $usedDays ?> de <?= $allowance ?></div>
        <div class="kpi-note">Dias úteis aprovados no ano</div>
    </div>
</div>

<form class="filters" method="get">
    <?php if ($isApprover): ?>
        <label class="sr-only" for="scope">Mostrar</label>
        <select class="select" id="scope" name="scope" data-autosubmit>
            <option value="">Toda a equipe</option>
            <option value="mine"<?= selected('mine', $scope) ?>>Só as minhas</option>
        </select>
    <?php endif; ?>
    <label class="sr-only" for="status">Status</label>
    <select class="select" id="status" name="status" data-autosubmit>
        <option value="">Status: todos</option>
        <?php foreach (Labels::options('leave_status') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $status) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <noscript><button class="btn btn-secondary" type="submit">Filtrar</button></noscript>
</form>

<section class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>Nenhuma solicitação</strong>Peça férias, folgas ou registre um atestado.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead><tr><th>Colaborador</th><th>Tipo</th><th>Período</th><th class="right">Dias úteis</th><th>Status</th><th class="right">Ações</th></tr></thead>
                <tbody>
                <?php foreach ($page['rows'] as $l):
                    $own = (int) $l['user_id'] === $me; ?>
                    <tr>
                        <td><span class="row"><span class="avatar avatar-muted" aria-hidden="true"><?= e(initials($l['user_name'])) ?></span><?= e($l['user_name']) ?></span></td>
                        <td><?= badge('leave_type', $l['type']) ?></td>
                        <td class="nowrap"><?= e(date_br($l['start_date'])) ?> a <?= e(date_br($l['end_date'])) ?>
                            <?php if ($l['reason']): ?><span class="cell-sub"><?= e($l['reason']) ?></span><?php endif; ?>
                        </td>
                        <td class="right num"><?= (int) $l['business_days'] ?></td>
                        <td>
                            <?= badge('leave_status', $l['status']) ?>
                            <?php if ($l['approver_name']): ?><span class="cell-sub">por <?= e($l['approver_name']) ?><?= $l['decision_note'] ? ': ' . e($l['decision_note']) : '' ?></span><?php endif; ?>
                        </td>
                        <td class="right">
                            <div class="row row-end">
                                <?php if ($l['status'] === 'pending' && $isApprover && !$own): ?>
                                    <form method="post" action="/hr/leaves/<?= (int) $l['id'] ?>/decide" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="decision" value="approve">
                                        <button class="btn btn-primary btn-sm" type="submit"><?= icon('check') ?> Aprovar</button>
                                    </form>
                                    <form method="post" action="/hr/leaves/<?= (int) $l['id'] ?>/decide" class="inline-form" data-confirm="Recusar esta solicitação?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="decision" value="reject">
                                        <button class="btn btn-danger btn-sm" type="submit">Recusar</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (in_array($l['status'], ['pending', 'approved'], true) && ($own || $isApprover)): ?>
                                    <form method="post" action="/hr/leaves/<?= (int) $l['id'] ?>/cancel" class="inline-form" data-confirm="Cancelar esta solicitação? Se estava aprovada, sai da agenda.">
                                        <?= csrf_field() ?>
                                        <button class="btn btn-ghost btn-sm" type="submit">Cancelar</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</section>
