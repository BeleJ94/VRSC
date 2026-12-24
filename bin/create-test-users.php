<?php

/**
 * Comptes de recette : crée (ou remet à jour) les 10 comptes utilisés dans la fiche de vérification
 * « Mises à jour au regard du cahier des charges ».
 *
 *   php bin/create-test-users.php --password='…' --dry-run   montre ce qui serait fait, sans rien écrire
 *   php bin/create-test-users.php --password='…'             crée ou met à jour les comptes
 *   option --site=KWZ : code du site affecté aux comptes « de site » (défaut : KOL)
 *
 * Le mot de passe commun n'est jamais écrit dans le dépôt : il est donné à l'exécution (--password ou variable
 * d'environnement TEST_USERS_PASSWORD), 10 caractères au moins.
 *
 * Pour chaque compte, le script vérifie d'abord s'il existe (même e-mail) :
 *   - absent : il est créé ;
 *   - présent et conforme (nom, rôle, périmètre, sites, mot de passe, actif, non verrouillé) : rien n'est écrit ;
 *   - présent avec des écarts : seules les attributions différentes sont corrigées, et chaque écart est affiché.
 * Tout est fait dans une seule transaction.
 */

declare(strict_types=1);

use App\Core\Database;

/** e-mail, prénom, nom, rôle, tous les sites ? */
const TEST_USERS = [
    ['albert.ngoy@vrsc.test', 'Albert', 'Ngoy', 'director', true],
    ['sandrine.kalala@vrsc.test', 'Sandrine', 'Kalala', 'finance', true],
    ['didace.mutamba@vrsc.test', 'Didace', 'Mutamba', 'operations', true],
    ['patrick.mukendi@vrsc.test', 'Patrick', 'Mukendi', 'logistics', true],
    ['josue.ilunga@vrsc.test', 'Josué', 'Ilunga', 'buyer', true],
    ['nathan.kabongo@vrsc.test', 'Nathan', 'Kabongo', 'sysadmin', true],
    ['didier.kabeya@vrsc.test', 'Didier', 'Kabeya', 'manager', false],
    ['henri.mwamba@vrsc.test', 'Henri', 'Mwamba', 'storekeeper', false],
    ['grace.nawej@vrsc.test', 'Grâce', 'Nawej', 'cashier', false],
    ['ruth.tshibangu@vrsc.test', 'Ruth', 'Tshibangu', 'requester', false],
];

$options = getopt('', ['dry-run', 'site:', 'password:']);
$password = (string) ($options['password'] ?? getenv('TEST_USERS_PASSWORD') ?: '');
if (mb_strlen($password) < 10) {
    fwrite(STDERR, "Mot de passe commun manquant ou trop court (10 caractères au moins) : --password='…'\n");
    exit(1);
}
$dryRun = isset($options['dry-run']);
$siteCode = strtoupper((string) ($options['site'] ?? 'KOL'));

$config = require dirname(__DIR__) . '/app/bootstrap.php';
$db = new Database($config['db']);

$site = $db->fetchOne('SELECT id, code, name FROM sites WHERE code = :c', ['c' => $siteCode]);
if ($site === null) {
    fwrite(STDERR, "Site « $siteCode » introuvable. Sites disponibles :\n");
    foreach ($db->fetchAll('SELECT code, name FROM sites ORDER BY code') as $s) {
        fwrite(STDERR, "  {$s['code']}  {$s['name']}\n");
    }
    fwrite(STDERR, "Relancer avec --site=CODE.\n");
    exit(1);
}

echo ($dryRun ? "[SIMULATION] " : '') . "Comptes de site rattachés à : {$site['code']} – {$site['name']}\n\n";

$hash = password_hash($password, PASSWORD_DEFAULT);

/**
 * Pour chaque compte : s'il n'existe pas, il est créé ; s'il existe, ses attributions sont comparées à l'attendu
 * (nom, rôle, périmètre, sites, mot de passe, état) et seules les différences sont corrigées.
 */
