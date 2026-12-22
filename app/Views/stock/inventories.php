<?php
/**
 * Inventaires physiques, vue de pilotage : parcours (comptage → écarts à approuver → approuvés), fiabilité du stock,
 * écart valorisé, puis la liste — filtre par statut sans rechargement, fiche courte au clic. L'ouverture d'un inventaire
 * se fait dans une fenêtre ; la synthèse sort en aperçu PDF et en classeur Excel.
 * @var array $inventories  @var array $sites sites où l'utilisateur tient l'inventaire
 */
$flow = ['draft' => 'clipboard-list', 'submitted' => 'stamp', 'approved' => 'check-check'];
$step = ['draft' => 1, 'submitted' => 2, 'approved' => 3];
$counts = array_count_values(array_column($inventories, 'status'));
$approved = array_values(array_filter($inventories, static fn (array $i): bool => $i['status'] === 'approved'));
$counted = array_sum(array_map(static fn (array $i): int => (int) $i['counted_count'], $approved));
$gapLines = array_sum(array_map(static fn (array $i): int => (int) $i['gap_count'], $approved));
$gapValue = array_sum(array_map(static fn (array $i): float => (float) $i['gap_value'], $approved));
$accuracy = $counted > 0 ? ($counted - $gapLines) / $counted * 100 : null;
$rate = static fn (array $i): ?float => (int) $i['counted_count'] > 0 ? ((int) $i['counted_count'] - (int) $i['gap_count']) / (int) $i['counted_count'] * 100 : null;
$signed = static fn (float $v): string => (abs($v) < 0.005 ? '' : ($v > 0 ? '+' : '−')) . format_money(abs($v));

// Liste (fiche courte au clic sur une ligne, détail d'un chiffre).
$report = [
    'id' => 'inv-rep', 'title' => t('stock.inventories'), 'subtitle' => '', 'icon' => 'clipboard-check', 'linkLabel' => t('stock.inventory_view'),
    'headers' => [t('fields.reference'), t('fields.site_id'), t('fields.counted_on'), t('stock.opened_by'), t('stock.lines'), t('stock.counted'), t('stock.gaps'), t('stock.accuracy'), t('stock.gap_value'), t('fields.status'), t('fields.note')],
    'types' => ['text', 'text', 'text', 'text', 'num', 'num', 'num', 'text', 'text', 'text', 'text'],
    'rows' => array_map(static fn (array $i): array => [$i['reference'], $i['site'], format_date($i['counted_on']), (string) $i['creator'], (int) $i['line_count'], (int) $i['counted_count'], (int) $i['gap_count'],
        $rate($i) !== null ? format_number($rate($i), 1) . ' %' : '', (int) $i['gap_count'] > 0 ? $signed((float) $i['gap_value']) : '', t('inventory_status.' . $i['status']), (string) ($i['note'] ?? '')], $inventories),
    'links' => array_map(static fn (array $i): string => url('/stock/inventories/' . $i['id']), $inventories),
];

