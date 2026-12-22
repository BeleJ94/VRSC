<?php
/**
 * Inventaire : parcours daté (ouvert → écarts soumis → décision), chiffres clés (clic = lignes en fenêtre), puis le
 * comptage — théorique photographié, compté, écart calculé à la saisie, justification. Tant que les écarts ne sont
 * pas approuvés, le stock n'est pas modifié. La fiche sort en aperçu PDF (à signer) et en classeur Excel.
 * @var array $inventory  @var array $lines  @var array|null $approval  @var bool $editable
 */
$status = $inventory['status'];
$isGap = static fn (array $l): bool => $l['gap'] !== null && abs((float) $l['gap']) > 0.0001;
$gapLines = array_values(array_filter($lines, $isGap));
$gapCount = count($gapLines);
$gapValue = array_sum(array_map(static fn (array $l): float => (float) ($l['gap_value'] ?? 0), $gapLines));
$counted = count(array_filter($lines, static fn (array $l): bool => $l['qty_counted'] !== null));
$accuracy = $counted > 0 ? ($counted - $gapCount) / $counted * 100 : null;
$signedMoney = static fn (float $v): string => (abs($v) < 0.005 ? '' : ($v > 0 ? '+' : '−')) . format_money(abs($v));
$signedQty = static fn (float $v): string => ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . format_qty(abs($v));
$closed = in_array($status, ['approved', 'rejected', 'cancelled'], true);
$steps = [
    ['clipboard-list', t('inventory_step.opened'), $inventory['created_at'], $inventory['creator']],
    ['send', t('inventory_step.submitted'), $inventory['submitted_at'], null],
    [$status === 'approved' || !$closed ? 'check-check' : 'ban', t($closed ? 'inventory_status.' . $status : 'inventory_status.approved'), $closed ? $inventory['closed_at'] : null, null],
];
$next = $status === 'draft' ? 1 : ($status === 'submitted' ? 2 : -1);
// Colonne « Emplacement » masquée quand aucun article n'en a.
$hasLocation = array_filter(array_column($lines, 'location'), static fn ($v): bool => (string) $v !== '') !== [];

$lineRow = static fn (array $l): array => [$l['reference'], $l['name'], (string) ($l['location'] ?? ''), $l['unit'], (float) $l['qty_theoretical'], $l['qty_counted'] !== null ? (float) $l['qty_counted'] : null,
    $l['gap'] !== null ? (float) $l['gap'] : null, $l['gap_value'] !== null && $isGap($l) ? (float) $l['gap_value'] : null, (string) ($l['justification'] ?? '')];
