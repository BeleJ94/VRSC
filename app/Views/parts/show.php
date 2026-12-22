<?php
/**
 * Fiche d'un article : chiffres clés (clic = détail en fenêtre), stock par magasin avec jauge de niveau,
 * puis une carte à onglets (mouvements, remplacements, consommation, compatibilité). Les mouvements et réglages
 * s'enregistrent sans rechargement (voir [data-ajax-page] dans app.js).
 * @var array $sheet  description de la fiche pour l'export PDF / Excel
 * @var array $part  @var array $stocks  @var array $movements  @var array $compatible  @var array $consumption  @var array $replacements
 */
$typeIcons = ['part' => 'cog', 'tyre' => 'circle-dot', 'lubricant' => 'droplet', 'filter' => 'filter', 'consumable' => 'box', 'fuel' => 'fuel'];
$unit = $part['unit'];
$held = array_values(array_filter($stocks, static fn (array $s): bool => (float) $s['quantity'] > 0 || (float) $s['min_quantity'] > 0));
$total = array_sum(array_map(static fn (array $s): float => (float) $s['quantity'], $stocks));
$value = array_sum(array_map(static fn (array $s): float => (float) $s['quantity'] * (float) ($s['avg_cost'] ?? $part['unit_cost']), $stocks));
$isLow = static fn (array $s): bool => (float) $s['min_quantity'] > 0 && (float) $s['quantity'] < (float) $s['min_quantity'];
$lowCount = count(array_filter($stocks, $isLow));
$used = array_sum(array_map(static fn (array $c): float => (float) $c['quantity'], $consumption));
$usedMax = $consumption === [] ? 0.0 : max(array_map(static fn (array $c): float => (float) $c['quantity'], $consumption));
$last = $movements[0] ?? null;
$canMove = $currentUser->can('stock.move');
$sizes = ['moves' => count($movements), 'replacements' => count($replacements), 'consumption' => count($consumption), 'compat' => count($compatible)];
$btn = ' role="button" tabindex="0"';
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="<?= e($typeIcons[$part['part_type']] ?? 'package') ?>"></i></span>
        <div>
            <h1><?= e($part['reference']) ?> · <?= e($part['name']) ?></h1>
            <div class="page-title__meta">
                <span class="chip"><?= e(t('part_type.' . $part['part_type'])) ?></span>
                <?php if ((int) $part['is_wear_part']): ?><span class="chip chip--warn"><?= e(t('fields.is_wear_part')) ?></span><?php endif; ?>
                <?php if ($part['manufacturer']): ?><span><?= e($part['manufacturer']) ?><?= $part['manufacturer_ref'] ? ' · ' . e($part['manufacturer_ref']) : '' ?></span><?php endif; ?>
                <span><?= e(format_money($part['unit_cost'])) ?> / <?= e($unit) ?></span>
                <?php if ($part['expected_life_hours'] || $part['expected_life_km']): ?><span><i data-lucide="activity"></i><?= e(t('parts.life_value', ['value' => trim(($part['expected_life_hours'] ? format_number($part['expected_life_hours']) . ' h ' : '') . ($part['expected_life_km'] ? format_number($part['expected_life_km']) . ' km' : ''))])) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <button type="button" class="btn" data-sheet-export="pdf" data-sheet-source="part-sheet"><i data-lucide="eye"></i><?= e(t('parts.sheet_pdf')) ?></button>
        <button type="button" class="btn" data-sheet-export="excel" data-sheet-source="part-sheet"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
        <?php if ($currentUser->can('stock.transfer')): ?>
            <a class="btn" href="<?= e(url('/stock/transfers/create', ['part_id' => $part['id']])) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('stock.transfer_new')) ?></a>
        <?php endif; ?>
        <?php if ($currentUser->can('parts.manage')): ?>
            <a class="btn" href="<?= e(url('/parts/' . $part['id'] . '/edit')) ?>"><i data-lucide="pencil"></i><?= e(t('common.edit')) ?></a>
        <?php endif; ?>
    </div>
</div>
<div data-ajax-page hidden></div>
<script type="application/json" id="part-sheet"><?= json_for_html($sheet) ?></script>

