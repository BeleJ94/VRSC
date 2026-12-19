<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Role;
use App\Repositories\SiteRepository;
use App\Repositories\UserRepository;
use App\Services\UserService;

final class UserController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly UserRepository $users,
        private readonly UserService $service,
        private readonly SiteRepository $sites,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('users/index', ['title' => t('nav.users'), 'roles' => Role::cases()]);
    }

    /** Revue périodique des habilitations (cahier des charges § 2) : qui a quels droits, sur quels sites, et s'en sert-il encore. */
    public function review(Request $request): Response
    {
        $flag = $request->string('flag');
        $flag = in_array($flag, UserRepository::REVIEW_FLAGS, true) ? $flag : null;
        $all = $this->users->review();
        $counts = array_fill_keys(UserRepository::REVIEW_FLAGS, 0);
        foreach ($all as $row) {
            foreach ($row['flags'] as $f) {
                $counts[$f]++;
            }
        }

        return $this->render('users/review', [
            'title' => t('users.review'),
            'rows' => $flag === null ? $all : $this->users->review($flag),
            'flag' => $flag,
            'counts' => $counts,
            'total' => count($all),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, UserRepository::SORTABLE, ['u.last_name', 'ASC']);
        $role = $request->string('role');

        return $this->json($this->users->datatable($dt, ['role' => in_array($role, Role::values(), true) ? $role : null]));
    }

    public function create(Request $request): Response
    {
        return $this->form(['role' => 'technician', 'locale' => 'fr', 'is_active' => 1, 'can_export' => 0, 'site_ids' => []], null);
    }

    public function store(Request $request): Response
    {
        $this->service->create($request->body);

        return $this->redirect('/users', t('flash.created'));
    }

    public function edit(Request $request, array $params): Response
    {
        $user = $this->users->find($this->id($params)) ?? throw HttpException::notFound();
        if ($user['role'] === Role::Admin->value && $this->user()->role !== Role::Admin) {
            throw HttpException::forbidden();
        }

        return $this->form($user, (int) $user['id']);
    }

    public function update(Request $request, array $params): Response
    {
        $this->service->update($this->id($params), $request->body);

        return $this->redirect('/users', t('flash.updated'));
    }

    private function form(array $user, ?int $id): Response
    {
        return $this->render('users/form', [
            'title' => $id === null ? t('users.new') : t('users.edit'),
            'item' => $user,
            'id' => $id,
            'roles' => $this->user()->role === Role::Admin ? Role::cases() : array_values(array_filter(Role::cases(), static fn (Role $r): bool => $r !== Role::Admin)),
            'sites' => $this->sites->listActive(),
            'minPassword' => UserService::MIN_PASSWORD,
        ]);
    }
}