$lineHead = [t('fields.reference'), t('stock.article'), t('fields.location'), t('fields.unit'), t('stock.qty_theoretical'), t('stock.qty_counted'), t('stock.gap'), t('stock.gap_value'), t('fields.justification')];
$lineFormats = [null, null, null, null, 'qty', 'qty', 'delta', 'money', null];
$sheet = [
    'title' => t('stock.inventory'),
    'code' => (string) $inventory['reference'],
    'name' => (string) $inventory['site'],
    'subtitle' => t('inventory_status.' . $status) . ' · ' . t('stock.counted_on', ['date' => format_date($inventory['counted_on'])]),
    'currency' => '$',
    'generated' => t('dashboard.report_generated', ['date' => format_date(date('Y-m-d H:i:s'), true), 'name' => $currentUser->name()]),
    'confidential' => t('js.drill.confidential'),
    'filename' => 'inventaire-' . trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $inventory['reference']), '-'),
    'labels' => ['summary' => t('parts.sheet_summary'), 'kpis' => t('parts.sheet_kpis'), 'identity' => t('stock.inventory'), 'none' => t('common.none'), 'total' => t('js.total'), 'contents' => t('parts.sheet_contents')],
    'kpis' => [
        ['label' => t('stock.counted'), 'value' => $counted . ' / ' . count($lines), 'hint' => ''],
        ['label' => t('stock.gap_lines'), 'value' => (string) $gapCount, 'hint' => ''],
        ['label' => t('stock.accuracy'), 'value' => $accuracy !== null ? format_number($accuracy, 1) . ' %' : '—', 'hint' => ''],
        ['label' => t('stock.gap_value'), 'value' => $gapCount > 0 ? $signedMoney($gapValue) : '—', 'hint' => ''],
    ],
    'identity' => array_values(array_filter([
        [t('fields.site_id'), (string) $inventory['site']],
        [t('fields.counted_on'), format_date($inventory['counted_on'])],
        [t('stock.opened_by'), (string) $inventory['creator']],
        [t('fields.status'), t('inventory_status.' . $status)],
        $inventory['submitted_at'] ? [t('inventory_step.submitted'), format_date($inventory['submitted_at'], true)] : null,
        $inventory['note'] ? [t('fields.note'), (string) $inventory['note']] : null,
    ])),
    'sections' => [
        ['title' => t('stock.gaps'), 'headers' => $lineHead, 'formats' => $lineFormats, 'rows' => array_map($lineRow, $gapLines),
            'widths' => [16, 34, 14, 8, 12, 12, 10, 16, 40], 'pdf_widths' => [50, '*', 40, 20, 42, 38, 30, 52, 96], 'totals' => [7], 'landscape' => true],
        ['title' => t('stock.count_sheet'), 'headers' => $lineHead, 'formats' => $lineFormats, 'rows' => array_map($lineRow, $lines),
            'widths' => [16, 34, 14, 8, 12, 12, 10, 16, 40], 'pdf_widths' => [50, '*', 40, 20, 42, 38, 30, 52, 96], 'totals' => [4, 5, 7], 'landscape' => true],
    ],
    'signatures' => [t('stock.sign_counter'), t('stock.sign_checker'), t('stock.sign_approver')],
];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="clipboard-check"></i></span>
        <div>
            <h1><?= e(t('stock.inventory')) ?> <?= e($inventory['reference']) ?></h1>
            <div class="page-title__meta">
                <span><?= e($inventory['site']) ?> · <?= e(format_date($inventory['counted_on'])) ?></span>
                <?php if ($inventory['note']): ?><span><?= e($inventory['note']) ?></span><?php endif; ?>
                <?php if ($status === 'rejected' || $status === 'cancelled'): ?><span class="badge badge--<?= $status === 'rejected' ? 'breakdown' : 'neutral' ?>"><?= e(t('inventory_status.' . $status)) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <button type="button" class="btn" data-sheet-export="pdf" data-sheet-source="inventory-sheet"><i data-lucide="eye"></i><?= e(t('parts.sheet_pdf')) ?></button>
        <button type="button" class="btn" data-sheet-export="excel" data-sheet-source="inventory-sheet"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
        <?php if ($editable): ?>
            <form method="post" action="<?= e(url('/stock/inventories/' . $inventory['id'] . '/cancel')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn"><i data-lucide="trash-2"></i><?= e(t('stock.inventory_cancel')) ?></button>
            </form>
        <?php endif; ?>
        <a class="btn btn--ghost" href="<?= e(url('/stock/inventories')) ?>"><i data-lucide="arrow-left"></i><?= e(t('common.back')) ?></a>
    </div>
</div>
<script type="application/json" id="inventory-sheet"><?= json_for_html($sheet) ?></script>

