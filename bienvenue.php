<?php
/* Lien reçu par e-mail : la personne choisit son mot de passe (invitation ou mot de passe oublié). */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

if (!is_installed()) { header('Location: install.php'); exit; }
force_https();
ensure_upgraded();
start_session();
header('Referrer-Policy: no-referrer');

$raw = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$u = find_token($raw);
$err = null;

if ($u && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $n1 = (string)($_POST['n1'] ?? ''); $n2 = (string)($_POST['n2'] ?? '');
  if (!csrf_ok($_POST['csrf'] ?? null)) $err = 'La page a expiré : réessayez.';
  elseif (mb_strlen($n1) < 10) $err = 'Le mot de passe doit faire au moins 10 caractères.';
  elseif ($n1 !== $n2) $err = 'Les deux mots de passe ne sont pas identiques.';
  else {
    $pdo = db();
    $pdo->prepare('UPDATE ' . t('users') . ' SET mdp = ?, session_gen = session_gen + 1, derniere_connexion = NOW() WHERE id = ?')->execute([password_hash($n1, PASSWORD_DEFAULT), $u['id']]);
    $pdo->prepare('DELETE FROM ' . t('tokens') . ' WHERE user_id = ?')->execute([$u['id']]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['gen'] = (int)$u['session_gen'] + 1;
    $_SESSION['seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    header('Location: ./'); exit;
  }
}

page_open($u && $u['kind'] === 'invite' ? 'Bienvenue' : 'Nouveau mot de passe');
if (!$u): ?>
<div class="card">
  <h1>Lien expiré</h1>
  <p class="lead">Ce lien n'est plus valable : il a déjà servi ou il a expiré. Demandez une nouvelle invitation à une co-fondatrice, ou utilisez « Mot de passe oublié ».</p>
  <a class="btn primary" href="oubli.php">Mot de passe oublié</a> <a class="btn" href="login.php">Connexion</a>
</div>
<?php else: ?>
<div class="card">
  <h1><?= $u['kind'] === 'invite' ? 'Bienvenue ' . h(trim(explode(' ', (string)$u['nom'])[0])) : 'Nouveau mot de passe' ?></h1>
  <p class="lead"><?= $u['kind'] === 'invite' ? 'Choisissez votre mot de passe pour accéder à la plateforme Celene.' : 'Choisissez votre nouveau mot de passe.' ?> Identifiant : <b><?= h($u['email']) ?></b></p>
  <?php flash_box(null, $err); ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="t" value="<?= h($raw) ?>">
    <input type="email" value="<?= h($u['email']) ?>" autocomplete="username" hidden>
    <label>Mot de passe <small>10 caractères minimum</small><input type="password" name="n1" minlength="10" autocomplete="new-password" required autofocus></label>
    <label>Confirmation<input type="password" name="n2" minlength="10" autocomplete="new-password" required></label>
    <button class="btn primary full">Enregistrer et accéder à la plateforme</button>
  </form>
</div>
<?php endif;
page_close();
