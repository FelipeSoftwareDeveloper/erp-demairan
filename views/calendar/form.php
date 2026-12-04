<?php
use App\Support\Labels;

/** @var array $values @var array|null $event @var array $projects */
$v = static fn (string $k, $d = '') => has_old() ? old($k, $d) : ($values[$k] ?? $d);
$allDay = (int) $v('all_day', 0) === 1 || $v('all_day') === '1';
$start = str_replace(' ', 'T', substr((string) $v('starts_at'), 0, 16));
$end = str_replace(' ', 'T', substr((string) $v('ends_at'), 0, 16));
$action = $event ? '/calendar/events/' . $event['id'] : '/calendar/events';
$kinds = array_diff_key(Labels::options('event_kind'), ['absence' => true]);
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/calendar?month=<?= e(substr($start, 0, 7)) ?>"><?= icon('arrow-left') ?> Agenda</a>
        <h1><?= e($title) ?></h1>
        <p>Reuniões de alinhamento, entregas, janelas de deploy e marcos. Ausências entram pela aprovação em RH.</p>
    </div>
</div>

<form method="post" action="<?= e($action) ?>" class="card" novalidate>
    <?= csrf_field() ?>
    <div class="form-grid">
        <div class="field span-full<?= field_error('title') ? ' has-error' : '' ?>">
            <label for="title">Título<span class="req" aria-hidden="true">*</span></label>
            <input class="input" id="title" name="title" value="<?= e($v('title')) ?>" maxlength="190" required>
            <?php if ($err = field_error('title')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
        </div>
        <div class="field<?= field_error('kind') ? ' has-error' : '' ?>">
            <label for="kind">Tipo</label>
            <select class="select" id="kind" name="kind">
                <?php foreach ($kinds as $k => $l): ?>
                    <option value="<?= e($k) ?>"<?= selected($k, $v('kind', 'meeting')) ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($err = field_error('kind')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
        </div>
        <div class="field">
            <label class="check"><input type="checkbox" name="all_day" value="1" data-all-day<?= $allDay ? ' checked' : '' ?>><span>Dia todo</span></label>
        </div>
        <div class="field<?= field_error('starts_at') ? ' has-error' : '' ?>" data-when="time">
            <label for="starts_at">Início</label>
            <input class="input" type="datetime-local" id="starts_at" name="starts_at" value="<?= e($start) ?>">
            <?php if ($err = field_error('starts_at')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
        </div>
        <div class="field<?= field_error('ends_at') ? ' has-error' : '' ?>" data-when="time">
            <label for="ends_at">Fim</label>
            <input class="input" type="datetime-local" id="ends_at" name="ends_at" value="<?= e($end) ?>">
            <?php if ($err = field_error('ends_at')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
        </div>
        <div class="field" data-when="day" hidden>
            <label for="start_date">Primeiro dia</label>
            <input class="input" type="date" id="start_date" name="start_date" value="<?= e(substr($start, 0, 10)) ?>">
        </div>
        <div class="field" data-when="day" hidden>
            <label for="end_date">Último dia</label>
            <input class="input" type="date" id="end_date" name="end_date" value="<?= e(substr($end, 0, 10)) ?>">
        </div>
        <div class="field">
            <label for="location">Local</label>
            <input class="input" id="location" name="location" value="<?= e($v('location')) ?>" maxlength="190" placeholder="Sala, link da chamada…">
        </div>
        <div class="field">
            <label for="project_id">Projeto</label>
            <select class="select" id="project_id" name="project_id">
                <option value="">—</option>
                <?php foreach ($projects as $id => $name): ?>
                    <option value="<?= (int) $id ?>"<?= selected($id, $v('project_id')) ?>><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field span-full">
            <label for="description">Descrição</label>
            <textarea class="textarea" id="description" name="description" rows="3"><?= e($v('description')) ?></textarea>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn btn-secondary" href="/calendar">Cancelar</a>
        <button class="btn btn-primary" type="submit"><?= icon('check') ?> Salvar evento</button>
    </div>
</form>

<?php if ($event): ?>
    <form method="post" action="/calendar/events/<?= (int) $event['id'] ?>/delete" class="mt-4" data-confirm="Excluir este evento?">
        <?= csrf_field() ?>
        <button class="btn btn-danger" type="submit"><?= icon('trash') ?> Excluir evento</button>
    </form>
<?php endif; ?>
