<?php
/* Celene — socle commun : configuration, base MySQL, session, droits. */
declare(strict_types=1);

const CELENE_VERSION = '1.0';
date_default_timezone_set('Europe/Paris');
const LEVELS = ['view' => 1, 'interact' => 2, 'admin' => 3];
const LEVEL_LABELS = [
  'admin'    => 'Co-fondatrice (accès complet)',
  'interact' => 'Assistante ou remplaçante (peut modifier)',
  'view'     => 'Équipe soignante (consultation)',
  'investor' => 'Investisseur (voit tout, ne modifie rien)',
];

/* Règles d'accès aux données, par collection (reprises de la plateforme d'origine).
   read / write = niveau minimum. « self » : chacun ne peut écrire que sa propre fiche. */
const RULES = [
  ''             => ['read' => 'view',     'write' => 'interact'],
  'recrutement'  => ['read' => 'interact', 'write' => 'interact'],
  'candidatures' => ['read' => 'interact', 'write' => 'interact'],
  'modeles'      => ['read' => 'interact', 'write' => 'interact'],
  'envois'       => ['read' => 'interact', 'write' => 'interact'],
  'cabinets'     => ['read' => 'interact', 'write' => 'interact'],
  'finance'      => ['read' => 'admin',    'write' => 'admin'],
  'factu'        => ['read' => 'admin',    'write' => 'admin'],
  'releves'      => ['read' => 'admin',    'write' => 'admin'],
  'studio'       => ['read' => 'admin',    'write' => 'admin'],
  'depenses'     => ['read' => 'admin',    'write' => 'admin'],
  'locaux'       => ['read' => 'admin',    'write' => 'admin'],
  'comm'         => ['read' => 'admin',    'write' => 'admin'],
  'entretiensCR' => ['read' => 'admin',    'write' => 'admin'],
  'roles'        => ['read' => 'view',     'write' => 'admin'],
  'config'       => ['read' => 'view',     'write' => 'admin'],
  'inscrits'     => ['read' => 'view',     'write' => 'admin', 'self' => 'interact'],
  /* Staffs : dates gérées par l'admin, l'assistante et les organisatrices désignées ;
     chaque soignante écrit sa propre inscription (identifiant <staff>__<son compte>). */
  'staff'        => ['read' => 'view',     'write' => 'interact'],
  'staffinscr'   => ['read' => 'view',     'write' => 'interact'],
  /* Messages affichés sur les tableaux de bord : écrits par les co-fondatrices ; chacune note elle-même « lu » (tbmsglus/<son compte>). */
  'tbmsg'        => ['read' => 'view',     'write' => 'admin'],
  'tbmsglus'     => ['read' => 'view',     'write' => 'admin', 'self' => 'view'],
  'formations'   => ['read' => 'view',     'write' => 'admin'],
  'feinscr'      => ['read' => 'view',     'write' => 'admin', 'self' => 'view'],
  /* Les soignantes signalent un consommable manquant et déclarent leurs absences */
  'consodem'     => ['read' => 'view',     'write' => 'view'],
  'absences'     => ['read' => 'view',     'write' => 'view'],
  'notifs'       => ['read' => 'view',     'write' => 'view'],
  'entretiens'   => ['read' => 'view',     'write' => 'view'],
  'evenements'   => ['read' => 'view',     'write' => 'admin'],
];

/* Données propres à chaque centre : rangées sous c/<centre>/… dans la base.
   Tout le reste (équipe, recrutement, communication, contacts, formation, événements, locaux…) est commun au réseau. */
const PER_CENTRE = ['config', 'planning', 'absences', 'remplacements', 'notifs', 'frequentation',
  'factu', 'releves', 'studio', 'depenses', 'finance', 'staff', 'staffinscr', 'rpoffres', 'conso', 'consodem'];
const SCHEMA_VERSION = 3;

const CONFIG_FILE = __DIR__ . '/config.php';

function is_installed(): bool { return is_file(CONFIG_FILE); }

if (is_installed()) { require CONFIG_FILE; }

function cfgv(string $k, $def = null) { return defined($k) ? constant($k) : $def; }

