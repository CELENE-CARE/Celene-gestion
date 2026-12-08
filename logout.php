<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
if (!is_installed()) { header('Location: install.php'); exit; }
start_session();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok($_POST['csrf'] ?? null)) {
  session_destroy_all();
  header('Location: login.php?sortie=1'); exit;
}
header('Location: ./'); exit;
