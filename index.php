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
/* Version des fichiers dans les liens : le navigateur recharge toujours la dernière mise en forme et le dernier code */
$v = fn($f) => $f . '?v=' . @filemtime(__DIR__ . '/' . $f);
echo str_replace(
  ['<!--CELENE_HEAD-->', '<!--CELENE_LOGOUT-->', '"css/point.css"', '"js/backend.js"', '"js/point.js"'],
  [$head, $logout, '"' . $v('css/point.css') . '"', '"' . $v('js/backend.js') . '"', '"' . $v('js/point.js') . '"'],
  $html);
