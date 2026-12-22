<?php
/**
 * Bon de transfert : parcours en quatre étapes (date, auteur), chiffres clés (clic = lignes en fenêtre), lignes
 * (demandé / expédié / reçu / écart / valeur) avec saisie de l'expédition ou de la réception, circuit d'autorisation.
 * @var array $transfer  @var array $lines  @var array|null $approval  @var bool $canShip  @var bool $canReceive  @var bool $canCancel  @var array $carriers
 * @var array $sheet  description du bon pour l'aperçu PDF et le classeur Excel
 */
$status = $transfer['status'];
$stopped = in_array($status, ['rejected', 'cancelled'], true);
$reached = ['requested' => 1, 'authorized' => 2, 'shipped' => 3, 'received' => 4][$status] ?? 1;
$steps = [
    ['send', t('transfer_step.requested'), $transfer['requested_at'], $transfer['requester']],
    ['stamp', t('transfer_step.authorized'), $transfer['authorized_at'], null],
    ['truck', t('transfer_step.shipped'), $transfer['shipped_at'], $transfer['shipper']],
    ['package-check', t('transfer_step.received'), $transfer['received_at'], $transfer['receiver']],
];
$qty = static fn (array $l): float => (float) ($l['qty_received'] ?? $l['qty_shipped'] ?? $l['qty_requested']);
$cost = static fn (array $l): float => (float) ($l['unit_cost'] ?? $l['part_unit_cost'] ?? 0);
$value = array_sum(array_map(static fn (array $l): float => $qty($l) * $cost($l), $lines));
$sum = static fn (string $col): ?float => array_filter(array_column($lines, $col), static fn ($v): bool => $v !== null) === [] ? null : array_sum(array_map('floatval', array_column($lines, $col)));
$days = (int) floor((strtotime((string) ($transfer['received_at'] ?? date('Y-m-d H:i:s'))) - strtotime((string) $transfer['requested_at'])) / 86400);
$early = $status === 'requested' || $status === 'authorized';
$formAction = $canShip ? 'ship' : ($canReceive ? 'receive' : null);
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="arrow-left-right"></i></span>
        <div>
            <h1><?= e(t('stock.voucher')) ?> <?= e($transfer['reference']) ?></h1>
            <div class="page-title__meta">
                <span><?= e($transfer['from_site']) ?> → <?= e($transfer['to_site']) ?></span>
                <span><?= e($transfer['reason']) ?></span>
                <?php if ($stopped): ?><span class="badge badge--<?= $status === 'rejected' ? 'breakdown' : 'neutral' ?>"><?= e(t('transfer_status.' . $status)) ?></span><?php endif; ?>
                <?php if ((int) $transfer['has_discrepancy'] === 1): ?><span class="badge badge--breakdown"><?= e(t('stock.discrepancy')) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <button type="button" class="btn" data-sheet-export="pdf" data-sheet-source="transfer-sheet"><i data-lucide="eye"></i><?= e(t('parts.sheet_pdf')) ?></button>
        <button type="button" class="btn" data-sheet-export="excel" data-sheet-source="transfer-sheet"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
        <?php if ($canCancel): ?>
            <button type="button" class="btn" data-open="#transfer-cancel"><i data-lucide="ban"></i><?= e(t('stock.cancel_transfer')) ?></button>
            <template id="transfer-cancel">
                <form method="post" action="<?= e(url('/stock/transfers/' . $transfer['id'] . '/cancel')) ?>" class="dialog-form">
                    <?= csrf_field() ?>
                    <h3 class="dialog-title"><?= e(t('stock.cancel_transfer')) ?> · <?= e($transfer['reference']) ?></h3>
                    <div class="field">
                        <label for="cancel-reason"><?= e(t('stock.cancel_reason')) ?></label>
                        <input id="cancel-reason" name="comment" class="input" maxlength="255" required>
                    </div>
                </form>
            </template>
        <?php endif; ?>
        <a class="btn btn--ghost" href="<?= e(url('/stock/transfers')) ?>"><i data-lucide="arrow-left"></i><?= e(t('common.back')) ?></a>
    </div>
