<?php
/**
 * Renders one form field from a CRUD field definition.
 * @var array $field
 * @var mixed $value
 */
$name = $field['name'];
$id = 'f_' . $name;
$type = $field['type'] ?? 'text';
$error = field_error($name);
$current = has_old() ? old($name, $type === 'checkbox' ? 0 : '') : $value;
$span = ($field['span'] ?? '') === 'full' || $type === 'textarea' ? ' span-full' : '';
$showIf = isset($field['show_if']) ? ' data-show-if="' . e($field['show_if']) . '"' : '';
$required = !empty($field['required']);
$described = $error ? "{$id}_error" : (isset($field['help']) ? "{$id}_help" : null);
$aria = $described ? ' aria-describedby="' . e($described) . '"' : '';
$aria .= $error ? ' aria-invalid="true"' : '';
?>
<div class="field<?= $span ?><?= $error ? ' has-error' : '' ?>"<?= $showIf ?>>
<?php if (!empty($field['locked'])):
    // Read-only: shown as text, never submitted (the server keeps the stored value).
    $shown = match ($type) {
        'select' => $field['options'][$value] ?? $value,
        'checkbox' => $value ? 'Sim' : 'Não',
        'money' => ($value === null || $value === '') ? '' : number_format((float) $value, 2, ',', '.'),
        default => $value,
    };
    ?>
    <label for="<?= e($id) ?>"><?= e($field['label']) ?></label>
    <input class="input" type="text" id="<?= e($id) ?>" value="<?= e($shown === null || $shown === '' ? '—' : $shown) ?>" readonly aria-readonly="true" aria-describedby="<?= e($id) ?>_locked">
    <span class="help" id="<?= e($id) ?>_locked"><?= e($field['locked_help'] ?? 'Somente leitura.') ?></span>
</div>
<?php return; endif; ?>
<?php if ($type === 'checkbox'): ?>
    <label class="check">
        <input type="hidden" name="<?= e($name) ?>" value="0">
        <input type="checkbox" id="<?= e($id) ?>" name="<?= e($name) ?>" value="1"<?= checked($current) ?><?= $aria ?>>
        <span><?= e($field['label']) ?></span>
    </label>
<?php else: ?>
    <label for="<?= e($id) ?>"><?= e($field['label']) ?><?php if ($required): ?><span class="req" aria-hidden="true">*</span><?php endif; ?></label>
    <?php if ($type === 'select'): ?>
        <select class="select" id="<?= e($id) ?>" name="<?= e($name) ?>"<?= $required ? ' required' : '' ?><?= $aria ?>>
            <option value=""><?= $required ? 'Escolha…' : '—' ?></option>
            <?php foreach ($field['options'] as $optValue => $optLabel): ?>
                <option value="<?= e($optValue) ?>"<?= selected($optValue, $current) ?>><?= e($optLabel) ?></option>
            <?php endforeach; ?>
        </select>
    <?php elseif ($type === 'textarea'): ?>
        <textarea class="textarea" id="<?= e($id) ?>" name="<?= e($name) ?>" rows="4"<?= $aria ?>><?= e($current) ?></textarea>
    <?php else:
        $htmlType = match ($type) {
            'email' => 'email', 'url' => 'url', 'tel' => 'tel', 'date' => 'date', 'password' => 'password',
            'int' => 'number', 'money' => 'text', default => 'text',
        };
        $display = match ($type) {
            'password' => '',
            'money' => ($current === null || $current === '') ? '' : (has_old() ? $current : number_format((float) $current, 2, ',', '.')),
            default => $current,
        };
        ?>
        <input class="input" type="<?= $htmlType ?>" id="<?= e($id) ?>" name="<?= e($name) ?>" value="<?= e($display) ?>"
            <?= $type === 'money' ? 'inputmode="decimal"' : '' ?>
            <?= $type === 'password' ? 'autocomplete="new-password"' : '' ?>
            <?= isset($field['placeholder']) ? 'placeholder="' . e($field['placeholder']) . '"' : '' ?>
            <?= $required && $type !== 'password' ? 'required' : '' ?><?= $aria ?>>
    <?php endif; ?>
<?php endif; ?>
<?php if ($error): ?>
    <span class="error" id="<?= e($id) ?>_error"><?= e($error) ?></span>
<?php elseif (isset($field['help'])): ?>
    <span class="help" id="<?= e($id) ?>_help"><?= e($field['help']) ?></span>
<?php endif; ?>
</div>
