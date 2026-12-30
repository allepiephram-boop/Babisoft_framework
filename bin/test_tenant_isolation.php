<?php
// Vérifie l'isolation tenant sans conserver les enregistrements de test.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/amorce.php';

$suffixe = strtoupper(bin2hex(random_bytes(5)));
$codeClient = 'TI-' . substr($suffixe, 0, 12);
$tenantA = 'TEST-A-' . $suffixe;
$tenantB = 'TEST-B-' . $suffixe;

try {
    Table::setTenantCode($tenantA);
    $clientA = new Client();
    $clientA->Validate('code', $codeClient);
    $clientA->Validate('Nom', 'Test isolation entreprise A');
    $clientA->Insert();

    Table::setTenantCode($tenantB);
    $clientB = new Client();
    if ($clientB->get($codeClient)) {
        throw new RuntimeException('Le tenant B peut lire le client du tenant A.');
    }
    $clientB->Validate('code', $codeClient);
    $clientB->Validate('Nom', 'Test isolation entreprise B');
    $clientB->Insert();

    Table::setTenantCode($tenantA);
    $verificationA = new Client();
    if (!$verificationA->get($codeClient) || $verificationA->Tenant_code->value !== $tenantA) {
        throw new RuntimeException('Le tenant A ne retrouve pas son propre client.');
    }

    Table::setTenantCode($tenantB);
    $verificationB = new Client();
    if (!$verificationB->get($codeClient) || $verificationB->Tenant_code->value !== $tenantB) {
        throw new RuntimeException('Le tenant B ne retrouve pas son propre client.');
    }

    echo "Isolation tenant vérifiée : accès séparés et code client réutilisable.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Échec du test : ' . $exception->getMessage() . "\n");
    if (db->inTransaction()) {
        db->rollback();
    }
    exit(1);
} finally {
    if (db->inTransaction()) {
        db->rollback();
    }
    Table::setTenantCode(null);
}