<ol class="tr-flow tr-flow--log<?= $status === 'rejected' || $status === 'cancelled' ? ' is-stopped' : '' ?>" aria-label="<?= e(t('stock.progress')) ?>">
    <?php foreach ($steps as $i => [$icon, $label, $at, $who]): ?>
        <?php $done = $at !== null && $at !== ''; $bad = $done && $i === 2 && $status !== 'approved'; ?>
        <li class="tr-flow__step<?= $done ? ($bad ? ' is-late' : ' is-done') : ($i === $next ? ' is-next' : ' is-empty') ?>">
            <span class="tr-flow__icon"><i data-lucide="<?= e($done && !$bad ? 'check' : $icon) ?>"></i></span>
            <span class="tr-flow__body">
                <span class="tr-flow__label"><?= e($label) ?></span>
                <strong><?= $done ? e(format_date($at, true)) : ($i === $next ? e(t('stock.step_pending')) : '—') ?></strong>
                <?php if ($done && $who): ?><em><?= e($who) ?></em><?php endif; ?>
            </span>
        </li>
    <?php endforeach; ?>
</ol>

<div class="risk-strip stk-strip" data-kpis-report="#inv-lines" data-report-title="<?= e(t('stock.count_sheet')) ?>" data-report-icon="clipboard-check">
    <div class="edb-stat"><span><?= e(t('stock.counted')) ?></span><strong><?= e($counted) ?> <small class="muted">/ <?= e(count($lines)) ?></small></strong></div>
    <div class="edb-stat<?= $gapCount > 0 ? ' edb-stat--bad' : ' edb-stat--off' ?>"<?= $gapCount > 0 ? ' data-report-table="#inv-lines" data-report-rows="gap=1" data-report-icon="triangle-alert" role="button" tabindex="0"' : '' ?>><span><?= e(t('stock.gap_lines')) ?></span><strong><?= $gapCount > 0 ? e($gapCount) : '—' ?></strong></div>
    <div class="edb-stat<?= $accuracy === null ? ' edb-stat--off' : ($accuracy < 85 ? ' edb-stat--bad' : '') ?>"><span><?= e(t('stock.accuracy')) ?></span><strong><?= $accuracy !== null ? e(format_number($accuracy, 1)) . ' %' : '—' ?></strong></div>
    <div class="edb-stat<?= $gapCount === 0 ? ' edb-stat--off' : ($gapValue < -0.005 ? ' edb-stat--bad' : '') ?>"<?= $gapCount > 0 ? ' data-report-table="#inv-lines" data-report-rows="gap=1" data-report-icon="scale" role="button" tabindex="0"' : '' ?>><span><?= e(t('stock.gap_value')) ?></span><strong><?= $gapCount > 0 ? e($signedMoney($gapValue)) : '—' ?></strong></div>
</div>

<?php if ($status === 'submitted' || $status === 'rejected'): ?>
    <p class="tr-note tr-note--info"><i data-lucide="info"></i><?= e(t($status === 'submitted' ? 'stock.inventory_pending' : 'stock.inventory_rejected')) ?></p>
<?php endif; ?>

