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

page_open('Connexion');
?>
<div class="card">
  <h1>Connexion</h1>
  <p class="lead">Accès réservé à l'équipe du centre Selene.</p>
  <?php flash_box($info, $err); ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <label>E-mail<input type="email" name="email" value="<?= h($email) ?>" autocomplete="username" required autofocus></label>
    <label>Mot de passe<input type="password" name="mdp" autocomplete="current-password" required></label>
    <button class="btn primary full">Se connecter</button>
  </form>
  <p class="note" style="margin:18px 0 0">Mot de passe oublié ? Demandez à une co-fondatrice de vous en attribuer un nouveau.</p>
</div>
<?php page_close();
