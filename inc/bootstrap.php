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
];

/* Données propres à chaque centre : rangées sous c/<centre>/… dans la base.
   Tout le reste (équipe, recrutement, communication, contacts, formation, événements, locaux…) est commun au réseau. */
const PER_CENTRE = ['config', 'planning', 'absences', 'remplacements', 'notifs', 'frequentation',
  'factu', 'releves', 'studio', 'depenses', 'finance'];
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

function send_mail(string $to, string $subject, string $body): bool {
  $host = preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
  $from = cfgv('MAIL_FROM', '') ?: 'noreply@' . $host;
  $headers = "From: =?UTF-8?B?" . base64_encode('Celene') . "?= <$from>\r\n"
    . "Reply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
}

/* Envoie l'invitation (nouveau compte) ou le lien de nouveau mot de passe. Renvoie [envoyé ?, lien]. */
function send_access_link(array $u, string $kind, string $par = ''): array {
  $link = base_url() . 'bienvenue.php?t=' . create_token((int)$u['id'], $kind);
  $prenom = trim(explode(' ', (string)$u['nom'])[0]);
  if ($kind === 'invite') {
    $subject = 'Votre accès à la plateforme Celene';
    $body = "Bonjour $prenom,\n\n" . ($par ? "$par vous a ouvert un accès à la plateforme de gestion du centre Celene." : 'Un accès à la plateforme de gestion du centre Celene vous a été ouvert.') . "\n\n"
      . "Pour choisir votre mot de passe, cliquez sur ce lien (valable 3 jours) :\n$link\n\n"
      . "Votre identifiant : {$u['email']}\nAdresse de la plateforme : " . base_url() . "\n\nÀ bientôt,\nL'équipe Celene\n";
  } else {
    $subject = 'Choisir un nouveau mot de passe — Celene';
    $body = "Bonjour $prenom,\n\nPour choisir un nouveau mot de passe sur la plateforme Celene, cliquez sur ce lien (valable 2 heures) :\n$link\n\n"
      . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message : votre mot de passe actuel reste valable.\n\nL'équipe Celene\n";
  }
  return [send_mail($u['email'], $subject, $body), $link];
}
