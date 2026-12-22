<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockDocumentRepository;
use App\Services\ApprovalService;
use App\Services\StockTransferService;

/** Transferts intermagasins : demande, suivi, expédition, réception contradictoire. */
final class StockTransferController extends Controller
{
    public const STATUSES = ['requested', 'authorized', 'shipped', 'received', 'rejected', 'cancelled'];

    public function __construct(
        ControllerContext $ctx,
        private readonly StockDocumentRepository $documents,
        private readonly StockTransferService $service,
        private readonly ApprovalService $approvals,
        private readonly ReferenceRepository $references,
        private readonly \App\Core\Database $db,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $status = $request->string('status');
        $status = in_array($status, self::STATUSES, true) ? $status : null;

        return $this->render('stock/transfers', [
            'title' => t('stock.transfers'),
            'transfers' => $this->documents->transfers(null, $this->siteFilter($request)),
            'status' => $status,
            'canRequest' => $this->user()->can('stock.transfer'),
        ]);
    }

    public function create(Request $request): Response
    {
        $partId = $request->int('part_id');

        return $this->render('stock/transfer_form', [
            'title' => t('stock.transfer_new'),
            // Tous les sites actifs : le bénéficiaire doit pouvoir désigner un magasin d'origine hors de son périmètre.
            'sites' => $this->db->fetchAll('SELECT id, name FROM sites WHERE is_active = 1 ORDER BY name'),
            'ownSites' => $this->user()->scopeFor('stock.transfer'),
            'parts' => $this->db->fetchAll('SELECT id, reference, name, unit FROM parts WHERE is_active = 1 ORDER BY reference LIMIT 2000'),
            'carriers' => $this->references->options('carriers'),
            'partId' => $partId,
            'availability' => $partId !== null ? $this->availabilityEverywhere($partId) : [],
        ]);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->request($request->body);

        return $this->redirect("/stock/transfers/$id", t('flash.created'));
    }

    public function show(Request $request, array $params): Response
    {
        $transfer = $this->documents->findTransfer($this->id($params)) ?? throw HttpException::notFound();
        $user = $this->user();

        $lines = $this->documents->transferLines((int) $transfer['id']);

        return $this->render('stock/transfer_show', [
            'title' => $transfer['reference'],
            'transfer' => $transfer,
            'lines' => $lines,
            'sheet' => $this->sheet($transfer, $lines),
            'approval' => $this->approvals->forEntity(StockTransferService::ENTITY, (int) $transfer['id']),
            'canShip' => $transfer['status'] === 'authorized' && $user->canAt('stock.move', (int) $transfer['from_site_id']),
            'canReceive' => $transfer['status'] === 'shipped' && $user->canAt('stock.move', (int) $transfer['to_site_id'])
                && (int) ($transfer['shipped_by'] ?? 0) !== $user->id,
            'canCancel' => in_array($transfer['status'], ['requested', 'authorized'], true)
                && ((int) ($transfer['requested_by'] ?? 0) === $user->id || $user->can('approvals.override')),
            'carriers' => $this->references->options('carriers'),
        ]);
    }