</div>
<script type="application/json" id="transfer-sheet"><?= json_for_html($sheet) ?></script>

<ol class="tr-flow tr-flow--log<?= $stopped ? ' is-stopped' : '' ?>" aria-label="<?= e(t('stock.progress')) ?>">
    <?php foreach ($steps as $i => [$icon, $label, $at, $who]): ?>
        <?php $done = $at !== null && $at !== ''; $next = !$stopped && !$done && $i === $reached; ?>
        <li class="tr-flow__step<?= $done ? ' is-done' : ($next ? ' is-next' : ' is-empty') ?>">
            <span class="tr-flow__icon"><i data-lucide="<?= e($done ? 'check' : $icon) ?>"></i></span>
            <span class="tr-flow__body">
                <span class="tr-flow__label"><?= e($label) ?></span>
                <strong><?= $done ? e(format_date($at, true)) : ($next ? e(t('stock.step_pending')) : '—') ?></strong>
                <?php if ($done && $who): ?><em><?= e($who) ?></em><?php endif; ?>
            </span>
        </li>
    <?php endforeach; ?>
</ol>

<div class="risk-strip stk-strip" data-kpis-report="#tr-lines" data-report-title="<?= e(t('stock.lines')) ?>" data-report-icon="package">
    <div class="edb-stat"><span><?= e(t('stock.lines')) ?></span><strong><?= e(count($lines)) ?></strong></div>
    <div class="edb-stat"><span><?= e(t('stock.qty_requested')) ?></span><strong><?= e(format_qty($sum('qty_requested') ?? 0)) ?></strong></div>
    <div class="edb-stat<?= $sum('qty_shipped') === null ? ' edb-stat--off' : '' ?>"><span><?= e(t('stock.qty_shipped')) ?></span><strong><?= $sum('qty_shipped') === null ? '—' : e(format_qty($sum('qty_shipped'))) ?></strong></div>
    <div class="edb-stat<?= $sum('qty_received') === null ? ' edb-stat--off' : ((int) $transfer['has_discrepancy'] === 1 ? ' edb-stat--bad' : '') ?>"><span><?= e(t('stock.qty_received')) ?></span><strong><?= $sum('qty_received') === null ? '—' : e(format_qty($sum('qty_received'))) ?></strong></div>
    <div class="edb-stat<?= $value > 0 ? '' : ' edb-stat--off' ?>"><span><?= e(t('js.stock.value')) ?></span><strong><?= $value > 0 ? e(format_money($value)) : '—' ?></strong></div>
    <div class="edb-stat<?= !$stopped && $status !== 'received' && $days > 7 ? ' edb-stat--bad' : '' ?>"><span><?= e(t($status === 'received' ? 'stock.lead_time' : 'stock.age')) ?></span><strong><?= e(t('stock.days', ['n' => $days])) ?></strong><?php if ($transfer['carrier']): ?><em><?= e($transfer['carrier']) ?></em><?php endif; ?></div>
</div>

<?php if ($transfer['discrepancy_note']): ?>
    <p class="tr-note"><i data-lucide="triangle-alert"></i><strong><?= e(t('stock.discrepancy')) ?></strong> <?= e($transfer['discrepancy_note']) ?></p>
<?php endif; ?>

