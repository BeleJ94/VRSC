<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Rôles et permissions. Les permissions s'appliquent toujours DANS le périmètre de sites de l'utilisateur.
 */
enum Role: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Technician = 'technician';
    case Viewer = 'viewer';
    /** Agent de saisie : n'accède qu'à la feuille de saisie des index de ses sites. */
    case Encoder = 'encoder';
    // Fonctions VRSC (séparation demandeur / approbateur / réceptionnaire / payeur), attribuables par site.
    /** Demandeur : émet les états de besoins et les demandes de transfert. */
    case Requester = 'requester';
    /** Responsable hiérarchique : donne l'avis hiérarchique (acte distinct de l'autorisation). */
    case Supervisor = 'supervisor';
    /** Direction Logistique : autorise (ordres de transfert, sorties intersites, achats). */
    case Logistics = 'logistics';
    /** Magasinier : tient la fiche du magasin de son site, réceptionne. */
    case Storekeeper = 'storekeeper';
    /** Acheteur : devis, commandes. */
    case Buyer = 'buyer';
    /** Caissier : exécute les décaissements autorisés. */
    case Cashier = 'cashier';
    /** Finance : contrôle des pièces, engagements, rapprochements. */
    case Finance = 'finance';
    /** Direction générale : approuve les décaissements, vues consolidées. */
    case Director = 'director';
    /** Direction des opérations : flotte, maintenance, stocks et EDB de tous ses sites, sans la finance. */
    case Operations = 'operations';
    /** Administrateur technique : paramétrage (comptes, sites, référentiels, tâches), aucun accès métier. */
    case SysAdmin = 'sysadmin';

    private const VRSC = ['requester', 'supervisor', 'logistics', 'storekeeper', 'buyer', 'cashier', 'finance', 'director', 'operations'];

    private const PERMISSIONS = [
        'meters.entry' => ['admin', 'manager', 'technician', 'encoder'],
        'readings.manage' => ['admin'],
        'dashboard.view' => ['admin', 'manager', 'technician', 'viewer', ...self::VRSC],
        'dashboard.executive' => ['admin', 'director', 'logistics', 'finance'],
        'dashboard.operations' => ['admin', 'operations', 'logistics', 'director'],
        'dashboard.purchasing' => ['admin', 'buyer', 'logistics', 'director'],
        'dashboard.stores' => ['admin', 'storekeeper', 'logistics', 'manager'],
        // Référentiels communs, délégations et circuit d'approbation
        'reference.view' => ['admin', 'sysadmin', 'manager', 'viewer', ...self::VRSC],
        'reference.manage' => ['admin', 'sysadmin', 'logistics'],
        'delegations.manage' => ['admin', 'logistics'],
        'backups.manage' => ['admin', 'sysadmin'],
        // L'archive contient toutes les données métier : l'administrateur technique la crée et la teste, sans l'emporter.
        'backups.download' => ['admin'],
        'approvals.use' => ['admin', 'manager', 'technician', ...self::VRSC],
        'approvals.override' => ['admin', 'logistics'],
        'attachments.view' => ['admin', 'manager', 'technician', 'viewer', ...self::VRSC],
        'equipment.view' => ['admin', 'manager', 'technician', 'viewer', 'supervisor', 'logistics', 'director', 'operations'],
        'equipment.manage' => ['admin', 'manager'],
        'equipment.status' => ['admin', 'manager', 'technician'],
        'equipment.reading' => ['admin', 'manager', 'technician'],
        'equipment.photo' => ['admin', 'manager', 'technician'],
        'workorder.view' => ['admin', 'manager', 'technician', 'viewer', 'operations', 'director'],
        'workorder.create' => ['admin', 'manager', 'technician'],
        'workorder.execute' => ['admin', 'manager', 'technician'],
        'workorder.manage' => ['admin', 'manager'],
        'preventive.view' => ['admin', 'manager', 'technician', 'viewer', 'operations', 'director'],
        'preventive.manage' => ['admin', 'manager'],
        'preventive.delete' => ['admin'],
        'parts.view' => ['admin', 'manager', 'technician', 'viewer', ...self::VRSC],
        // Stocks multisites : états, mouvements du magasinier, transferts, inventaires, clôture mensuelle
        'stock.view' => ['admin', 'manager', 'viewer', ...self::VRSC],
        'stock.move' => ['admin', 'manager', 'storekeeper'],
        'stock.transfer' => ['admin', 'manager', 'storekeeper', 'requester', 'supervisor', 'logistics'],
        'stock.inventory' => ['admin', 'manager', 'storekeeper'],
        'stock.close' => ['admin', 'logistics', 'finance'],
        // Page « Clôtures du mois » : ceux qui clôturent le stock, les coûts ou la caisse.
        'closings.view' => ['admin', 'logistics', 'finance', 'cashier'],
        // États de besoins (EDB) et achats : émission, service depuis le stock, devis et commandes
        'edb.view' => ['admin', 'manager', 'technician', 'viewer', ...self::VRSC],
        'edb.create' => ['admin', 'manager', 'technician', 'requester', 'supervisor', 'storekeeper'],
        'purchase.manage' => ['admin', 'buyer', 'logistics'],
        // Transferts d'engins entre sites : demande, contrôle technique (check-list), départ et réception
        'fleet.transfer.view' => ['admin', 'manager', 'technician', 'viewer', ...self::VRSC],
        'fleet.transfer' => ['admin', 'manager', 'supervisor', 'logistics', 'requester'],
        'fleet.check' => ['admin', 'manager', 'technician'],
        'fleet.dispatch' => ['admin', 'manager', 'supervisor', 'logistics'],
        // Finance : factures, demandes de décaissement, paiement (caissier), caisse
        'finance.view' => ['admin', 'finance', 'cashier', 'logistics', 'director', 'buyer'],
        'finance.invoice' => ['admin', 'finance', 'buyer'],
        // TVA : consultation, puis paramètres fiscaux, TVA collectée et arrêté du mois.
        'vat.view' => ['admin', 'finance', 'director'],
        'vat.manage' => ['admin', 'finance'],
        'finance.request' => ['admin', 'finance', 'buyer', 'logistics', 'requester', 'supervisor', 'manager'],
        'finance.pay' => ['admin', 'cashier'],
        'cash.manage' => ['admin', 'cashier', 'finance'],
        // Carburant et coût mensuel par équipement
        'fuel.view' => ['admin', 'manager', 'technician', 'viewer', 'logistics', 'storekeeper', 'finance', 'director', 'supervisor', 'operations'],
        'fuel.record' => ['admin', 'manager', 'technician', 'storekeeper', 'encoder'],
        'costs.view' => ['admin', 'manager', 'viewer', 'logistics', 'finance', 'director', 'supervisor', 'operations'],
        'costs.charge' => ['admin', 'manager', 'finance'],
        'costs.validate' => ['admin', 'manager'],
        'costs.close' => ['admin', 'finance', 'logistics'],
        'parts.manage' => ['admin', 'manager'],
        'field.use' => ['admin', 'manager', 'technician'],
        'personnel.view' => ['admin', 'manager', 'technician', 'viewer', 'operations'],
        'personnel.manage' => ['admin', 'manager'],
        'equipment.assign' => ['admin', 'manager'],
        'documents.manage' => ['admin', 'manager'],
        // Le journal de l'administrateur technique se limite aux éléments techniques (voir ActivityLogRepository).
        'activity.view' => ['admin', 'manager', 'sysadmin'],
        'activity.business' => ['admin', 'manager'],
        'reports.view' => ['admin', 'manager', 'viewer', 'director', 'logistics', 'operations'],
        'sites.manage' => ['admin', 'sysadmin'],
        'users.manage' => ['admin', 'sysadmin'],
        'settings.manage' => ['admin', 'sysadmin'],
    ];

    public function can(string $permission): bool
    {
        return in_array($this->value, self::PERMISSIONS[$permission] ?? [], true);
    }

    /** Rôle d'administration : jamais délégué ni donné en fonction supplémentaire, et toujours pour tous les sites. */
    public function isAdministrative(): bool
    {
        return $this === self::Admin || $this === self::SysAdmin;
    }

    /** @return list<self> rôles que l'on peut déléguer ou ajouter à un compte */
    public static function assignable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $r): bool => !$r->isAdministrative()));
    }

    /** Page d'accueil après connexion. */
    public function homePath(): string
    {
        return match ($this) {
            self::Technician => '/terrain',
            self::Encoder => '/saisie',
            self::SysAdmin => '/users',
            default => '/',
        };
    }

    public function labelKey(): string
    {
        return 'role.' . $this->value;
    }

    /** @return list<string> */
    public static function permissions(): array
    {
        return array_keys(self::PERMISSIONS);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $r): string => $r->value, self::cases());
    }
}