<div class="risk-strip stk-strip">
    <div class="edb-stat<?= $total > 0 ? '' : ' edb-stat--bad' ?>" data-report-table="#part-stocks" data-report-icon="warehouse"<?= $btn ?>>
        <span><?= e(t('parts.kpi_stock')) ?></span><strong><?= e(format_qty($total)) ?> <?= e($unit) ?></strong><em><?= e(t('js.stock.sites', ['n' => count($held)])) ?></em>
    </div>
    <div class="edb-stat<?= $value > 0 ? '' : ' edb-stat--off' ?>" data-report-table="#part-stocks" data-report-icon="warehouse"<?= $btn ?>>
        <span><?= e(t('js.stock.value')) ?></span><strong><?= $value > 0 ? e(format_money($value)) : '—' ?></strong>
    </div>
    <div class="edb-stat<?= $lowCount > 0 ? ' edb-stat--bad' : ' edb-stat--off' ?>" data-report-table="#part-stocks" data-report-rows="low=1" data-report-icon="package-minus"<?= $btn ?>>
        <span><?= e(t('stock_level.low')) ?></span><strong><?= $lowCount > 0 ? e($lowCount) : '—' ?></strong>
    </div>
    <div class="edb-stat<?= $used > 0 ? '' : ' edb-stat--off' ?>" data-report-table="#part-consumption" data-report-icon="trending-down"<?= $btn ?>>
        <span><?= e(t('parts.kpi_used_90')) ?></span><strong><?= $used > 0 ? e(format_qty($used)) . ' ' . e($unit) : '—' ?></strong>
    </div>
    <div class="edb-stat<?= $replacements !== [] ? '' : ' edb-stat--off' ?>" data-report-table="#part-replacements" data-report-icon="wrench"<?= $btn ?>>
        <span><?= e(t('parts.kpi_replacements')) ?></span><strong><?= $replacements !== [] ? e(count($replacements)) : '—' ?></strong>
    </div>
    <div class="edb-stat<?= $last !== null ? '' : ' edb-stat--off' ?>" data-report-table="#part-moves" data-report-icon="arrow-down-up"<?= $btn ?>>
        <span><?= e(t('parts.kpi_last_move')) ?></span><strong><?= $last !== null ? e(format_date($last['created_at'])) : '—' ?></strong>
        <?php if ($last !== null): ?><em><?= e(t('movement.' . $last['type'])) ?></em><?php endif; ?>
    </div>
</div>

