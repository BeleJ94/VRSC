<?php
/**
 * Bon de commande : avancement, lignes (commandé / reçu / reste chez le fournisseur), saisie d'un bon de réception et réceptions passées.
 * Les envois se font en AJAX (voir [data-ajax-page] dans app.js) ; « Imprimer » ouvre l'aperçu PDF de la fiche.
 * @var array $order  @var array $lines  @var array $receipts  @var array $carriers  @var bool $canReceive  @var bool $canCancel
 */
$badge = ['issued' => 'maintenance', 'partially_received' => 'high', 'received' => 'available', 'cancelled' => 'neutral'];
$tones = ['issued' => 'info', 'partially_received' => 'warn', 'received' => 'good', 'cancelled' => 'neutral'];
$status = $order['status'];
$isOpen = in_array($status, ['issued', 'partially_received'], true);
$qtyOrdered = array_sum(array_map(static fn (array $l) => (float) $l['qty_ordered'], $lines));
$qtyReceived = array_sum(array_map(static fn (array $l) => (float) $l['qty_received'], $lines));
$receivedValue = array_sum(array_map(static fn (array $l) => (float) $l['qty_received'] * (float) $l['unit_price'], $lines));
$dueValue = $isOpen ? array_sum(array_map(static fn (array $l) => (float) $l['qty_outstanding'] * (float) $l['unit_price'], $lines)) : 0.0;
$percent = $qtyOrdered > 0 ? (int) min(100, floor($qtyReceived / $qtyOrdered * 100)) : 0;
$lateDays = $isOpen && $order['expected_on'] ? (int) floor((strtotime(date('Y-m-d')) - strtotime((string) $order['expected_on'])) / 86400) : 0;
$toReceive = array_values(array_filter($lines, static fn (array $l): bool => (float) $l['qty_outstanding'] > 0));
$base = '/purchases/' . $order['id'];

// Parcours : commandée → en réception → reçue.
$reached = ['issued' => 1, 'partially_received' => 1, 'received' => 3, 'cancelled' => -1][$status] ?? 1;
$steps = [
    ['icon' => 'receipt-text', 'label' => t('purchases.step_ordered'), 'sub' => format_date($order['ordered_at'])],
    ['icon' => 'truck', 'label' => t('purchases.step_delivery'), 'sub' => $order['expected_on'] ? format_date($order['expected_on']) : ''],
    ['icon' => 'package-check', 'label' => t('purchases.step_received'), 'sub' => $status !== 'cancelled' ? format_qty($qtyReceived) . ' / ' . format_qty($qtyOrdered) : ''],
];
foreach ($steps as $i => &$step) {
    $step['state'] = $i < $reached ? 'done' : ($i === $reached ? ($lateDays > 0 ? 'warn' : 'current') : 'todo');
}
unset($step);
$details = array_filter([
    'purchases.buyer' => $order['buyer'],
    'fields.date' => format_date($order['ordered_at'], true),
    'fields.expected_on' => $order['expected_on'] ? format_date($order['expected_on']) : null,
    'fields.note' => $order['note'] ?? null,
], static fn ($v): bool => $v !== null && $v !== '');
?>
<div data-ajax-page hidden></div>
<div class="wo-hero edb-hero wo-hero--<?= $lateDays > 0 ? 'critical' : 'normal' ?>">
    <div class="wo-hero__main">
        <div class="wo-hero__ref"><?= e(t('purchases.order')) ?> <?= e($order['reference']) ?> · <?= e($order['site']) ?></div>
        <h1><?= e($order['supplier']) ?></h1>
        <div class="eq-hero__tags">
            <span class="badge badge--<?= e($badge[$status]) ?>"><?= e(t('order_status.' . $status)) ?></span>
            <?php if ($lateDays > 0): ?><span class="chip chip--bad"><?= e(t('purchases.late')) ?> · <?= e(t('stock.days', ['n' => $lateDays])) ?></span><?php endif; ?>
            <a class="edb-hero__by" href="<?= e(url('/edb/' . $order['request_id'])) ?>"><i data-lucide="file-pen-line"></i><?= e($order['request_reference']) ?></a>
        </div>
    </div>
    <div class="eq-hero__actions">
        <button type="button" class="btn" data-edb-preview><i data-lucide="printer"></i><?= e(t('stock.print')) ?></button>
        <?php if ($canCancel): ?>
            <button type="button" class="btn btn--ghost edb-hero__cancel" data-open="#po-cancel-dialog"><i data-lucide="ban"></i><?= e(t('common.cancel')) ?></button>
        <?php endif; ?>
    </div>
