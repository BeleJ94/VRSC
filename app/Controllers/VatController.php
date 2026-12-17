<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\SiteRepository;
use App\Repositories\VatRepository;
use App\Services\VatService;

/** TVA : position du mois et état préparatoire, journal des achats, consolidations, anomalies, paramètres fiscaux. */
final class VatController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly VatRepository $vat,
        private readonly VatService $service,
        private readonly SiteRepository $sites,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $period = self::month($request, 'period') ?? date('Y-m');
        $siteId = $this->siteFilter($request);
        $user = $this->user();
        $closing = $this->vat->closing($period);

        return $this->render('finance/vat/index', [
            'title' => t('nav.finance_vat'),
            'period' => $period,
            'siteId' => $siteId,
            'sites' => $this->sites->listActive(),
            'position' => $this->vat->position($period, $period, $siteId),
            'byRate' => $this->vat->purchasesByRate($period, $period, $siteId),
            'collected' => $this->vat->collected($period, $period, $siteId),
            'closing' => $closing,
            'anomalyCount' => count($this->vat->anomalies($period, $period, $siteId)),
            'entrySites' => array_values(array_filter($this->sites->listActive(), static fn (array $s): bool => $user->canAt('vat.manage', (int) $s['id']))),
            'canManage' => $user->can('vat.manage') && $closing === null,
            'canClose' => $closing === null && $period < date('Y-m') && $user->scopeFor('vat.manage')->isAll(),
        ]);
    }

    public function journal(Request $request): Response
    {
        return $this->table($request, 'finance/vat/journal', 'vat.journal');
    }

    public function journalData(Request $request): Response
    {
        [$from, $to] = self::range($request);
        $dt = DataTableRequest::fromQuery($request->query, VatRepository::SORTABLE, ['x.invoice_date', 'ASC']);

        return $this->json($this->vat->journal($dt, $from, $to, $this->siteFilter($request)));
    }

    public function summary(Request $request): Response
    {
        return $this->table($request, 'finance/vat/summary', 'vat.summary', ['group' => self::group($request)]);
    }

    public function summaryData(Request $request): Response
    {
        [$from, $to] = self::range($request);
        $dt = DataTableRequest::fromQuery($request->query, VatRepository::SORTABLE, ['x.total', 'DESC']);

        return $this->json($this->vat->summary($dt, self::group($request), $from, $to, $this->siteFilter($request)));
    }

    public function anomalies(Request $request): Response
    {
        [$from, $to] = self::range($request);

        return $this->table($request, 'finance/vat/anomalies', 'vat.anomalies', ['rows' => $this->vat->anomalies($from, $to, $this->siteFilter($request))]);
    }

    public function settings(Request $request): Response
    {
        return $this->render('finance/vat/settings', [
            'title' => t('vat.settings'),
            'rates' => $this->vat->rates(false),
            'currencies' => array_values(array_filter($this->vat->currencies(), static fn (array $c): bool => $c['code'] !== currency_code())),
            'history' => $this->vat->exchangeRates(),
            'canManage' => $this->user()->can('vat.manage'),
        ]);
    }

    public function storeRate(Request $request): Response
    {
        $this->service->saveRate(null, $request->body);

        return $this->redirect('/finance/vat/settings', t('flash.created'));
    }

    public function updateRate(Request $request, array $params): Response
    {
        $this->service->saveRate($this->id($params), $request->body);

        return $this->redirect('/finance/vat/settings', t('flash.updated'));
    }

    public function storeExchangeRate(Request $request): Response
    {
        $this->service->addExchangeRate($request->body);

        return $this->redirect('/finance/vat/settings', t('flash.created'));
    }

    public function storeCollected(Request $request): Response
    {
        $this->service->addCollected($request->body);

        return $this->redirect('/finance/vat?period=' . rawurlencode((string) $request->string('period')), t('flash.created'));
    }

    public function cancelCollected(Request $request, array $params): Response
    {
        $this->service->cancelCollected($this->id($params), (string) $request->string('cancel_reason'));

        return $this->redirect('/finance/vat?period=' . rawurlencode((string) (self::month($request, 'period') ?? date('Y-m'))), t('flash.updated'));
    }

    public function close(Request $request): Response
    {
        $period = (string) $request->string('period');
        $this->service->close($period, $request->string('note'));

        return $this->redirect('/finance/vat?period=' . rawurlencode($period), t('flash.vat_closed'));
    }

    private function table(Request $request, string $view, string $title, array $data = []): Response
    {
        [$from, $to] = self::range($request);

        return $this->render($view, $data + [
            'title' => t($title), 'from' => $from, 'to' => $to, 'sites' => $this->sites->listActive(), 'siteId' => $this->siteFilter($request),
        ]);
    }

    private static function group(Request $request): string
    {
        $group = (string) $request->string('group');

        return in_array($group, VatRepository::GROUPS, true) ? $group : 'supplier';
    }

    private static function month(Request $request, string $key): ?string
    {
        $value = (string) $request->string($key);

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    /** @return array{0: string, 1: string} mois de début et de fin, dans l'ordre */
    private static function range(Request $request): array
    {
        $from = self::month($request, 'from') ?? date('Y-m');
        $to = self::month($request, 'to') ?? max($from, date('Y-m'));

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
