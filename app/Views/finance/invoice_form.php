<?php
/**
 * Saisie d'une facture fournisseur, de sa correction ou d'une note de crédit / débit : en-tête, lignes avec TVA, total de contrôle.
 * Les totaux affichés sont indicatifs ; le serveur recalcule tout.
 * @var string $mode  record | correct | note
 * @var string $title  @var string $action  @var array $item  @var array $lines  @var array $orders  @var array|null $order  @var array|null $invoice
 * @var array $rates  @var array $currencies
 */
$view->share('pageScripts', ['js/invoice-form.js']);
$rateOptions = [];
foreach ($rates as $rate) {
    $rateOptions[(int) $rate['id']] = $rate['name'];
}
$taxable = array_values(array_filter($rates, static fn (array $r): bool => $r['regime'] === 'taxable'));
$defaultRate = (int) ($taxable[0]['id'] ?? ($rates[0]['id'] ?? 0));
$hasOld = \App\Core\FormState::hasOld();
$rows = $hasOld ? array_values(array_filter((array) old('lines', []), 'is_array')) : array_values($lines);
if ($rows === []) {
    $rows = [[]];
}
$f = static fn (string $name, string $type, array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name, $item[$name] ?? null),
]);
$isNote = $mode === 'note' || ($invoice !== null && $invoice['doc_type'] !== 'invoice');
$currencyOptions = array_combine(array_column($currencies, 'code'), array_map(static fn (array $c): string => $c['code'] . ' – ' . $c['name'], $currencies));
$known = [];
foreach ($currencies as $c) {
    $known[$c['code']] = $c['rate'] !== null ? (float) $c['rate'] : null;
}
$orderOptions = ['' => '—'];
foreach ($orders as $o) {
    $orderOptions[$o['id']] = $o['reference'] . ' – ' . $o['supplier'] . ' (' . t('vat.billable', ['amount' => format_money($o['billable'])]) . ')';
}
$row = static function (int|string $i, array $line) use ($rateOptions, $defaultRate, $hasOld): void {
    $selected = (int) ($line['vat_rate_id'] ?? $defaultRate);
    // Nouvelle ligne : déductible par défaut. Ligne relue : la valeur enregistrée (ou cochée) fait foi.
    $deductible = array_key_exists('is_deductible', $line) ? (bool) $line['is_deductible'] : (!$hasOld || $line === []);
    $number = static fn (mixed $v): string => $v === null || $v === '' ? '' : (is_numeric($v) ? (string) (float) $v : (string) $v);
    ?>
    <tr data-line>
        <td><input type="text" name="lines[<?= e($i) ?>][label]" class="input" maxlength="190" value="<?= e($line['label'] ?? '') ?>" aria-label="<?= e(t('vat.line_label')) ?>"></td>
        <td class="num"><input type="number" name="lines[<?= e($i) ?>][quantity]" class="input num" min="0" step="0.001" value="<?= e($number($line['quantity'] ?? 1)) ?>" aria-label="<?= e(t('fields.quantity')) ?>" data-qty></td>
        <td class="num"><input type="number" name="lines[<?= e($i) ?>][unit_price]" class="input num" min="0" step="0.0001" value="<?= e($number($line['unit_price'] ?? '')) ?>" aria-label="<?= e(t('vat.unit_price')) ?>" data-price></td>
        <td>
            <select name="lines[<?= e($i) ?>][vat_rate_id]" class="input" aria-label="<?= e(t('vat.rate')) ?>" data-rate>
                <?php foreach ($rateOptions as $id => $label): ?><option value="<?= e($id) ?>"<?= $id === $selected ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </td>
        <td class="center"><input type="checkbox" name="lines[<?= e($i) ?>][is_deductible]" value="1"<?= $deductible ? ' checked' : '' ?> aria-label="<?= e(t('vat.deductible_line')) ?>" data-deductible></td>
        <td class="num nowrap" data-line-net>—</td>
        <td class="num nowrap" data-line-vat>—</td>
        <td><button type="button" class="icon-btn" data-remove-line aria-label="<?= e(t('vat.remove_line')) ?>" title="<?= e(t('vat.remove_line')) ?>"><i data-lucide="x"></i></button></td>
    </tr>
    <?php
};
?>
<div class="page-header"><h1><?= e($title) ?></h1></div>

