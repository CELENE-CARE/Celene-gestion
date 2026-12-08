<?php
/* Assistant d'installation : à ouvrir une seule fois, puis à supprimer du serveur. */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/schema.php';

$err = null; $done = false; $manual = null;

if (is_installed()) {
  page_open('Installation');
  echo '<div class="card"><h1>Déjà installée</h1><p class="lead">La plateforme est déjà configurée. Pour des raisons de sécurité, supprimez le fichier <b>install.php</b> de votre hébergement (avec FileZilla).</p><a class="btn primary" href="login.php">Aller à la connexion</a></div>';
  page_close(); exit;
}

$v = fn($k, $d = '') => trim((string)($_POST[$k] ?? $d));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $host = $v('db_host'); $name = $v('db_name'); $user = $v('db_user'); $pass = (string)($_POST['db_pass'] ?? ''); $port = (int)($v('db_port', '3306') ?: 3306);
  $aNom = $v('a_nom'); $aMail = mb_strtolower($v('a_email')); $aPass = (string)($_POST['a_pass'] ?? ''); $aPass2 = (string)($_POST['a_pass2'] ?? '');
  $key = $v('anthropic_key');
  if (!$host || !$name || !$user) $err = 'Renseignez le serveur, le nom de la base et l\'utilisateur MySQL.';
  elseif (!$aNom || !filter_var($aMail, FILTER_VALIDATE_EMAIL)) $err = 'Indiquez votre nom et une adresse e-mail valide.';
  elseif (mb_strlen($aPass) < 10) $err = 'Le mot de passe doit faire au moins 10 caractères.';
  elseif ($aPass !== $aPass2) $err = 'Les deux mots de passe ne sont pas identiques.';
  else {
    try {
      $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      create_schema($pdo, 'celene_');
      $n = (int)$pdo->query('SELECT COUNT(*) FROM celene_users')->fetchColumn();
      if ($n === 0) {
        $st = $pdo->prepare('INSERT INTO celene_users (email, nom, mdp, niveau, proprietaire, actif, cree) VALUES (?, ?, ?, \'admin\', 1, 1, NOW())');
        $st->execute([$aMail, $aNom, password_hash($aPass, PASSWORD_DEFAULT)]);
      }
      $ex = fn($s) => var_export($s, true);
      $conf = "<?php\n/* Configuration Celene — généré par install.php le " . date('d/m/Y H:i') . ". Ne pas publier ce fichier. */\n"
        . "const DB_HOST = " . $ex($host) . ";\nconst DB_PORT = " . $port . ";\nconst DB_NAME = " . $ex($name) . ";\nconst DB_USER = " . $ex($user) . ";\nconst DB_PASS = " . $ex($pass) . ";\nconst DB_PREFIX = 'celene_';\n"
        . "const CELENE_FORCE_HTTPS = " . (is_https() ? 'true' : 'false') . ";\n"
        . "/* Rédaction automatique par Claude (facultatif) : clé API Anthropic, à créer sur console.anthropic.com */\n"
        . "const ANTHROPIC_API_KEY = " . $ex($key) . ";\nconst ANTHROPIC_MODEL = 'claude-sonnet-5-5';\n"
        . "/* Taille maximale d'un visuel importé (en octets) */\nconst UPLOAD_MAX = 20 * 1024 * 1024;\n";
      if (@file_put_contents(CONFIG_FILE, $conf) === false) $manual = $conf; else $done = true;
    } catch (PDOException $e) {
      $err = 'Connexion à MySQL impossible : vérifiez le serveur, le nom de la base, l\'utilisateur et le mot de passe. (' . $e->getMessage() . ')';
    }
  }
}

page_open('Installation');
if ($done) {
  echo '<div class="card"><h1>C\'est installé</h1><p class="lead">La base de données est prête et votre compte co-fondatrice est créé.</p>';
  echo '<div class="msg err"><b>Dernière étape importante :</b> supprimez maintenant le fichier <b>install.php</b> de votre hébergement avec FileZilla.</div>';
  echo '<a class="btn primary full" href="login.php">Me connecter</a></div>';
  page_close(); exit;
}
if ($manual) {
  echo '<div class="card"><h1>Presque fini</h1><p class="lead">Les tables sont créées, mais le serveur refuse d\'écrire le fichier de configuration. Créez un fichier <b>config.php</b> dans le dossier <b>inc</b> avec exactement ce contenu, puis supprimez install.php :</p><pre>' . h($manual) . '</pre><a class="btn primary" href="login.php">Me connecter</a></div>';
  page_close(); exit;
}
?>
<div class="card">
  <h1>Installation</h1>
  <p class="lead">Deux minutes : relier la plateforme à votre base MySQL OVH, puis créer votre compte.</p>
  <?php flash_box(null, $err); ?>
  <?php if (!is_https()): ?><div class="msg err">Vous n'êtes pas en <b>https</b>. Activez d'abord le certificat SSL dans votre espace OVH, puis rouvrez cette page avec https://, sinon les mots de passe circuleront en clair.</div><?php endif; ?>
  <form method="post" autocomplete="off">
    <h2>Base de données MySQL</h2>
    <p class="note" style="margin-top:-6px">Dans l'espace client OVH : Hébergements › votre hébergement › onglet « Bases de données ».</p>
    <label>Serveur <small>ex. nomdelabase.mysql.db</small><input name="db_host" value="<?= h($v('db_host')) ?>" required></label>
    <div class="grid2">
      <label>Nom de la base<input name="db_name" value="<?= h($v('db_name')) ?>" required></label>
      <label>Port<input name="db_port" value="<?= h($v('db_port', '3306')) ?>" inputmode="numeric"></label>
    </div>
    <label>Utilisateur<input name="db_user" value="<?= h($v('db_user')) ?>" required></label>
    <label>Mot de passe de la base<input type="password" name="db_pass"></label>
    <h2 style="margin-top:22px">Votre compte co-fondatrice</h2>
    <label>Prénom et nom<input name="a_nom" value="<?= h($v('a_nom')) ?>" required></label>
    <label>E-mail<input type="email" name="a_email" value="<?= h($v('a_email')) ?>" required></label>
    <div class="grid2">
      <label>Mot de passe <small>10 caractères minimum</small><input type="password" name="a_pass" minlength="10" required autocomplete="new-password"></label>
      <label>Confirmation<input type="password" name="a_pass2" minlength="10" required autocomplete="new-password"></label>
    </div>
    <details style="margin:6px 0 18px"><summary>Rédaction automatique par Claude (facultatif)</summary>
      <label>Clé API Anthropic <small>commence par sk-ant-… · laissez vide pour désactiver</small><input name="anthropic_key" value="<?= h($v('anthropic_key')) ?>"></label>
    </details>
    <button class="btn primary full">Installer</button>
  </form>
</div>
<?php page_close();
