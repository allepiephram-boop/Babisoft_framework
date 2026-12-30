<?php
// Connexion des employés de BIEN : session PHP et jeton CSRF.
// Tous les employés actifs ont les mêmes droits.

const DUREE_INACTIVITE = 8 * 3600;   // déconnexion après 8 h sans activité

function cheminDemande() {
    $chemin = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    return str_replace(DIR, '', $chemin);   // même règle que App::route()
}

function employeActif($email) {
    $user = new User();
    if (!$user->get($email) || $user->Is_active->value != '1') {
        return null;
    }
    return $user;
}

function fermerSession() {
    $_SESSION = [];
    session_regenerate_id(true);
}

// Appelée avant toutes les routes : tout est fermé sauf la liste ci-dessous
function exigerAcces() {
    $methode = $_SERVER['REQUEST_METHOD'];
    $chemin  = cheminDemande();

    if (($methode === 'GET' && $chemin === '/') || ($methode === 'POST' && $chemin === '/connexion')) {
        return;
    }

    $email = $_SESSION['employe'] ?? null;
    if ($email === null) {
        ErrorCode(401, 'Connexion requise');
    }
    // Un compte désactivé perd l'accès dès sa prochaine requête
    $user = employeActif($email);
    if (time() - ($_SESSION['derniere_activite'] ?? 0) > DUREE_INACTIVITE || $user === null) {
        fermerSession();
        ErrorCode(401, 'Session expirée, reconnectez-vous');
    }
    $tenantCode = trim((string) $user->Tenant_code->value);
    if ($tenantCode === '') {
        fermerSession();
        ErrorCode(403, 'Ce compte n’est associé à aucune entreprise');
    }
    Table::setTenantCode($tenantCode);
    $_SESSION['derniere_activite'] = time();

    if (!in_array($methode, ['GET', 'HEAD'], true)) {
        $recu = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!hash_equals($_SESSION['jeton_csrf'] ?? '', $recu) || $recu === '') {
            ErrorCode(403, 'Jeton de sécurité invalide, rechargez la page');
        }
    }
}

function reponseSession($user) {
    echo json_encode([
        'status' => 200,
        'nom'    => (string) $user->Full_name->value,
        'email'  => (string) $user->Email->value,
        'jeton'  => $_SESSION['jeton_csrf'],
    ], JSON_UNESCAPED_UNICODE);
}
