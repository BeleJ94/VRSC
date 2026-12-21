<?php
/**
 * Tableau de bord financier : à vérifier, à payer, impayés fournisseurs, engagements, avances à justifier, caisses.
 * @var array $summary  @var array $toPay  @var array $unpaid  @var array $advances  @var array $registers  @var array $dueAlerts
 */
// Détail des chiffres, ouvert en fenêtre : tableau avec export s'il y a plusieurs lignes, fiche courte s'il n'y en a qu'une.
$invoiceReport = static function (string $title, array $rows, string $page): array {
    return ['title' => $title, 'subtitle' => '', 'icon' => 'calendar-clock',
        'headers' => [t('fields.invoice_number'), t('fields.supplier_id'), t('fields.site_id'), t('fields.due_date'), t('notify.days_late'), t('finance.unpaid')],
        'types' => ['text', 'text', 'text', 'text', 'num', 'money'],
        'rows' => array_map(static fn (array $i): array => [$i['invoice_number'], $i['supplier'], $i['site'], format_date($i['due_date'] ?? $i['invoice_date']), max(0, (int) $i['overdue_days']), (float) $i['unpaid']], $rows),
        'links' => array_map(static fn (array $i): string => url('/finance/invoices/' . $i['id']), $rows), 'page' => $page];
};
// dueAlerts() trie par retard décroissant : les factures échues viennent d'abord.
$reports = [
    'fin-rep-overdue' => $invoiceReport(t('finance.due_overdue'), array_slice($dueAlerts['items'], 0, $dueAlerts['overdue_count']), url('/finance/invoices', ['due' => 'overdue'])),
    'fin-rep-soon' => $invoiceReport(t('finance.due_soon', ['days' => \App\Repositories\FinanceRepository::DUE_SOON_DAYS]), array_slice($dueAlerts['items'], $dueAlerts['overdue_count']), url('/finance/invoices', ['due' => 'soon'])),
    'fin-rep-advances' => ['title' => t('finance.kpi_advances'), 'subtitle' => '', 'icon' => 'hand-coins',
        'headers' => [t('fields.reference'), t('fields.beneficiary'), t('fields.site_id'), t('finance.paid_on'), t('fields.amount'), t('finance.to_justify_col')],
        'types' => ['text', 'text', 'text', 'text', 'money', 'money'],
        'rows' => array_map(static fn (array $p): array => [$p['reference'], $p['beneficiary'], $p['site'], format_date($p['paid_at']), (float) $p['amount'], (float) $p['to_justify']], $advances),
        'links' => array_map(static fn (array $p): string => url('/finance/payments/' . $p['id']), $advances), 'page' => url('/finance/payments', ['to_justify' => 1])],
];
$open = static fn (string $id): string => $reports[$id]['rows'] !== [] ? ' data-report="' . e($id) . '"' : '';
$payments = static fn (string $status, string $title, int $count): string => $count > 0 ? drill('drill_payments', '/dashboard/drill/payments', $title, ['status' => $status], '/finance/payments', '{!link}') : '';
?>
<?php foreach ($reports as $id => $rep): ?><?php if ($rep['rows'] !== []): ?><script type="application/json" id="<?= e($id) ?>"><?= json_for_html($rep) ?></script><?php endif; ?><?php endforeach; ?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="landmark"></i></span>
        <div>
            <h1><?= e(t('nav.finance')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('finance.subtitle')) ?></span></div>
        </div>
    </div>
    <?php if ($currentUser->can('finance.request')): ?>
        <div class="page-header__actions">
            <a class="btn btn--primary" href="<?= e(url('/finance/payments/create')) ?>"><i data-lucide="plus"></i><?= e(t('finance.payment_new')) ?></a>
        </div>
    <?php endif; ?>
</div>
<?= $view->partial('finance/_tabs', ['active' => 'index']) ?>

