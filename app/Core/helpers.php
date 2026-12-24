<?php

declare(strict_types=1);

use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Url;

/**
 * Échappe une valeur pour une sortie HTML (texte ou attribut).
 * À utiliser pour TOUTE donnée affichée dans une vue.
 */
function e(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    if ($value instanceof BackedEnum) {
        $value = $value->value;
    }

    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Traduction via le catalogue i18n courant (non échappée : passer par e()). */
function t(string $key, array $params = []): string
{
    return I18n::current()->get($key, $params);
}

/** URL absolue depuis la racine de l'application (gère un sous-répertoire). */
function url(string $path = '/', array $query = []): string
{
    return Url::to($path, $query);
}

function asset(string $path): string
{
    return Url::asset($path);
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Csrf::current()->token()) . '">';
}

function csrf_token(): string
{
    return Csrf::current()->token();
}

/** Encode des données pour un bloc <script type="application/json"> sans risque d'injection. */
function json_for_html(mixed $data): string
{
    return json_encode(
        $data,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

function format_date(?string $value, bool $withTime = false): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return '';
    }
    $format = I18n::current()->locale() === 'en'
        ? ($withTime ? 'Y-m-d H:i' : 'Y-m-d')
        : ($withTime ? 'd/m/Y H:i' : 'd/m/Y');

    return date($format, $ts);
}

/** Valeur à réafficher dans un champ : saisie précédente (après erreur) sinon valeur courante. */
function old(string $field, mixed $default = null): mixed
{
    return \App\Core\FormState::hasOld() ? \App\Core\FormState::old($field) : $default;
}

/** Message d'erreur de validation d'un champ, déjà traduit (non échappé). */
function field_error(string $field): ?string
{
    return \App\Core\FormState::error($field);
}

/** Libellé d'un statut / d'une énumération via le catalogue i18n. */
function label(string $group, ?string $value): string
{
    return $value === null || $value === '' ? '' : t($group . '.' . $value);
}

/** Libellé d'un type de document (traduction « doc_type.code » si elle existe, sinon nom saisi). */
function doc_type_label(array $type): string
{
    $key = 'doc_type.' . ($type['code'] ?? $type['type_code'] ?? '');

    return \App\Core\I18n::current()->has($key) ? t($key) : (string) ($type['name'] ?? $type['type_name'] ?? '');
}

/** Pastille d'échéance d'un document : expirée, à renouveler, valide. */
function document_badge(?array $document): string
{
    if ($document === null) {
        return '<span class="badge badge--neutral">' . e(t('documents.missing')) . '</span>';
    }
    $days = $document['days_left'] !== null ? (int) $document['days_left'] : null;
    [$class, $text] = match ($document['state']) {
        'expired' => ['breakdown', t('documents.expired_since', ['days' => -$days])],
        'soon' => ['waiting_part', t('documents.days_left', ['days' => $days])],
        'valid' => ['available', t('documents.valid')],
        'renewing' => ['pending_release', t('documents.renewing') . ($days !== null ? ' · ' . ($days < 0 ? t('documents.expired_since', ['days' => -$days]) : t('documents.days_left', ['days' => $days])) : '')],
        default => ['neutral', t('documents.no_expiry')],
    };

    return '<span class="badge badge--' . $class . '">' . e($text) . '</span>';
}

/** Pastille d'état d'engin (couleurs de la charte). */
function status_badge(?string $status): string
{
    if ($status === null || $status === '') {
        return '';
    }

    return '<span class="badge badge--' . e($status) . '">' . e(label('status', $status)) . '</span>';
}

/** Pastille de statut d'OT : reprend la couleur de l'état d'engin correspondant. */
function wo_status_badge(?string $status): string
{
    $class = match ($status) {
        'open' => 'breakdown',
        'in_progress' => 'maintenance',
        'waiting_part' => 'waiting_part',
        'done' => 'available',
        default => 'neutral',
    };

    return '<span class="badge badge--' . $class . '">' . e(label('wo_status', $status)) . '</span>';
}

function priority_badge(?string $priority): string
{
    $class = in_array($priority, ['critical', 'high'], true) ? $priority : 'neutral';

    return '<span class="badge badge--' . $class . '">' . e(label('priority', $priority)) . '</span>';
}

/** Attribut aria-current pour la navigation. */
function nav_current(string $currentPath, string $prefix): string
{
    $active = $prefix === '/' ? $currentPath === '/' : ($currentPath === $prefix || str_starts_with($currentPath, $prefix . '/'));

    return $active ? ' aria-current="page"' : '';
}

function format_number(mixed $value, int $decimals = 0): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $fr = \App\Core\I18n::current()->locale() !== 'en';

    return number_format((float) $value, $decimals, $fr ? ',' : '.', $fr ? "\u{202F}" : ',');
}

/** Symbole de la devise de l'application (APP_CURRENCY, USD par défaut). */
function currency_symbol(): string
{
    $code = currency_code();

    return ['USD' => '$', 'EUR' => '€', 'CDF' => 'FC', 'ZAR' => 'R'][$code] ?? $code;
}

/** Code ISO de la devise de l'application (celle des montants consolidés). */
function currency_code(): string
{
    return strtoupper((string) \App\Core\Env::get('APP_CURRENCY', 'USD'));
}

/** Montant formaté dans la devise de l'application. */
function format_money(mixed $value): string
{
    return $value === null || $value === '' ? '' : format_number($value, 2) . ' ' . currency_symbol();
}

