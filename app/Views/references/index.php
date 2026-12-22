<?php
/**
 * Référentiels communs : un onglet par référentiel. Toute la liste est dans la page : filtre actif / inactif sans
 * rechargement, recherche et tri côté client au-delà de 15 lignes, export Excel / PDF, fiche courte au clic sur une ligne.
 * @var string $type  @var array $def  @var array $list  @var string $search  @var int|null $siteId  @var array $sites
 * @var array<int, array{orders: int, last_order: ?string}>|null $activity commandes par fournisseur ; null hors fournisseurs ou sans droit sur les achats
 */
use App\Domain\ReferenceCatalog;

$canManage = $currentUser->can('reference.manage');
$rows = $list['rows'];
$label = t(ReferenceCatalog::labelKey($type));
$active = count(array_filter($rows, static fn (array $r): bool => (int) $r['is_active'] === 1));
$inactive = count($rows) - $active;
$withOrders = $activity !== null;
// Texte d'un champ, pour la fiche et les exports.
$text = static function (array $row, string $name, array $field): string {
    $value = $row[$name] ?? null;
    return match ($field[0]) {
        'bool' => t((int) $value === 1 ? 'common.yes' : 'common.no'),
        'site', 'ref' => (string) ($row[$name . '_label'] ?? ''),
        'select' => $value === null ? '' : t($field[2]['label'] . '.' . $value),
        'date' => $value === null ? '' : format_date($value),
        default => (string) $value,
    };
};
// Colonnes affichées : le contact et son téléphone partagent une colonne, le RCCM passe sous le n° impôt.
$columns = array_values(array_diff($def['list'], ['code', 'name', 'is_active', 'phone']));
// Une colonne que personne n'a renseignée n'est pas affichée (elle reste dans la fiche et les exports).
$columns = array_values(array_filter($columns, static fn (string $n): bool => array_filter(array_column($rows, $n), static fn ($v): bool => $v !== null && $v !== '' && $v !== 0 && $v !== '0') !== []));
$headers = array_map(static fn (string $n): string => t('fields.' . $n), array_keys($def['fields']));
$report = [
    'title' => $label, 'subtitle' => '', 'icon' => $def['icon'],
    'headers' => array_merge($headers, $withOrders ? [t('risk.orders'), t('reference.last_order')] : []),
    'types' => array_merge(array_fill(0, count($headers), 'text'), $withOrders ? ['num', 'text'] : []),
    'rows' => [], 'links' => [], 'linkLabel' => t('common.edit'),
];
foreach ($rows as $row) {
    $line = [];
    foreach ($def['fields'] as $name => $field) {
        $line[] = $text($row, $name, $field);
    }
    if ($withOrders) {
        $line[] = (int) ($activity[(int) $row['id']]['orders'] ?? 0);
        $line[] = isset($activity[(int) $row['id']]['last_order']) ? format_date($activity[(int) $row['id']]['last_order']) : '';
    }
    $report['rows'][] = $line;
    $report['links'][] = $canManage ? url("/references/$type/{$row['id']}/edit") : null;
}
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="library"></i></span>
        <div><h1><?= e(t('nav.references')) ?></h1></div>
    </div>
    <?php if ($canManage): ?>
        <div class="page-header__actions">
            <a class="btn" href="<?= e(url("/references/$type/import")) ?>"><i data-lucide="file-up"></i><?= e(t('reference.import')) ?></a>
            <a class="btn btn--primary" href="<?= e(url("/references/$type/create", $siteId ? ['site_id' => $siteId] : [])) ?>"><i data-lucide="plus"></i><?= e(t('reference.new')) ?></a>
        </div>
    <?php endif; ?>
</div>

<nav class="chips" aria-label="<?= e(t('nav.references')) ?>">
    <?php foreach (ReferenceCatalog::types() as $other): ?>
        <a class="chip-btn" aria-pressed="<?= $other === $type ? 'true' : 'false' ?>" href="<?= e(url("/references/$other")) ?>"><?= e(t(ReferenceCatalog::labelKey($other))) ?></a>
    <?php endforeach; ?>
</nav>

