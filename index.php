<?php
/* Point d'entrée : vérifie la connexion puis sert l'application. */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
$me = require_login_page();
security_headers();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$html = file_get_contents(__DIR__ . '/inc/app.html');
$head = '<meta name="csrf" content="' . h(csrf_token()) . '"><meta name="robots" content="noindex, nofollow">';
$logout = '<form id="logout-form" method="post" action="logout.php" hidden><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"></form>';
echo str_replace(['<!--CELENE_HEAD-->', '<!--CELENE_LOGOUT-->'], [$head, $logout], $html);
