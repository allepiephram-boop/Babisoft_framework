<?php
// Chargement de l'application pour les scripts en ligne de commande
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
chdir(dirname(__DIR__));
$_SERVER += ['REQUEST_METHOD' => 'CLI', 'REMOTE_ADDR' => '127.0.0.1', 'REQUEST_URI' => '/'];
require 'vendor/env.php';
require 'vendor/meta/global.config.php';
require 'vendor/app.main.php';
require 'vendor/configs/configs.php';