</div>

<?php if ($status === 'cancelled'): ?>
    <div class="alert alert--neutral"><i data-lucide="ban"></i><div><strong><?= e(t('order_status.cancelled')) ?></strong> · <?= e($order['cancel_reason']) ?></div></div>
<?php else: ?>
    <ol class="flow" aria-label="<?= e(t('purchases.flow')) ?>">
        <?php foreach ($steps as $step): ?>
            <li class="flow__step flow__step--<?= e($step['state']) ?>"<?= $step['state'] === 'current' || $step['state'] === 'warn' ? ' aria-current="step"' : '' ?>>
                <span class="flow__dot"><i data-lucide="<?= e($step['state'] === 'done' ? 'check' : $step['icon']) ?>"></i></span>
                <span class="flow__text"><strong><?= e($step['label']) ?></strong><?php if ($step['sub'] !== ''): ?><small><?= e($step['sub']) ?></small><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>

<div class="edb-stats" data-kpis-report=".edb-lines">
    <div class="edb-stat"><span><?= e(t('fields.amount')) ?></span><strong><?= e(format_money($order['total_amount'])) ?></strong></div>
    <div class="edb-stat<?= $receivedValue > 0 ? '' : ' edb-stat--off' ?>"><span><?= e(t('stock.qty_received')) ?></span><strong><?= $receivedValue > 0 ? e(format_money($receivedValue)) : '—' ?></strong></div>
    <div class="edb-stat<?= $dueValue > 0 ? '' : ' edb-stat--off' ?>"><span><?= e(t('purchases.to_receive')) ?></span><strong><?= $dueValue > 0 ? e(format_money($dueValue)) : '—' ?></strong></div>
    <div class="edb-stat edb-stat--progress">
        <span><?= e(t('purchases.step_received')) ?></span>
        <strong><?= e($percent) ?> %</strong>
        <div class="meter meter--good"><span style="width: <?= e($percent) ?>%"></span></div>
    </div>
</div>