<section class="card po-card">
    <div class="card__title"><h2><?= e(t('parts.stock_by_site')) ?></h2></div>
    <div class="table-wrap"><table class="table table--compact" id="part-stocks" data-no-dt>
        <thead><tr><th><?= e(t('fields.site_id')) ?></th><th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('parts.thresholds')) ?></th><th><?= e(t('fields.location')) ?></th><th class="num"><?= e(t('parts.avg_cost')) ?></th><?php if ($canMove): ?><th></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($stocks as $s): ?>
            <?php
            $qty = (float) $s['quantity'];
            $min = (float) $s['min_quantity'];
            $max = (float) $s['max_quantity'];
            $low = $isLow($s);
            $over = $max > 0 && $qty > $max;
            $tone = $low || ($qty <= 0 && $min > 0) ? 'bad' : ($over ? 'warn' : 'good');
            $scale = max($qty, $max > 0 ? $max : $min * 2, 1);
            ?>
            <tr data-low="<?= $low ? '1' : '0' ?>">
                <td><?= e($s['site']) ?></td>
                <td class="num">
                    <span class="stk-level">
                        <span><strong><?= e(format_qty($qty)) ?></strong> <?= e($unit) ?><?= $low ? ' <span class="sr-only">' . e(t('parts.below_min')) . '</span>' : '' ?></span>
                        <?php if ($min > 0): ?><span class="stk-gauge stk-gauge--<?= e($tone) ?>"><span style="width: <?= e((int) round(min(100, $qty / $scale * 100))) ?>%"></span><i style="left: <?= e((int) round(min(100, $min / $scale * 100))) ?>%"></i></span><?php endif; ?>
                        <?php if ($low || $over): ?><small class="stk-level__note stk-level__note--<?= e($tone) ?>"><?= e(t($low ? 'stock_level.low' : 'stock_level.surplus')) ?></small><?php endif; ?>
                        <?php if ((float) $s['reserved'] > 0): ?><small class="muted"><?= e(t('stock.reserved_short', ['qty' => format_qty($s['reserved'])])) ?></small><?php endif; ?>
                    </span>
                </td>
                <td class="num nowrap"><?= $min > 0 ? e(format_qty($min)) : '—' ?> <span class="muted">/</span> <?= $max > 0 ? e(format_qty($max)) : '—' ?></td>
                <td><?= e($s['location'] ?? '') ?></td>
                <td class="num nowrap"><?= $s['avg_cost'] !== null ? e(format_money($s['avg_cost'])) : '<span class="muted">—</span>' ?></td>
                <?php if ($canMove): ?>
                    <td class="num nowrap">
                        <?php if ($currentUser->canAt('stock.move', (int) $s['site_id'])): ?>
                            <span class="part-actions">
                                <button type="button" class="btn btn--sm" data-open="#move-<?= e($s['site_id']) ?>"><i data-lucide="arrow-down-up"></i><?= e(t('parts.move')) ?></button>
                                <button type="button" class="icon-btn" data-open="#settings-<?= e($s['site_id']) ?>" title="<?= e(t('parts.settings')) ?>" aria-label="<?= e(t('parts.settings')) ?>"><i data-lucide="settings-2"></i></button>
                            </span>
                            <template id="move-<?= e($s['site_id']) ?>">
                                <form method="post" action="<?= e(url('/parts/' . $part['id'] . '/movements')) ?>" class="grid" style="text-align:left">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="site_id" value="<?= e($s['site_id']) ?>">
                                    <p><strong><?= e($s['site']) ?></strong> — <?= e(t('parts.current_stock')) ?> : <?= e(format_qty($s['quantity'])) ?> <?= e($part['unit']) ?></p>
                                    <div class="field">
                                        <label for="mv-type-<?= e($s['site_id']) ?>"><?= e(t('fields.type')) ?></label>
                                        <select id="mv-type-<?= e($s['site_id']) ?>" name="type" class="input">
                                            <?php foreach (\App\Services\StockService::MANUAL as $mvType): ?>
                                                <option value="<?= e($mvType) ?>"><?= e(t('movement.' . $mvType)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <span class="hint"><?= e(t('parts.adjust_hint')) ?></span>
                                    </div>
                                    <div class="field">
                                        <label for="mv-qty-<?= e($s['site_id']) ?>"><?= e(t('fields.quantity')) ?></label>
                                        <input id="mv-qty-<?= e($s['site_id']) ?>" name="quantity" type="number" min="0.01" step="0.01" class="input" required>
                                    </div>
                                    <div class="field">
                                        <label for="mv-cost-<?= e($s['site_id']) ?>"><?= e(t('fields.unit_cost')) ?></label>
                                        <input id="mv-cost-<?= e($s['site_id']) ?>" name="unit_cost" type="number" min="0" step="0.0001" class="input">
                                        <span class="hint"><?= e(t('stock.cost_hint')) ?></span>
                                    </div>
                                    <div class="field">
                                        <label for="mv-date-<?= e($s['site_id']) ?>"><?= e(t('fields.moved_on')) ?></label>
                                        <input id="mv-date-<?= e($s['site_id']) ?>" name="moved_on" type="date" class="input" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>">
                                    </div>
                                    <div class="field">
                                        <label for="mv-sup-<?= e($s['site_id']) ?>"><?= e(t('fields.supplier_id')) ?></label>
                                        <select id="mv-sup-<?= e($s['site_id']) ?>" name="supplier_id" class="input">
                                            <option value="">—</option>
                                            <?php foreach ($suppliers as $optId => $optLabel): ?><option value="<?= e($optId) ?>"><?= e($optLabel) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <p class="hint"><?= e(t('stock.beneficiary_hint')) ?></p>
                                    <div class="field">
                                        <label for="mv-eq-<?= e($s['site_id']) ?>"><?= e(t('fields.equipment_id')) ?></label>
                                        <select id="mv-eq-<?= e($s['site_id']) ?>" name="equipment_id" class="input">
                                            <option value="">—</option>
                                            <?php foreach ($beneficiaries['equipment'][(int) $s['site_id']] ?? [] as $optId => $optLabel): ?><option value="<?= e($optId) ?>"><?= e($optLabel) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="mv-prj-<?= e($s['site_id']) ?>"><?= e(t('fields.project_id')) ?></label>
                                        <select id="mv-prj-<?= e($s['site_id']) ?>" name="project_id" class="input">
                                            <option value="">—</option>
                                            <?php foreach ($beneficiaries['projects'][(int) $s['site_id']] ?? [] as $optId => $optLabel): ?><option value="<?= e($optId) ?>"><?= e($optLabel) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="mv-dep-<?= e($s['site_id']) ?>"><?= e(t('fields.department_id')) ?></label>
                                        <select id="mv-dep-<?= e($s['site_id']) ?>" name="department_id" class="input">
                                            <option value="">—</option>
                                            <?php foreach ($departments as $optId => $optLabel): ?><option value="<?= e($optId) ?>"><?= e($optLabel) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label for="mv-comment-<?= e($s['site_id']) ?>"><?= e(t('fields.comment')) ?></label>
                                        <input id="mv-comment-<?= e($s['site_id']) ?>" name="comment" maxlength="255" class="input">
                                    </div>
                                </form>
                            </template>
                            <template id="settings-<?= e($s['site_id']) ?>">
                                <form method="post" action="<?= e(url('/parts/' . $part['id'] . '/settings')) ?>" class="grid" style="text-align:left">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="site_id" value="<?= e($s['site_id']) ?>">
                                    <div class="field">
                                        <label for="st-min-<?= e($s['site_id']) ?>"><?= e(t('fields.min_quantity')) ?></label>
                                        <input id="st-min-<?= e($s['site_id']) ?>" name="min_quantity" type="number" min="0" step="0.01" class="input" value="<?= e((float) $s['min_quantity']) ?>" required>
                                    </div>
                                    <div class="field">
                                        <label for="st-max-<?= e($s['site_id']) ?>"><?= e(t('fields.max_quantity')) ?></label>
                                        <input id="st-max-<?= e($s['site_id']) ?>" name="max_quantity" type="number" min="0" step="0.01" class="input" value="<?= e((float) $s['max_quantity']) ?>">
                                        <span class="muted small"><?= e(t('stock.max_hint', ['factor' => \App\Repositories\StockLedgerRepository::SURPLUS_FACTOR])) ?></span>
                                    </div>
                                    <div class="field">
                                        <label for="st-loc-<?= e($s['site_id']) ?>"><?= e(t('fields.location')) ?></label>
                                        <input id="st-loc-<?= e($s['site_id']) ?>" name="location" maxlength="60" class="input" value="<?= e($s['location'] ?? '') ?>">
                                    </div>
                                </form>
                            </template>
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>

<section class="card po-card" data-panes>
    <div class="card__title">
        <nav class="chips po-chips" aria-label="<?= e(t('parts.history')) ?>">
            <a class="chip-btn" data-value="moves" href="#moves" aria-pressed="true"><?= e(t('parts.tab_moves')) ?> <b><?= e($sizes['moves']) ?></b></a>
            <a class="chip-btn" data-value="replacements" href="#replacements" aria-pressed="false"><?= e(t('parts.tab_replacements')) ?> <b><?= e($sizes['replacements']) ?></b></a>
            <a class="chip-btn" data-value="consumption" href="#consumption" aria-pressed="false"><?= e(t('parts.tab_consumption')) ?> <b><?= e($sizes['consumption']) ?></b></a>
            <a class="chip-btn" data-value="compat" href="#compat" aria-pressed="false"><?= e(t('parts.tab_compat')) ?> <b><?= e($sizes['compat']) ?></b></a>
        </nav>
    </div>

    <div id="moves" data-pane="moves">
        <?php if ($movements === []): ?>
            <p class="empty"><?= e(t('common.none')) ?></p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table--compact" id="part-moves">
                <thead><tr><th><?= e(t('js.date')) ?></th><th><?= e(t('fields.site_id')) ?></th><th><?= e(t('fields.type')) ?></th><th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('parts.stock_after')) ?></th><th><?= e(t('js.stock.document')) ?></th><th><?= e(t('approvals.actor')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($movements as $m): ?>
                    <?php
                    $minus = $m['type'] === 'out' || (float) $m['quantity'] < 0 || (float) ($m['delta'] ?? 0) < 0;
                    // Le commentaire d'un transfert reprend son numéro de bon : on ne l'affiche pas deux fois.
                    $note = (string) ($m['comment'] ?? '');
                    if ($m['document_ref'] && str_starts_with($note, (string) $m['document_ref'])) {
                        $note = ltrim(substr($note, strlen((string) $m['document_ref'])));
                    }
                    ?>
                    <tr<?= $m['work_order_id'] ? ' data-href="' . e(url('/work-orders/' . $m['work_order_id'])) . '"' : '' ?>>
                        <td class="nowrap" data-order="<?= e($m['created_at']) ?>"><?= e(format_date($m['created_at'], true)) ?></td>
                        <td class="nowrap"><?= e($m['site']) ?></td>
                        <td class="nowrap"><?= e(t('movement.' . $m['type'])) ?></td>
                        <td class="num nowrap" data-order="<?= e(($minus ? -1 : 1) * abs((float) $m['quantity'])) ?>"><strong class="stk-qty stk-qty--<?= $minus ? 'out' : 'in' ?>"><?= $minus ? '−' : '+' ?><?= e(format_qty(abs((float) $m['quantity']))) ?></strong></td>
                        <td class="num nowrap"><?= e(format_qty($m['stock_after'])) ?></td>
                        <td class="nowrap">
                            <?php if ($m['work_order_id']): ?><a href="<?= e(url('/work-orders/' . $m['work_order_id'])) ?>"><?= e($m['work_order_reference']) ?></a>
                            <?php elseif ($m['document_ref']): ?><span class="mono"><?= e($m['document_ref']) ?></span><?php endif; ?>
                            <?php if ($note !== '' && !$m['work_order_id']): ?><span class="muted small"><?= e($note) ?></span><?php endif; ?>
                        </td>
                        <td class="small"><?= e($m['user'] ?? 'system') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>

    <div id="replacements" data-pane="replacements" hidden>
        <?php if ($replacements === []): ?>
            <p class="empty"><?= e(t('common.none')) ?></p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table--compact" id="part-replacements">
                <thead><tr><th><?= e(t('js.date')) ?></th><th><?= e(t('fields.equipment_id')) ?></th><th><?= e(t('fields.reference')) ?></th><th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('fields.hour_meter')) ?></th><th class="num"><?= e(t('fields.odometer_km')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($replacements as $r): ?>
                    <tr data-href="<?= e(url('/work-orders/' . $r['work_order_id'])) ?>">
                        <td class="nowrap" data-order="<?= e($r['created_at']) ?>"><?= e(format_date($r['created_at'])) ?></td>
                        <td><a href="<?= e(url('/equipment/' . $r['equipment_id'])) ?>"><?= e($r['equipment_code']) ?></a> <span class="muted small"><?= e($r['site']) ?></span></td>
                        <td><a href="<?= e(url('/work-orders/' . $r['work_order_id'])) ?>"><?= e($r['reference']) ?></a></td>
                        <td class="num"><?= e(format_qty($r['quantity'])) ?></td>
                        <td class="num"><?= $r['hour_meter'] !== null ? e(format_number($r['hour_meter'])) . ' h' : '—' ?></td>
                        <td class="num"><?= $r['odometer_km'] !== null ? e(format_number($r['odometer_km'])) . ' km' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>

    <div id="consumption" data-pane="consumption" hidden>
        <?php if ($consumption === []): ?>
            <p class="empty"><?= e(t('common.none')) ?></p>
        <?php else: ?>
            <div class="table-wrap"><table class="table table--compact" id="part-consumption" data-no-dt>
                <thead><tr><th><?= e(t('fields.site_id')) ?></th><th class="num"><?= e(t('parts.kpi_used_90')) ?></th><th><?= e(t('parts.share')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($consumption as $c): ?>
                    <tr>
                        <td><?= e($c['site']) ?></td>
                        <td class="num nowrap"><strong><?= e(format_qty($c['quantity'])) ?></strong> <?= e($unit) ?></td>
                        <td class="part-share"><div class="meter"><span style="width: <?= e((int) round((float) $c['quantity'] / max($usedMax, 0.01) * 100)) ?>%"></span></div><span class="muted small"><?= e((int) round((float) $c['quantity'] / max($used, 0.01) * 100)) ?> %</span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>

    <div id="compat" data-pane="compat" hidden>
        <?php if ($compatible === []): ?>
            <p class="empty"><?= e(t('parts.no_compat')) ?></p>
        <?php else: ?>
            <div class="tag-cloud">
                <?php foreach ($compatible as $m): ?><span class="tag"><strong><?= e($m['brand']) ?></strong>&nbsp;<?= e($m['name']) ?></span><?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
