<?php
// Interdit en base deux factures pour le même devis.
// À lancer une seule fois : php bin/une_facture_par_devis.php
require __DIR__ . '/amorce.php';

if (db->getResult("SHOW INDEX FROM facture WHERE Key_name = 'uk_facture_devis'")) {
    exit("La protection est déjà en place.\n");
}
$doublons = db->getResult('SELECT numero_devis, GROUP_CONCAT(numero) AS factures FROM facture
    GROUP BY numero_devis HAVING COUNT(*) > 1');
if ($doublons) {
    echo "Rien n'a été modifié. Plusieurs factures existent déjà pour un même devis :\n";
    foreach ($doublons as $d) {
        echo "  {$d['numero_devis']} : {$d['factures']}\n";
    }
    exit(1);
}
db->executeQuery('ALTER TABLE facture ADD UNIQUE KEY uk_facture_devis (numero_devis)');
echo "Protection ajoutée.\n";
