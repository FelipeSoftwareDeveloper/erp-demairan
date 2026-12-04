<?php
use App\Support\Labels;

/**
 * @var array $values @var array $items @var array|null $proposal
 * @var array $contacts @var array $projects @var array $products
 */
$action = $proposal ? '/sales/proposals/' . $proposal['id'] : '/sales/proposals';
$v = static fn (string $k, $d = '') => has_old() ? old($k, $d) : ($values[$k] ?? $d);
$kinds = Labels::options('item_kind');

$row = function (array $item, string $index) use ($kinds, $products): string {
    ob_start(); ?>
    <tr>
        <?php if ($products): ?>
        <td class="col-product">
            <label class="sr-only">Produto do catálogo</label>
            <select class="select input-sm" data-product data-name="items[__i__][product_id]">
                <option value="">Item livre</option>
                <?php foreach ($products as $p): ?>
                    <option value="<?= (int) $p['id'] ?>" data-unit-price="<?= e(number_format((float) $p['price'], 2, ',', '.')) ?>" data-label="<?= e($p['name']) ?>" data-type="<?= e($p['type']) ?>"<?= selected($p['id'], $item['product_id'] ?? '') ?>><?= e($p['sku'] . ' · ' . $p['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <?php endif; ?>
        <td>
            <label class="sr-only">Descrição</label>
            <input class="input input-sm" data-desc data-name="items[__i__][description]" value="<?= e($item['description'] ?? '') ?>" placeholder="Descrição do item" maxlength="255">
        </td>
        <td class="col-kind">
            <label class="sr-only">Tipo</label>
            <select class="select input-sm" data-kind data-name="items[__i__][kind]">
                <?php foreach ($kinds as $k => $l): ?><option value="<?= e($k) ?>"<?= selected($k, $item['kind'] ?? 'license') ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </td>
        <td class="col-qty">
            <label class="sr-only">Quantidade</label>
            <input class="input input-sm right" data-qty inputmode="decimal" data-name="items[__i__][quantity]" value="<?= e(isset($item['quantity']) && $item['quantity'] !== '' ? (is_numeric($item['quantity']) ? num($item['quantity'], fmod((float) $item['quantity'], 1) ? 2 : 0) : $item['quantity']) : '1') ?>">
        </td>
        <td class="col-price">
            <label class="sr-only">Preço unitário</label>
            <input class="input input-sm right" data-price inputmode="decimal" data-name="items[__i__][unit_price]" value="<?= e(isset($item['unit_price']) && $item['unit_price'] !== '' ? (is_numeric($item['unit_price']) ? number_format((float) $item['unit_price'], 2, ',', '.') : $item['unit_price']) : '') ?>" placeholder="0,00">
        </td>
        <td class="col-total right num" data-line-total>R$ 0,00</td>
        <td class="col-remove"><button type="button" class="btn btn-ghost btn-sm" data-remove aria-label="Remover item"><?= icon('trash') ?></button></td>
    </tr>
    <?php
    // Real names for no-JS submits; data-name lets the script renumber rows after add/remove.
    return (string) preg_replace(
        '/data-name="items\[__i__\]\[(\w+)\]"/',
        'name="items[' . $index . '][$1]" data-name="items[__i__][$1]"',
        (string) ob_get_clean()
    );
};
?>
<div class="page-header">
    <div>
        <a class="backlink" href="<?= $proposal ? '/sales/proposals/' . (int) $proposal['id'] : '/sales/proposals' ?>"><?= icon('arrow-left') ?> <?= $proposal ? e($proposal['number']) : 'Propostas' ?></a>
        <h1><?= e($title) ?></h1>
    </div>
</div>

<form method="post" action="<?= e($action) ?>" novalidate>
    <?= csrf_field() ?>
    <section class="card">
        <div class="form-grid">
            <div class="field<?= field_error('contact_id') ? ' has-error' : '' ?>">
                <label for="contact_id">Cliente ou lead<span class="req" aria-hidden="true">*</span></label>
                <select class="select" id="contact_id" name="contact_id" required>
                    <option value="">Escolha…</option>
                    <?php foreach ($contacts as $id => $name): ?>
                        <option value="<?= (int) $id ?>"<?= selected($id, $v('contact_id')) ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($err = field_error('contact_id')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <div class="field<?= field_error('title') ? ' has-error' : '' ?>">
                <label for="title">Título<span class="req" aria-hidden="true">*</span></label>
                <input class="input" id="title" name="title" value="<?= e($v('title')) ?>" maxlength="190" required placeholder="Ex.: Implantação do ERP com módulo fiscal">
                <?php if ($err = field_error('title')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label for="project_id">Projeto / centro de custo</label>
                <select class="select" id="project_id" name="project_id">
                    <option value="">—</option>
                    <?php foreach ($projects as $id => $name): ?>
                        <option value="<?= (int) $id ?>"<?= selected($id, $v('project_id')) ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help">O pedido gerado herda o projeto, para apurar a margem.</span>
            </div>
            <div class="field<?= field_error('valid_until') ? ' has-error' : '' ?>">
                <label for="valid_until">Validade</label>
                <input class="input" type="date" id="valid_until" name="valid_until" value="<?= e($v('valid_until')) ?>">
                <?php if ($err = field_error('valid_until')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            </div>
            <div class="field span-full">
                <label for="scope">Escopo</label>
                <textarea class="textarea" id="scope" name="scope" rows="4" placeholder="O que está incluído, entregas, premissas e o que fica fora."><?= e($v('scope')) ?></textarea>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h3>Itens</h3>
            <?php if (field_error('items')): ?><span class="error"><?= e(field_error('items')) ?></span><?php endif; ?>
        </div>
        <div class="table-wrap" data-items>
            <table class="table items-table">
                <thead>
                <tr>
                    <?php if ($products): ?><th>Catálogo</th><?php endif; ?>
                    <th>Descrição</th><th>Tipo</th><th class="right">Qtd.</th><th class="right">Preço unit.</th><th class="right">Total</th><th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $i => $item): ?>
                    <?= $row($item, (string) $i) ?>
                <?php endforeach; ?>
                </tbody>
            </table>
            <template><?= $row(['kind' => 'development', 'quantity' => '1'], '__i__') ?></template>
        </div>
        <div class="spread mt-4">
            <button type="button" class="btn btn-secondary btn-sm" data-add-row><?= icon('plus') ?> Adicionar item</button>
        </div>
        <div class="totals mt-4">
            <div><span class="muted">Subtotal</span><span class="num" data-subtotal>R$ 0,00</span></div>
            <div class="field<?= field_error('discount') ? ' has-error' : '' ?>">
                <span class="row"><label for="discount" class="muted">Desconto (R$)</label></span>
                <input class="input input-sm right" id="discount" name="discount" inputmode="decimal" value="<?= e(has_old() ? old('discount') : number_format((float) ($values['discount'] ?? 0), 2, ',', '.')) ?>">
            </div>
            <?php if ($err = field_error('discount')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
            <div class="grand"><span>Total</span><span class="num" data-total>R$ 0,00</span></div>
        </div>
    </section>

    <section class="card">
        <div class="field">
            <label for="terms">Condições comerciais</label>
            <textarea class="textarea" id="terms" name="terms" rows="3"><?= e($v('terms')) ?></textarea>
        </div>
        <div class="form-actions">
            <a class="btn btn-secondary" href="<?= $proposal ? '/sales/proposals/' . (int) $proposal['id'] : '/sales/proposals' ?>">Cancelar</a>
            <button class="btn btn-primary" type="submit"><?= icon('check') ?> Salvar proposta</button>
        </div>
    </section>
</form>
