<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AlertRepository;
use App\Repositories\EquipmentDocumentRepository;
use App\Repositories\EquipmentRepository;
use App\Repositories\FinanceRepository;
use App\Repositories\PreventivePlanRepository;
use App\Repositories\ProcurementRepository;
use App\Repositories\WorkOrderRepository;

/**
 * Points d'attention du périmètre courant : source commune de la cloche de notifications
 * et du récapitulatif des alarmes envoyé par e-mail.
 */
final class NotificationService
{
    public function __construct(
        private readonly WorkOrderRepository $workOrders,
        private readonly EquipmentRepository $equipment,
        private readonly PreventivePlanRepository $plans,
        private readonly ProcurementRepository $procurement,
        private readonly AlertRepository $alerts,
        private readonly MeterMonitorService $meters,
        private readonly EquipmentDocumentRepository $documents,
        private readonly FinanceRepository $finance,
    ) {
    }

    /**
     * @param bool $withStock inclure les alertes de stock (réservées aux profils qui voient les pièces)
     * @param bool $withFinance inclure les échéances des factures fournisseurs (profils qui voient la finance)
     * @return list<array{key: string, level: string, icon: string, count: int, label: string, drill: ?array, report: ?array, link: ?string}>
     */
    public function items(bool $withStock = true, bool $withFinance = false): array
    {
        $wo = $this->workOrders->kpis();
        $down = $this->equipment->countByStatus()['breakdown'] ?? 0;
        $items = [];
        $add = static function (string $key, string $level, string $icon, int $count, ?array $drill, ?string $link = null, ?array $report = null) use (&$items): void {
            if ($count > 0) {
                $items[] = ['key' => $key, 'level' => $level, 'icon' => $icon, 'count' => $count,
                    'label' => t('notify.' . $key, ['count' => $count]), 'drill' => $drill, 'report' => $report, 'link' => $link];
            }
        };
        $spec = static fn (string $table, string $source, string $title, array $params, string $page, string $row) => [
            'table' => $table, 'source' => url($source), 'title' => $title, 'params' => $params,
            'page' => url($page, $params), 'row' => url($row), 'chips' => [],
        ];

        $add('down', 'bad', 'alert-octagon', (int) $down,
            $spec('equipment', '/equipment/data', t('dashboard.breakdowns'), ['status' => 'breakdown'], '/equipment', '/equipment/{id}'));
        $add('critical', 'bad', 'flame', (int) $wo['critical'],
            $spec('work_orders', '/work-orders/data', t('notify.title_critical'), ['status' => 'active', 'priority' => 'critical'], '/work-orders', '/work-orders/{id}'));
        $add('overdue', 'bad', 'alarm-clock', (int) $wo['overdue'],
            $spec('work_orders', '/work-orders/data', t('dashboard.overdue'), ['status' => 'overdue'], '/work-orders', '/work-orders/{id}'));
        $add('preventive', 'warn', 'calendar-clock', $this->plans->countDue(PreventiveService::DEFAULT_HORIZON_DAYS),
            $spec('preventive', '/preventive/data', t('dashboard.preventive_due'), ['due' => '1'], '/preventive', '/preventive/{id}/edit'));
        // Listes déjà calculées : envoyées avec la notification, ouvertes en fenêtre (fiche courte s'il n'y a qu'une ligne).
        $report = static fn (string $key, string $icon, string $title, array $headers, array $types, array $rows, array $links, string $page): array => [
            'id' => 'notif-' . $key, 'title' => $title, 'subtitle' => '', 'icon' => $icon, 'headers' => $headers, 'types' => $types,
            'rows' => $rows, 'links' => $links, 'page' => $page,
        ];
        $overview = $this->meters->overview();
        $meters = $overview['summary'];
        $meterReport = static function (string $key, string $icon, callable $keep) use ($overview, $report): array {
            $rows = array_values(array_filter($overview['rows'], $keep));

            return $report($key, $icon, t('notify.' . $key, ['count' => count($rows)]),
                [t('fields.equipment_id'), t('fields.site_id'), t('fields.hour_meter'), t('fields.odometer_km'), t('notify.last_reading'), t('notify.days_since')],
                ['text', 'text', 'num', 'num', 'text', 'num'],
                array_map(static fn (array $r): array => [$r['code'] . ' – ' . $r['name'], $r['site'], $r['hour_meter'], $r['odometer_km'],
                    $r['last_reading_at'] !== null ? format_date($r['last_reading_at']) : '', $r['days_since']], $rows),
                array_map(static fn (array $r): string => url('/equipment/' . $r['id']), $rows), url('/meters'));
        };
        $add('meter_soon', 'warn', 'gauge', $meters['soon'], null, url('/meters'), $meterReport('meter_soon', 'gauge', static fn (array $r): bool => $r['status'] === 'soon'));
        $add('meter_stale', 'warn', 'timer-off', $meters['stale'], null, url('/meters'), $meterReport('meter_stale', 'timer-off', static fn (array $r): bool => (bool) $r['stale']));
        if ($withStock) {
            $summary = $this->procurement->summary();
            $add('stock_out', 'bad', 'package-x', (int) $summary['out_count'],
                $spec('procurement', '/procurement/data', t('level.out'), ['level' => 'out'], '/procurement', '/parts/{id}'));
            $add('stock_low', 'warn', 'package-minus', (int) $summary['low_count'],
                $spec('procurement', '/procurement/data', t('level.low'), ['level' => 'low'], '/procurement', '/parts/{id}'));
        }
        $add('contracts', 'warn', 'file-clock', count($this->equipment->contractsEnding(30)),
            $spec('equipment', '/equipment/data', t('site.contracts_ending'), ['contract_days' => '30'], '/equipment', '/equipment/{id}'));
        $documents = $this->documents->expiring();
        $expired = count(array_filter($documents, static fn (array $d) => (int) $d['days_left'] < 0));
        $add('documents_expired', 'bad', 'file-x', $expired,
            $spec('documents', '/documents/data', t('doc_state_title.expired'), ['state' => 'expired'], '/documents', '/equipment/{equipment_id}'));
        $add('documents_soon', 'warn', 'file-clock', count($documents) - $expired,
            $spec('documents', '/documents/data', t('doc_state_title.soon'), ['state' => 'soon'], '/documents', '/equipment/{equipment_id}'));
        if ($withFinance) {
            $due = $this->finance->dueAlerts();
            // dueAlerts() trie par retard décroissant : les factures échues viennent d'abord.
            $invoiceReport = static function (string $key, string $icon, array $rows, string $page) use ($report): array {
                return $report($key, $icon, t('notify.' . $key, ['count' => count($rows)]),
                    [t('fields.invoice_number'), t('fields.supplier_id'), t('fields.site_id'), t('fields.due_date'), t('notify.days_late'), t('finance.unpaid')],
                    ['text', 'text', 'text', 'text', 'num', 'money'],
                    array_map(static fn (array $i): array => [$i['invoice_number'], $i['supplier'], $i['site'],
                        format_date($i['due_date'] ?? $i['invoice_date']), max(0, (int) $i['overdue_days']), (float) $i['unpaid']], $rows),
                    array_map(static fn (array $i): string => url('/finance/invoices/' . $i['id']), $rows), $page);
            };
            $overduePage = url('/finance/invoices', ['due' => 'overdue']);
            $soonPage = url('/finance/invoices', ['due' => 'soon']);
            $add('invoices_overdue', 'bad', 'calendar-x', $due['overdue_count'], null, $overduePage,
                $invoiceReport('invoices_overdue', 'calendar-x', array_slice($due['items'], 0, $due['overdue_count']), $overduePage));
            $add('invoices_soon', 'warn', 'calendar-clock', $due['soon_count'], null, $soonPage,
                $invoiceReport('invoices_soon', 'calendar-clock', array_slice($due['items'], $due['overdue_count']), $soonPage));
        }
        $wear = $this->alerts->prematureWear();
        $add('wear', 'info', 'trending-down', count($wear), null, url('/alerts') . '#wear', $report('wear', 'trending-down', t('notify.wear', ['count' => count($wear)]),
            [t('fields.equipment_id'), t('fields.site_id'), t('fields.part_id'), t('alerts.replaced_on'), t('notify.life_pct')],
            ['text', 'text', 'text', 'text', 'num'],
            array_map(static fn (array $w): array => [$w['equipment_code'] . ' – ' . trim($w['brand'] . ' ' . $w['model']), $w['site'],
                $w['reference'] . ' – ' . $w['part_name'], format_date($w['created_at']), (int) $w['life_pct']], $wear),
            array_map(static fn (array $w): string => url('/work-orders/' . $w['work_order_id']), $wear), url('/alerts') . '#wear'));
        $overuse = $this->alerts->lubricantOveruse();
        $add('overuse', 'info', 'droplets', count($overuse), null, url('/alerts') . '#overuse', $report('overuse', 'droplets', t('notify.overuse', ['count' => count($overuse)]),
            [t('fields.equipment_id'), t('fields.site_id'), t('fields.part_id'), t('alerts.consumed'), t('alerts.rate'), t('alerts.fleet_rate'), t('notify.excess_pct')],
            ['text', 'text', 'text', 'num', 'num', 'num', 'num'],
            array_map(static fn (array $o): array => [$o['equipment_code'] . ' – ' . trim($o['brand'] . ' ' . $o['model']), $o['site'],
                $o['part_name'], (float) $o['quantity'], round((float) $o['rate'], 1), round((float) $o['fleet_rate'], 1), (int) $o['excess_pct']], $overuse),
            array_map(static fn (array $o): string => url('/equipment/' . $o['equipment_id']), $overuse), url('/alerts') . '#overuse'));

        return $items;
    }
}
