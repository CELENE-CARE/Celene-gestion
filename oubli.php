<?php
/* Mot de passe oublié : envoie un lien par e-mail (même réponse que le compte existe ou non). */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

if (!is_installed()) { header('Location: install.php'); exit; }
force_https();
ensure_upgraded();
start_session();

$done = false; $err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $pdo = db();
  $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
  $st = $pdo->prepare('SELECT COUNT(*) FROM ' . t('attempts') . ' WHERE ip = ? AND ts > ?'); $st->execute([$ip, time() - 900]);
  if (!csrf_ok($_POST['csrf'] ?? null)) $err = 'La page a expiré : réessayez.';
  elseif ((int)$st->fetchColumn() >= 8) $err = 'Trop de demandes. Patientez un quart d\'heure.';
  else {
    $pdo->prepare('INSERT INTO ' . t('attempts') . ' (ip, ts) VALUES (?, ?)')->execute([$ip, time()]);
    $st = $pdo->prepare('SELECT * FROM ' . t('users') . ' WHERE email = ? AND actif = 1');
    $st->execute([mb_strtolower(trim((string)($_POST['email'] ?? '')))]);
    if ($u = $st->fetch()) send_access_link($u, 'reset');
    $done = true;
  }
}

page_open('Mot de passe oublié');
?>
<div class="card">
  <h1>Mot de passe oublié</h1>
  <?php if ($done): ?>
    <p class="lead">Si cette adresse correspond à un compte, un e-mail vient de partir avec un lien pour choisir un nouveau mot de passe (valable 2 heures). Pensez à regarder dans les indésirables.</p>
    <a class="btn" href="login.php">Retour à la connexion</a>
  <?php else: ?>
    <p class="lead">Indiquez votre e-mail : vous recevrez un lien pour choisir un nouveau mot de passe.</p>
    <?php flash_box(null, $err); ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <label>E-mail<input type="email" name="email" autocomplete="username" required autofocus></label>
      <button class="btn primary full">Recevoir le lien</button>
    </form>
    <p class="note" style="margin:18px 0 0"><a href="login.php">Retour à la connexion</a></p>
  <?php endif; ?>
</div>
<?php page_close();
