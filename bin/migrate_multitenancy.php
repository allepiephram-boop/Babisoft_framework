<?php
// Ajoute les clés tenant aux données métier et archive les anciennes données de test.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if (!in_array('--purge-test-data', $argv, true) && !in_array('--dry-run', $argv, true)) {
    fwrite(STDERR, "Usage : php bin/migrate_multitenancy.php --dry-run | --purge-test-data\n");
    exit(2);
}
$dryRun = in_array('--dry-run', $argv, true);

require __DIR__ . '/amorce.php';
set_time_limit(0);
ini_set('max_execution_time', '0');

function executerMigration(string $sql): void
{
    $statement = db->executeQuery($sql);
    if ($statement) {
        while ($statement->nextRowset()) {}
        $statement->closeCursor();
    }
}

function indexTenant(Table $table): array
{
    $nomTable = $table->table_name;
    $cles = array_map(function ($cle) { return $cle->_name; }, $table->keysList);
    $colonnesAttenues = array_merge(['Tenant_code'], $cles);
    $index = [];
    foreach (db->getResult("SHOW INDEX FROM `$nomTable`") ?: [] as $ligne) {
        if ((int) $ligne['Non_unique'] !== 0 || $ligne['Key_name'] === 'PRIMARY') {
            continue;
        }
        $index[$ligne['Key_name']][(int) $ligne['Seq_in_index']] = $ligne['Column_name'];
    }
    foreach ($index as &$colonnes) {
        ksort($colonnes);
        $colonnes = array_values($colonnes);
    }
    unset($colonnes);

    foreach ($index as $nomIndex => $colonnes) {
        if ($colonnes === $cles) {
            executerMigration("ALTER TABLE `$nomTable` DROP INDEX `$nomIndex`");
        }
    }
    if (!in_array($colonnesAttenues, $index, true)) {
        $nomIndex = 'uk_tenant_' . $nomTable;
        $colonnesSql = implode(', ', array_map(function ($colonne) { return "`$colonne`"; }, $colonnesAttenues));
        executerMigration("ALTER TABLE `$nomTable` ADD UNIQUE KEY `$nomIndex` ($colonnesSql)");
    }

    return $index;
}

$classes = [Client::class, Produit::class, Devis::class, LigneDevis::class,
    EcheanceDevis::class, Facture::class, LigneFacture::class, Paiement::class,
    CompanyInfo::class];
$tablesDonnees = ['paiement', 'echeance_devis', 'ligne_facture', 'facture', 'ligne_devis', 'devis', 'client', 'produit'];
if ($dryRun) {
    $nomsTables = array_map(function ($ligne) { return reset($ligne); }, db->getResult('SHOW TABLES') ?: []);
    foreach ($tablesDonnees as $nomTable) {
        if (!db->table_exists($nomTable)) {
            echo "$nomTable: table absente\n";
            continue;
        }
        $compte = db->getResult("SELECT COUNT(*) AS nombre FROM `$nomTable`");
        $colonneTenant = db->getResult("SHOW COLUMNS FROM `$nomTable` LIKE 'Tenant_code'");
        $index = db->getResult("SHOW INDEX FROM `$nomTable`");
        $indexResume = array_map(function ($ligne) { return $ligne['Key_name'].':'.$ligne['Column_name']; }, $index ?: []);
        $archives = array_filter($nomsTables, function ($nom) use ($nomTable) {
            return preg_match('/^archive_\d{14}_'.preg_quote($nomTable, '/').'$/', $nom) === 1;
        });
        $comptesArchives = [];
        foreach ($archives as $nomArchive) {
            $compteArchive = db->getResult("SELECT COUNT(*) AS nombre FROM `$nomArchive`");
            $comptesArchives[] = $nomArchive.':'.(int) ($compteArchive[0]['nombre'] ?? 0);
        }
        echo "$nomTable: Tenant_code=".(empty($colonneTenant) ? 'absent' : 'présent')
            .", actif=".(int) ($compte[0]['nombre'] ?? 0)." ligne(s), index=".implode(',', $indexResume)
            .", archives=".($comptesArchives ? implode(',', $comptesArchives) : 'aucune')
            .", aucune modification\n";
    }
    foreach (['utilisateur', 'companyinfo'] as $tablePreservee) {
        if (db->table_exists($tablePreservee)) {
            $compte = db->getResult("SELECT COUNT(*) AS nombre FROM `$tablePreservee`");
            echo "$tablePreservee: ".(int) ($compte[0]['nombre'] ?? 0)." ligne(s), conservée(s)\n";
        }
    }
    if (db->table_exists('application_migrations')) {
        $migration = db->getResult("SELECT migration_key FROM `application_migrations` WHERE migration_key = 'tenant_isolation_v1'");
        echo 'migration tenant: '.($migration ? 'déjà terminée' : 'à exécuter')."\n";
    } else {
        echo "migration tenant: à exécuter\n";
    }
    exit(0);
}