function is_https(): bool {
  if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
  if (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
  if (strtolower($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on') return true;
  return (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function force_https(): void {
  if (cfgv('CELENE_FORCE_HTTPS', false) && !is_https() && PHP_SAPI !== 'cli') {
    header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
  }
}

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $dsn = 'mysql:host=' . cfgv('DB_HOST') . ';port=' . cfgv('DB_PORT', 3306) . ';dbname=' . cfgv('DB_NAME') . ';charset=utf8mb4';
  $pdo = new PDO($dsn, cfgv('DB_USER'), cfgv('DB_PASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  return $pdo;
}

function t(string $name): string { return cfgv('DB_PREFIX', 'celene_') . $name; }

function start_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  session_name('celene_sid');
  session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict']);
  session_start();
}

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function csrf_token(): string {
  start_session();
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
  return $_SESSION['csrf'];
}
function csrf_ok(?string $t): bool { return is_string($t) && hash_equals(csrf_token(), $t); }

/* Utilisateur connecté (relu en base à chaque requête : un compte désactivé est coupé tout de suite). */
function current_user(): ?array {
  static $u = false;
  if ($u !== false) return $u;
  start_session();
  $u = null;
  if (empty($_SESSION['uid'])) return null;
  if (time() - ($_SESSION['seen'] ?? 0) > 12 * 3600) { session_destroy_all(); return null; }
  $st = db()->prepare('SELECT * FROM ' . t('users') . ' WHERE id = ? AND actif = 1');
  $st->execute([$_SESSION['uid']]);
  $row = $st->fetch();
  if (!$row || (int)$row['session_gen'] !== (int)($_SESSION['gen'] ?? -1)) { session_destroy_all(); return null; }
  $_SESSION['seen'] = time();
  return $u = $row;
}

function session_destroy_all(): void {
  start_session();
  $_SESSION = [];
  if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
  }
  session_destroy();
}

function require_login_page(): array {
  if (!is_installed()) { header('Location: install.php'); exit; }
  force_https();
  $u = current_user();
  if (!$u) { header('Location: login.php'); exit; }
  return $u;
}

function uid_of(array $u): string { return 'u' . $u['id']; }
/* Lecture : un investisseur lit tout comme une co-fondatrice. Écriture : il ne peut rien modifier. */
function level_of(array $u): int { return $u['niveau'] === 'investor' ? LEVELS['admin'] : (LEVELS[$u['niveau']] ?? 1); }
function write_level_of(array $u): int { return $u['niveau'] === 'investor' ? 0 : (LEVELS[$u['niveau']] ?? 1); }

function security_headers(): void {
  header('X-Content-Type-Options: nosniff');
  header('X-Frame-Options: DENY');
  header('Referrer-Policy: same-origin');
}

function initials_avatar(string $name): string {
  $parts = preg_split('/\s+/u', trim($name)) ?: [];
  $ini = '';
  foreach (array_slice($parts, 0, 2) as $p) $ini .= mb_strtoupper(mb_substr($p, 0, 1));
  $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="60" height="60"><rect width="60" height="60" fill="#f0ece2"/><text x="30" y="38" font-family="Arial,sans-serif" font-size="22" font-weight="700" fill="#6f6955" text-anchor="middle">' . h($ini ?: '?') . '</text></svg>';
  return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/* ---------- Centres ---------- */
function new_centre_id(): string { return 'c' . bin2hex(random_bytes(4)); }

/* Mise à niveau automatique de la base (passage multi-centres) : crée les tables des centres,
   un premier centre, et y range les données existantes. Sans effet si c'est déjà fait. */
function ensure_upgraded(): void {
  static $done = false;
  if ($done) return;
  $done = true;
  $pdo = db();
  $st = $pdo->prepare('SELECT v FROM ' . t('meta') . " WHERE k = 'schema'");
  $st->execute();
  if ((int)$st->fetchColumn() >= SCHEMA_VERSION) return;
  require_once __DIR__ . '/schema.php';
  create_schema($pdo, cfgv('DB_PREFIX', 'celene_'));
  $pdo->beginTransaction();
  try {
    $st = $pdo->query('SELECT v FROM ' . t('meta') . " WHERE k = 'schema' FOR UPDATE");
    if ((int)$st->fetchColumn() >= SCHEMA_VERSION) { $pdo->commit(); return; }
    $n = (int)$pdo->query('SELECT COUNT(*) FROM ' . t('centres'))->fetchColumn();
    if ($n === 0) {
      $id = new_centre_id();
      $pdo->prepare('INSERT INTO ' . t('centres') . ' (id, nom, ordre, actif, cree) VALUES (?, ?, 1, 1, NOW())')->execute([$id, 'Centre principal']);
      /* Les données déjà saisies appartiennent au premier centre */
      $in = implode(',', array_fill(0, count(PER_CENTRE), '?'));
      $pdo->prepare('UPDATE ' . t('docs') . " SET path = CONCAT('c/', ?, '/', path), parent = CONCAT('c/', ?, '/', parent) WHERE SUBSTRING_INDEX(path, '/', 1) IN ($in)")
          ->execute(array_merge([$id, $id], PER_CENTRE));
      /* Les comptes existants (hors co-fondatrices) sont rattachés à ce centre */
      $pdo->prepare('INSERT IGNORE INTO ' . t('user_centres') . " (user_id, centre_id) SELECT id, ? FROM " . t('users') . " WHERE niveau <> 'admin'")->execute([$id]);
    }
    $pdo->exec('INSERT INTO ' . t('meta') . " (k, v) VALUES ('schema', " . SCHEMA_VERSION . ") ON DUPLICATE KEY UPDATE v = " . SCHEMA_VERSION);
    $pdo->exec('UPDATE ' . t('meta') . " SET v = v + 1 WHERE k = 'rev'");
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function all_centres(bool $activeOnly = true): array {
  return db()->query('SELECT * FROM ' . t('centres') . ($activeOnly ? ' WHERE actif = 1' : '') . ' ORDER BY ordre, nom')->fetchAll();
}

/* Centres visibles par un compte : tous pour une co-fondatrice, sinon ceux qui lui sont attribués. */
function centres_of(array $u): array {
  if ($u['niveau'] === 'admin' || $u['niveau'] === 'investor') return all_centres();
  $st = db()->prepare('SELECT c.* FROM ' . t('centres') . ' c JOIN ' . t('user_centres') . ' uc ON uc.centre_id = c.id WHERE uc.user_id = ? AND c.actif = 1 ORDER BY c.ordre, c.nom');
  $st->execute([$u['id']]);
  return $st->fetchAll();
}

/* ---------- Invitations et mots de passe par e-mail ---------- */
function base_url(): string {
  $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
  return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/';
}

/* Crée un lien à usage unique (invitation : 3 jours, mot de passe oublié : 2 heures). Seule l'empreinte est gardée en base. */
function create_token(int $userId, string $kind): string {
  $raw = bin2hex(random_bytes(24));
  $pdo = db();
  $pdo->prepare('DELETE FROM ' . t('tokens') . ' WHERE user_id = ? OR expires < ?')->execute([$userId, time()]);
  $pdo->prepare('INSERT INTO ' . t('tokens') . ' (hash, user_id, kind, expires) VALUES (?, ?, ?, ?)')
      ->execute([hash('sha256', $raw), $userId, $kind, time() + ($kind === 'invite' ? 72 : 2) * 3600]);
  return $raw;
}

function find_token(string $raw): ?array {
  if (!preg_match('/^[a-f0-9]{48}$/', $raw)) return null;
  $st = db()->prepare('SELECT t.kind, t.expires, u.* FROM ' . t('tokens') . ' t JOIN ' . t('users') . ' u ON u.id = t.user_id WHERE t.hash = ? AND t.expires > ? AND u.actif = 1');
  $st->execute([hash('sha256', $raw), time()]);
  return $st->fetch() ?: null;
}

function send_mail(string $to, string $subject, string $text, ?string $html = null): bool {
  $host = preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
  $from = cfgv('MAIL_FROM', '') ?: 'noreply@' . $host;
  $head = "From: =?UTF-8?B?" . base64_encode('Celene') . "?= <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\n";
  if ($html === null) {
    $headers = $head . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    $body = $text;
  } else {
    /* Texte + version mise en page, avec la bannière jointe dans le message (affichée sans téléchargement externe) */
    $r = 'rel_' . bin2hex(random_bytes(8)); $a = 'alt_' . bin2hex(random_bytes(8));
    $headers = $head . "Content-Type: multipart/related; boundary=\"$r\"\r\n";
    $body = "--$r\r\nContent-Type: multipart/alternative; boundary=\"$a\"\r\n\r\n"
      . "--$a\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
      . "--$a\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n"
      . "--$a--\r\n";
    $img = dirname(__DIR__) . '/img/email-banner.jpg';
    if (is_file($img)) $body .= "--$r\r\nContent-Type: image/jpeg; name=\"celene.jpg\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <banniere@celene>\r\nContent-Disposition: inline; filename=\"celene.jpg\"\r\n\r\n" . chunk_split(base64_encode((string)file_get_contents($img))) . "\r\n";
    $body .= "--$r--\r\n";
  }
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
}

/* Mise en page de l'e-mail : bannière Celene, texte, bouton, aux couleurs de la plateforme. */
function mail_html(string $title, array $paras, string $btnLabel, string $link, array $infos, string $foot): string {
  $p = ''; foreach ($paras as $x) $p .= '<p style="margin:0 0 16px;font:16px/1.6 Helvetica,Arial,sans-serif;color:#46443f">' . $x . '</p>';
  $inf = ''; foreach ($infos as $k => $v) $inf .= '<tr><td style="padding:6px 0;font:13px/1.4 Helvetica,Arial,sans-serif;color:#7c776b;width:150px">' . h($k) . '</td><td style="padding:6px 0;font:600 14px/1.4 Helvetica,Arial,sans-serif;color:#1d1d1b">' . h($v) . '</td></tr>';
  return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '</title></head>'
    . '<body style="margin:0;padding:0;background:#fff8f1"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fff8f1"><tr><td align="center" style="padding:28px 12px">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #ece4d9;border-radius:22px;overflow:hidden">'
    . '<tr><td><img src="cid:banniere@celene" width="560" alt="Celene — Centre de santé des femmes" style="display:block;width:100%;max-width:560px;height:auto;border:0"></td></tr>'
    . '<tr><td style="padding:36px 40px 12px">'
    . '<h1 style="margin:0 0 18px;font:500 22px/1.25 \'Courier New\',Courier,monospace;letter-spacing:.02em;text-transform:uppercase;color:#1d1d1b">' . h($title) . '</h1>' . $p
    . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:26px 0 28px"><tr><td style="border-radius:999px;background:#1d1d1b"><a href="' . h($link) . '" style="display:inline-block;padding:15px 30px;font:600 15px/1 Helvetica,Arial,sans-serif;color:#fff8f1;text-decoration:none;border-radius:999px">' . h($btnLabel) . '</a></td></tr></table>'
    . ($inf ? '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-top:1px solid #f4eee6;padding-top:10px;margin-bottom:18px">' . $inf . '</table>' : '')
    . '<p style="margin:0 0 8px;font:12.5px/1.6 Helvetica,Arial,sans-serif;color:#7c776b">Le bouton ne fonctionne pas ? Copiez ce lien dans votre navigateur :<br><a href="' . h($link) . '" style="color:#6f6955;word-break:break-all">' . h($link) . '</a></p>'
    . '</td></tr><tr><td style="padding:18px 40px 32px;font:13px/1.6 Helvetica,Arial,sans-serif;color:#7c776b">' . $foot . '</td></tr></table>'
    . '<p style="margin:18px 0 0;font:11px/1.5 \'Courier New\',Courier,monospace;letter-spacing:.08em;text-transform:uppercase;color:#a59f8b">Celene · Gestion du cabinet</p>'
    . '</td></tr></table></body></html>';
}

/* Envoie l'invitation (nouveau compte) ou le lien de nouveau mot de passe. Renvoie [envoyé ?, lien]. */
function send_access_link(array $u, string $kind, string $par = ''): array {
  $link = base_url() . 'bienvenue.php?t=' . create_token((int)$u['id'], $kind);
  $prenom = trim(explode(' ', (string)$u['nom'])[0]);
  if ($kind === 'invite') {
    $subject = 'Votre accès à la plateforme Celene';
    $intro = $par ? "$par vous a ouvert un accès à la plateforme de gestion du centre Celene." : 'Un accès à la plateforme de gestion du centre Celene vous a été ouvert.';
    $text = "Bonjour $prenom,\n\n$intro\n\nPour choisir votre mot de passe, cliquez sur ce lien (valable 3 jours) :\n$link\n\n"
      . "Votre identifiant : {$u['email']}\nAdresse de la plateforme : " . base_url() . "\n\nÀ bientôt,\nL'équipe Celene\n";
    $html = mail_html("Bienvenue $prenom", [h($intro), 'Choisissez votre mot de passe pour y accéder. Ce lien personnel est valable 3 jours.'],
      'Choisir mon mot de passe', $link, ['Identifiant' => $u['email'], 'Adresse' => base_url()], 'À bientôt,<br>L\'équipe Celene');
  } else {
    $subject = 'Choisir un nouveau mot de passe — Celene';
    $text = "Bonjour $prenom,\n\nPour choisir un nouveau mot de passe sur la plateforme Celene, cliquez sur ce lien (valable 2 heures) :\n$link\n\n"
      . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message : votre mot de passe actuel reste valable.\n\nL'équipe Celene\n";
    $html = mail_html("Bonjour $prenom", ['Pour choisir un nouveau mot de passe sur la plateforme Celene, cliquez sur le bouton ci-dessous. Ce lien est valable 2 heures.'],
      'Choisir un nouveau mot de passe', $link, ['Identifiant' => $u['email']], 'Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message : votre mot de passe actuel reste valable.<br><br>L\'équipe Celene');
  }
  return [send_mail($u['email'], $subject, $text, $html), $link];
}
