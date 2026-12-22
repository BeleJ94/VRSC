<?php
/**
 * Transferts intermagasins, vue de pilotage : flux en quatre étapes (volume, plus ancien dossier), chiffres clés
 * (valeur en transit, délai moyen, écarts), puis la liste complète — filtre par statut sans rechargement, export,
 * fiche courte au clic. Chaque chiffre ouvre son détail en fenêtre.
 * @var array $transfers  tous les transferts du périmètre  @var string|null $status  statut présélectionné  @var bool $canRequest
 */
$flow = ['requested' => 'stamp', 'authorized' => 'package-check', 'shipped' => 'truck', 'received' => 'check-check'];
$step = ['requested' => 1, 'authorized' => 2, 'shipped' => 3, 'received' => 4];
$lateAfter = 7; // jours : au-delà, un transfert non réceptionné est signalé
$counts = array_count_values(array_column($transfers, 'status'));
$oldest = [];
$transitValue = 0.0;
$leads = [];
$gaps = 0;
foreach ($transfers as $tr) {
    $s = $tr['status'];
    if (isset($step[$s]) && $s !== 'received') {
        $oldest[$s] = max($oldest[$s] ?? 0, (int) $tr['age_days']);
    }
    if ($s === 'shipped') {
        $transitValue += (float) $tr['value'];
    }
    if ($s === 'received') {
        $leads[] = (int) $tr['age_days'];
        $gaps += (int) $tr['has_discrepancy'] === 1 ? 1 : 0;
    }
}
$received = (int) ($counts['received'] ?? 0);
$lead = $leads === [] ? null : array_sum($leads) / count($leads);
$report = [
    'id' => 'tr-rep', 'title' => t('stock.transfers'), 'subtitle' => '', 'icon' => 'arrow-left-right', 'linkLabel' => t('stock.transfer_open'),
    'headers' => [t('stock.voucher'), t('stock.from_site'), t('stock.to_site'), t('fields.reason'), t('stock.lines'), t('js.stock.value'), t('approvals.requester'), t('stock.requested_on'), t('stock.age'), t('fields.status'), t('stock.discrepancy')],
    'types' => ['text', 'text', 'text', 'text', 'num', 'money', 'text', 'text', 'text', 'text', 'text'],
    'rows' => array_map(static fn (array $tr): array => [$tr['reference'], $tr['from_site'], $tr['to_site'], (string) $tr['reason'], (int) $tr['line_count'], round((float) $tr['value'], 2), (string) $tr['requester'],
        format_date($tr['requested_at'], true), t('stock.days', ['n' => (int) $tr['age_days']]), t('transfer_status.' . $tr['status']), (int) $tr['has_discrepancy'] === 1 ? t('common.yes') : ''], $transfers),
    'links' => array_map(static fn (array $tr): string => url('/stock/transfers/' . $tr['id']), $transfers),
];
$open = ' role="button" tabindex="0" data-report-table="#tr-table"';
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="arrow-left-right"></i></span>
        <div><h1><?= e(t('stock.transfers')) ?></h1></div>
    </div>
    <?php if ($canRequest): ?>
        <div class="page-header__actions">
            <a class="btn btn--primary" href="<?= e(url('/stock/transfers/create')) ?>"><i data-lucide="plus"></i><?= e(t('stock.transfer_new')) ?></a>
        </div>
    <?php endif; ?>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'transfers']) ?>

<?php if ($transfers === []): ?>
    <section class="card"><div class="empty-state"><i data-lucide="arrow-left-right"></i><p><?= e(t('stock.transfers_none')) ?></p></div></section>