$plan = function (Database $db) use ($hash, $site, $dryRun, $password): array {
    $report = [];
    foreach (TEST_USERS as [$email, $first, $last, $role, $all]) {
        $wantSites = $all ? [] : [(int) $site['id']];
        $label = sprintf('  %-28s %-12s %-15s', $email, $role, $all ? 'tous les sites' : $site['code']);
        $user = $db->fetchOne('SELECT * FROM users WHERE email = :e', ['e' => $email]);

        if ($user === null) {
            if (!$dryRun) {
                $id = $db->insert(
                    'INSERT INTO users (email, password_hash, first_name, last_name, role, all_sites, can_export, is_active)
                     VALUES (:e, :h, :f, :l, :r, :a, 1, 1)',
                    ['e' => $email, 'h' => $hash, 'f' => $first, 'l' => $last, 'r' => $role, 'a' => $all ? 1 : 0]
                );
                foreach ($wantSites as $siteId) {
                    $db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, :s)', ['u' => $id, 's' => $siteId]);
                }
            }
            $report[] = ['created', $label . ($dryRun ? 'à créer' : 'créé')];
            continue;
        }

        $id = (int) $user['id'];
        $haveSites = array_map('intval', array_column($db->fetchAll('SELECT site_id FROM user_sites WHERE user_id = :u ORDER BY site_id', ['u' => $id]), 'site_id'));
        $set = [];
        $diff = [];
        if ($user['first_name'] !== $first || $user['last_name'] !== $last) {
            $set['first_name'] = $first;
            $set['last_name'] = $last;
            $diff[] = 'nom';
        }
        if ($user['role'] !== $role) {
            $set['role'] = $role;
            $diff[] = "rôle {$user['role']} → $role";
        }
        if ((int) $user['all_sites'] !== ($all ? 1 : 0)) {
            $set['all_sites'] = $all ? 1 : 0;
            $diff[] = $all ? 'passe à tous les sites' : 'limité à un site';
        }
        if (!password_verify($password, (string) $user['password_hash'])) {
            $set['password_hash'] = $hash;
            $diff[] = 'mot de passe';
        }
        if ((int) $user['is_active'] !== 1) {
            $set['is_active'] = 1;
            $diff[] = 'réactivé';
        }
        if ((int) $user['failed_logins'] !== 0 || $user['locked_until'] !== null) {
            $set['failed_logins'] = 0;
            $set['locked_until'] = null;
            $diff[] = 'déverrouillé';
        }
        $sitesDiffer = $haveSites !== $wantSites;
        if ($sitesDiffer) {
            $diff[] = 'sites';
        }

        if ($diff === []) {
            $report[] = ['same', $label . 'existe, déjà conforme'];
            continue;
        }
        if (!$dryRun) {
            if ($set !== []) {
                $cols = implode(', ', array_map(static fn (string $c): string => "$c = :$c", array_keys($set)));
                $db->execute("UPDATE users SET $cols WHERE id = :id", $set + ['id' => $id]);
            }
            if ($sitesDiffer) {
                $db->execute('DELETE FROM user_sites WHERE user_id = :u', ['u' => $id]);
                foreach ($wantSites as $siteId) {
                    $db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, :s)', ['u' => $id, 's' => $siteId]);
                }
            }
        }
        $report[] = ['updated', $label . ($dryRun ? 'existe, à corriger : ' : 'existe, corrigé : ') . implode(', ', $diff)];
    }

    return $report;
};

$report = $dryRun ? $plan($db) : $db->transaction($plan);
echo implode("\n", array_column($report, 1)) . "\n\n";
$count = array_count_values(array_column($report, 0)) + ['created' => 0, 'updated' => 0, 'same' => 0];
printf(
    "%s : %d créé(s), %d corrigé(s), %d déjà conforme(s).\n",
    $dryRun ? 'Simulation, aucune écriture' : 'Terminé',
    $count['created'],
    $count['updated'],
    $count['same']
);
echo $dryRun ? "Relancer sans --dry-run pour appliquer.\n" : "Mot de passe commun : celui donné avec --password.\n";
