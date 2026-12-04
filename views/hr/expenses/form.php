<?php
use App\Support\Labels;

/** @var array $projects */
$cats = Labels::options('expense_category');
$rows = has_old() ? array_values(array_filter((array) old('items', []), 'is_array')) : [];
$rows = $rows ?: [['spent_on' => today(), 'category' => 'travel']];

$row = function (array $item, string $index) use ($cats): string {
    ob_start(); ?>
    <tr>
        <td class="col-qty">
            <label class="sr-only">Data</label>
            <input class="input input-sm" type="date" data-name="items[__i__][spent_on]" value="<?= e($item['spent_on'] ?? today()) ?>" max="<?= e(today()) ?>">
        </td>
        <td class="col-kind">
            <label class="sr-only">Categoria</label>
            <select class="select input-sm" data-name="items[__i__][category]">
                <?php foreach ($cats as $k => $l): ?><option value="<?= e($k) ?>"<?= selected($k, $item['category'] ?? '') ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </td>
        <td>
            <label class="sr-only">Descrição</label>
            <input class="input input-sm" data-name="items[__i__][description]" value="<?= e($item['description'] ?? '') ?>" placeholder="O que foi pago" maxlength="255">
        </td>
        <td class="col-price">
            <label class="sr-only">Valor</label>
            <input class="input input-sm right" data-price inputmode="decimal" data-name="items[__i__][amount]" value="<?= e($item['amount'] ?? '') ?>" placeholder="0,00">
        </td>
        <td>
            <label class="sr-only">Comprovante</label>
            <input class="input input-sm" type="file" data-file accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp">
        </td>
        <td class="col-remove"><button type="button" class="btn btn-ghost btn-sm" data-remove aria-label="Remover despesa"><?= icon('trash') ?></button></td>
    </tr>
    <?php
    $html = (string) ob_get_clean();
    $html = (string) preg_replace('/data-name="items\[__i__\]\[(\w+)\]"/', 'name="items[' . $index . '][$1]" data-name="items[__i__][$1]"', $html);
    // File inputs are indexed the same way so each receipt matches its line.
    return str_replace('data-file', 'name="receipts[' . $index . ']" data-name="receipts[__i__]"', $html);
};
?>
<div class="page-header">
    <div>
        <a class="backlink" href="/hr/expenses"><?= icon('arrow-left') ?> Reembolsos</a>
        <h1>Novo relatório de reembolso</h1>
        <p>Comprovantes em PDF, JPG, PNG ou WEBP, até 5 MB cada.</p>
    </div>
</div>

<form method="post" action="/hr/expenses" enctype="multipart/form-data" novalidate>
    <?= csrf_field() ?>
    <section class="card">
        <div class="form-grid">
            <div class="field<?= field_error('title') ? ' has-error' : '' ?>">
                <label for="title">Título<span class="req" aria-hidden="true">*</span></label>
                <input class="input" id="title" name="title" value="<?= e(old('title')) ?>" placeholder="Ex.: Visita ao cliente em Campinas" maxlength="190" required>
                <?php if ($err = field_error('title')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label for="project_id">Projeto</label>
                <select class="select" id="project_id" name="project_id">
                    <option value="">Despesa interna (sem projeto)</option>
                    <?php foreach ($projects as $id => $name): ?>
                        <option value="<?= (int) $id ?>"<?= selected($id, old('project_id')) ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help">Com projeto, a despesa vira custo direto dele.</span>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h3>Despesas</h3>
            <?php if (field_error('items')): ?><span class="error"><?= e(field_error('items')) ?></span><?php endif; ?>
        </div>
        <div class="table-wrap" data-items>
            <table class="table items-table">
                <thead><tr><th>Data</th><th>Categoria</th><th>Descrição</th><th class="right">Valor</th><th>Comprovante</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $i => $item): ?><?= $row($item, (string) $i) ?><?php endforeach; ?>
                </tbody>
            </table>
            <template><?= $row([], '__i__') ?></template>
        </div>
        <div class="spread mt-4">
            <button type="button" class="btn btn-secondary btn-sm" data-add-row><?= icon('plus') ?> Adicionar despesa</button>
            <span class="small">Total: <strong class="num" data-total>R$ 0,00</strong></span>
        </div>
        <div class="form-actions">
            <a class="btn btn-secondary left" href="/hr/expenses">Cancelar</a>
            <button class="btn btn-secondary" type="submit" name="action" value="draft">Salvar rascunho</button>
            <button class="btn btn-primary" type="submit" name="action" value="submit"><?= icon('check') ?> Enviar para aprovação</button>
        </div>
    </section>
</form>
