<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

if (!is_installed()) { header('Location: install.php'); exit; }
force_https();
start_session();
if (current_user()) { header('Location: ./'); exit; }

$err = null; $info = null; $email = '';
if (isset($_GET['expire'])) $info = 'Votre session a expiré : reconnectez-vous.';
if (isset($_GET['sortie'])) $info = 'Vous êtes déconnectée.';

$ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
$pdo = db();
$pdo->prepare('DELETE FROM ' . t('attempts') . ' WHERE ts < ?')->execute([time() - 3600]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
  $pass = (string)($_POST['mdp'] ?? '');
  $st = $pdo->prepare('SELECT COUNT(*) FROM ' . t('attempts') . ' WHERE ip = ? AND ts > ?');
  $st->execute([$ip, time() - 900]);
  if (!csrf_ok($_POST['csrf'] ?? null)) {
    $err = 'La page a expiré : réessayez.';
  } elseif ((int)$st->fetchColumn() >= 8) {
    $err = 'Trop de tentatives. Patientez un quart d\'heure avant de réessayer.';
  } else {
    $st = $pdo->prepare('SELECT * FROM ' . t('users') . ' WHERE email = ?');
    $st->execute([$email]);
    $u = $st->fetch();
    $hash = $u['mdp'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT); /* même durée de calcul, compte connu ou non */
    if (password_verify($pass, $hash) && $u && (int)$u['actif'] === 1) {
      if (password_needs_rehash($u['mdp'], PASSWORD_DEFAULT)) $pdo->prepare('UPDATE ' . t('users') . ' SET mdp = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
      session_regenerate_id(true);
      $_SESSION['uid'] = (int)$u['id'];
      $_SESSION['gen'] = (int)$u['session_gen'];
      $_SESSION['seen'] = time();
      $_SESSION['csrf'] = bin2hex(random_bytes(32));
      $pdo->prepare('UPDATE ' . t('users') . ' SET derniere_connexion = NOW() WHERE id = ?')->execute([$u['id']]);
      $pdo->prepare('DELETE FROM ' . t('attempts') . ' WHERE ip = ?')->execute([$ip]);
      header('Location: ./'); exit;
    }
    $pdo->prepare('INSERT INTO ' . t('attempts') . ' (ip, ts) VALUES (?, ?)')->execute([$ip, time()]);
    $err = 'E-mail ou mot de passe incorrect.';
  }
}

security_headers();
header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Connexion — Celene</title>
<link rel="icon" href="favicon.ico?v=1" sizes="any"><link rel="icon" type="image/svg+xml" href="img/favicon.svg?v=1"><link rel="apple-touch-icon" href="img/apple-touch-icon.png?v=1">
<link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,600;9..40,700&family=Martian+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/auth.css?v=<?= filemtime(__DIR__ . '/css/auth.css') ?>"></head>
<body class="lg-body">
<main class="lg">
  <section class="lg-photo" aria-hidden="true">
    <div class="lg-photo-in">
      <div class="lg-mark"><?= CELENE_LOGO ?></div>
      <p class="lg-tag">Centre de santé des femmes · Paris</p>
    </div>
  </section>
  <section class="lg-form">
    <div class="lg-box">
      <h1>Bonjour</h1>
      <p class="lead">Accès réservé à l'équipe du centre Celene.</p>
      <?php flash_box($info, $err); ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <label>E-mail<input type="email" name="email" value="<?= h($email) ?>" autocomplete="username" required autofocus></label>
        <label>Mot de passe<input type="password" name="mdp" autocomplete="current-password" required></label>
        <button class="btn primary full">Se connecter</button>
      </form>
      <p class="note lg-help"><a href="oubli.php">Mot de passe oublié ?</a></p>
    </div>
  </section>
</main>
</body></html>