<div class="grid grid--main-side edb-layout">
<div>
<?php if ($canReceive): ?>
<section class="card card--accent" id="receive">
    <div class="card__title">
        <h2><i data-lucide="package-check"></i><?= e(t('purchases.new_receipt')) ?></h2>
        <span class="edb-help" tabindex="0" title="<?= e(t('purchases.receipt_rule')) ?>" aria-label="<?= e(t('purchases.receipt_rule')) ?>"><i data-lucide="info"></i></span>
    </div>
    <?php foreach (['accepted', 'reject_reason', 'status', 'delivery_note', 'attachment'] as $errorField): ?>
        <?php if (field_error($errorField)): ?><p class="error"><?= e(field_error($errorField)) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <form method="post" action="<?= e(url($base . '/receive')) ?>" enctype="multipart/form-data" data-confirm-title="<?= e(t('purchases.record_receipt')) ?>" data-confirm-kind="create">
        <?= csrf_field() ?>
        <?php foreach ($lines as $line): ?>
            <?php if ((float) $line['qty_outstanding'] <= 0): ?>
                <input type="hidden" name="accepted[<?= e($line['id']) ?>]" value="0"><input type="hidden" name="rejected[<?= e($line['id']) ?>]" value="0">
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="table-wrap">
            <table class="table table--compact" data-no-dt>
                <thead><tr><th><?= e(t('edb.need')) ?></th><th class="num"><?= e(t('edb.remaining')) ?></th><th class="num"><?= e(t('purchases.accept')) ?></th><th class="num"><?= e(t('purchases.reject')) ?></th><th><?= e(t('purchases.reject_reason')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($toReceive as $line): ?>
                        <tr>
                            <td><strong><?= e($line['description']) ?></strong></td>
                            <td class="num nowrap"><?= e(format_qty($line['qty_outstanding'])) ?> <?= e($line['unit']) ?></td>
                            <td class="num"><input type="number" class="input input--sm edb-num" name="accepted[<?= e($line['id']) ?>]" min="0" max="<?= e((float) $line['qty_outstanding']) ?>" step="0.01" value="<?= e((float) $line['qty_outstanding']) ?>" aria-label="<?= e(t('purchases.accept')) ?> — <?= e($line['description']) ?>"></td>
                            <td class="num"><input type="number" class="input input--sm edb-num po-reject" name="rejected[<?= e($line['id']) ?>]" min="0" step="0.01" value="0" aria-label="<?= e(t('purchases.reject')) ?> — <?= e($line['description']) ?>"></td>
                            <td><input type="text" class="input input--sm" name="reject_reason[<?= e($line['id']) ?>]" maxlength="255" aria-label="<?= e(t('purchases.reject_reason')) ?> — <?= e($line['description']) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="edb-order-foot">
            <?= $view->partial('partials/field', ['name' => 'delivery_note', 'labelKey' => 'fields.delivery_note', 'type' => 'text', 'required' => true, 'value' => old('delivery_note'), 'attrs' => ['maxlength' => 60]]) ?>
            <div class="field">
                <label for="f-delivery-file"><?= e(t('purchases.delivery_file')) ?></label>
                <input id="f-delivery-file" type="file" name="delivery_file" class="input" accept="application/pdf,image/jpeg,image/png,image/webp">
            </div>
        </div>
        <details class="po-more"<?= old('carrier_id') || old('vehicle_plate') || old('driver_name') || old('note') ? ' open' : '' ?>>
            <summary><i data-lucide="chevron-right"></i><?= e(t('purchases.transport_more')) ?></summary>
            <div class="form-grid">
                <?= $view->partial('partials/field', ['name' => 'carrier_id', 'labelKey' => 'fields.carrier_id', 'type' => 'select', 'value' => old('carrier_id'), 'options' => ['' => '—'] + $carriers]) ?>
                <?= $view->partial('partials/field', ['name' => 'vehicle_plate', 'labelKey' => 'fields.vehicle_plate', 'type' => 'text', 'value' => old('vehicle_plate'), 'attrs' => ['maxlength' => 30]]) ?>
                <?= $view->partial('partials/field', ['name' => 'driver_name', 'labelKey' => 'fields.driver_name', 'type' => 'text', 'value' => old('driver_name'), 'attrs' => ['maxlength' => 120]]) ?>
                <?= $view->partial('partials/field', ['name' => 'note', 'labelKey' => 'fields.note', 'type' => 'text', 'value' => old('note'), 'attrs' => ['maxlength' => 255]]) ?>
            </div>
        </details>
        <div class="form-actions"><button type="submit" class="btn btn--primary"><i data-lucide="package-check"></i><?= e(t('purchases.record_receipt')) ?></button></div>
    </form>
</section>
<?php endif; ?>

<section class="card">
    <div class="card__title"><h2><?= e(t('stock.lines')) ?> <span class="chip"><?= e(count($lines)) ?></span></h2></div>
    <div class="table-wrap">
        <table class="table table--compact edb-lines">
            <thead>
                <tr>
                    <th><?= e(t('edb.need')) ?></th>
                    <th class="num"><?= e(t('purchases.ordered')) ?></th>
                    <th class="num"><?= e(t('edb.unit_price')) ?></th>
                    <th><?= e(t('stock.qty_received')) ?></th>
                    <th class="num"><?= e(t('edb.remaining')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lines as $line): ?>
                    <?php $linePct = (float) $line['qty_ordered'] > 0 ? (int) min(100, floor((float) $line['qty_received'] / (float) $line['qty_ordered'] * 100)) : 0; ?>
                    <tr>
                        <td><strong><?= e($line['description']) ?></strong><?php if ($line['part_id'] === null): ?><br><span class="muted small"><?= e(t('edb.not_stocked')) ?></span><?php endif; ?></td>
                        <td class="num nowrap"><?= e(format_qty($line['qty_ordered'])) ?> <?= e($line['unit']) ?></td>
                        <td class="num nowrap"><?= e(format_money($line['unit_price'])) ?></td>
                        <td class="edb-lines__done">
                            <span><?= e(format_qty($line['qty_received'])) ?></span><?php if ((float) $line['qty_rejected'] > 0): ?> <span class="chip chip--bad"><?= e(t('purchases.rejected_short', ['qty' => format_qty($line['qty_rejected'])])) ?></span><?php endif; ?>
                            <div class="meter meter--good"><span style="width: <?= e($linePct) ?>%"></span></div>
                        </td>
                        <td class="num<?= $isOpen && (float) $line['qty_outstanding'] > 0 ? ' overdue' : '' ?>"><?= e(format_qty($line['qty_outstanding'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($isOpen && !$canReceive): ?><p class="hint small po-hint"><i data-lucide="info"></i><?= e(t('purchases.receive_other')) ?></p><?php endif; ?>
</section>

<?php if ($receipts !== []): ?>
<section class="card" id="receipts">
    <div class="card__title"><h2><?= e(t('purchases.receipts')) ?> <span class="chip"><?= e(count($receipts)) ?></span></h2></div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th><?= e(t('purchases.receipt')) ?></th><th><?= e(t('fields.delivery_note')) ?></th><th class="num"><?= e(t('purchases.accept')) ?></th><th><?= e(t('stock.received_by')) ?></th><th></th></tr></thead>
            <tbody>
                <?php foreach ($receipts as $receipt): ?>
                    <?php $transport = implode(' · ', array_filter([$receipt['carrier'], $receipt['vehicle_plate'], $receipt['driver_name']])); ?>
                    <tr>
                        <td><strong class="mono"><?= e($receipt['reference']) ?></strong><br><span class="muted small"><?= e(format_date($receipt['received_at'], true)) ?></span></td>
                        <td><?= e($receipt['delivery_note']) ?><?php if ($transport !== ''): ?><br><span class="muted small"><?= e($transport) ?></span><?php endif; ?></td>
                        <td class="num nowrap"><?= e(format_qty($receipt['qty_accepted'])) ?><?php if ((float) $receipt['qty_rejected'] > 0): ?> <span class="chip chip--bad"><?= e(t('purchases.rejected_short', ['qty' => format_qty($receipt['qty_rejected'])])) ?></span><?php endif; ?></td>
                        <td><?= e($receipt['receiver']) ?></td>
                        <td class="num">
                            <?php foreach ($receipt['attachments'] as $attachment): ?>
                                <a class="icon-btn" href="<?= e(url('/attachments/' . $attachment['id'])) ?>" target="_blank" rel="noopener" title="<?= e($attachment['original_name']) ?>" aria-label="<?= e($attachment['original_name']) ?>"><i data-lucide="paperclip"></i></a>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
</div>

<aside>
    <section class="card edb-side">
        <div class="card__title"><h2><?= e(t('edb.details')) ?></h2></div>
        <dl class="edb-facts">
            <div><dt><?= e(t('nav.edb')) ?></dt><dd><a href="<?= e(url('/edb/' . $order['request_id'])) ?>"><?= e($order['request_reference']) ?></a><br><span class="muted small"><?= e($order['request_subject']) ?></span></dd></div>
            <?php foreach ($details as $labelKey => $value): ?>
                <div><dt><?= e(t($labelKey)) ?></dt><dd><?= e($value) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    </section>
</aside>
</div>

<?php if ($canCancel): ?>
<template id="po-cancel-dialog">
    <form method="post" action="<?= e(url($base . '/cancel')) ?>" class="grid" style="text-align:left" data-confirm-kind="danger" data-confirm-ok="<?= e(t('purchases.cancel_order')) ?>">
        <?= csrf_field() ?>
        <h3 class="dialog-title"><i data-lucide="ban"></i><?= e(t('purchases.cancel_order')) ?></h3>
        <?php if (field_error('cancel_reason')): ?><p class="error"><?= e(field_error('cancel_reason')) ?></p><?php endif; ?>
        <div class="field">
            <label for="cancel-reason" class="required"><?= e(t('stock.cancel_reason')) ?></label>
            <input id="cancel-reason" name="cancel_reason" class="input" maxlength="255" required>
        </div>
    </form>
</template>
<?php endif; ?>

<?php
// Fiche PDF (aperçu en fenêtre) : mêmes valeurs qu'à l'écran, déjà formatées.
$pdfDetails = [[t('nav.edb'), $order['request_reference'] . ' — ' . $order['request_subject']]];
foreach ($details as $labelKey => $value) {
    $pdfDetails[] = [t($labelKey), $value];
}
$pdf = [
    'reference' => $order['reference'],
    'subject' => $order['supplier'],
    'kicker' => t('purchases.order'),
    'status' => t('order_status.' . $status),
    'tone' => $tones[$status],
    'urgency' => $lateDays > 0 ? t('purchases.late') . ' ' . t('stock.days', ['n' => $lateDays]) : '',
    'meta' => $order['site'],
    'steps' => $status === 'cancelled' ? [] : array_map(static fn (array $s): array => ['label' => $s['label'], 'sub' => $s['sub'], 'state' => $s['state']], $steps),
    'note' => $status === 'cancelled' ? ['label' => t('order_status.cancelled'), 'text' => (string) $order['cancel_reason'], 'tone' => 'neutral'] : null,
    'stats' => [
        ['label' => t('fields.amount'), 'value' => format_money($order['total_amount'])],
        ['label' => t('stock.qty_received'), 'value' => $receivedValue > 0 ? format_money($receivedValue) : '—', 'off' => $receivedValue <= 0],
        ['label' => t('purchases.to_receive'), 'value' => $dueValue > 0 ? format_money($dueValue) : '—', 'off' => $dueValue <= 0],
    ],
    'progress' => ['label' => t('purchases.step_received'), 'percent' => $percent, 'detail' => ''],
    'details' => $pdfDetails,
    'sections' => [
        [
            'title' => t('stock.lines'), 'right' => [1, 2, 3, 4, 5],
            'headers' => [t('edb.need'), t('purchases.ordered'), t('edb.unit_price'), t('stock.qty_received'), t('purchases.reject'), t('edb.remaining')],
            'rows' => array_map(static fn (array $l): array => [
                $l['description'],
                format_qty($l['qty_ordered']) . ' ' . $l['unit'],
                format_money($l['unit_price']),
                format_qty($l['qty_received']),
                (float) $l['qty_rejected'] > 0 ? ['text' => format_qty($l['qty_rejected']), 'tone' => 'bad'] : '',
                $isOpen && (float) $l['qty_outstanding'] > 0 ? ['text' => format_qty($l['qty_outstanding']), 'tone' => 'bad'] : format_qty($l['qty_outstanding']),
            ], $lines),
        ],
        [
            'title' => t('purchases.receipts'), 'right' => [4, 5], 'wide' => 3,
            'headers' => [t('purchases.receipt'), t('fields.date'), t('fields.delivery_note'), t('purchases.transport'), t('purchases.accept'), t('purchases.reject'), t('stock.received_by')],
            'rows' => array_map(static fn (array $r): array => [
                $r['reference'], format_date($r['received_at'], true), $r['delivery_note'],
                implode(' · ', array_filter([$r['carrier'], $r['vehicle_plate'], $r['driver_name']])),
                format_qty($r['qty_accepted']),
                (float) $r['qty_rejected'] > 0 ? ['text' => format_qty($r['qty_rejected']), 'tone' => 'bad'] : '',
                $r['receiver'],
            ], $receipts),
        ],
    ],
];
?>
<script type="application/json" id="edb-data"><?= json_for_html($pdf) ?></script>
