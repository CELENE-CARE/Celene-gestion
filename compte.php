<?php
/* Mon compte (mot de passe) et, pour les co-fondatrices, gestion des comptes de l'équipe. */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

$me = require_login_page();
$pdo = db();
ensure_upgraded();
$C = t('centres'); $UC = t('user_centres');
$U = t('users');
$isAdmin = $me['niveau'] === 'admin';
$ok = null; $err = null; $shown = null;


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

  if ($isAdmin && in_array($act, ['ctr_new', 'ctr_nom', 'ctr_actif', 'ctr_up'], true)) {
    if ($act === 'ctr_new') {
      $nom = trim((string)($_POST['nom'] ?? ''));
      if (!$nom) $err = 'Donnez un nom au centre.';
      else {
        $id = new_centre_id();
        $ordre = (int)$pdo->query("SELECT COALESCE(MAX(ordre), 0) + 1 FROM $C")->fetchColumn();
        $pdo->prepare("INSERT INTO $C (id, nom, ordre, actif, cree) VALUES (?, ?, ?, 1, NOW())")->execute([$id, $nom, $ordre]);
        /* Le nouveau centre reprend les réglages (salles, créneaux, menus, modèles) du premier centre : à ajuster ensuite dans Accès & paramètres */
        $src = $pdo->query("SELECT id FROM $C WHERE id <> " . $pdo->quote($id) . " ORDER BY actif DESC, ordre LIMIT 1")->fetchColumn();
        if ($src) {
          $st = $pdo->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?'); $st->execute(['c/' . $src . '/config/app']);
          $d = $st->fetchColumn();
          if ($d !== false) $pdo->prepare('INSERT INTO ' . t('docs') . ' (path, parent, data, maj, par) VALUES (?, ?, ?, NOW(), ?)')->execute(['c/' . $id . '/config/app', 'c/' . $id . '/config', $d, uid_of($me)]);
        }
        $pdo->exec('UPDATE ' . t('meta') . " SET v = v + 1 WHERE k = 'rev'");
        $ok = 'Centre « ' . $nom . ' » créé. Il reprend les salles et les créneaux du premier centre : ajustez-les dans Accès & paramètres une fois dans ce centre.';
      }
    } else {
      $st = $pdo->prepare("SELECT * FROM $C WHERE id = ?"); $st->execute([(string)($_POST['cid'] ?? '')]); $ctr = $st->fetch();
      if (!$ctr) $err = 'Centre introuvable.';
      elseif ($act === 'ctr_nom') { $nom = trim((string)($_POST['nom'] ?? '')); if ($nom) { $pdo->prepare("UPDATE $C SET nom = ? WHERE id = ?")->execute([$nom, $ctr['id']]); $ok = 'Centre renommé.'; } }
      elseif ($act === 'ctr_actif') {
        $actifs = (int)$pdo->query("SELECT COUNT(*) FROM $C WHERE actif = 1")->fetchColumn();
        if ((int)$ctr['actif'] && $actifs <= 1) $err = 'Il faut garder au moins un centre actif.';
        else { $pdo->prepare("UPDATE $C SET actif = 1 - actif WHERE id = ?")->execute([$ctr['id']]); $ok = (int)$ctr['actif'] ? 'Centre masqué : ses données sont conservées.' : 'Centre réactivé.'; }
      } elseif ($act === 'ctr_up') {
        $all = $pdo->query("SELECT id FROM $C ORDER BY ordre, nom")->fetchAll(PDO::FETCH_COLUMN);
        $i = array_search($ctr['id'], $all, true);
        if ($i > 0) { [$all[$i - 1], $all[$i]] = [$all[$i], $all[$i - 1]]; foreach ($all as $k => $cid) $pdo->prepare("UPDATE $C SET ordre = ? WHERE id = ?")->execute([$k + 1, $cid]); }
      }
    }
  }

  if ($isAdmin && $act === 'centres_user') {
    $st = $pdo->prepare("SELECT * FROM $U WHERE id = ?"); $st->execute([(int)($_POST['id'] ?? 0)]); $target = $st->fetch();
    if ($target) {
      $valid = array_column(all_centres(false), 'id');
      $pick = array_values(array_intersect($valid, array_map('strval', (array)($_POST['centres'] ?? []))));
      $pdo->prepare("DELETE FROM $UC WHERE user_id = ?")->execute([$target['id']]);
      foreach ($pick as $cid) $pdo->prepare("INSERT INTO $UC (user_id, centre_id) VALUES (?, ?)")->execute([$target['id'], $cid]);
      $ok = 'Centres de ' . $target['nom'] . ' enregistrés.';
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
      elseif (!isset(LEVEL_LABELS[$niv])) $err = 'Niveau d\'accès inconnu.';
      else {
        $st = $pdo->prepare("SELECT COUNT(*) FROM $U WHERE email = ?"); $st->execute([$email]);
        if ((int)$st->fetchColumn()) $err = 'Un compte existe déjà avec cet e-mail.';
        else {
          /* Mot de passe inutilisable tant que la personne n'a pas choisi le sien via le lien reçu */
          $pdo->prepare("INSERT INTO $U (email, nom, mdp, niveau, actif, cree) VALUES (?, ?, ?, ?, 1, NOW())")->execute([$email, $nom, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $niv]);
          $newId = (int)$pdo->lastInsertId();
          $act_c = all_centres();
          $pick = count($act_c) === 1 ? [$act_c[0]['id']] : array_values(array_intersect(array_column($act_c, 'id'), array_map('strval', (array)($_POST['centres'] ?? []))));
          foreach ($pick as $cid) $pdo->prepare("INSERT INTO $UC (user_id, centre_id) VALUES (?, ?)")->execute([$newId, $cid]);
          $st = $pdo->prepare("SELECT * FROM $U WHERE id = ?"); $st->execute([$newId]);
          [$sent, $link] = send_access_link($st->fetch(), 'invite', $me['nom']);
          if ($sent) $ok = 'Compte créé : ' . $nom . ' vient de recevoir un e-mail (' . $email . ') pour choisir son mot de passe.';
          else { $ok = 'Compte créé.'; $shown = ['nom' => $nom, 'email' => $email, 'link' => $link]; }
        }
      }
    } elseif ($act === 'niveau') {
      $niv = (string)($_POST['niveau'] ?? '');
      if (!isset(LEVEL_LABELS[$niv])) $err = 'Niveau d\'accès inconnu.';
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
      [$sent, $link] = send_access_link($target, $target['derniere_connexion'] ? 'reset' : 'invite', $me['nom']);
      if ($sent) $ok = 'E-mail envoyé à ' . $target['nom'] . ' (' . $target['email'] . ') pour choisir ' . ($target['derniere_connexion'] ? 'un nouveau' : 'son') . ' mot de passe.';
      else $shown = ['nom' => $target['nom'], 'email' => $target['email'], 'link' => $link];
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
  <h2>L'e-mail n'a pas pu partir</h2>
  <p style="margin:0 0 8px">Envoyez vous-même ce lien à <?= h($shown['nom']) ?> (<?= h($shown['email']) ?>) : il lui permet de choisir son mot de passe.</p>
  <input readonly value="<?= h($shown['link']) ?>" onclick="this.select()" style="font-size:13px;margin-bottom:8px">
  <p class="note" style="margin:0">Lien personnel, à usage unique, valable 3 jours pour une invitation et 2 heures pour un mot de passe oublié.</p>
</div>
<?php endif; ?>

<?php if ($isAdmin):
  $rows = $pdo->query("SELECT * FROM $U ORDER BY actif DESC, FIELD(niveau,'admin','interact','view','investor'), nom")->fetchAll();
  $centres = all_centres(false); $actC = array_values(array_filter($centres, fn($c) => (int)$c['actif']));
  $links = [];
  foreach ($pdo->query("SELECT user_id, centre_id FROM $UC") as $l) $links[(int)$l['user_id']][] = $l['centre_id']; ?>
<div class="card">
  <h2>Comptes de l'équipe <span class="muted" style="font-family:var(--sans);text-transform:none;letter-spacing:0;font-size:13px"><?= count($rows) ?></span></h2>
  <div class="tbl"><table>
    <thead><tr><th>Personne</th><th>Niveau d'accès</th><?php if (count($actC) > 1): ?><th>Centres</th><?php endif; ?><th>Dernière connexion</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $self = (int)$r['id'] === (int)$me['id']; $lock = $r['proprietaire'] && !$me['proprietaire']; ?>
      <tr style="<?= (int)$r['actif'] ? '' : 'opacity:.55' ?>">
        <td><b><?= h($r['nom']) ?></b><?= $r['proprietaire'] ? ' <span class="badge">Propriétaire</span>' : '' ?><?= (int)$r['actif'] ? '' : ' <span class="badge off">Désactivé</span>' ?><div class="muted" style="font-size:12.5px"><?= h($r['email']) ?></div></td>
        <td><?php if ($self || $lock): ?><?= h(LEVEL_LABELS[$r['niveau']] ?? $r['niveau']) ?><?php else: ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="niveau"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <select name="niveau" onchange="this.form.submit()" aria-label="Niveau d'accès de <?= h($r['nom']) ?>"><?php foreach (LEVEL_LABELS as $k => $l): ?><option value="<?= $k ?>" <?= $r['niveau'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></form><?php endif; ?></td>
        <?php if (count($actC) > 1): ?><td><?php if ($r['niveau'] === 'admin' || $r['niveau'] === 'investor'): ?><span class="muted">Tous</span><?php else: $mine = $links[(int)$r['id']] ?? []; ?>
          <form method="post" class="ctr-pick"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="centres_user"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <?php foreach ($actC as $c): ?><label class="ck"><input type="checkbox" name="centres[]" value="<?= h($c['id']) ?>" <?= in_array($c['id'], $mine, true) ? 'checked' : '' ?> onchange="this.form.submit()"> <?= h($c['nom']) ?></label><?php endforeach; ?>
          <?php if (!$mine): ?><div class="badge off" style="margin-top:4px">Aucun centre : pas d'accès</div><?php endif; ?></form><?php endif; ?></td><?php endif; ?>
        <td class="muted" style="white-space:nowrap"><?= $r['derniere_connexion'] ? h(date('d/m/Y H:i', strtotime($r['derniere_connexion']))) : 'jamais' ?></td>
        <td style="white-space:nowrap;text-align:right"><?php if (!$self && !$lock): ?>
          <form method="post" onsubmit="return confirm('Envoyer à <?= h(addslashes($r['nom'])) ?> un e-mail pour choisir son mot de passe ?')"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="reset"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sm"><?= $r['derniere_connexion'] ? 'Envoyer un lien de mot de passe' : 'Renvoyer l\'invitation' ?></button></form>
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
    <?php if (count($actC) > 1): ?><div style="grid-column:1/-1;margin-bottom:14px"><div style="font-size:13px;font-weight:600;color:var(--ink2);margin-bottom:6px">Centres <span class="muted" style="font-weight:500">(inutile pour une co-fondatrice, qui voit tout)</span></div><div class="row"><?php foreach ($actC as $c): ?><label class="ck"><input type="checkbox" name="centres[]" value="<?= h($c['id']) ?>"> <?= h($c['nom']) ?></label><?php endforeach; ?></div></div><?php endif; ?>
    <label style="grid-column:1/-1">Niveau d'accès<select name="niveau"><?php foreach (LEVEL_LABELS as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'view' ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <div style="grid-column:1/-1"><button class="btn primary">Créer le compte et envoyer l'invitation</button></div>
  </form>
  <p class="note" style="margin:14px 0 0">La personne reçoit aussitôt un e-mail avec un lien pour choisir elle-même son mot de passe (valable 3 jours). Le niveau d'accès protège les données : la comptabilité, les redevances, la communication et les comptes rendus d'entretien sont réservés aux co-fondatrices ; le recrutement et les modèles d'e-mails demandent au moins « assistante ». Le rôle affiché dans la plateforme (assistante, remplaçante, équipe soignante) se règle ensuite dans l'onglet Accès &amp; paramètres.</p>
</div>
<div class="card">
  <h2>Centres <span class="muted" style="font-family:var(--sans);text-transform:none;letter-spacing:0;font-size:13px"><?= count($actC) ?> actif<?= count($actC) > 1 ? 's' : '' ?></span></h2>
  <div class="tbl"><table><tbody>
  <?php foreach ($centres as $i => $c): ?>
    <tr style="<?= (int)$c['actif'] ? '' : 'opacity:.55' ?>">
      <td><form method="post" class="row" style="flex-wrap:nowrap"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="ctr_nom"><input type="hidden" name="cid" value="<?= h($c['id']) ?>"><input name="nom" value="<?= h($c['nom']) ?>" aria-label="Nom du centre" style="max-width:320px"><button class="btn sm">Renommer</button></form></td>
      <td style="white-space:nowrap;text-align:right">
        <?php if ($i > 0): ?><form method="post"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="ctr_up"><input type="hidden" name="cid" value="<?= h($c['id']) ?>"><button class="btn sm" aria-label="Monter dans la liste">↑</button></form><?php endif; ?>
        <form method="post"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="ctr_actif"><input type="hidden" name="cid" value="<?= h($c['id']) ?>"><button class="btn sm <?= (int)$c['actif'] ? 'danger' : '' ?>"><?= (int)$c['actif'] ? 'Masquer' : 'Réactiver' ?></button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <form method="post" class="row" style="margin-top:16px"><input type="hidden" name="csrf" value="<?= $tok ?>"><input type="hidden" name="act" value="ctr_new"><input name="nom" placeholder="Nom du nouveau centre, ex. Celene Lyon 6e" required style="flex:1;min-width:220px"><button class="btn primary">Ajouter un centre</button></form>
  <p class="note" style="margin:14px 0 0">Chaque centre a son planning, ses salles, ses absences, ses redevances, ses dépenses et sa comptabilité. L'équipe, le recrutement, la communication, les contacts, la formation, les événements et les projets de locaux sont communs à tout le réseau. Un centre masqué n'apparaît plus, mais ses données sont conservées.</p>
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