<section class="card po-card">
    <div class="card__title ref-head">
        <h2><?= e($label) ?> <span class="chip"><?= e(count($rows)) ?></span></h2>
        <?php if ($active > 0 && $inactive > 0): ?>
            <nav class="chips po-chips" aria-label="<?= e(t('fields.status')) ?>" data-status-filter="#ref-table">
                <a class="chip-btn" data-value="" aria-pressed="true" href="#"><?= e(t('common.all')) ?></a>
                <a class="chip-btn" data-value="active" aria-pressed="false" href="#"><?= e(t('reference.active')) ?> <b><?= e($active) ?></b></a>
                <a class="chip-btn" data-value="inactive" aria-pressed="false" href="#"><?= e(t('common.inactive')) ?> <b><?= e($inactive) ?></b></a>
            </nav>
        <?php endif; ?>
        <div class="risk-tools ref-tools">
            <?php if ($def['site_scoped'] && count($sites) > 1): ?>
                <form method="get" action="<?= e(url("/references/$type")) ?>">
                    <select name="site_id" class="input input--sm" data-autosubmit aria-label="<?= e(t('fields.site_id')) ?>">
                        <option value=""><?= e(t('common.all_sites')) ?></option>
                        <?php foreach ($sites as $site): ?>
                            <option value="<?= e($site['id']) ?>"<?= (int) $site['id'] === (int) $siteId ? ' selected' : '' ?>><?= e($site['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
            <?php if ($rows !== []): ?>
                <button type="button" class="btn btn--sm" data-static-export="excel" data-export-source="ref-rep"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
                <button type="button" class="btn btn--sm" data-static-export="pdf" data-export-source="ref-rep"><i data-lucide="file-text"></i><?= e(t('common.export_pdf')) ?></button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($rows === []): ?>
        <div class="empty-state">
            <i data-lucide="<?= e($def['icon']) ?>"></i>
            <p><?= e(t('reference.none')) ?></p>
        </div>
    <?php else: ?>
        <script type="application/json" id="ref-rep"><?= json_encode($report, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        <div class="table-wrap">
            <table class="table table--compact" id="ref-table" data-reference-table="<?= e($type) ?>">
                <thead>
                    <tr>
                        <th><?= e(t('fields.code')) ?></th>
                        <th><?= e(t('fields.name')) ?></th>
                        <?php foreach ($columns as $name): ?><th><?= e(t($name === 'contact_name' ? 'reference.contact' : 'fields.' . $name)) ?></th><?php endforeach; ?>
                        <?php if ($withOrders): ?><th class="num"><?= e(t('risk.orders')) ?></th><?php endif; ?>
                        <th><?= e(t('fields.status')) ?></th>
                        <?php if ($canManage): ?><th></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $i => $row): ?>
                        <?php $on = (int) $row['is_active'] === 1; $orders = $activity[(int) $row['id']] ?? null; ?>
                        <tr class="row-peek" tabindex="0" data-report-row="ref-rep" data-index="<?= e($i) ?>" data-status="<?= $on ? 'active' : 'inactive' ?>">
                            <td class="nowrap"><strong><?= e($row['code']) ?></strong></td>
                            <td><?= e($row['name']) ?></td>
                            <?php foreach ($columns as $name): ?>
                                <td>
                                    <?php if ($name === 'contact_name'): ?>
                                        <?= e($row['contact_name']) ?>
                                        <?php $reach = array_filter([$row['phone'] ?? null, $row['email'] ?? null]); ?>
                                        <?php if ($reach !== []): ?><br><span class="muted small"><?= e(implode(' · ', $reach)) ?></span><?php endif; ?>
                                    <?php elseif ($name === 'tax_id'): ?>
                                        <?= e($row['tax_id']) ?>
                                        <?php if (($row['rccm'] ?? '') !== ''): ?><br><span class="muted small"><?= e(t('fields.rccm')) ?> <?= e($row['rccm']) ?></span><?php endif; ?>
                                    <?php elseif ($def['fields'][$name][0] === 'bool'): ?>
                                        <?php if ((int) $row[$name] === 1): ?><span class="chip"><?= e(t('common.yes')) ?></span><?php endif; ?>
                                    <?php else: ?>
                                        <?= e($text($row, $name, $def['fields'][$name])) ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <?php if ($withOrders): ?>
                                <td class="num nowrap" data-order="<?= e($orders['orders'] ?? 0) ?>">
                                    <?php if ($orders !== null): ?><strong><?= e($orders['orders']) ?></strong><br><span class="muted small"><?= e(format_date($orders['last_order'])) ?></span><?php else: ?><span class="muted">—</span><?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td><span class="badge badge--<?= $on ? 'available' : 'neutral' ?>"><?= e(t($on ? 'reference.active' : 'common.inactive')) ?></span></td>
                            <?php if ($canManage): ?>
                                <td class="num"><a class="icon-btn" href="<?= e(url("/references/$type/{$row['id']}/edit")) ?>" title="<?= e(t('common.edit')) ?>" aria-label="<?= e(t('common.edit')) ?>"><i data-lucide="pencil"></i></a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