// Synthèse pour l'aperçu PDF et le classeur Excel.
$bySite = [];
foreach ($approved as $i) {
    $row = $bySite[$i['site']] ?? [$i['site'], 0, 0, 0, null, 0.0, $i['counted_on']];
    $row[1]++;
    $row[2] += (int) $i['counted_count'];
    $row[3] += (int) $i['gap_count'];
    $row[5] += (float) $i['gap_value'];
    $row[6] = max($row[6], $i['counted_on']);
    $bySite[$i['site']] = $row;
}
foreach ($bySite as $name => $row) {
    $bySite[$name][4] = $row[2] > 0 ? round(($row[2] - $row[3]) / $row[2] * 100, 1) : null;
    $bySite[$name][5] = round($row[5], 2);
}
ksort($bySite);
$scope = array_values(array_unique(array_column($inventories, 'site')));
$sheet = [
    'title' => t('stock.inventories'),
    'code' => t('stock.as_of', ['date' => format_date(date('Y-m-d'))]),
    'name' => count($scope) === 1 ? $scope[0] : t('common.all_sites'),
    'subtitle' => t('stock.inv_scope', ['n' => count($inventories), 'sites' => count($scope)]),
    'currency' => '$',
    'generated' => t('dashboard.report_generated', ['date' => format_date(date('Y-m-d H:i:s'), true), 'name' => $currentUser->name()]),
    'confidential' => t('js.drill.confidential'),
    'filename' => 'inventaires-physiques-' . date('Ymd'),
    'labels' => ['summary' => t('parts.sheet_summary'), 'kpis' => t('parts.sheet_kpis'), 'identity' => t('stock.inv_status_split'), 'none' => t('common.none'), 'total' => t('js.total'), 'contents' => t('parts.sheet_contents')],
    'kpis' => [
        ['label' => t('stock.inventories'), 'value' => (string) count($inventories), 'hint' => t('stock.inv_approved_n', ['n' => count($approved)])],
        ['label' => t('stock.accuracy'), 'value' => $accuracy !== null ? format_number($accuracy, 1) . ' %' : '—', 'hint' => t('stock.accuracy_hint')],
        ['label' => t('stock.gap_lines'), 'value' => $gapLines . ' / ' . $counted, 'hint' => ''],
        ['label' => t('stock.gap_value'), 'value' => $signed($gapValue), 'hint' => t('stock.gap_value_hint')],
    ],
    'identity' => array_map(static fn (string $s): array => [t('inventory_status.' . $s), (string) ($counts[$s] ?? 0)], ['draft', 'submitted', 'approved', 'rejected', 'cancelled']),
    'sections' => [
        [
            'title' => t('stock.inv_by_site'),
            'headers' => [t('fields.site_id'), t('stock.inventories'), t('stock.counted'), t('stock.gaps'), t('stock.accuracy_pct'), t('stock.gap_value'), t('stock.last_count')],
            'formats' => [null, 'int', 'int', 'int', 'qty', 'money', 'date'],
            'rows' => array_values($bySite),
            'widths' => [30, 14, 14, 12, 14, 18, 16], 'pdf_widths' => ['*', 60, 60, 50, 60, 80, 70], 'totals' => [1, 2, 3, 5],
        ],
        [
            'title' => t('stock.inv_list'),
            'headers' => [t('fields.reference'), t('fields.site_id'), t('fields.counted_on'), t('stock.opened_by'), t('stock.lines'), t('stock.counted'), t('stock.gaps'), t('stock.gap_value'), t('fields.status')],
            'formats' => [null, null, 'date', null, 'int', 'int', 'int', 'money', null],
            'rows' => array_map(static fn (array $i): array => [$i['reference'], $i['site'], $i['counted_on'], (string) $i['creator'], (int) $i['line_count'], (int) $i['counted_count'], (int) $i['gap_count'],
                (int) $i['gap_count'] > 0 ? round((float) $i['gap_value'], 2) : null, t('inventory_status.' . $i['status'])], $inventories),
            'widths' => [18, 28, 13, 24, 10, 10, 10, 16, 22], 'pdf_widths' => [66, '*', 48, 76, 28, 36, 30, 58, 48], 'totals' => [4, 5, 6, 7], 'landscape' => true,
        ],
    ],
];
$open = ' role="button" tabindex="0" data-report-table="#inv-table"';
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="clipboard-check"></i></span>
        <div><h1><?= e(t('stock.inventories')) ?></h1></div>
    </div>
    <div class="page-header__actions">
        <?php if ($inventories !== []): ?>
            <button type="button" class="btn" data-sheet-export="pdf" data-sheet-source="inv-sheet"><i data-lucide="eye"></i><?= e(t('parts.sheet_pdf')) ?></button>
            <button type="button" class="btn" data-sheet-export="excel" data-sheet-source="inv-sheet"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
        <?php endif; ?>
        <?php if ($sites !== []): ?>
            <button type="button" class="btn btn--primary" data-open="#inventory-new"><i data-lucide="plus"></i><?= e(t('stock.inventory_new')) ?></button>
            <template id="inventory-new">
                <form method="post" action="<?= e(url('/stock/inventories')) ?>" class="dialog-form">
                    <?= csrf_field() ?>
                    <h3 class="dialog-title"><?= e(t('stock.inventory_new')) ?></h3>
                    <?= $view->partial('partials/field', ['name' => 'site_id', 'labelKey' => 'fields.site_id', 'type' => 'select', 'required' => true,
                        'value' => old('site_id', count($sites) === 1 ? $sites[0]['id'] : null), 'options' => (count($sites) === 1 ? [] : ['' => '—']) + array_column($sites, 'name', 'id')]) ?>
                    <?= $view->partial('partials/field', ['name' => 'counted_on', 'labelKey' => 'fields.counted_on', 'type' => 'date',
                        'value' => old('counted_on', date('Y-m-d')), 'attrs' => ['max' => date('Y-m-d')]]) ?>
                    <?= $view->partial('partials/field', ['name' => 'note', 'labelKey' => 'fields.note', 'type' => 'text', 'value' => old('note'), 'attrs' => ['maxlength' => 255]]) ?>
                    <p class="muted small"><?= e(t('stock.inventories_subtitle')) ?></p>
                </form>
            </template>
        <?php endif; ?>
    </div>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'inventories']) ?>