<?php else: ?>
    <script type="application/json" id="tr-rep"><?= json_for_html($report) ?></script>
    <section class="tr-exec">
        <ol class="tr-flow" aria-label="<?= e(t('stock.transfer_flow')) ?>">
            <?php foreach ($flow as $key => $icon): ?>
                <?php $n = (int) ($counts[$key] ?? 0); $age = $oldest[$key] ?? null; $late = $age !== null && $age > $lateAfter; ?>
                <li class="tr-flow__step<?= $n === 0 ? ' is-empty' : '' ?><?= $late ? ' is-late' : '' ?><?= $key === 'received' ? ' is-done' : '' ?>"<?= $n > 0 ? $open . ' data-report-rows="status=' . e($key) . '" data-report-title="' . e(t('transfer_status.' . $key)) . '" data-report-icon="' . e($icon) . '"' : '' ?>>
                    <span class="tr-flow__icon"><i data-lucide="<?= e($icon) ?>"></i></span>
                    <span class="tr-flow__body">
                        <span class="tr-flow__label"><?= e(t('transfer_flow.' . $key)) ?></span>
                        <strong><?= e($n) ?></strong>
                        <?php if ($age !== null): ?><em><?= e(t('stock.oldest', ['n' => $age])) ?></em><?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ol>
        <div class="tr-figures">
            <div class="tr-figure"<?= $transitValue > 0 ? $open . ' data-report-rows="status=shipped" data-report-title="' . e(t('stock.transit_value')) . '" data-report-icon="truck"' : '' ?>>
                <span><?= e(t('stock.transit_value')) ?></span><strong><?= $transitValue > 0 ? e(format_money($transitValue)) : '—' ?></strong>
            </div>
            <div class="tr-figure"<?= $lead !== null ? $open . ' data-report-rows="status=received" data-report-title="' . e(t('stock.lead_time')) . '" data-report-icon="timer"' : '' ?>>
                <span title="<?= e(t('stock.lead_time_hint')) ?>"><?= e(t('stock.lead_time')) ?></span><strong><?= $lead !== null ? e(t('stock.days', ['n' => format_number($lead, 1)])) : '—' ?></strong>
            </div>
            <div class="tr-figure<?= $gaps > 0 ? ' is-bad' : '' ?>"<?= $gaps > 0 ? $open . ' data-report-rows="gap=1" data-report-title="' . e(t('stock.discrepancy')) . '" data-report-icon="triangle-alert"' : '' ?>>
                <span><?= e(t('stock.reception_gaps')) ?></span><strong><?= e($gaps) ?><?php if ($received > 0): ?> <small>/ <?= e($received) ?></small><?php endif; ?></strong>
            </div>
        </div>
    </section>

    <section class="card po-card">
        <div class="card__title ref-head">
            <nav class="chips po-chips" aria-label="<?= e(t('fields.status')) ?>" data-status-filter="#tr-table" data-current="<?= e($status ?? '') ?>">
                <a class="chip-btn" data-value="" aria-pressed="<?= $status === null ? 'true' : 'false' ?>" href="<?= e(url('/stock/transfers')) ?>"><?= e(t('common.all')) ?> <b><?= e(count($transfers)) ?></b></a>
                <?php foreach (\App\Controllers\StockTransferController::STATUSES as $s): ?>
                    <?php if (($counts[$s] ?? 0) > 0 || $status === $s): ?>
                        <a class="chip-btn" data-value="<?= e($s) ?>" aria-pressed="<?= $status === $s ? 'true' : 'false' ?>" href="<?= e(url('/stock/transfers', ['status' => $s])) ?>"><?= e(t('transfer_status.' . $s)) ?> <b><?= e((int) ($counts[$s] ?? 0)) ?></b></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
            <div class="risk-tools ref-tools">
                <button type="button" class="btn btn--sm" data-static-export="excel" data-export-source="tr-rep"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
                <button type="button" class="btn btn--sm" data-static-export="pdf" data-export-source="tr-rep"><i data-lucide="file-text"></i><?= e(t('common.export_pdf')) ?></button>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table table--compact" id="tr-table">
                <thead>
                    <tr>
                        <th><?= e(t('stock.voucher')) ?></th>
                        <th><?= e(t('stock.route')) ?></th>
                        <th><?= e(t('fields.reason')) ?></th>
                        <th><?= e(t('approvals.requester')) ?></th>
                        <th class="num"><?= e(t('js.stock.value')) ?></th>
                        <th class="num"><?= e(t('stock.age')) ?></th>
                        <th><?= e(t('stock.progress')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($transfers as $i => $tr): ?>
                        <?php
                        $gap = (int) $tr['has_discrepancy'] === 1;
                        $at = $step[$tr['status']] ?? 0;
                        $lateRow = $at > 0 && $at < 4 && (int) $tr['age_days'] > $lateAfter;
                        ?>
                        <tr class="row-peek" tabindex="0" data-report-row="tr-rep" data-index="<?= e($i) ?>" data-status="<?= e($tr['status']) ?>" data-gap="<?= $gap ? '1' : '0' ?>" data-href="<?= e(url('/stock/transfers/' . $tr['id'])) ?>">
                            <td class="nowrap"><a href="<?= e(url('/stock/transfers/' . $tr['id'])) ?>"><strong><?= e($tr['reference']) ?></strong></a> <span class="muted small"><?= e(t('stock.line_count', ['count' => $tr['line_count']])) ?></span></td>
                            <td class="nowrap"><?= e($tr['from_site']) ?> <span class="muted">→</span> <?= e($tr['to_site']) ?></td>
                            <td class="tr-reason" title="<?= e($tr['reason']) ?>"><?= e($tr['reason']) ?></td>
                            <td class="nowrap" data-order="<?= e($tr['requested_at']) ?>"><?= e($tr['requester']) ?> <span class="muted small"><?= e(format_date($tr['requested_at'])) ?></span></td>
                            <td class="num nowrap" data-order="<?= e((float) $tr['value']) ?>"><?= (float) $tr['value'] > 0 ? e(format_money($tr['value'])) : '<span class="muted">—</span>' ?></td>
                            <td class="num nowrap<?= $lateRow ? ' tr-late' : '' ?>" data-order="<?= e((int) $tr['age_days']) ?>"><?= e(t('stock.days', ['n' => (int) $tr['age_days']])) ?></td>
                            <td class="nowrap" data-order="<?= e($at) ?>">
                                <span class="tr-progress<?= $at === 0 ? ' is-stopped' : ($at === 4 ? ' is-done' : '') ?>" aria-hidden="true"><?php for ($k = 1; $k <= 4; $k++): ?><i<?= $k <= $at ? ' class="on"' : '' ?>></i><?php endfor; ?></span>
                                <span class="tr-progress__label"><?= e(t('transfer_status.' . $tr['status'])) ?></span>
                                <?php if ($gap): ?><span class="badge badge--breakdown"><?= e(t('stock.discrepancy')) ?></span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
