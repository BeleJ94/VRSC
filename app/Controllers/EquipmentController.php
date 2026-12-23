<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\EquipmentStatus;
use App\Domain\Workforce;
use App\Repositories\ActivityLogRepository;
use App\Repositories\AssignmentRepository;
use App\Repositories\PersonnelRepository;
use App\Repositories\CatalogRepository;
use App\Repositories\EquipmentDocumentRepository;
use App\Repositories\EquipmentPhotoRepository;
use App\Repositories\FluidRepository;
use App\Repositories\FuelGaugeRepository;
use App\Repositories\PartRepository;
use App\Services\FluidService;
use App\Repositories\EquipmentRepository;
use App\Repositories\PreventivePlanRepository;
use App\Repositories\SiteRepository;
use App\Repositories\WorkOrderRepository;
use App\Services\EquipmentDocumentService;
use App\Services\EquipmentService;
use App\Services\MeterService;
use App\Services\PhotoService;

final class EquipmentController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly EquipmentRepository $equipment,
        private readonly \App\Services\EquipmentReportService $reports,
        private readonly EquipmentService $service,
        private readonly SiteRepository $sites,
        private readonly WorkOrderRepository $workOrders,
        private readonly PreventivePlanRepository $plans,
        private readonly ActivityLogRepository $activity,
        private readonly CatalogRepository $catalog,
        private readonly EquipmentPhotoRepository $photos,
        private readonly MeterService $meters,
        private readonly PhotoService $photoService,
        private readonly AssignmentRepository $assignments,
        private readonly PersonnelRepository $personnel,
        private readonly PartRepository $parts,
        private readonly FluidRepository $fluids,
        private readonly FluidService $fluidService,
        private readonly EquipmentDocumentRepository $documents,
        private readonly EquipmentDocumentService $documentService,
        private readonly FuelGaugeRepository $gauges,
        private readonly \App\Services\EquipmentReleaseService $releases,
        private readonly \App\Repositories\UserRepository $users,
        private readonly \App\Core\Database $db,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('equipment/index', [
            'title' => t('nav.equipment'),
            'sites' => $this->sites->listActive(),
            'categories' => $this->equipment->categories(),
            'statuses' => EquipmentStatus::cases(),
            'projects' => $this->equipment->projects(),
            'filters' => ['site_id' => $this->siteFilter($request), 'status' => (string) $request->string('status'), 'incomplete' => $request->string('incomplete') === '1',
                'category_id' => $request->int('category_id'), 'project_id' => $request->int('project_id')],
            'tiles' => self::tiles($this->equipment->summary($this->summaryFilters($request))),
        ]);
    }

    /** Bande de chiffres du parc, recalculée quand le site, la catégorie ou le projet change. */
    public function summary(Request $request): Response
    {
        return $this->json(['tiles' => self::tiles($this->equipment->summary($this->summaryFilters($request)))]);
    }

    private function summaryFilters(Request $request): array
    {
        return ['site_id' => $this->siteFilter($request), 'category_id' => $request->int('category_id'), 'project_id' => $request->int('project_id')];
    }

    /** @return list<array{key: string, label: string, value: string, hint: string, tone: string, filter: string, filter_value: string}> */
    private static function tiles(array $s): array
    {
        $tile = static fn (string $key, string $label, int $n, string $tone, string $hint = '', string $filter = 'status', ?string $value = null): array
            => ['key' => $key, 'label' => $label, 'value' => $n > 0 ? format_number($n) : '—', 'hint' => $n > 0 ? $hint : '', 'tone' => $n > 0 ? $tone : 'off', 'filter' => $filter, 'filter_value' => $value ?? $key];
        $active = $s['total'] - $s['retired'];

        return [
            $tile('fleet', t('equipment.kpi_fleet'), $s['total'], '', $s['retired'] > 0 ? t('equipment.kpi_retired', ['n' => $s['retired']]) : t('equipment.categories_n', ['n' => $s['categories']]), 'status', ''),
            $tile('available', t('status.available'), $s['available'], '', $active > 0 ? t('equipment.kpi_rate', ['pct' => (int) round($s['available'] / $active * 100)]) : ''),
            $tile('breakdown', t('status.breakdown'), $s['breakdown'], 'bad'),
            $tile('maintenance', t('status.maintenance'), $s['maintenance'], ''),
            $tile('waiting_part', t('status.waiting_part'), $s['waiting_part'], 'warn'),
            $tile('incomplete', t('equipment.kpi_incomplete'), $s['incomplete'], 'warn', '', 'incomplete', '1'),
        ];
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, EquipmentRepository::SORTABLE, ['e.code', 'ASC']);

        return $this->json($this->equipment->datatable($dt, [
            'site_id' => $this->siteFilter($request),
            'status' => in_array($request->string('status'), EquipmentStatus::values(), true) ? $request->string('status') : null,
            'category_id' => $request->int('category_id'),
            'project_id' => $request->int('project_id'),
            'incomplete' => $request->string('incomplete') === '1',
            'contract_days' => in_array($request->int('contract_days'), [30, 60, 90], true) ? $request->int('contract_days') : null,
        ]));
    }

    public function search(Request $request): Response
    {
        $term = (string) $request->string('q');
        if (mb_strlen($term) < 1) {
            return $this->json(['results' => []]);
        }

        return $this->json(['results' => $this->equipment->search($term, $this->siteFilter($request))]);
    }

    public function show(Request $request, array $params): Response
    {
        $item = $this->equipment->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->render('equipment/show', [
            'title' => $item['code'],
            'item' => $item,
            'statuses' => EquipmentStatus::manual(),
            'release' => $this->releases->latest((int) $item['id']),
            'infoStates' => \App\Domain\EquipmentInfo::states($item),
            'responsibles' => $this->user()->can('documents.manage') ? $this->users->assignableForSite((int) $item['site_id']) : [],
            'history' => $this->equipment->statusHistory((int) $item['id']),
            'photos' => $this->photos->forEquipment((int) $item['id']),
            'readings' => $this->equipment->readings((int) $item['id'], 1000), // tableau paginé côté navigateur
            'fuelGauge' => $this->gauges->forEquipment((int) $item['id']),
            'assignments' => $this->assignments->current((int) $item['id']),
            'compatibleParts' => $item['model_id'] !== null ? $this->parts->forModel((int) $item['model_id'], (int) $item['site_id']) : [],
            'documents' => $this->documents->forEquipment((int) $item['id']),
            'documentTypes' => $this->user()->can('documents.manage') ? $this->documents->types() : [],
            'fluidLogs' => $this->fluids->forEquipment((int) $item['id']),
            'fluidRates' => $this->fluids->ratesForEquipment((int) $item['id']),
            'fluidOptions' => $this->user()->can('equipment.reading') ? $this->parts->fluidsOnSite((int) $item['site_id'], $item['model_id'] !== null ? (int) $item['model_id'] : null) : [],
            'assignmentHistory' => $this->assignments->history((int) $item['id']),
            'operators' => $this->user()->can('equipment.assign') ? $this->personnel->forSite((int) $item['site_id'], Workforce::OPERATOR_JOBS) : [],
            'workOrders' => $this->workOrders->recentForEquipment((int) $item['id']),
            'plans' => $this->plans->forEquipment((int) $item['id']),
            'activity' => $this->user()->can('activity.view') ? $this->activity->forEntity('equipment', (int) $item['id'], 300) : [],
        ]);
    }

    /** Données de la fiche exécutive (PDF / Excel générés par le navigateur). */
    public function report(Request $request, array $params): Response
    {
        if (!$this->user()->canExport) {
            throw HttpException::forbidden();
        }

        return $this->json($this->reports->build($this->id($params)));
    }

    public function create(Request $request): Response
    {
        return $this->form(['site_id' => $this->siteFilter($request)], null);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->create($request->body);

        return $this->redirect("/equipment/$id", t('flash.created'));
    }

    public function edit(Request $request, array $params): Response
    {
        $item = $this->equipment->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->form($item, (int) $item['id']);
    }

    public function update(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->update($id, $request->body);

        return $this->redirect("/equipment/$id", t('flash.updated'));
    }

    public function status(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $message = $this->service->changeStatus($id, $request->body) === 'pending' ? t('flash.release_requested') : t('flash.status_changed');
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'message' => $message]);
        }

        return $this->redirect("/equipment/$id", $message);
    }

    /** Lien « document » d'une demande de remise en service (page Validations) : renvoie à la fiche de l'engin. */
    public function release(Request $request, array $params): Response
    {
        $release = $this->releases->find($this->id($params)) ?? throw HttpException::notFound();
        $item = $this->equipment->find((int) $release['equipment_id']) ?? throw HttpException::notFound();

        return $this->redirect('/equipment/' . $item['id'] . '#approval');
    }

    /** Document « en renouvellement » (ou fin du renouvellement) avec son responsable. */
    public function documentRenewal(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->documentService->setRenewal($id, (int) $params['documentId'], $request->body);

        return $this->redirect("/equipment/$id#documents", t('flash.document_saved'));
    }

    /** Type de document déclaré « non applicable » à cet engin (motif obligatoire). */
    public function exemptDocument(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->documentService->exempt($id, $request->body);

        return $this->redirect("/equipment/$id#documents", t('flash.document_saved'));
    }

    public function unexemptDocument(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->documentService->unexempt($id, (int) $params['typeId']);

        return $this->redirect("/equipment/$id#documents", t('flash.document_saved'));
    }

    public function archive(Request $request, array $params): Response
    {
        $this->service->archive($this->id($params));

        return $this->redirect('/equipment', t('flash.archived'));
    }

    /** Relevé de compteurs / carburant (dialogue fiche engin ou écran terrain). */
    public function reading(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->meters->record($id, $request->body);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'message' => t('flash.reading_saved')]);
        }

        return $this->redirect("/equipment/$id", t('flash.reading_saved'));
    }

    /** Appoint / vidange de lubrifiant ou carburant. */
    public function fluid(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->fluidService->log($id, $request->body);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'message' => t('flash.fluid_saved')]);
        }

        return $this->redirect("/equipment/$id", t('flash.fluid_saved'));
    }

    /** Nouveau document à échéance (assurance, contrôle technique…) ou renouvellement. */
    public function storeDocument(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->documentService->add($id, $request->body, $request->file('document_file'));

        return $this->redirect("/equipment/$id#documents", t('flash.document_saved'));
    }

    public function updateDocument(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->documentService->update($id, (int) $params['documentId'], $request->body, $request->file('document_file'), $request->string('remove_file') === '1');

        return $this->redirect("/equipment/$id#documents", t('flash.document_saved'));
    }

    /** Fichier joint d'un document (scan, photo), servi après contrôle du périmètre. */
    public function documentFile(Request $request, array $params): Response
    {
        $file = $this->documentService->file($this->id($params), (int) $params['documentId']) ?? throw HttpException::notFound();
        $disposition = $request->string('download') === '1' ? 'attachment' : 'inline';

        return new Response((string) file_get_contents($file['path']), 200, [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $disposition . "; filename*=UTF-8''" . rawurlencode($file['name']),
        ]);
    }

    public function deleteDocument(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->documentService->delete($id, (int) $params['documentId']);

        return $this->redirect("/equipment/$id#documents", t('flash.document_deleted'));
    }

    public function uploadPhoto(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $photoId = $this->photoService->upload($id, $request->file('photo'), $request->string('caption'));
        // Envoi depuis l'en-tête de la fiche : la nouvelle photo remplace la photo principale.
        if ($request->string('primary') === '1') {
            $this->photoService->setPrimary($id, $photoId);
        }
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'id' => $photoId, 'url' => url("/equipment/$id/photos/$photoId"), 'message' => t('flash.photo_added')]);
        }

        return $this->redirect("/equipment/$id", t('flash.photo_added'));
    }

    /** Sert une photo après contrôle du périmètre (fichiers hors racine web). */
    public function photo(Request $request, array $params): Response
    {
        $file = $this->photoService->path($this->id($params), (int) $params['photoId']) ?? throw HttpException::notFound();
        $etag = '"' . $file['file_name'] . '"';
        $headers = [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, max-age=604800, immutable',
            'ETag' => $etag,
            'Content-Disposition' => 'inline',
        ];
        if ($request->header('if-none-match') === $etag) {
            return new Response('', 304, $headers);
        }

        return new Response((string) file_get_contents($file['path']), 200, $headers);
    }

    public function primaryPhoto(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->photoService->setPrimary($id, (int) $params['photoId']);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'message' => t('flash.updated')]);
        }

        return $this->redirect("/equipment/$id", t('flash.updated'));
    }

    public function deletePhoto(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->photoService->delete($id, (int) $params['photoId']);

        return $this->redirect("/equipment/$id", t('flash.photo_deleted'));
    }

    private function form(array $item, ?int $id): Response
    {
        return $this->render('equipment/form', [
            'title' => $id === null ? t('equipment.new') : t('equipment.edit'),
            'item' => $item,
            'id' => $id,
            'sites' => $this->sites->listActive(),
            'categories' => $this->catalog->categories(isset($item['category_id']) ? (int) $item['category_id'] : null),
            'brands' => $this->catalog->brands(true),
            'models' => $this->catalog->models(true, isset($item['model_id']) ? (int) $item['model_id'] : null),
            'gauges' => $this->gauges->all(),
            'projects' => $this->equipment->projects(isset($item['project_id']) ? (int) $item['project_id'] : null),
            'costCenters' => $this->db->fetchAll('SELECT id, code, name FROM cost_centers WHERE is_active = 1 OR id = :id ORDER BY code', ['id' => (int) ($item['cost_center_id'] ?? 0)]),
        ]);
    }
}