executerMigration('CREATE TABLE IF NOT EXISTS `application_migrations` (`migration_key` VARCHAR(100) NOT NULL PRIMARY KEY, `completed_at` DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$migration = db->getResult("SELECT migration_key FROM `application_migrations` WHERE migration_key = 'tenant_isolation_v1'");
if ($migration) {
    echo "La migration tenant est déjà terminée ; aucune donnée n'a été modifiée.\n";
    exit(0);
}

foreach ($classes as $classe) {
    $table = new $classe();
    $nomTable = $table->table_name;
    if (!db->table_exists($nomTable)) {
        executerMigration($table->MySQL_CreateQuery());
    } else {
        $schema = $table->MySQL_UpdateSchema();
        if ($schema !== '') {
            executerMigration($schema);
        }
    }
}

// Les lignes existantes doivent recevoir leur tenant avant les index uniques composites.
$tenantHistorique = db->getResult("SELECT Tenant_code FROM `utilisateur` WHERE Tenant_code IS NOT NULL AND Tenant_code <> '' ORDER BY Id_Incr ASC LIMIT 1");
if (!$tenantHistorique) {
    $tenantHistorique = db->getResult("SELECT Tenant_code FROM `companyinfo` WHERE Tenant_code IS NOT NULL AND Tenant_code <> '' ORDER BY Id_Incr ASC LIMIT 1");
}
$tenantHistorique = $tenantHistorique ? (string) $tenantHistorique[0]['Tenant_code'] : 'T-BIEN-LEGACY';
$tenantSql = db->getConnect()->quote($tenantHistorique);
executerMigration("UPDATE `utilisateur` SET `Tenant_code` = $tenantSql WHERE `Tenant_code` IS NULL OR `Tenant_code` = ''");
executerMigration("UPDATE `companyinfo` SET `Tenant_code` = $tenantSql WHERE `Tenant_code` IS NULL OR `Tenant_code` = ''");
foreach ($tablesDonnees as $nomTable) {
    executerMigration("UPDATE `$nomTable` SET `Tenant_code` = $tenantSql WHERE `Tenant_code` IS NULL OR `Tenant_code` = ''");
}

foreach ($classes as $classe) {
    indexTenant(new $classe());
}

// L'unicité d'une facture par devis doit elle aussi être limitée à l'entreprise.
$indexFactures = [];
foreach (db->getResult('SHOW INDEX FROM `facture`') ?: [] as $ligne) {
    if ((int) $ligne['Non_unique'] === 0 && $ligne['Key_name'] !== 'PRIMARY') {
        $indexFactures[$ligne['Key_name']][(int) $ligne['Seq_in_index']] = $ligne['Column_name'];
    }
}
foreach ($indexFactures as &$colonnes) {
    ksort($colonnes);
    $colonnes = array_values($colonnes);
}
unset($colonnes);
$aFactureParDevis = false;
foreach ($indexFactures as $nomIndex => $colonnes) {
    if ($colonnes === ['numero_devis']) {
        executerMigration("ALTER TABLE `facture` DROP INDEX `$nomIndex`");
    } elseif ($colonnes === ['Tenant_code', 'numero_devis']) {
        $aFactureParDevis = true;
    }
}
if (!$aFactureParDevis) {
    executerMigration('ALTER TABLE `facture` ADD UNIQUE KEY `uk_facture_devis_tenant` (`Tenant_code`, `numero_devis`)');
}

// Sauvegarde les anciennes données métier avant de vider les tables actives.
$suffixe = date('YmdHis');
$archives = [];
foreach ($tablesDonnees as $nomTable) {
    $compte = db->getResult("SELECT COUNT(*) AS nombre FROM `$nomTable`");
    if ((int) ($compte[0]['nombre'] ?? 0) === 0) {
        continue;
    }
    $nomArchive = 'archive_' . $suffixe . '_' . $nomTable;
    executerMigration("CREATE TABLE `$nomArchive` LIKE `$nomTable`");
    executerMigration("INSERT INTO `$nomArchive` SELECT * FROM `$nomTable`");
    $archives[$nomTable] = $nomArchive;
}

db->getConnect()->exec('SET FOREIGN_KEY_CHECKS = 0');
db->beginTransaction();
try {
    foreach ($tablesDonnees as $nomTable) {
        executerMigration("DELETE FROM `$nomTable`");
    }
    db->commit();
} catch (Throwable $exception) {
    db->rollback();
    db->getConnect()->exec('SET FOREIGN_KEY_CHECKS = 1');
    throw $exception;
}
db->getConnect()->exec('SET FOREIGN_KEY_CHECKS = 1');
executerMigration("INSERT INTO `application_migrations` (`migration_key`, `completed_at`) VALUES ('tenant_isolation_v1', NOW())");

echo "Migration multi-entreprise effectuée.\n";
echo "Les comptes et paramètres d'entreprise sont conservés.\n";
echo "Les anciennes données métier ont été archivées puis retirées des tables actives.\n";
foreach ($archives as $nomTable => $nomArchive) {
    echo "  $nomTable -> $nomArchive\n";
}