<?php
// Provisionne le compte de test BIEN dans un tenant indépendant.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
set_time_limit(0);
require __DIR__ . '/amorce.php';
set_time_limit(0);
ini_set('max_execution_time', '0');

$email = 'bienentreprise@gmail.com';
$nom = 'BIEN';
$user = new User();
if ($user->get($email)) {
    fwrite(STDERR, "L'adresse $email est déjà utilisée. Aucun compte n'a été modifié.\n");
    db->rollback();
    exit(3);
}
if (in_array('--check', $argv, true)) {
    echo "Adresse disponible : $email\n";
    db->rollback();
    exit(0);
}

$motDePasse = getenv('BIEN_TEST_PASSWORD') ?: '';
if ($motDePasse === '') {
    fwrite(STDERR, "Mot de passe manquant. Lancez bin/creer_compte_bien_test.ps1.\n");
    exit(2);
}
$validation = Security::validateInput(['Password' => $motDePasse], [
    'Password' => ['required' => true, 'strong_password' => true],
]);
if ($validation !== true) {
    fwrite(STDERR, "Le mot de passe ne respecte pas les exigences de sécurité.\n");
    exit(2);
}

$tenantCode = 'T-BIEN-' . strtoupper(bin2hex(random_bytes(6)));
$logoSource = __DIR__ . '/../pdf/logo.png';
$logoDirectory = __DIR__ . '/../uploads/companies/' . $tenantCode;
$logoDestination = $logoDirectory . '/logo.png';
$logoCreated = false;

try {
    $company = new CompanyInfo();
    $schema = $company->MySQL_UpdateSchema();
    if ($schema !== '') {
        $statement = db->executeQuery($schema);
        if ($statement) {
            while ($statement->nextRowset()) {}
            $statement->closeCursor();
        }
    }
    if (!db->inTransaction()) {
        db->beginTransaction();
    }

    $profile = new Profile();
    if (!$profile->get('USER')) {
        $profile->Validate('Code', 'USER');
        $profile->Validate('Name', 'Utilisateur');
        $profile->Validate('Caption', 'Utilisateur');
        $profile->Validate('Dashboard', 'dashboard');
        $profile->Insert();
    }

    if (!is_file($logoSource)) {
        throw new RuntimeException('Le fichier pdf/logo.png est introuvable.');
    }
    if (!is_dir($logoDirectory) && !mkdir($logoDirectory, 0755, true) && !is_dir($logoDirectory)) {
        throw new RuntimeException('Impossible de créer le dossier du logo tenant.');
    }
    if (!copy($logoSource, $logoDestination)) {
        throw new RuntimeException('Impossible de copier le logo dans le dossier du tenant.');
    }
    $logoCreated = true;

    Table::setTenantCode($tenantCode);
    $company->Validate('Code', $tenantCode);
    $company->Validate('Company_name', 'BIEN');
    $company->Validate('Address', 'Abidjan / Yopougon Sidecilem');
    $company->Validate('Telephone_mobile', '07 08 29 09 83');
    $company->Validate('Telephone_fixe', '01 03 68 46 19');
    $company->Validate('Email', $email);
    $company->Validate('Site', 'www.bien.ci');
    $company->Validate('Slogan', 'LA SECURITE EXIGE LA QUALITE.');
    $company->Validate('Tenant_code', $tenantCode);
    $company->Insert();

    Table::setTenantCode(null);
    $user = new User();
    $user->Validate('Email', $email);
    $user->Validate('Full_name', $nom);
    $user->Validate('Password', Security::hashPassword($motDePasse));
    $user->Validate('Profile', 'USER');
    $user->Validate('Is_active', '1');
    $user->Validate('Tenant_code', $tenantCode);
    $user->Validate('Is_admin', '1');
    $user->Validate('Mobile_access', '1');
    $user->Insert();

    db->commit();
    echo "Compte de test créé : $email\n";
    echo "Entreprise BIEN isolée : $tenantCode\n";
    echo "Les nouvelles données commenceront dans ce tenant.\n";
} catch (Throwable $exception) {
    if (db->inTransaction()) {
        db->rollback();
    }
    if ($logoCreated && is_file($logoDestination)) {
        unlink($logoDestination);
        @rmdir($logoDirectory);
    }
    fwrite(STDERR, 'Échec de création : ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    Table::setTenantCode(null);
}
