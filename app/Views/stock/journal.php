<?php
/**
 * Journal des mouvements : bande de chiffres (clic = détail en fenêtre) tenue à jour avec les filtres, filtres sur une
 * ligne, tableau compact. Toute écriture est datée, justifiée, imputée.
 * @var array $sites  @var array $filters
 * @var list<string> $types  @var list<array{key: string, label: string, value: string, hint: string, tone: string}> $tiles
 */
$directions = \App\Repositories\StockLedgerRepository::DIRECTIONS;
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="scroll-text"></i></span>
        <div><h1><?= e(t('stock.journal')) ?></h1></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'stock_journal', 'exportTitle' => t('stock.journal')]) ?>
    </div>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'journal']) ?>

<div class="risk-strip stk-strip" data-journal-summary="<?= e(url('/stock/journal/summary')) ?>">
    <?php foreach ($tiles as $tile): ?>
        <?php $open = in_array($tile['key'], $directions, true)
            ? ' data-set-filter="direction" data-value="' . e($tile['key']) . '" aria-pressed="' . ($filters['direction'] === $tile['key'] ? 'true' : 'false') . '"'
            : ' data-table-detail'; ?>
        <button type="button" class="edb-stat<?= $tile['tone'] !== '' ? ' edb-stat--' . e($tile['tone']) : '' ?>" data-journal-tile="<?= e($tile['key']) ?>"<?= $open ?><?= $tile['tone'] === 'off' ? ' disabled' : '' ?>>
            <span><?= e($tile['label']) ?></span>
            <strong><?= e($tile['value']) ?></strong>
            <em<?= $tile['hint'] === '' ? ' hidden' : '' ?>><?= e($tile['hint']) ?></em>
        </button>
    <?php endforeach; ?>
</div>

<section class="card po-card">
    <form class="filters stk-filters" data-filters-for="stock_journal">
        <div class="field stk-search">
            <label class="sr-only" for="jr-search"><?= e(t('common.search')) ?></label>
            <i data-lucide="search"></i>
            <input id="jr-search" type="search" class="input" placeholder="<?= e(t('stock.journal_search')) ?>" autocomplete="off">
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
        <?php endif; ?>
        <div class="field">
            <label class="sr-only" for="filter-type"><?= e(t('fields.type')) ?></label>
            <select id="filter-type" name="type" class="input" data-filter>
                <option value=""><?= e(t('stock.all_types')) ?></option>
                <?php foreach ($types as $type): ?>
                    <option value="<?= e($type) ?>"<?= $filters['type'] === $type ? ' selected' : '' ?>><?= e(t('movement.' . $type)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field stk-range">
            <label class="sr-only" for="filter-from"><?= e(t('fields.starts_on')) ?></label>
            <input id="filter-from" type="date" name="from" class="input" value="<?= e($filters['from']) ?>" title="<?= e(t('fields.starts_on')) ?>" data-filter>
            <span class="muted">→</span>
            <label class="sr-only" for="filter-to"><?= e(t('fields.ends_on')) ?></label>
            <input id="filter-to" type="date" name="to" class="input" value="<?= e($filters['to']) ?>" title="<?= e(t('fields.ends_on')) ?>" data-filter>
        </div>
        <div class="field" hidden>
            <select name="direction" data-filter aria-label="<?= e(t('stock.direction')) ?>">
                <option value=""></option>
                <?php foreach ($directions as $direction): ?>
                    <option value="<?= e($direction) ?>"<?= $filters['direction'] === $direction ? ' selected' : '' ?>><?= e(t('stock_direction.' . $direction)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display" style="width:100%" data-table="stock_journal" data-source="<?= e(url('/stock/journal/data')) ?>" data-row-link="<?= e(url('/parts/{part_id}')) ?>" data-search-input="#jr-search"<?= count($sites) > 1 ? '' : ' data-hide-cols="site"' ?>></table>
    </div>
</section>
