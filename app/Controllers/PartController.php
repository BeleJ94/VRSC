<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\CatalogRepository;
use App\Repositories\PartRepository;
use App\Repositories\SiteRepository;
use App\Services\PartService;
use App\Services\StockService;

final class PartController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly CatalogRepository $catalog,
        private readonly PartRepository $parts,
        private readonly PartService $service,
        private readonly StockService $stock,
        private readonly SiteRepository $sites,
        private readonly \App\Repositories\ReferenceRepository $references,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('parts/index', [
            'title' => t('nav.parts'),
            'sites' => $this->sites->listActive(),
            'filters' => [
                'site_id' => $this->siteFilter($request), 'low' => $request->string('low'),
                'part_type' => $request->string('part_type'), 'wear' => $request->string('wear'),
            ],
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, PartRepository::SORTABLE, ['p.reference', 'ASC']);

        return $this->json($this->parts->datatable($dt, [
            'site_id' => $this->siteFilter($request),
            'low' => $request->string('low'),
            'part_type' => in_array($request->string('part_type'), \App\Services\PartService::TYPES, true) ? $request->string('part_type') : null,
            'wear' => $request->string('wear'),
            'model_id' => $request->int('model_id'),
        ]));
    }

    public function show(Request $request, array $params): Response
    {
        $part = $this->parts->find($this->id($params)) ?? throw HttpException::notFound();

        $id = (int) $part['id'];
        $stocks = $this->parts->stocks($id);
        $movements = $this->parts->movements($id);
        $compatible = $this->parts->compatibleModels($id);
        $consumption = $this->parts->consumptionBySite($id);
        $replacements = $this->parts->replacements($id);

        return $this->render('parts/show', [
            'title' => $part['reference'],
            'part' => $part,
            'stocks' => $stocks,
            'movements' => $movements,
            'compatible' => $compatible,
            'consumption' => $consumption,
            'replacements' => $replacements,
            'sheet' => $this->sheet($part, $stocks, $movements, $compatible, $consumption, $replacements),
            'suppliers' => $this->references->options('suppliers'),
            'departments' => $this->references->options('departments'),
            'beneficiaries' => $this->parts->beneficiaries(),
        ]);
    }

    /**
     * Fiche article pour l'export PDF / Excel : les mêmes données que la page (périmètre de sites de l'utilisateur),
     * en valeurs brutes — la mise en forme (montants, dates, quantités) est faite par le générateur.
     */
    private function sheet(array $part, array $stocks, array $movements, array $compatible, array $consumption, array $replacements): array
    {
        $unit = (string) $part['unit'];
        $cost = static fn (array $s): float => (float) ($s['avg_cost'] ?? $part['unit_cost']);
        $total = array_sum(array_map(static fn (array $s): float => (float) $s['quantity'], $stocks));
        $value = array_sum(array_map(static fn (array $s): float => (float) $s['quantity'] * $cost($s), $stocks));
        $low = count(array_filter($stocks, static fn (array $s): bool => (float) $s['min_quantity'] > 0 && (float) $s['quantity'] < (float) $s['min_quantity']));
        $used = array_sum(array_map(static fn (array $c): float => (float) $c['quantity'], $consumption));
        $life = trim(($part['expected_life_hours'] ? format_number($part['expected_life_hours']) . ' h ' : '') . ($part['expected_life_km'] ? format_number($part['expected_life_km']) . ' km' : ''));
        $identity = array_values(array_filter([
            [t('fields.reference'), (string) $part['reference']],
            [t('fields.name'), (string) $part['name']],
            [t('fields.type'), t('part_type.' . $part['part_type'])],
            [t('fields.unit'), $unit],
            [t('fields.unit_cost'), format_money($part['unit_cost'])],
            $part['manufacturer'] ? [t('fields.manufacturer'), (string) $part['manufacturer']] : null,
            $part['manufacturer_ref'] ? [t('fields.manufacturer_ref'), (string) $part['manufacturer_ref']] : null,
            [t('fields.is_wear_part'), t((int) $part['is_wear_part'] ? 'common.yes' : 'common.no')],
            $life !== '' ? [t('parts.life'), $life] : null,
        ]));
        $signed = static function (array $m): float {
            $q = abs((float) $m['quantity']);

            return $m['type'] === 'out' || (float) $m['quantity'] < 0 || (float) ($m['delta'] ?? 0) < 0 ? -$q : $q;
        };

        // Le commentaire reprend souvent le numéro du bon (OT, transfert, inventaire) : on ne garde que ce qu'il ajoute.
        $note = static function (array $m): string {
            $text = (string) ($m['comment'] ?? '');
            foreach ([(string) ($m['work_order_reference'] ?? ''), (string) ($m['document_ref'] ?? '')] as $ref) {
                if ($ref !== '' && str_starts_with($text, $ref)) {
                    $text = ltrim(substr($text, strlen($ref)), " :\u{00A0}");
                }
            }

            return $text;
        };

        return [
            'title' => t('parts.sheet'),
            'code' => (string) $part['reference'],
            'name' => (string) $part['name'],
            'subtitle' => t('part_type.' . $part['part_type']) . ' · ' . format_money($part['unit_cost']) . ' / ' . $unit,
            'currency' => '$',
            'generated' => t('dashboard.report_generated', ['date' => format_date(date('Y-m-d H:i:s'), true), 'name' => $this->user()->name()]),
            'confidential' => t('js.drill.confidential'),
            'filename' => 'fiche-article-' . trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $part['reference']), '-') . '-' . date('Ymd'),
            'labels' => ['summary' => t('parts.sheet_summary'), 'kpis' => t('parts.sheet_kpis'), 'identity' => t('parts.section_identity'), 'none' => t('common.none'), 'total' => t('js.total'), 'contents' => t('parts.sheet_contents')],
            'kpis' => [
                ['label' => t('parts.kpi_stock'), 'value' => format_qty($total) . ' ' . $unit, 'hint' => t('js.stock.sites', ['n' => count(array_filter($stocks, static fn (array $s): bool => (float) $s['quantity'] > 0))])],
                ['label' => t('js.stock.value'), 'value' => format_money($value), 'hint' => ''],
                ['label' => t('stock_level.low'), 'value' => (string) $low, 'hint' => ''],
                ['label' => t('parts.kpi_used_90'), 'value' => format_qty($used) . ' ' . $unit, 'hint' => ''],
                ['label' => t('parts.kpi_replacements'), 'value' => (string) count($replacements), 'hint' => ''],
            ],
            'identity' => $identity,
            'sections' => [
                [
                    'title' => t('parts.stock_by_site'),
                    'headers' => [t('fields.site_id'), t('fields.quantity'), t('parts.reserved'), t('fields.min_quantity'), t('fields.max_quantity'), t('fields.location'), t('parts.avg_cost'), t('js.stock.value')],
                    'formats' => [null, 'qty', 'qty', 'qty', 'qty', null, 'money', 'money'],
                    'rows' => array_map(static fn (array $s): array => [$s['site'], (float) $s['quantity'], (float) $s['reserved'], (float) $s['min_quantity'] ?: null, (float) $s['max_quantity'] ?: null,
                        (string) ($s['location'] ?? ''), $s['avg_cost'] !== null ? (float) $s['avg_cost'] : null, round((float) $s['quantity'] * $cost($s), 2)], $stocks),
                    'widths' => [30, 12, 12, 12, 12, 20, 14, 16], 'pdf_widths' => ['*', 46, 46, 40, 40, 80, 56, 62], 'totals' => [1, 2, 7],
                ],
                [
                    'title' => t('parts.tab_moves'),
                    'headers' => [t('js.date'), t('fields.site_id'), t('fields.type'), t('fields.quantity'), t('parts.stock_after'), t('js.stock.document'), t('fields.comment'), t('approvals.actor')],
                    'formats' => ['datetime', null, null, 'delta', 'qty', null, null, null],
                    'rows' => array_map(static fn (array $m): array => [$m['created_at'], $m['site'], t('movement.' . $m['type']), $signed($m), (float) $m['stock_after'],
                        (string) ($m['work_order_reference'] ?? $m['document_ref'] ?? ''), $note($m), (string) ($m['user'] ?? '')], $movements),
                    'widths' => [17, 26, 22, 11, 12, 18, 44, 22], 'pdf_widths' => [60, 80, 70, 34, 38, 64, '*', 62], 'landscape' => true,
                ],
                [
                    'title' => t('parts.tab_replacements'),
                    'headers' => [t('js.date'), t('fields.equipment_id'), t('fields.site_id'), t('fields.reference'), t('fields.quantity'), t('fields.hour_meter'), t('fields.odometer_km')],
                    'formats' => ['date', null, null, null, 'qty', 'int', 'int'],
                    'rows' => array_map(static fn (array $r): array => [$r['created_at'], $r['equipment_code'], $r['site'], $r['reference'], (float) $r['quantity'],
                        $r['hour_meter'] !== null ? (float) $r['hour_meter'] : null, $r['odometer_km'] !== null ? (float) $r['odometer_km'] : null], $replacements),
                    'widths' => [12, 18, 28, 18, 11, 16, 16], 'pdf_widths' => [50, 80, '*', 80, 44, 64, 64],
                ],
                [
                    'title' => t('parts.tab_consumption'),
                    'headers' => [t('fields.site_id'), t('parts.kpi_used_90')],
                    'formats' => [null, 'qty'],
                    'rows' => array_map(static fn (array $c): array => [$c['site'], (float) $c['quantity']], $consumption),
                    'widths' => [34, 18], 'pdf_widths' => ['*', 90], 'totals' => [1],
                ],
                [
                    'title' => t('parts.tab_compat'),
                    'headers' => [t('fields.brand'), t('fields.model')],
                    'formats' => [null, null],
                    'rows' => array_map(static fn (array $m): array => [$m['brand'], $m['name']], $compatible),
                    'widths' => [24, 40], 'pdf_widths' => [140, '*'],
                ],
            ],
        ];
    }

    public function create(Request $request): Response
    {
        return $this->render('parts/form', [
            'title' => t('parts.new'), 'item' => ['unit' => 'u', 'is_active' => 1, 'part_type' => $request->string('part_type') ?? 'part'], 'id' => null,
            'models' => $this->catalogModels(), 'selectedModels' => [],
        ]);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->create($request->body);

        return $this->redirect("/parts/$id", t('flash.created'));
    }

    public function edit(Request $request, array $params): Response
    {
        $part = $this->parts->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->render('parts/form', [
            'title' => t('parts.edit'), 'item' => $part, 'id' => (int) $part['id'],
            'models' => $this->catalogModels(),
            'selectedModels' => array_map('intval', array_column($this->parts->compatibleModels((int) $part['id']), 'id')),
        ]);
    }

    public function update(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->update($id, $request->body);

        return $this->redirect("/parts/$id", t('flash.updated'));
    }

    private function catalogModels(): array
    {
        return $this->catalog->models(true);
    }

    public function movement(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->stock->moveFromInput($id, $request->body);

        return $this->redirect("/parts/$id", t('flash.stock_moved'));
    }

    public function settings(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->stock->updateSettings($id, $request->body);

        return $this->redirect("/parts/$id", t('flash.updated'));
    }
}