<?php if ($formAction !== null): ?><form method="post" action="<?= e(url('/stock/transfers/' . $transfer['id'] . '/' . $formAction)) ?>"><?= csrf_field() ?><?php endif; ?>
<section class="card po-card">
    <div class="card__title"><h2><?= e(t('stock.lines')) ?> <span class="chip"><?= e(count($lines)) ?></span></h2></div>
    <div class="table-wrap">
        <table class="table table--compact" id="tr-lines" data-no-dt>
            <thead>
                <tr>
                    <th><?= e(t('stock.article')) ?></th>
                    <th class="num"><?= e(t('stock.qty_requested')) ?></th>
                    <?php if ($early): ?><th class="num"><?= e(t('stock.source_stock')) ?></th><?php endif; ?>
                    <th class="num"><?= e(t('stock.qty_shipped')) ?></th>
                    <th class="num"><?= e(t('stock.qty_received')) ?></th>
                    <th class="num"><?= e(t('stock.gap')) ?></th>
                    <th class="num"><?= e(t('js.stock.value')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lines as $line): ?>
                    <?php
                    $gap = $line['qty_received'] !== null ? (float) $line['qty_received'] - (float) $line['qty_shipped'] : null;
                    $short = $early && (float) $line['source_quantity'] - (float) $line['source_reserved'] < (float) $line['qty_requested'];
                    ?>
                    <tr data-href="<?= e(url('/parts/' . $line['part_id'])) ?>">
                        <td><a href="<?= e(url('/parts/' . $line['part_id'])) ?>"><strong><?= e($line['reference']) ?></strong></a> <span class="muted"><?= e($line['name']) ?></span></td>
                        <td class="num nowrap"><?= e(format_qty($line['qty_requested'])) ?> <span class="muted small"><?= e($line['unit']) ?></span></td>
                        <?php if ($early): ?>
                            <td class="num nowrap<?= $short ? ' tr-late' : '' ?>"><?= e(format_qty($line['source_quantity'])) ?><?php if ((float) $line['source_reserved'] > 0): ?> <span class="muted small"><?= e(t('stock.reserved_short', ['qty' => format_qty($line['source_reserved'])])) ?></span><?php endif; ?></td>
                        <?php endif; ?>
                        <td class="num nowrap">
                            <?php if ($canShip): ?>
                                <input type="number" class="input input--sm tr-qty" name="shipped[<?= e($line['part_id']) ?>]" min="0" max="<?= e((float) $line['qty_requested']) ?>" step="0.01" value="<?= e((float) $line['qty_requested']) ?>" aria-label="<?= e(t('stock.qty_shipped')) ?>">
                            <?php else: ?>
                                <?= $line['qty_shipped'] !== null ? e(format_qty($line['qty_shipped'])) : '<span class="muted">—</span>' ?>
                            <?php endif; ?>
                        </td>
                        <td class="num nowrap">
                            <?php if ($canReceive): ?>
                                <input type="number" class="input input--sm tr-qty" name="received[<?= e($line['part_id']) ?>]" min="0" max="<?= e((float) $line['qty_shipped']) ?>" step="0.01" value="<?= e((float) $line['qty_shipped']) ?>" aria-label="<?= e(t('stock.qty_received')) ?>">
                            <?php else: ?>
                                <?= $line['qty_received'] !== null ? e(format_qty($line['qty_received'])) : '<span class="muted">—</span>' ?>
                            <?php endif; ?>
                        </td>
                        <td class="num nowrap<?= $gap !== null && abs($gap) > 0.0001 ? ' tr-late' : '' ?>"><?= $gap !== null ? e(format_qty($gap)) : '<span class="muted">—</span>' ?></td>
                        <td class="num nowrap"><?= $cost($line) > 0 ? e(format_money($qty($line) * $cost($line))) : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($canShip): ?>
        <div class="tr-act">
            <?= $view->partial('partials/field', ['name' => 'carrier_id', 'labelKey' => 'fields.carrier_id', 'type' => 'select', 'value' => $transfer['carrier_id'], 'options' => ['' => '—'] + $carriers]) ?>
            <button type="submit" class="btn btn--primary"><i data-lucide="truck"></i><?= e(t('stock.ship')) ?></button>
        </div>
    <?php elseif ($canReceive): ?>
        <div class="tr-act">
            <?= $view->partial('partials/field', ['name' => 'discrepancy_note', 'labelKey' => 'fields.discrepancy_note', 'type' => 'text', 'value' => old('discrepancy_note'),
                'attrs' => ['maxlength' => 500], 'hint' => t('stock.discrepancy_hint')]) ?>
            <button type="submit" class="btn btn--primary"><i data-lucide="package-check"></i><?= e(t('stock.receive')) ?></button>
        </div>
    <?php elseif ($status === 'shipped'): ?>
        <p class="muted small tr-hint"><?= e(t('stock.receive_other')) ?></p>
    <?php endif; ?>
</section>
<?php if ($formAction !== null): ?></form><?php endif; ?>

<?= $view->partial('partials/approval', ['approval' => $approval]) ?>
