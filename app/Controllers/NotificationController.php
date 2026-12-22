<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;

/**
 * Centre de notifications (cloche de la barre supérieure) : points d'attention du périmètre,
 * chacun ouvrant la fenêtre de détail correspondante (tableau filtrable, exports).
 */
final class NotificationController extends Controller
{
    /** Droit de lecture nécessaire pour ouvrir le détail d'une notification : sans lui, elle n'est pas proposée. */
    private const REQUIRES = [
        'down' => 'equipment.view', 'contracts' => 'equipment.view',
        'documents_expired' => 'equipment.view', 'documents_soon' => 'equipment.view',
        'meter_soon' => 'equipment.view', 'meter_stale' => 'equipment.view',
        'critical' => 'workorder.view', 'overdue' => 'workorder.view',
        'preventive' => 'preventive.view',
    ];

    public function __construct(ControllerContext $ctx, private readonly NotificationService $notifications)
    {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $items = $this->notifications->items($this->user()->can('parts.view'), $this->user()->can('finance.view'));
        $user = $this->user();
        $items = array_values(array_filter($items, static fn (array $i): bool => !isset(self::REQUIRES[$i['key']]) || $user->can(self::REQUIRES[$i['key']])));

        return $this->json([
            'count' => count(array_filter($items, static fn (array $i) => $i['level'] === 'bad')),
            'total' => count($items),
            'items' => $items,
        ]);
    }
}
