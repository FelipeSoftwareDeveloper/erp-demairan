<?php
use App\Support\Labels;

/** @var array $users (only for approvers) */
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/hr/leaves"><?= icon('arrow-left') ?> Férias e ausências</a>
        <h1>Solicitar ausência</h1>
        <p>Um gestor aprova ou recusa. Aprovada, a ausência entra na agenda da equipe.</p>
    </div>
</div>

<form method="post" action="/hr/leaves" class="card" novalidate>
    <?= csrf_field() ?>
    <div class="form-grid">
        <?php if ($users): ?>
            <div class="field">
                <label for="user_id">Colaborador</label>
                <select class="select" id="user_id" name="user_id">
                    <?php foreach ($users as $id => $name): ?>
                        <option value="<?= (int) $id ?>"<?= selected($id, old('user_id', auth_user()['id'])) ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help">Gestores podem registrar em nome de alguém da equipe.</span>
            </div>
        <?php endif; ?>
        <div class="field<?= field_error('type') ? ' has-error' : '' ?>">
            <label for="type">Tipo<span class="req" aria-hidden="true">*</span></label>
            <select class="select" id="type" name="type" required>
                <?php foreach (Labels::options('leave_type') as $k => $l): ?>
                    <option value="<?= e($k) ?>"<?= selected($k, old('type', 'vacation')) ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field<?= field_error('start_date') ? ' has-error' : '' ?>">
            <label for="start_date">Início<span class="req" aria-hidden="true">*</span></label>
            <input class="input" type="date" id="start_date" name="start_date" value="<?= e(old('start_date')) ?>" required>
            <?php if ($err = field_error('start_date')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
        </div>
        <div class="field<?= field_error('end_date') ? ' has-error' : '' ?>">
            <label for="end_date">Fim<span class="req" aria-hidden="true">*</span></label>
            <input class="input" type="date" id="end_date" name="end_date" value="<?= e(old('end_date')) ?>" required>
            <?php if ($err = field_error('end_date')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
        </div>
        <div class="field span-full">
            <label for="reason">Motivo ou observação</label>
            <textarea class="textarea" id="reason" name="reason" rows="3"><?= e(old('reason')) ?></textarea>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn btn-secondary" href="/hr/leaves">Cancelar</a>
        <button class="btn btn-primary" type="submit"><?= icon('check') ?> Enviar para aprovação</button>
    </div>
</form>