<form method="post" action="<?= e(url($action)) ?>" enctype="multipart/form-data" class="card form" data-invoice-form>
    <?= csrf_field() ?>
    <?php if ($mode === 'note'): ?><input type="hidden" name="doc_type" value="<?= e($item['doc_type']) ?>"><?php endif; ?>
    <?php if ($invoice !== null): ?>
        <p class="muted"><?= e($invoice['supplier']) ?> · <?= e($invoice['order_reference']) ?> · <?= e($invoice['site']) ?>
            <?php if ($mode === 'note'): ?> · <?= e(t('vat.left_to_pay', ['amount' => format_money($invoice['unpaid'])])) ?><?php endif; ?></p>
    <?php else: ?>
        <p class="muted"><?= e(t('vat.form_help')) ?></p>
    <?php endif; ?>

    <div class="form-grid">
        <?php if ($mode === 'record'): ?>
            <?= $f('order_id', 'select', ['required' => true, 'class' => 'span-2', 'value' => old('order_id', $order['id'] ?? null), 'options' => $orderOptions, 'attrs' => ['data-order-select' => url('/finance/invoices/create')]]) ?>
        <?php endif; ?>
        <?php if ($mode === 'note'): ?>
            <?= $f('reason', 'text', ['required' => true, 'class' => 'span-2', 'attrs' => ['maxlength' => 255]]) ?>
        <?php endif; ?>
        <?php if ($mode === 'correct'): ?>
            <?= $f('correction_reason', 'text', ['required' => true, 'class' => 'span-2', 'hint' => t('vat.correction_hint'), 'attrs' => ['maxlength' => 255]]) ?>
        <?php endif; ?>
        <?= $f('invoice_number', 'text', ['required' => true, 'attrs' => ['maxlength' => 60]]) ?>
        <?= $f('supplier_tax_id', 'text', ['hint' => t('vat.tax_id_hint'), 'attrs' => ['maxlength' => 40]]) ?>
        <?= $f('invoice_date', 'date', ['required' => true, 'attrs' => ['max' => date('Y-m-d')]]) ?>
        <?= $f('due_date', 'date') ?>
        <?php if ($isNote): ?>
            <div class="field"><span class="label"><?= e(t('fields.currency_code')) ?></span>
                <div><strong><?= e($item['currency_code']) ?></strong><?php if ($item['currency_code'] !== currency_code()): ?> <span class="muted">(1 <?= e(currency_code()) ?> = <?= e(format_number($item['exchange_rate'], 2)) ?>)</span><?php endif; ?></div>
                <input type="hidden" name="currency_code" value="<?= e($item['currency_code']) ?>"><input type="hidden" name="exchange_rate" value="<?= e((float) $item['exchange_rate']) ?>">
            </div>
        <?php else: ?>
            <?= $f('currency_code', 'select', ['required' => true, 'options' => $currencyOptions]) ?>
            <?= $f('exchange_rate', 'number', ['hint' => t('vat.exchange_hint', ['base' => currency_code()]), 'attrs' => ['min' => '0.000001', 'step' => 'any']]) ?>
        <?php endif; ?>
        <?= $f('vat_period', 'month', ['hint' => t('vat.period_hint')]) ?>
        <?= $f('note', 'text', ['attrs' => ['maxlength' => 255]]) ?>
    </div>

    <h2 class="section-title"><i data-lucide="list"></i><?= e(t('vat.lines')) ?></h2>
    <?php if (field_error('lines')): ?><p class="error"><?= e(field_error('lines')) ?></p><?php endif; ?>
    <div class="table-wrap">
        <table class="table table--compact invoice-lines">
            <thead>
                <tr>
                    <th><?= e(t('vat.line_label')) ?></th>
                    <th class="num"><?= e(t('fields.quantity')) ?></th>
                    <th class="num"><?= e(t('vat.unit_price')) ?></th>
                    <th><?= e(t('vat.rate')) ?></th>
                    <th class="center"><?= e(t('vat.deductible_line')) ?></th>
                    <th class="num"><?= e(t('vat.net')) ?></th>
                    <th class="num"><?= e(t('vat.vat')) ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody data-lines><?php foreach ($rows as $i => $line) { $row($i, $line); } ?></tbody>
        </table>
    </div>
    <template data-line-template><?php $row('__i__', []); ?></template>
    <button type="button" class="btn btn--sm" data-add-line><i data-lucide="plus"></i><?= e(t('vat.add_line')) ?></button>

    <div class="invoice-totals">
        <dl class="dl">
            <dt><?= e(t('vat.net')) ?></dt><dd data-total-net>—</dd>
            <dt><?= e(t('vat.vat')) ?></dt><dd data-total-vat>—</dd>
            <dt><?= e(t('vat.computed_total')) ?></dt><dd><strong data-total-all>—</strong></dd>
            <dt data-base-label hidden><?= e(t('vat.in_base', ['currency' => currency_code()])) ?></dt><dd data-total-base hidden>—</dd>
        </dl>
        <div>
            <?= $f('amount', 'number', ['required' => true, 'labelKey' => 'vat.stated_total', 'hint' => t('vat.stated_hint'), 'attrs' => ['min' => '0.01', 'step' => '0.01']]) ?>
            <p class="invoice-check" data-check hidden aria-live="polite"></p>
        </div>
    </div>

    <div class="field">
        <label for="f-invoice-file"><?= e(t('finance.invoice_file')) ?></label>
        <input id="f-invoice-file" type="file" name="invoice_file" class="input" accept="application/pdf,image/jpeg,image/png,image/webp">
        <?php if (field_error('attachment')): ?><span class="error"><?= e(field_error('attachment')) ?></span><?php endif; ?>
    </div>

    <div class="form-actions">
        <a class="btn" href="<?= e(url($invoice !== null ? '/finance/invoices/' . $invoice['id'] : '/finance/invoices')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
    </div>
</form>
<script type="application/json" id="invoice-data"><?= json_for_html([
    'base' => currency_code(),
    'rates' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'regime' => $r['regime'], 'rate' => (float) $r['rate']], $rates),
    'exchange' => $known,
]) ?></script>