<?php if ($editable): ?><form method="post" action="<?= e(url('/stock/inventories/' . $inventory['id'] . '/counts')) ?>"><?= csrf_field() ?><?php endif; ?>
<section class="card po-card">
    <?php if ($lines === []): ?>
        <p class="empty"><?= e(t('stock.inventory_no_lines')) ?></p>
    <?php else: ?>
        <div class="card__title ref-head">
            <nav class="chips po-chips" aria-label="<?= e(t('stock.lines')) ?>" data-status-filter="#inv-lines">
                <a class="chip-btn" data-value="" aria-pressed="true" href="#"><?= e(t('common.all')) ?> <b><?= e(count($lines)) ?></b></a>
                <?php if ($gapCount > 0): ?><a class="chip-btn" data-value="gap" aria-pressed="false" href="#"><?= e(t('stock.gaps')) ?> <b><?= e($gapCount) ?></b></a><?php endif; ?>
                <?php if ($counted < count($lines)): ?><a class="chip-btn" data-value="todo" aria-pressed="false" href="#"><?= e(t('stock.to_count')) ?> <b><?= e(count($lines) - $counted) ?></b></a><?php endif; ?>
            </nav>
        </div>
        <?php if (field_error('justification') || field_error('quantity')): ?><p class="error"><?= e(field_error('justification') ?? field_error('quantity')) ?></p><?php endif; ?>
        <div class="table-wrap">
            <table class="table table--compact" id="inv-lines"<?= $editable ? ' data-no-dt' : '' ?>>
                <thead>
                    <tr>
                        <th><?= e(t('stock.article')) ?></th>
                        <?php if ($hasLocation): ?><th><?= e(t('fields.location')) ?></th><?php endif; ?>
                        <th class="num"><?= e(t('stock.qty_theoretical')) ?></th>
                        <th class="num"><?= e(t('stock.qty_counted')) ?></th>
                        <th class="num"><?= e(t('stock.gap')) ?></th>
                        <th class="num"><?= e(t('stock.gap_value')) ?></th>
                        <th><?= e(t('fields.justification')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lines as $line): ?>
                        <?php $hasGap = $isGap($line); $gap = $line['gap'] !== null ? (float) $line['gap'] : null; ?>
                        <tr data-gap="<?= $hasGap ? '1' : '0' ?>" data-status="<?= $line['qty_counted'] === null ? 'todo' : ($hasGap ? 'gap' : 'ok') ?>">
                            <td><strong><?= e($line['reference']) ?></strong> <span class="muted"><?= e($line['name']) ?></span></td>
                            <?php if ($hasLocation): ?><td class="nowrap"><?= e($line['location'] ?? '') ?></td><?php endif; ?>
                            <td class="num nowrap"><?= e(format_qty($line['qty_theoretical'])) ?> <span class="muted small"><?= e($line['unit']) ?></span></td>
                            <td class="num nowrap">
                                <?php if ($editable): ?>
                                    <input type="number" class="input input--sm tr-qty" name="counted[<?= e($line['part_id']) ?>]" min="0" step="0.01" value="<?= e($line['qty_counted'] !== null ? (float) $line['qty_counted'] : '') ?>" data-inv-count="<?= e((float) $line['qty_theoretical']) ?>" aria-label="<?= e(t('stock.qty_counted')) ?>">
                                <?php else: ?>
                                    <?= $line['qty_counted'] !== null ? e(format_qty($line['qty_counted'])) : '<span class="muted">' . e(t('stock.not_counted')) . '</span>' ?>
                                <?php endif; ?>
                            </td>
                            <td class="num nowrap<?= $hasGap ? ' tr-late' : '' ?>" data-inv-gap data-order="<?= e($gap ?? 0) ?>"><?= $gap === null ? '<span class="muted">—</span>' : ($hasGap ? e($signedQty($gap)) : '0') ?></td>
                            <td class="num nowrap<?= $hasGap && (float) ($line['gap_value'] ?? 0) < 0 ? ' tr-late' : '' ?>" data-order="<?= e((float) ($line['gap_value'] ?? 0)) ?>"><?= $hasGap && $line['gap_value'] !== null ? e($signedMoney((float) $line['gap_value'])) : '<span class="muted">—</span>' ?></td>
                            <td>
                                <?php if ($editable): ?>
                                    <input type="text" class="input input--sm" name="justification[<?= e($line['part_id']) ?>]" maxlength="255" value="<?= e($line['justification']) ?>" aria-label="<?= e(t('fields.justification')) ?>">
                                <?php else: ?>
                                    <?= e($line['justification']) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($editable): ?>
        <div class="tr-act">
            <p class="hint small"><?= e(t('stock.inventory_rule')) ?></p>
            <button type="submit" class="btn"><i data-lucide="save"></i><?= e(t('stock.inventory_save')) ?></button>
            <button type="submit" name="submit" value="1" class="btn btn--primary"><i data-lucide="send"></i><?= e(t('stock.inventory_submit')) ?></button>
        </div>
    <?php endif; ?>
</section>
<?php if ($editable): ?></form><?php endif; ?>

<?= $view->partial('partials/approval', ['approval' => $approval]) ?>
