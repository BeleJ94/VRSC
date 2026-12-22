<?php
/**
 * État des stocks sur une période mensuelle : bande de chiffres (clic = détail en fenêtre), filtres sur une ligne,
 * tableau réduit à l'essentiel. Chiffres et tableau se mettent à jour sans rechargement (voir [data-stock-summary] dans app.js).
 * @var array $sites  @var list<array{key: string, label: string, value: string, hint: string, tone: string}> $tiles
 * @var array $filters  @var bool $closed  @var array $transit transferts en transit (rapport de la fenêtre de détail)
 */
$levels = \App\Repositories\StockLedgerRepository::LEVELS;
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="warehouse"></i></span>
        <div>
            <h1><?= e(t('nav.stock')) ?> <span class="badge badge--neutral" data-stock-closed<?= $closed ? '' : ' hidden' ?>><?= e(t('stock.period_closed')) ?></span></h1>
        </div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'stock_statement', 'exportTitle' => t('stock.statement') . ' ' . $filters['period']]) ?>
        <?php if ($currentUser->can('stock.transfer')): ?>
            <a class="btn btn--primary" href="<?= e(url('/stock/transfers/create')) ?>"><i data-lucide="arrow-left-right"></i><?= e(t('stock.transfer_new')) ?></a>
        <?php endif; ?>
    </div>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'statement']) ?>

<div class="risk-strip stk-strip" data-stock-summary="<?= e(url('/stock/summary')) ?>">
    <?php foreach ($tiles as $tile): ?>
        <?php
        $open = match (true) {
            in_array($tile['key'], $levels, true) => ' data-set-filter="level" data-value="' . e($tile['key']) . '" aria-pressed="' . ($filters['level'] === $tile['key'] ? 'true' : 'false') . '"',
            $tile['key'] === 'transit' => ' data-report="stk-transit"',
            default => drill('drill_stock_values', '/dashboard/drill/stock-values', $tile['label'], [], null, '{!link}') . ' data-drill-live="stock_statement"',
        };
        ?>
        <button type="button" class="edb-stat<?= $tile['tone'] !== '' ? ' edb-stat--' . e($tile['tone']) : '' ?>" data-stock-tile="<?= e($tile['key']) ?>"<?= $open ?><?= $tile['tone'] === 'off' ? ' disabled' : '' ?>>
            <span><?= e($tile['label']) ?></span>
            <strong><?= e($tile['value']) ?></strong>
            <em<?= $tile['hint'] === '' ? ' hidden' : '' ?>><?= e($tile['hint']) ?></em>
        </button>
    <?php endforeach; ?>
</div>
<script type="application/json" id="stk-transit"><?= json_encode($transit, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<section class="card po-card">
    <form class="filters stk-filters" data-filters-for="stock_statement">
        <div class="field stk-search">
            <label class="sr-only" for="stk-search"><?= e(t('common.search')) ?></label>
            <i data-lucide="search"></i>
            <input id="stk-search" type="search" class="input" placeholder="<?= e(t('stock.search_placeholder')) ?>" autocomplete="off">
        </div>
        <div class="field">
            <label class="sr-only" for="filter-period"><?= e(t('fields.period')) ?></label>
            <input id="filter-period" type="month" name="period" class="input" value="<?= e($filters['period']) ?>" max="<?= e(date('Y-m')) ?>" required data-filter data-filter-quiet>
        </div>
        <?php if (count($sites) > 1): ?>
            <div class="field">
                <label class="sr-only" for="filter-site"><?= e(t('fields.site_id')) ?></label>
                <select id="filter-site" name="site_id" class="input" data-filter>
                    <option value=""><?= e(t('common.all_sites')) ?></option>
                    <?php foreach ($sites as $site): ?>
                        <option value="<?= e($site['id']) ?>"<?= (int) $site['id'] === (int) ($filters['site_id'] ?? 0) ? ' selected' : '' ?>><?= e($site['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="sr-only" for="filter-view"><?= e(t('stock.view')) ?></label>
                <select id="filter-view" name="consolidated" class="input" data-filter>
                    <option value=""><?= e(t('stock.view_by_site')) ?></option>
                    <option value="1"<?= $filters['consolidated'] ? ' selected' : '' ?>><?= e(t('stock.view_consolidated')) ?></option>
                </select>
            </div>
        <?php endif; ?>
        <div class="field" hidden>
            <select name="level" data-filter aria-label="<?= e(t('stock.level')) ?>">
                <option value=""></option>
                <?php foreach ($levels as $level): ?>
                    <option value="<?= e($level) ?>"<?= $filters['level'] === $level ? ' selected' : '' ?>><?= e(t('stock_level.' . $level)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <span class="edb-help" tabindex="0" title="<?= e(t('stock.rule')) ?>" aria-label="<?= e(t('stock.rule')) ?>"><i data-lucide="info"></i></span>
    </form>
    <div class="table-wrap">
        <table class="display" style="width:100%" data-table="stock_statement" data-source="<?= e(url('/stock/data')) ?>" data-row-link="<?= e(url('/parts/{id}')) ?>" data-search-input="#stk-search"<?= count($sites) > 1 ? '' : ' data-hide-cols="site"' ?>></table>
    </div>
</section>