<?php if ($dueAlerts['overdue_count'] + $dueAlerts['soon_count'] > 0): ?>
<section class="card" id="due-alerts">
    <div class="card__title"><h2><i data-lucide="calendar-clock"></i> <?= e(t('finance.due_alerts')) ?></h2></div>
    <div class="kpis kpis--compact">
        <a class="kpi<?= $dueAlerts['overdue_count'] > 0 ? ' kpi--alert' : '' ?>" href="<?= e(url('/finance/invoices', ['due' => 'overdue'])) ?>"<?= $open('fin-rep-overdue') ?>>
            <div class="kpi__label"><?= e(t('finance.due_overdue')) ?></div>
            <div class="kpi__value"><?= e((string) $dueAlerts['overdue_count']) ?></div>
            <div class="kpi__hint"><?= e(format_money($dueAlerts['overdue_amount'])) ?></div>
        </a>
        <a class="kpi<?= $dueAlerts['soon_count'] > 0 ? ' kpi--warn' : '' ?>" href="<?= e(url('/finance/invoices', ['due' => 'soon'])) ?>"<?= $open('fin-rep-soon') ?>>
            <div class="kpi__label"><?= e(t('finance.due_soon', ['days' => \App\Repositories\FinanceRepository::DUE_SOON_DAYS])) ?></div>
            <div class="kpi__value"><?= e((string) $dueAlerts['soon_count']) ?></div>
            <div class="kpi__hint"><?= e(format_money($dueAlerts['soon_amount'])) ?></div>
        </a>
    </div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th><?= e(t('fields.invoice_number')) ?></th><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('fields.due_date')) ?></th><th class="num"><?= e(t('finance.unpaid')) ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($dueAlerts['items'], 0, 10) as $i): ?>
                <tr>
                    <td><a href="<?= e(url('/finance/invoices/' . $i['id'])) ?>"><strong><?= e($i['invoice_number']) ?></strong></a><br><span class="muted small"><?= e($i['site']) ?></span></td>
                    <td><?= e($i['supplier']) ?></td>
                    <td class="nowrap"><?= e(format_date($i['due_date'] ?? $i['invoice_date'])) ?><?= $view->partial('finance/_due', ['invoice' => $i]) ?></td>
                    <td class="num"><strong><?= e(format_money($i['unpaid'])) ?></strong><?php if ((float) $i['in_progress'] > 0): ?><br><span class="muted small"><?= e(t('finance.in_progress', ['amount' => format_money($i['in_progress'])])) ?></span><?php endif; ?></td>
                    <td class="num"><?php if ($currentUser->can('finance.request') && (float) $i['payable'] > 0): ?><a class="btn btn--sm btn--primary" href="<?= e(url('/finance/payments/create', ['invoice_id' => $i['id']])) ?>"><i data-lucide="banknote"></i><?= e(t('finance.request_payment')) ?></a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<div class="kpis kpis--compact">
    <a class="kpi<?= (int) $summary['pending_count'] > 0 ? ' kpi--warn' : '' ?>" href="<?= e(url('/finance/payments', ['status' => 'pending'])) ?>"<?= $payments('pending', t('finance.kpi_pending'), (int) $summary['pending_count']) ?>>
        <div class="kpi__label"><?= e(t('finance.kpi_pending')) ?></div>
        <div class="kpi__value"><?= e((int) $summary['pending_count']) ?></div>
        <div class="kpi__hint"><?= e(format_money($summary['pending_amount'])) ?></div>
    </a>
    <a class="kpi<?= (int) $summary['to_pay_count'] > 0 ? ' kpi--alert' : '' ?>" href="<?= e(url('/finance/payments', ['status' => 'approved'])) ?>"<?= $payments('approved', t('finance.kpi_to_pay'), (int) $summary['to_pay_count']) ?>>
        <div class="kpi__label"><?= e(t('finance.kpi_to_pay')) ?></div>
        <div class="kpi__value"><?= e((int) $summary['to_pay_count']) ?></div>
        <div class="kpi__hint"><?= e(format_money($summary['to_pay_amount'])) ?></div>
    </a>
    <a class="kpi" href="<?= e(url('/finance/invoices', ['unpaid' => 1])) ?>"<?= (float) $summary['unpaid_invoices'] > 0 ? drill('drill_invoices', '/dashboard/drill/invoices', t('finance.kpi_unpaid'), ['unpaid' => '1'], '/finance/invoices', '{!link}') : '' ?>>
        <div class="kpi__label"><?= e(t('finance.kpi_unpaid')) ?></div>
        <div class="kpi__value"><?= e(format_money($summary['unpaid_invoices'])) ?></div>
    </a>
    <a class="kpi" href="<?= e(url('/finance/reconciliation')) ?>">
        <div class="kpi__label"><?= e(t('finance.kpi_engaged')) ?></div>
        <div class="kpi__value"><?= e(format_money($summary['engaged_unpaid'])) ?></div>
        <div class="kpi__hint"><?= e(t('finance.kpi_edb', ['pending' => $summary['edb_pending'], 'open' => $summary['edb_open']])) ?></div>
    </a>
    <a class="kpi<?= (float) $summary['advances_to_justify'] > 0 ? ' kpi--warn' : '' ?>" href="<?= e(url('/finance/payments', ['to_justify' => 1])) ?>"<?= $open('fin-rep-advances') ?>>
        <div class="kpi__label"><?= e(t('finance.kpi_advances')) ?></div>
        <div class="kpi__value"><?= e(format_money($summary['advances_to_justify'])) ?></div>
    </a>
    <a class="kpi kpi--hero" href="<?= e(url('/finance/cash')) ?>">
        <div class="kpi__label"><?= e(t('finance.kpi_cash')) ?></div>
        <div class="kpi__value"><?= e(format_money($summary['cash'])) ?></div>
        <div class="kpi__hint"><?= e(t('finance.kpi_paid_month', ['amount' => format_money($summary['paid_month'])])) ?></div>
    </a>