<?php if ($inventories === []): ?>
    <section class="card"><div class="empty-state"><i data-lucide="clipboard-check"></i><p><?= e(t('stock.inventories_none')) ?></p></div></section>
<?php else: ?>
    <script type="application/json" id="inv-rep"><?= json_for_html($report) ?></script>
    <script type="application/json" id="inv-sheet"><?= json_for_html($sheet) ?></script>
    <section class="tr-exec">
        <ol class="tr-flow" aria-label="<?= e(t('stock.progress')) ?>">
            <?php foreach ($flow as $key => $icon): ?>
                <?php $n = (int) ($counts[$key] ?? 0); ?>
                <li class="tr-flow__step<?= $n === 0 ? ' is-empty' : '' ?><?= $key === 'approved' ? ' is-done' : '' ?>"<?= $n > 0 ? $open . ' data-report-rows="status=' . e($key) . '" data-report-title="' . e(t('inventory_status.' . $key)) . '" data-report-icon="' . e($icon) . '"' : '' ?>>
                    <span class="tr-flow__icon"><i data-lucide="<?= e($icon) ?>"></i></span>
                    <span class="tr-flow__body">
                        <span class="tr-flow__label"><?= e(t('inventory_status.' . $key)) ?></span>
                        <strong><?= e($n) ?></strong>
                    </span>
                </li>
            <?php endforeach; ?>
        </ol>
        <div class="tr-figures">
            <div class="tr-figure<?= $accuracy !== null && $accuracy < 85 ? ' is-bad' : '' ?>"<?= $accuracy !== null ? $open . ' data-report-rows="status=approved" data-report-title="' . e(t('stock.accuracy')) . '" data-report-icon="target"' : '' ?>>
                <span title="<?= e(t('stock.accuracy_hint')) ?>"><?= e(t('stock.accuracy')) ?></span><strong><?= $accuracy !== null ? e(format_number($accuracy, 1)) . ' %' : '—' ?></strong>
            </div>
            <div class="tr-figure"<?= $gapLines > 0 ? $open . ' data-report-rows="gap=1" data-report-title="' . e(t('stock.gap_lines')) . '" data-report-icon="triangle-alert"' : '' ?>>
                <span><?= e(t('stock.gap_lines')) ?></span><strong><?= e($gapLines) ?> <small>/ <?= e($counted) ?></small></strong>
            </div>
            <div class="tr-figure<?= $gapValue < -0.005 ? ' is-bad' : '' ?>"<?= $gapLines > 0 ? $open . ' data-report-rows="gap=1" data-report-title="' . e(t('stock.gap_value')) . '" data-report-icon="scale"' : '' ?>>
                <span title="<?= e(t('stock.gap_value_hint')) ?>"><?= e(t('stock.gap_value')) ?></span><strong><?= $gapLines > 0 ? e($signed($gapValue)) : '—' ?></strong>
            </div>
        </div>
    </section>

    <section class="card po-card">
        <div class="card__title ref-head">
            <nav class="chips po-chips" aria-label="<?= e(t('fields.status')) ?>" data-status-filter="#inv-table">
                <a class="chip-btn" data-value="" aria-pressed="true" href="<?= e(url('/stock/inventories')) ?>"><?= e(t('common.all')) ?> <b><?= e(count($inventories)) ?></b></a>
                <?php foreach (['draft', 'submitted', 'approved', 'rejected', 'cancelled'] as $s): ?>
                    <?php if (($counts[$s] ?? 0) > 0): ?>
                        <a class="chip-btn" data-value="<?= e($s) ?>" aria-pressed="false" href="<?= e(url('/stock/inventories')) ?>"><?= e(t('inventory_status.' . $s)) ?> <b><?= e((int) $counts[$s]) ?></b></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
        </div>
        <div class="table-wrap">
            <table class="table table--compact" id="inv-table">
                <thead>
                    <tr>
                        <th><?= e(t('fields.reference')) ?></th>
                        <th><?= e(t('fields.site_id')) ?></th>
                        <th><?= e(t('fields.counted_on')) ?></th>
                        <th><?= e(t('stock.opened_by')) ?></th>
                        <th class="num"><?= e(t('stock.counted')) ?></th>
                        <th class="num"><?= e(t('stock.gaps')) ?></th>
                        <th class="num"><?= e(t('stock.accuracy')) ?></th>
                        <th class="num"><?= e(t('stock.gap_value')) ?></th>
                        <th><?= e(t('fields.status')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inventories as $n => $inv): ?>
                        <?php
                        $gaps = (int) $inv['gap_count'];
                        $at = $step[$inv['status']] ?? 0;
                        $pct = $rate($inv);
                        ?>
                        <tr class="row-peek" tabindex="0" data-report-row="inv-rep" data-index="<?= e($n) ?>" data-status="<?= e($inv['status']) ?>" data-gap="<?= $gaps > 0 ? '1' : '0' ?>" data-href="<?= e(url('/stock/inventories/' . $inv['id'])) ?>">
                            <td class="nowrap"><a href="<?= e(url('/stock/inventories/' . $inv['id'])) ?>"><strong><?= e($inv['reference']) ?></strong></a></td>
                            <td><?= e($inv['site']) ?></td>
                            <td class="nowrap" data-order="<?= e($inv['counted_on']) ?>"><?= e(format_date($inv['counted_on'])) ?></td>
                            <td><?= e($inv['creator']) ?></td>
                            <td class="num nowrap" data-order="<?= e((int) $inv['counted_count']) ?>"><?= e($inv['counted_count']) ?> <span class="muted small">/ <?= e($inv['line_count']) ?></span></td>
                            <td class="num<?= $gaps > 0 ? ' tr-late' : '' ?>"><?= $gaps > 0 ? e($gaps) : '<span class="muted">—</span>' ?></td>
                            <td class="num nowrap" data-order="<?= e($pct ?? -1) ?>">
                                <?php if ($pct !== null): ?>
                                    <span class="stk-level"><span><?= e(format_number($pct, 1)) ?> %</span><span class="stk-gauge stk-gauge--<?= $pct >= 95 ? 'good' : ($pct >= 85 ? 'warn' : 'bad') ?>"><span style="width: <?= e((int) round($pct)) ?>%"></span></span></span>
                                <?php else: ?><span class="muted">—</span><?php endif; ?>
                            </td>
                            <td class="num nowrap<?= $gaps > 0 && (float) $inv['gap_value'] < -0.005 ? ' tr-late' : '' ?>" data-order="<?= e((float) $inv['gap_value']) ?>"><?= $gaps > 0 ? e($signed((float) $inv['gap_value'])) : '<span class="muted">—</span>' ?></td>
                            <td class="nowrap" data-order="<?= e($at) ?>">
                                <span class="tr-progress<?= $at === 0 ? ' is-stopped' : ($at === 3 ? ' is-done' : '') ?>" aria-hidden="true"><?php for ($k = 1; $k <= 3; $k++): ?><i<?= $k <= $at ? ' class="on"' : '' ?>></i><?php endfor; ?></span>
                                <span class="tr-progress__label"><?= e(t('inventory_status.' . $inv['status'])) ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
