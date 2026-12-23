<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\StockAnalysisRepository;
use App\Repositories\StockLedgerRepository;
use App\Repositories\SiteRepository;
use App\Services\StockPeriodService;
use App\Services\StockService;

/** États de stock : fiche de magasin, état consolidé, journal des mouvements, clôtures mensuelles. */
final class StockController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly StockLedgerRepository $ledger,
        private readonly SiteRepository $sites,
        private readonly StockPeriodService $periods,
        private readonly StockService $stock,
        private readonly StockAnalysisRepository $analysis,
        private readonly \App\Repositories\StockDocumentRepository $documents,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $siteId = $this->siteFilter($request);
        [$period, $from, $to] = self::period($request);

        return $this->render('stock/index', [
            'title' => t('nav.stock'),
            'sites' => $this->sites->listActive(),
            'tiles' => self::tiles($this->ledger->statementSummary($from, $to, $siteId)),
            'transit' => $this->transitReport($siteId),
            'filters' => ['site_id' => $siteId, 'period' => $period, 'consolidated' => $request->string('consolidated') === '1', 'level' => $request->string('level')],
            'closed' => $siteId !== null && $this->stock->isClosed($siteId, $from),
        ]);
    }

    /** Bande de chiffres de l'état, recalculée quand la période ou le magasin change. */
    public function summary(Request $request): Response
    {
        $siteId = $this->siteFilter($request);
        [$period, $from, $to] = self::period($request);

        return $this->json([
            'period' => $period,
            'tiles' => self::tiles($this->ledger->statementSummary($from, $to, $siteId)),
            'transit' => $this->transitReport($siteId),
            'closed' => $siteId !== null && $this->stock->isClosed($siteId, $from),
        ]);
    }

    /** Transferts expédiés et pas encore réceptionnés : lignes de la fenêtre ouverte par le chiffre « En transit ». */
    private function transitReport(?int $siteId): array
    {
        $rows = $this->documents->transfers('shipped', $siteId);

        return [
            'title' => t('stock.kpi_transit'), 'subtitle' => '', 'icon' => 'truck',
            'headers' => [t('stock.voucher'), t('stock.from_site'), t('stock.to_site'), t('fields.reason'), t('approvals.requester'), t('stock.lines'), t('stock.age')],
            'types' => ['text', 'text', 'text', 'text', 'text', 'num', 'text'],
            'rows' => array_map(static fn (array $r): array => [$r['reference'], $r['from_site'], $r['to_site'], (string) $r['reason'], (string) $r['requester'],
                (int) $r['line_count'], t('stock.days', ['n' => (int) $r['age_days']])], $rows),
            'links' => array_map(static fn (array $r): string => url('/stock/transfers/' . $r['id']), $rows),
            'page' => url('/stock/transfers', ['status' => 'shipped']),
        ];
    }

    /**
     * Chiffres affichés au-dessus de l'état : libellé, valeur déjà mise en forme, précision éventuelle, ton.
     * @return list<array{key: string, label: string, value: string, hint: string, tone: string}>
     */
    private static function tiles(array $summary): array
    {
        $count = static fn (string $key): int => (int) ($summary[$key] ?? 0);
        $tile = static fn (string $key, string $label, int $n, string $tone, string $hint = ''): array => [
            'key' => $key, 'label' => $label, 'value' => $n > 0 ? (string) $n : '—', 'hint' => $n > 0 ? $hint : '', 'tone' => $n > 0 ? $tone : 'off',
        ];
        $transit = (float) ($summary['in_transit'] ?? 0);

        return [
            ['key' => 'value', 'label' => t('stock.kpi_value'), 'value' => format_money($summary['value_close'] ?? 0),
                'hint' => $count('value_missing') > 0 ? t('stock.kpi_value_missing', ['count' => $count('value_missing')]) : '', 'tone' => ''],
            $tile('out', t('stock_level.out'), $count('out_count'), 'bad'),
            $tile('low', t('stock_level.low'), $count('low_count'), 'warn'),
            $tile('surplus', t('stock_level.surplus'), $count('surplus_count'), 'warn', format_money($summary['surplus_value'] ?? 0)),
            ['key' => 'transit', 'label' => t('stock.kpi_transit'), 'value' => $transit > 0 ? format_qty($transit) : '—', 'hint' => '', 'tone' => $transit > 0 ? '' : 'off'],
        ];
    }

    public function data(Request $request): Response
    {
        [, $from, $to] = self::period($request);
        $dt = DataTableRequest::fromQuery($request->query, StockLedgerRepository::SORTABLE, ['x.reference', 'ASC']);
        $level = $request->string('level');

        return $this->json($this->ledger->statement($dt, $from, $to, [
            'site_id' => $this->siteFilter($request),
            'consolidated' => $request->string('consolidated') === '1',
            'level' => in_array($level, StockLedgerRepository::LEVELS, true) ? $level : null,
        ]));
    }

    public function journal(Request $request): Response
    {
        $filters = $this->journalFilters($request);

        return $this->render('stock/journal', [
            'title' => t('stock.journal'),
            'sites' => $this->sites->listActive(),
            'filters' => $filters,
            'types' => array_merge(StockService::INBOUND, StockService::OUTBOUND, StockService::SIGNED),
            'tiles' => self::journalTiles($this->ledger->journalSummary($filters)),
        ]);
    }

    /** Chiffres du journal recalculés quand les filtres changent (sans rechargement de la page). */
    public function journalSummary(Request $request): Response
    {
        return $this->json(['tiles' => self::journalTiles($this->ledger->journalSummary($this->journalFilters($request)))]);
    }

    /** Filtres du journal lus dans la requête (valeurs inconnues écartées). */
    private function journalFilters(Request $request): array
    {
        $types = array_merge(StockService::INBOUND, StockService::OUTBOUND, StockService::SIGNED);

        return [
            'site_id' => $this->siteFilter($request),
            'type' => in_array($request->string('type'), $types, true) ? $request->string('type') : null,
            'from' => self::date($request->string('from')),
            'to' => self::date($request->string('to')),
            'part_id' => $request->int('part_id'),
            'direction' => in_array($request->string('direction'), StockLedgerRepository::DIRECTIONS, true) ? $request->string('direction') : null,
        ];
    }

    /** @return list<array{key: string, label: string, value: string, hint: string, tone: string}> */
    private static function journalTiles(array $s): array
    {
        $net = $s['in_value'] + $s['out_value'];
        $signed = static fn (float $v): string => (abs($v) < 0.005 ? '' : ($v > 0 ? '+' : '−')) . format_money(abs($v));

        return [
            ['key' => 'entries', 'label' => t('stock.entries'), 'value' => format_number($s['entries']), 'hint' => $s['entries'] > 0 ? t('stock.parts_n', ['n' => $s['parts']]) : '', 'tone' => $s['entries'] > 0 ? '' : 'off'],
            ['key' => 'in', 'label' => t('stock_direction.in'), 'value' => $s['in_count'] > 0 ? format_money($s['in_value']) : '—', 'hint' => $s['in_count'] > 0 ? t('stock.entries_n', ['n' => format_number($s['in_count'])]) : '', 'tone' => $s['in_count'] > 0 ? '' : 'off'],
            ['key' => 'out', 'label' => t('stock_direction.out'), 'value' => $s['out_count'] > 0 ? format_money(abs($s['out_value'])) : '—', 'hint' => $s['out_count'] > 0 ? t('stock.entries_n', ['n' => format_number($s['out_count'])]) : '', 'tone' => $s['out_count'] > 0 ? '' : 'off'],
            ['key' => 'net', 'label' => t('stock.net_value'), 'value' => $s['entries'] > 0 ? $signed($net) : '—', 'hint' => '', 'tone' => $s['entries'] > 0 ? ($net < -0.005 ? 'bad' : '') : 'off'],
            ['key' => 'unvalued', 'label' => t('stock_direction.unvalued'), 'value' => $s['unvalued'] > 0 ? format_number($s['unvalued']) : '—', 'hint' => '', 'tone' => $s['unvalued'] > 0 ? 'bad' : 'off'],
        ];
    }

    public function journalData(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, StockLedgerRepository::SORTABLE, ['m.moved_on', 'DESC']);

        return $this->json($this->ledger->journal($dt, $this->journalFilters($request)));
    }

    /** Où trouver un article : stock de chaque magasin du périmètre. */
    public function where(Request $request): Response
    {
        $q = trim((string) $request->string('q'));

        return $this->render('stock/where', ['title' => t('stock.where'), 'q' => $q, 'rows' => $this->analysis->where($q)]);
    }

    /** Ancienne adresse de « Où trouver » : renvoie vers /stock/where en gardant la recherche. */
    public function locate(Request $request): Response
    {
        $q = trim((string) $request->string('q'));

        return $this->redirect('/stock/where' . ($q !== '' ? '?q=' . rawurlencode($q) : ''));
    }

    /** Consommation mensuelle comparée par famille, projet, site ou engin. */
    public function consumption(Request $request): Response
    {
        $group = (string) $request->string('group');
        $group = in_array($group, StockAnalysisRepository::GROUPS, true) ? $group : 'part_type';
        $siteId = $this->siteFilter($request);

        return $this->render('stock/consumption', [
            'title' => t('stock.consumption'),
            'group' => $group,
            'siteId' => $siteId,
            'sites' => $this->sites->listActive(),
            'consumption' => $this->analysis->consumption($group, 6, $siteId),
            'parts' => $this->analysis->consumptionParts($group, 6, $siteId),
        ]);
    }

    public function periods(Request $request): Response
    {
        return $this->render('stock/periods', [
            'title' => t('stock.periods'),
            'periods' => $this->ledger->periods(),
            'canClose' => $this->user()->can('stock.close'),
        ]);
    }

    public function closePeriod(Request $request): Response
    {
        $this->periods->close($request->body);
        if ($request->string('return') === 'closings') {
            return $this->redirect('/closings?period=' . rawurlencode((string) $request->string('period')), t('flash.period_closed'));
        }

        return $this->redirect('/stock/periods', t('flash.period_closed'));
    }

    /** @return array{0: string, 1: string, 2: string} [période AAAA-MM, premier jour, dernier jour] */
    private static function period(Request $request): array
    {
        $period = (string) $request->string('period');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $period = date('Y-m');
        }
        [$from, $to] = StockPeriodService::bounds($period);

        return [$period, $from, $to];
    }

    private static function date(?string $value): ?string
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
