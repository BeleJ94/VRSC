<?php /** @var array $sites  @var array $categories  @var array $projects  @var \App\Domain\EquipmentStatus[] $statuses  @var array $filters  @var array $tiles */ ?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="truck"></i></span>
        <div><h1><?= e(t('nav.equipment')) ?></h1></div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('partials/export_buttons', ['table' => 'equipment', 'exportTitle' => t('nav.equipment')]) ?>
        <?php if ($currentUser->can('equipment.manage')): ?>
            <a class="btn btn--primary" href="<?= e(url('/equipment/create', $filters['site_id'] ? ['site_id' => $filters['site_id']] : [])) ?>"><i data-lucide="plus"></i><?= e(t('equipment.new')) ?></a>
        <?php endif; ?>
    </div>
</div>

<div class="risk-strip stk-strip" data-live-summary="<?= e(url('/equipment/summary')) ?>" data-summary-for="equipment">
    <?php foreach ($tiles as $tile): ?>
        <button type="button" class="edb-stat<?= $tile['tone'] !== '' ? ' edb-stat--' . e($tile['tone']) : '' ?>" data-tile="<?= e($tile['key']) ?>" data-set-filter="<?= e($tile['filter']) ?>" data-value="<?= e($tile['filter_value']) ?>" aria-pressed="<?= (string) ($filters[$tile['filter']] ?? '') === $tile['filter_value'] && $tile['key'] !== 'fleet' ? 'true' : 'false' ?>"<?= $tile['tone'] === 'off' ? ' disabled' : '' ?>>
            <span><?= e($tile['label']) ?></span>
            <strong><?= e($tile['value']) ?></strong>
            <em<?= $tile['hint'] === '' ? ' hidden' : '' ?>><?= e($tile['hint']) ?></em>
        </button>
    <?php endforeach; ?>
</div>

<section class="card po-card">
    <form class="filters stk-filters" id="equipment-filters" data-filters-for="equipment">
        <div class="field stk-search">
            <label class="sr-only" for="eq-search"><?= e(t('common.search')) ?></label>
            <i data-lucide="search"></i>
            <input id="eq-search" type="search" class="input" placeholder="<?= e(t('equipment.search_ph')) ?>" autocomplete="off">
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
            <label class="sr-only" for="filter-status"><?= e(t('fields.status')) ?></label>
            <select id="filter-status" name="status" class="input" data-filter>
                <option value=""><?= e(t('equipment.all_statuses')) ?></option>
                <?php foreach ($statuses as $status): ?>
                    <option value="<?= e($status->value) ?>"<?= $filters['status'] === $status->value ? ' selected' : '' ?>><?= e(t($status->labelKey())) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label class="sr-only" for="filter-category"><?= e(t('fields.category_id')) ?></label>
            <select id="filter-category" name="category_id" class="input" data-filter>
                <option value=""><?= e(t('equipment.all_categories')) ?></option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= e($category['id']) ?>"<?= (int) $category['id'] === (int) $filters['category_id'] ? ' selected' : '' ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($projects !== []): ?>
            <div class="field">
                <label class="sr-only" for="filter-project"><?= e(t('fields.project_id')) ?></label>
                <select id="filter-project" name="project_id" class="input" data-filter>
                    <option value=""><?= e(t('equipment.all_projects')) ?></option>
                    <?php foreach ($projects as $project): ?>
                        <option value="<?= e($project['id']) ?>"<?= (int) $project['id'] === (int) $filters['project_id'] ? ' selected' : '' ?>><?= e($project['code'] . ' – ' . $project['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="field">
            <label class="sr-only" for="filter-incomplete"><?= e(t('equipment.sheet')) ?></label>
            <select id="filter-incomplete" name="incomplete" class="input" data-filter>
                <option value=""><?= e(t('equipment.all_sheets')) ?></option>
                <option value="1"<?= $filters['incomplete'] ? ' selected' : '' ?>><?= e(t('equipment.sheet_incomplete')) ?></option>
            </select>
        </div>
    </form>
    <div class="table-wrap">
        <table class="display compact" style="width:100%" data-table="equipment" data-source="<?= e(url('/equipment/data')) ?>" data-row-link="<?= e(url('/equipment/{id}')) ?>" data-search-input="#eq-search"<?= count($sites) > 1 ? '' : ' data-hide-cols="site"' ?>></table>
    </div>
</section>