</div>

<div class="grid grid--2">
    <section class="card">
        <div class="card__title"><h2><?= e(t('finance.to_pay')) ?></h2></div>
        <?php if ($toPay === []): ?>
            <p class="empty"><?= e(t('finance.to_pay_none')) ?></p>
        <?php else: ?>
            <table class="table table--compact">
                <tbody>
                    <?php foreach ($toPay as $p): ?>
                        <tr>
                            <td><a href="<?= e(url('/finance/payments/' . $p['id'])) ?>"><strong><?= e($p['reference']) ?></strong></a><br><span class="muted small"><?= e($p['site']) ?></span></td>
                            <td><?= e($p['beneficiary']) ?></td>
                            <td class="num"><strong><?= e(format_money($p['amount'])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
    <section class="card">
        <div class="card__title"><h2><?= e(t('finance.unpaid_suppliers')) ?></h2></div>
        <?php if ($unpaid === []): ?>
            <p class="empty"><?= e(t('finance.unpaid_none')) ?></p>
        <?php else: ?>
            <table class="table table--compact">
                <tbody>
                    <?php foreach ($unpaid as $i): ?>
                        <tr>
                            <td><strong><?= e($i['supplier']) ?></strong><br><span class="muted small"><?= e($i['invoice_number']) ?> · <?= e($i['order_reference']) ?></span></td>
                            <td class="num<?= (int) $i['overdue_days'] > 0 && $i['due_date'] !== null ? ' overdue' : '' ?>"><?= e($i['due_date'] ? format_date($i['due_date']) : format_date($i['invoice_date'])) ?></td>
                            <td class="num"><strong><?= e(format_money($i['unpaid'])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
    <section class="card">
        <div class="card__title"><h2><?= e(t('finance.kpi_advances')) ?></h2></div>
        <?php if ($advances === []): ?>
            <p class="empty"><?= e(t('finance.advances_none')) ?></p>
        <?php else: ?>
            <table class="table table--compact">
                <tbody>
                    <?php foreach ($advances as $p): ?>
                        <tr>
                            <td><a href="<?= e(url('/finance/payments/' . $p['id'])) ?>"><strong><?= e($p['reference']) ?></strong></a><br><span class="muted small"><?= e(format_date($p['paid_at'])) ?></span></td>
                            <td><?= e($p['beneficiary']) ?></td>
                            <td class="num overdue"><strong><?= e(format_money($p['to_justify'])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
    <section class="card">
        <div class="card__title"><h2><?= e(t('finance.cash')) ?></h2></div>
        <?php if ($registers === []): ?>
            <p class="empty"><?= e(t('finance.cash_none')) ?></p>
        <?php else: ?>
            <table class="table table--compact">
                <tbody>
                    <?php foreach ($registers as $r): ?>
                        <tr>
                            <td><a href="<?= e(url('/finance/cash', ['register_id' => $r['id']])) ?>"><strong><?= e($r['name']) ?></strong></a><br><span class="muted small"><?= e($r['site']) ?></span></td>
                            <td class="muted small"><?= $r['last_closing'] ? e(t('finance.last_closing', ['date' => format_date($r['last_closing'])])) : e(t('finance.never_closed')) ?></td>
                            <td class="num"><strong><?= e(format_money($r['balance'])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>
