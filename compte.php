<?php
/* Mon compte (mot de passe) et, pour les co-fondatrices, gestion des comptes de l'équipe. */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

$me = require_login_page();
$pdo = db();
$U = t('users');
$isAdmin = $me['niveau'] === 'admin';
$ok = null; $err = null; $shown = null;

function temp_password(): string {
  $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  $s = '';
  for ($i = 0; $i < 12; $i++) $s .= $a[random_int(0, strlen($a) - 1)];
  return substr($s, 0, 4) . '-' . substr($s, 4, 4) . '-' . substr($s, 8, 4);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = (string)($_POST['act'] ?? '');
  if (!csrf_ok($_POST['csrf'] ?? null)) { $err = 'La page a expiré : réessayez.'; $act = ''; }

  if ($act === 'mdp') {
    $old = (string)($_POST['old'] ?? ''); $n1 = (string)($_POST['n1'] ?? ''); $n2 = (string)($_POST['n2'] ?? '');
    if (!password_verify($old, $me['mdp'])) $err = 'Mot de passe actuel incorrect.';
    elseif (mb_strlen($n1) < 10) $err = 'Le nouveau mot de passe doit faire au moins 10 caractères.';
    elseif ($n1 !== $n2) $err = 'Les deux nouveaux mots de passe ne sont pas identiques.';
    else {
      $pdo->prepare("UPDATE $U SET mdp = ?, session_gen = session_gen + 1 WHERE id = ?")->execute([password_hash($n1, PASSWORD_DEFAULT), $me['id']]);
      $_SESSION['gen'] = (int)$me['session_gen'] + 1;
      $ok = 'Mot de passe modifié. Vos autres appareils ont été déconnectés.';
    }
  }

  if ($isAdmin && in_array($act, ['creer', 'niveau', 'actif', 'reset', 'nom'], true)) {
    $target = null;
    if ($act !== 'creer') {
      $st = $pdo->prepare("SELECT * FROM $U WHERE id = ?"); $st->execute([(int)($_POST['id'] ?? 0)]); $target = $st->fetch();
      if (!$target) { $err = 'Compte introuvable.'; $act = ''; }
      elseif ($target['proprietaire'] && !$me['proprietaire'] && $act !== 'nom') { $err = 'Seule la propriétaire de la plateforme peut modifier ce compte.'; $act = ''; }
    }
    if ($act === 'creer') {
      $email = mb_strtolower(trim((string)($_POST['email'] ?? ''))); $nom = trim((string)($_POST['nom'] ?? '')); $niv = (string)($_POST['niveau'] ?? 'view');
      if (!$nom || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Indiquez un nom et une adresse e-mail valide.';
      elseif (!isset(LEVELS[$niv])) $err = 'Niveau d\'accès inconnu.';
      else {
        $st = $pdo->prepare("SELECT COUNT(*) FROM $U WHERE email = ?"); $st->execute([$email]);
        if ((int)$st->fetchColumn()) $err = 'Un compte existe déjà avec cet e-mail.';
        else {
          $tmp = temp_password();
          $pdo->prepare("INSERT INTO $U (email, nom, mdp, niveau, actif, cree) VALUES (?, ?, ?, ?, 1, NOW())")->execute([$email, $nom, password_hash($tmp, PASSWORD_DEFAULT), $niv]);
          $shown = ['nom' => $nom, 'email' => $email, 'mdp' => $tmp];
          $ok = 'Compte créé.';
        }
      }
    } elseif ($act === 'niveau') {
      $niv = (string)($_POST['niveau'] ?? '');
      if (!isset(LEVELS[$niv])) $err = 'Niveau d\'accès inconnu.';
      elseif ((int)$target['id'] === (int)$me['id'] && $niv !== 'admin') $err = 'Vous ne pouvez pas retirer vos propres droits de co-fondatrice.';
      else { $pdo->prepare("UPDATE $U SET niveau = ? WHERE id = ?")->execute([$niv, $target['id']]); $ok = 'Niveau d\'accès modifié pour ' . $target['nom'] . '.'; }
    } elseif ($act === 'actif') {
      if ((int)$target['id'] === (int)$me['id']) $err = 'Vous ne pouvez pas désactiver votre propre compte.';
      else {
        $v = (int)$target['actif'] ? 0 : 1;
        $pdo->prepare("UPDATE $U SET actif = ?, session_gen = session_gen + 1 WHERE id = ?")->execute([$v, $target['id']]);
        $ok = $target['nom'] . ($v ? ' peut de nouveau se connecter.' : ' ne peut plus se connecter (déconnexion immédiate).');
      }
    } elseif ($act === 'reset') {
      $tmp = temp_password();
      $pdo->prepare("UPDATE $U SET mdp = ?, session_gen = session_gen + 1 WHERE id = ?")->execute([password_hash($tmp, PASSWORD_DEFAULT), $target['id']]);
      $shown = ['nom' => $target['nom'], 'email' => $target['email'], 'mdp' => $tmp];
      $ok = 'Nouveau mot de passe attribué.';
    } elseif ($act === 'nom') {
      $nom = trim((string)($_POST['nom'] ?? ''));
      if ($nom) { $pdo->prepare("UPDATE $U SET nom = ? WHERE id = ?")->execute([$nom, $target['id']]); $ok = 'Nom modifié.'; }
    }
  }
  $st = $pdo->prepare("SELECT * FROM $U WHERE id = ?"); $st->execute([$me['id']]); $me = $st->fetch();
}

page_open('Mon compte', $isAdmin);
$tok = h(csrf_token());
?>
<div class="top"><div><h1>Mon compte</h1><p class="lead" style="margin:0"><?= h($me['nom']) ?> · <?= h($me['email']) ?> · <?= h(LEVEL_LABELS[$me['niveau']] ?? '') ?></p></div>
  <div class="row"><a class="btn" href="./">Retour à la plateforme</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?= $tok ?>"><button class="btn">Se déconnecter</button></form></div></div>
<?php flash_box($ok, $err); ?>
<?php if ($shown): ?>
<div class="card" style="border-color:var(--peach);background:var(--peach-soft)">
  <h2>À transmettre à <?= h($shown['nom']) ?></h2>
  <p style="margin:0 0 8px">Adresse : <b><?= h(($_SERVER['HTTP_HOST'] ?? '')) ?></b><br>Identifiant : <b><?= h($shown['email']) ?></b><br>Mot de passe provisoire : <b style="font-family:var(--serif);font-size:16px"><?= h($shown['mdp']) ?></b></p>
  <p class="note" style="margin:0">Ce mot de passe ne sera plus affiché. Transmettez-le de vive voix ou par SMS (pas dans le même e-mail que l'identifiant), et demandez à la personne de le changer dans « Mon compte » dès sa première connexion.</p>
</div>
<?php endif; ?>

<?php if ($isAdmin):
  $rows = $pdo->query("SELECT * FROM $U ORDER BY actif DESC, FIELD(niveau,'admin','interact','view'), nom")->fetchAll(); ?>
<div class="card">
  <h2>Comptes de l'équipe <span class="muted" style="font-family:var(--sans);text-transform:none;letter-spacing:0;font-size:13px"><?= count($rows) ?></span></h2>
  <div class="tbl"><table>
    <thead><tr><th>Personne</th><th>Niveau d'accès</th><th>Dernière connexion</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $self = (int)$r['id'] === (int)$me['id']; $lock = $r['proprietaire'] && !$me['proprietaire']; ?>
      <tr style="<?= (int)$r['actif'] ? '' : 'opacity:.55' ?>">
        <td><b><?= h($r['nom']) ?></b><?= $r['proprietaire'] ? ' <span class="badge">Propriétaire</span>' : '' ?><?= (int)$r['actif'] ? '' : ' <span class="badge off">Désactivé</span>' ?><div class="muted" style="font-size:12.5px"><?= h($r['email']) ?></div></td>
        <td><?php if ($self || $lock): ?><?= h(LEVEL_LABELS[$r['niveau']] ?? $r['niveau']) ?><?php else: ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="niveau"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <select name="niveau" onchange="this.form.submit()" aria-label="Niveau d'accès de <?= h($r['nom']) ?>"><?php foreach (LEVEL_LABELS as $k => $l): ?><option value="<?= $k ?>" <?= $r['niveau'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></form><?php endif; ?></td>
        <td class="muted" style="white-space:nowrap"><?= $r['derniere_connexion'] ? h(date('d/m/Y H:i', strtotime($r['derniere_connexion']))) : 'jamais' ?></td>
        <td style="white-space:nowrap;text-align:right"><?php if (!$self && !$lock): ?>
          <form method="post" onsubmit="return confirm('Attribuer un nouveau mot de passe à <?= h(addslashes($r['nom'])) ?> ?')"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="reset"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sm">Nouveau mot de passe</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="actif"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sm <?= (int)$r['actif'] ? 'danger' : '' ?>"><?= (int)$r['actif'] ? 'Désactiver' : 'Réactiver' ?></button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>
<div class="card">
  <h2>Créer un compte</h2>
  <form method="post" class="grid2"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="creer">
    <label>Prénom et nom<input name="nom" required></label>
    <label>E-mail<input type="email" name="email" required></label>
    <label style="grid-column:1/-1">Niveau d'accès<select name="niveau"><?php foreach (LEVEL_LABELS as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'view' ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <div style="grid-column:1/-1"><button class="btn primary">Créer le compte</button></div>
  </form>
  <p class="note" style="margin:14px 0 0">Un mot de passe provisoire est généré et affiché une seule fois. Le niveau d'accès protège les données : la comptabilité, les redevances, la communication et les comptes rendus d'entretien sont réservés aux co-fondatrices ; le recrutement et les modèles d'e-mails demandent au moins « assistante ». Le rôle affiché dans la plateforme (assistante, remplaçante, équipe soignante) se règle ensuite dans l'onglet Accès &amp; paramètres.</p>
</div>
<?php endif; ?>

<div class="card">
  <h2>Changer mon mot de passe</h2>
  <form method="post"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="mdp">
    <label>Mot de passe actuel<input type="password" name="old" autocomplete="current-password" required></label>
    <div class="grid2">
      <label>Nouveau mot de passe <small>10 caractères minimum</small><input type="password" name="n1" minlength="10" autocomplete="new-password" required></label>
      <label>Confirmation<input type="password" name="n2" minlength="10" autocomplete="new-password" required></label>
    </div>
    <button class="btn primary">Enregistrer</button>
  </form>
</div>
<?php page_close();