/** Quantité sans décimales inutiles (2,50 → 2,5 ; 3,00 → 3). */
function format_qty(mixed $value): string
{
    $float = (float) $value;
    $decimals = fmod($float, 1.0) === 0.0 ? 0 : (fmod($float * 10, 1.0) === 0.0 ? 1 : 2);

    return format_number($float, $decimals);
}

/**
 * Attribut data-drill : ouvre, au clic, la fenêtre de détail (tableau filtrable + exports Excel / PDF).
 *
 * @param string      $table  définition de tableau (PMTables) : work_orders, equipment, preventive, parts, procurement…
 * @param string      $source route JSON DataTables (ex. /work-orders/data)
 * @param array       $params filtres imposés (status, site_id…)
 * @param string|null $page   page complète équivalente (lien « Ouvrir la liste »)
 * @param string|null $row    lien d'une ligne (ex. /work-orders/{id})
 * @param list<array{label: string, params: array}> $chips filtres rapides proposés dans la fenêtre
 */
function drill(string $table, string $source, string $title, array $params = [], ?string $page = null, ?string $row = null, array $chips = []): string
{
    return ' data-drill="' . e(json_encode(drill_spec($table, $source, $title, $params, $page, $row, $chips), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}

/**
 * Spécification d'une fenêtre de détail (tableau). $row « {!link} » = lien de ligne fourni par le serveur.
 * $page reçoit les filtres seulement si elle les comprend ($pageParams = false pour une page sans ces filtres).
 */
/**
 * Droit exigé par la route de données de chaque fenêtre de détail (même règle que app/routes.php).
 * Une source absente de la liste reste ouverte : la route décide.
 */
const DRILL_PERMISSIONS = [
    '/work-orders/data' => 'workorder.view', '/preventive/data' => 'preventive.view', '/equipment/data' => 'equipment.view',
    '/documents/data' => 'equipment.view', '/edb/data' => 'edb.view', '/costs/data' => 'costs.view', '/procurement/data' => 'parts.view',
    '/stock/journal/data' => 'stock.view', '/dashboard/drill/payments' => 'finance.view', '/dashboard/drill/my-payments' => 'finance.request',
    '/dashboard/drill/invoices' => 'finance.view', '/dashboard/drill/commitments' => 'finance.view', '/dashboard/drill/orders' => 'edb.view',
    '/dashboard/drill/cost-lines' => 'costs.view', '/dashboard/drill/stock-values' => 'stock.view',
];

/** Fiches ouvertes au clic sur une ligne dont le droit diffère de celui des données (sinon : ligne non cliquable). */
const DRILL_ROW_PERMISSIONS = ['/preventive/{id}/edit' => 'preventive.manage'];

/** Le compte peut-il lire les données de cette fenêtre de détail ? */
function drill_allowed(array $spec, ?object $user): bool
{
    $source = (string) ($spec['source'] ?? '');
    foreach (DRILL_PERMISSIONS as $path => $permission) {
        if (str_ends_with($source, $path)) {
            return $user !== null && method_exists($user, 'can') && $user->can($permission);
        }
    }

    return true;
}

/**
 * Fenêtre de détail adaptée au compte : null s'il ne peut pas en lire les données ; sinon, les lignes ne mènent
 * pas à une fiche qu'il ne pourrait pas ouvrir.
 */
function drill_for(array $spec, ?object $user): ?array
{
    if (!drill_allowed($spec, $user)) {
        return null;
    }
    foreach (DRILL_ROW_PERMISSIONS as $path => $permission) {
        if (str_ends_with((string) ($spec['row'] ?? ''), $path) && ($user === null || !method_exists($user, 'can') || !$user->can($permission))) {
            $spec['row'] = null;
        }
    }

    return $spec;
}

/**
 * Attribut d'ouverture d'une fenêtre de détail, ou rien si le compte n'a pas le droit d'en lire les données :
 * l'élément reste affiché mais n'est plus cliquable (pas de message « droits insuffisants » au clic).
 */
function drill_attr(array $spec, ?object $user): string
{
    $spec = drill_for($spec, $user);
    if ($spec === null) {
        return ' data-drill-off';
    }

    return ' data-drill="' . e(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}

function drill_spec(string $table, string $source, string $title, array $params = [], ?string $page = null, ?string $row = null, array $chips = [], bool $pageParams = true): array
{
    $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');

    return [
        'table' => $table,
        'source' => url($source),
        'title' => $title,
        'params' => $params,
        'page' => $page !== null ? url($page, $pageParams ? $params : []) : null,
        'row' => $row !== null ? (str_starts_with($row, '{!') ? $row : url($row)) : null,
        'chips' => $chips,
    ];
}

/**
 * Fiche compacte d'un élément unique : chiffres clés, lien « Voir plus », détail éventuel en tableau.
 * @param list<array{0: string, 1: string, 2?: string}> $fields [libellé, valeur, ton good|warn|bad]
 */
function peek(string $title, ?string $subtitle, string $icon, array $fields, ?string $url = null, ?string $urlLabel = null, ?array $drill = null, ?string $drillLabel = null): string
{
    $spec = ['title' => $title, 'subtitle' => $subtitle, 'icon' => $icon, 'fields' => $fields, 'url' => $url !== null ? url($url) : null,
        'urlLabel' => $urlLabel ?? t('dashboard.see_more'), 'drill' => $drill, 'drillLabel' => $drillLabel];

    return ' data-peek="' . e(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}
