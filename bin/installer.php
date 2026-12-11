<?php
// Crée ou complète les tables. À lancer en ligne de commande : php bin/installer.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$_GET['SystemUpdateSchema'] = 1;
require __DIR__ . '/amorce.php';