    /** Bon de transfert pour l'aperçu PDF et le classeur Excel : identité, étapes, lignes valorisées, cases de signature. */
    private function sheet(array $transfer, array $lines): array
    {
        $qty = static fn (array $l): float => (float) ($l['qty_received'] ?? $l['qty_shipped'] ?? $l['qty_requested']);
        $cost = static fn (array $l): float => (float) ($l['unit_cost'] ?? $l['part_unit_cost'] ?? 0);
        $value = array_sum(array_map(static fn (array $l): float => $qty($l) * $cost($l), $lines));
        $days = (int) floor((strtotime((string) ($transfer['received_at'] ?? date('Y-m-d H:i:s'))) - strtotime((string) $transfer['requested_at'])) / 86400);
        $number = static fn (mixed $v): ?float => $v === null ? null : (float) $v;
        $steps = [
            [t('transfer_step.requested'), $transfer['requested_at'], (string) ($transfer['requester'] ?? '')],
            [t('transfer_step.authorized'), $transfer['authorized_at'], ''],
            [t('transfer_step.shipped'), $transfer['shipped_at'], (string) ($transfer['shipper'] ?? '')],
            [t('transfer_step.received'), $transfer['received_at'], (string) ($transfer['receiver'] ?? '')],
        ];

        return [
            'title' => t('stock.voucher'),
            'code' => (string) $transfer['reference'],
            'name' => $transfer['from_site'] . ' > ' . $transfer['to_site'],
            'subtitle' => t('transfer_status.' . $transfer['status']) . ' · ' . $transfer['reason'],
            'currency' => '$',
            'generated' => t('dashboard.report_generated', ['date' => format_date(date('Y-m-d H:i:s'), true), 'name' => $this->user()->name()]),
            'confidential' => t('js.drill.confidential'),
            'filename' => 'bon-transfert-' . trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $transfer['reference']), '-'),
            'labels' => ['summary' => t('parts.sheet_summary'), 'kpis' => t('parts.sheet_kpis'), 'identity' => t('stock.voucher'), 'none' => t('common.none'), 'total' => t('js.total'), 'contents' => t('parts.sheet_contents')],
            'kpis' => [
                ['label' => t('fields.status'), 'value' => t('transfer_status.' . $transfer['status']), 'hint' => (int) $transfer['has_discrepancy'] === 1 ? t('stock.discrepancy') : ''],
                ['label' => t('stock.lines'), 'value' => (string) count($lines), 'hint' => ''],
                ['label' => t('js.stock.value'), 'value' => format_money($value), 'hint' => ''],
                ['label' => t($transfer['status'] === 'received' ? 'stock.lead_time' : 'stock.age'), 'value' => t('stock.days', ['n' => $days]), 'hint' => ''],
            ],
            'identity' => array_values(array_filter([
                [t('stock.from_site'), (string) $transfer['from_site']],
                [t('stock.to_site'), (string) $transfer['to_site']],
                [t('fields.reason'), (string) $transfer['reason']],
                [t('approvals.requester'), (string) ($transfer['requester'] ?? '')],
                [t('fields.carrier_id'), (string) ($transfer['carrier'] ?? '—')],
                $transfer['discrepancy_note'] ? [t('stock.discrepancy'), (string) $transfer['discrepancy_note']] : null,
            ])),
            'sections' => [
                [
                    'title' => t('stock.progress'),
                    'headers' => [t('stock.step'), t('js.date'), t('approvals.actor')],
                    'formats' => [null, 'datetime', null],
                    'rows' => array_map(static fn (array $s): array => [$s[0], $s[1], $s[2]], $steps),
                    'widths' => [26, 18, 30], 'pdf_widths' => [150, 110, '*'],
                ],
                [
                    'title' => t('stock.lines'),
                    'headers' => [t('fields.reference'), t('stock.article'), t('fields.unit'), t('stock.qty_requested'), t('stock.qty_shipped'), t('stock.qty_received'), t('stock.gap'), t('fields.unit_cost'), t('js.stock.value')],
                    'formats' => [null, null, null, 'qty', 'qty', 'qty', 'qty', 'money', 'money'],
                    'rows' => array_map(static fn (array $l): array => [$l['reference'], $l['name'], $l['unit'], (float) $l['qty_requested'], $number($l['qty_shipped']), $number($l['qty_received']),
                        $l['qty_received'] !== null ? (float) $l['qty_received'] - (float) $l['qty_shipped'] : null, $cost($l) > 0 ? $cost($l) : null, $cost($l) > 0 ? round($qty($l) * $cost($l), 2) : null], $lines),
                    'widths' => [16, 38, 8, 12, 12, 12, 10, 14, 16], 'pdf_widths' => [62, '*', 26, 46, 46, 40, 36, 54, 60], 'totals' => [3, 4, 5, 8], 'landscape' => true,
                ],
            ],
            'signatures' => [t('stock.sign_requester'), t('stock.sign_shipper'), t('stock.sign_receiver')],
        ];
    }

    public function ship(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->ship($id, $request->body);

        return $this->redirect("/stock/transfers/$id", t('flash.transfer_shipped'));
    }

    public function receive(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->receive($id, $request->body);

        return $this->redirect("/stock/transfers/$id", t('flash.transfer_received'));
    }

    public function cancel(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->cancel($id, (string) $request->string('comment'));

        return $this->redirect("/stock/transfers/$id", t('flash.updated'));
    }

    /** Disponibilité d'un article dans tous les magasins (recherche « stock local puis autres sites »). */
    private function availabilityEverywhere(int $partId): array
    {
        return $this->db->fetchAll(
            'SELECT s.id AS site_id, s.name AS site, ps.quantity - ps.reserved AS available
               FROM part_stocks ps JOIN sites s ON s.id = ps.site_id AND s.is_active = 1
              WHERE ps.part_id = :p AND ps.quantity - ps.reserved > 0 ORDER BY available DESC',
            ['p' => $partId]
        );
    }
}
