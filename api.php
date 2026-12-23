<?php
/* Celene — API de données. Remplace la base partagée de claude.ai par MySQL,
   avec les mêmes règles d'accès par niveau (lecture / modification / co-fondatrice). */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

const UPLOAD_DIR = __DIR__ . '/data/uploads/';
const MAX_DOC = 3 * 1024 * 1024;
const ALLOWED_MEDIA = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', 'image/tiff',
  'video/mp4', 'video/quicktime', 'video/webm', 'video/x-m4v'];

security_headers();

function out($data, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
  exit;
}
function fail(string $code, int $http, string $msg = ''): void { out(['error' => $code, 'message' => $msg], $http); }

if (!is_installed()) fail('unavailable', 503, 'Plateforme non installée.');
if (cfgv('CELENE_FORCE_HTTPS', false) && !is_https()) fail('bad_request', 400, 'HTTPS requis.');

$me = current_user();
if (!$me) fail('unauthenticated', 401);
session_write_close(); /* évite de bloquer les requêtes parallèles */
$UID = uid_of($me);
$LVL = level_of($me);
$WLVL = write_level_of($me);
ensure_upgraded();
$CENTRES = array_column(centres_of($me), null, 'id');
$act = (string)($_GET['a'] ?? '');

/* ---------- Fichiers importés (lecture) ---------- */
if ($act === 'file' && $_SERVER['REQUEST_METHOD'] === 'GET') {
  $id = (string)($_GET['id'] ?? '');
  if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('not_found', 404);
  $st = db()->prepare('SELECT * FROM ' . t('assets') . ' WHERE id = ?'); $st->execute([$id]); $a = $st->fetch();
  $f = UPLOAD_DIR . $id;
  if (!$a || !is_file($f)) fail('not_found', 404);
  serve_file($f, $a['type'], (int)filesize($f));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('bad_request', 405);
if (!csrf_ok($_SERVER['HTTP_X_CSRF'] ?? null)) fail('unauthenticated', 401, 'Jeton de sécurité invalide.');

/* ---------- Import de fichier (multipart) ---------- */
if ($act === 'upload') {
  if ($WLVL < LEVELS['interact']) fail('not_granted', 403);
  $f = $_FILES['file'] ?? null;
  if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
    $e = $f['error'] ?? -1;
    fail(in_array($e, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'quota_exceeded' : 'bad_request', 400, 'Fichier non reçu.');
  }
  $max = (int)cfgv('UPLOAD_MAX', 20 * 1024 * 1024);
  if ($f['size'] > $max) fail('quota_exceeded', 413);
  $type = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
  if (!in_array($type, ALLOWED_MEDIA, true)) fail('bad_request', 415, 'Format non accepté.');
  if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0750, true);
  $id = bin2hex(random_bytes(16));
  if (!move_uploaded_file($f['tmp_name'], UPLOAD_DIR . $id)) fail('unavailable', 500, 'Enregistrement du fichier impossible.');
  $nom = mb_substr(basename((string)$f['name']), 0, 250);
  db()->prepare('INSERT INTO ' . t('assets') . ' (id, nom, type, taille, cree, par) VALUES (?, ?, ?, ?, NOW(), ?)')->execute([$id, $nom, $type, (int)$f['size'], $UID]);
  out(['id' => $id, 'contentType' => $type, 'sizeBytes' => (int)$f['size']]);
}

$raw = file_get_contents('php://input') ?: '{}';
if (strlen($raw) > MAX_DOC + 4096) fail('quota_exceeded', 413);
$in = json_decode($raw);
if (!is_object($in)) fail('bad_request', 400);

try {
  switch ($act) {
    case 'me':
      out(['user' => [
          'id' => $UID, 'name' => $me['nom'], 'email' => $me['email'], 'avatarUrl' => initials_avatar($me['nom']),
          'isOwner' => (bool)$me['proprietaire'], 'canEdit' => $me['niveau'] === 'admin', 'level' => $me['niveau'],
        ],
        'centres' => array_values(array_map(fn($c) => ['id' => $c['id'], 'nom' => $c['nom']], $CENTRES)),
        'perCentre' => PER_CENTRE,
        'caps' => ['sample' => (bool)cfgv('ANTHROPIC_API_KEY', '') && $WLVL >= LEVELS['interact'], 'assets' => true, 'uploadMax' => (int)cfgv('UPLOAD_MAX', 20 * 1024 * 1024)],
        'rev' => current_rev()]);

    case 'rev':
      out(['rev' => current_rev()]);

    case 'query':
      $rev = current_rev();
      $res = [];
      foreach (array_slice((array)($in->q ?? []), 0, 60) as $q) $res[] = run_query($q);
      out(['rev' => $rev, 'r' => $res]);

    case 'write':
      out(run_write($in));

    case 'profiles':
      $ids = array_values(array_filter(array_map('strval', (array)($in->ids ?? [])), fn($x) => preg_match('/^u\d+$/', $x)));
      $prof = new stdClass();
      if ($ids) {
        $nums = array_map(fn($x) => (int)substr($x, 1), array_slice($ids, 0, 200));
        $st = db()->prepare('SELECT id, nom FROM ' . t('users') . ' WHERE id IN (' . implode(',', array_fill(0, count($nums), '?')) . ')');
        $st->execute($nums);
        foreach ($st as $r) $prof->{'u' . $r['id']} = ['id' => 'u' . $r['id'], 'name' => $r['nom'], 'avatarUrl' => initials_avatar($r['nom'])];
      }
      out(['profiles' => $prof]);

    case 'search':
      if ($LVL < LEVELS['interact']) fail('permission_denied', 403);
      $q = trim((string)($in->q ?? ''));
      if (mb_strlen($q) < 2) out(['hits' => []]);
      $st = db()->prepare('SELECT id, nom FROM ' . t('users') . ' WHERE actif = 1 AND (nom LIKE ? OR email LIKE ?) ORDER BY nom LIMIT 10');
      $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
      $st->execute([$like, $like]);
      out(['hits' => array_map(fn($r) => ['id' => 'u' . $r['id'], 'name' => $r['nom']], $st->fetchAll())]);

    case 'asset_delete':
      if ($WLVL < LEVELS['interact']) fail('not_granted', 403);
      $id = (string)($in->id ?? '');
      if (preg_match('/^[a-f0-9]{32}$/', $id)) {
        db()->prepare('DELETE FROM ' . t('assets') . ' WHERE id = ?')->execute([$id]);
        @unlink(UPLOAD_DIR . $id);
      }
      out(['ok' => true]);

    /* Comptes créés d'un coup à partir des fiches Équipe, SANS envoyer d'e-mail (invitation envoyée plus tard depuis Mon compte). */
    case 'comptes_equipe':
      if ($WLVL < LEVELS['admin']) fail('not_granted', 403);
      $valid = array_column(all_centres(), 'id');
      $res = ['crees' => [], 'relies' => [], 'deja' => [], 'erreurs' => []];
      foreach (array_slice((array)($in->items ?? []), 0, 300) as $it) {
        $email = mb_strtolower(trim((string)($it->email ?? ''))); $nom = trim((string)($it->nom ?? ''));
        $role = (string)($it->role ?? 'equipe'); $eq = (string)($it->equipeId ?? '');
        if (!in_array($role, ['equipe', 'infirmiere', 'assistante', 'remplacante'], true)) $role = 'equipe';
        $niv = in_array($role, ['assistante', 'remplacante'], true) ? 'interact' : 'view';
        if (!$nom || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[\w-]{1,80}$/', $eq)) { $res['erreurs'][] = $nom ?: $email; continue; }
        $st = db()->prepare('SELECT * FROM ' . t('users') . ' WHERE email = ?'); $st->execute([$email]); $u = $st->fetch();
        $path = null;
        if ($u) {
          $path = 'roles/u' . $u['id'];
          $st = db()->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?'); $st->execute([$path]);
          $d = json_decode((string)$st->fetchColumn(), true); if (!is_array($d)) $d = [];
          if (!empty($d['equipeId'])) { $res['deja'][] = $nom; continue; }
          $d['equipeId'] = $eq; $res['relies'][] = $nom;
        } else {
          db()->prepare('INSERT INTO ' . t('users') . ' (email, nom, mdp, niveau, actif, cree) VALUES (?, ?, ?, ?, 1, NOW())')->execute([$email, $nom, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $niv]);
          $id = (int)db()->lastInsertId();
          $pick = array_values(array_intersect($valid, array_map('strval', (array)($it->centres ?? []))));
          if (!$pick) $pick = $valid;
          foreach ($pick as $cid) db()->prepare('INSERT INTO ' . t('user_centres') . ' (user_id, centre_id) VALUES (?, ?)')->execute([$id, $cid]);
          $path = 'roles/u' . $id; $d = ['role' => $role, 'equipeId' => $eq]; $res['crees'][] = $nom;
        }
        db()->prepare('INSERT INTO ' . t('docs') . ' (path, parent, data, maj, par) VALUES (?, ?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE data = VALUES(data), maj = NOW(), par = VALUES(par)')
          ->execute([$path, 'roles', json_encode($d, JSON_UNESCAPED_UNICODE), $UID]);
      }
      out($res);

    case 'associes':
      if ($LVL < LEVELS['interact']) fail('permission_denied', 403);
      $st = db()->query("SELECT id, nom FROM " . t('users') . " WHERE actif = 1 AND niveau = 'admin' ORDER BY nom");
      out(['associes' => array_map(fn($r) => ['id' => 'u' . $r['id'], 'nom' => $r['nom']], $st->fetchAll())]);

    case 'tt_status':
      if ($LVL < LEVELS['interact']) fail('permission_denied', 403);
      require_once __DIR__ . '/inc/teamtailor.php';
      out(tt_status() + ['canEdit' => $WLVL >= LEVELS['admin']]);

    case 'tt_key':
      if ($WLVL < LEVELS['admin']) fail('not_granted', 403);
      require_once __DIR__ . '/inc/teamtailor.php';
      if (!empty($in->remove)) { secret_set('tt_key', null); out(['ok' => true] + tt_status()); }
      if (isset($in->since)) { $d = (string)$in->since; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) fail('bad_request', 400); secret_set('tt_since', $d); secret_set('tt_run', null); if (empty($in->key)) out(['ok' => true] + tt_status()); }
      $key = trim((string)($in->key ?? '')); $region = ($in->region ?? 'eu') === 'na' ? 'na' : 'eu';
      if ($key === '' || strlen($key) > 300 || preg_match('/\s/', $key)) fail('bad_request', 400, 'Clé invalide.');
      $t = tt_test($key, $region);
      if (!$t['ok']) out(['ok' => false, 'message' => $t['msg']]);
      secret_set('tt_key', $key); secret_set('tt_region', $region);
      out(['ok' => true] + tt_status());

    case 'tt_diag':
      if ($WLVL < LEVELS['admin']) fail('not_granted', 403);
      require_once __DIR__ . '/inc/teamtailor.php';
      out(tt_diag((string)($in->q ?? '')));

    case 'tt_sync':
      if ($WLVL < LEVELS['interact']) fail('not_granted', 403);
      require_once __DIR__ . '/inc/teamtailor.php';
      out(tt_sync($UID, empty($in->suite)));

    case 'network':
      if ($LVL < LEVELS['admin']) fail('permission_denied', 403);
      $m = preg_match('/^\d{4}-\d{2}$/', (string)($in->mois ?? '')) ? (string)$in->mois : date('Y-m', strtotime('first day of last month'));
      out(network($m));

    case 'sample':
      if ($WLVL < LEVELS['interact'] || !cfgv('ANTHROPIC_API_KEY', '')) fail('not_granted', 403);
      out(['text' => claude_sample((string)($in->prompt ?? ''))]);
  }
  fail('bad_request', 400, 'Action inconnue.');
} catch (PDOException $e) {
  error_log('Celene API : ' . $e->getMessage());
  fail('unavailable', 503);
}

/* ================= Données ================= */
function current_rev(): int { return (int)db()->query("SELECT v FROM " . t('meta') . " WHERE k = 'rev'")->fetchColumn(); }

function split_path($p): array {
  $p = trim((string)$p, '/');
  if ($p === '' || strlen($p) > 190) fail('invalid_argument', 400, 'Chemin invalide.');
  $seg = explode('/', $p);
  foreach ($seg as $s) if (!preg_match('/^[A-Za-z0-9_\-.:@]{1,120}$/', $s) || $s === '.' || $s === '..') fail('invalid_argument', 400, 'Chemin invalide.');
  return $seg;
}

/* Partie du chemin soumise aux règles : sans le préfixe c/<centre>/ ; false si le centre n'est pas accessible
   ou si une donnée propre aux centres est demandée hors d'un centre. */
function inner(array $seg) {
  global $CENTRES;
  if ($seg[0] === 'c') {
    if (count($seg) < 3 || !isset($CENTRES[$seg[1]]) || !in_array($seg[2], PER_CENTRE, true)) return false;
    return array_slice($seg, 2);
  }
  if (in_array($seg[0], PER_CENTRE, true)) return false;
  return $seg;
}
function rule(array $seg): array { return RULES[$seg[0]] ?? RULES['']; }

/* Entretiens : réservés aux cofondatrices et aux soignantes (qui réservent leur créneau). L'assistante et les remplaçantes n'y ont pas accès. */
function no_entretiens(array $seg): bool {
  global $WLVL;
  return in_array($seg[0], ['entretiens', 'entretiensCR'], true) && $WLVL === LEVELS['interact'] && !in_array(my_role(), ['equipe', 'infirmiere'], true);
}
function may_read(array $seg): bool { global $LVL; $seg = inner($seg); return $seg !== false && !no_entretiens($seg) && $LVL >= LEVELS[rule($seg)['read']]; }
function may_write(array $seg): bool {
  global $WLVL, $UID;
  $LVL = $WLVL;
  $full = $seg;
  $seg = inner($seg);
  if ($seg === false) return false;
  if (no_entretiens($seg)) return false;
  $r = rule($seg);
  if (isset($r['self']) && count($seg) === 2 && $seg[1] === $UID && $LVL >= LEVELS[$r['self']]) return true;
  /* Remplaçante : elle prend ou libère ses vacations, s'inscrit à un staff, signale un consommable manquant. Rien d'autre. */
  if (my_role() === 'remplacante' && $LVL < LEVELS['admin']) {
    if (count($seg) !== 2) return false;
    if ($seg[0] === 'remplacements') {
      $st = db()->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?'); $st->execute([implode('/', $full)]);
      $old = $st->fetchColumn();
      if ($old === false) return true;
      $d = json_decode((string)$old, true);
      return is_array($d) && ($d['remplacantUid'] ?? '') === $UID;
    }
    if ($seg[0] === 'staffinscr') { $p = explode('__', $seg[1]); return count($p) === 2 && $p[1] === $UID; }
    return $seg[0] === 'consodem';
  }
  if ($seg[0] === 'staff' || $seg[0] === 'staffinscr') {
    if ($LVL < LEVELS['view'] || count($seg) !== 2) return false;
    if ($seg[0] === 'staff' && $seg[1] === '_reglages') return $LVL >= LEVELS['admin'];
    if ($LVL >= LEVELS['interact'] || staff_organiser($full) || ($seg[0] === 'staff' && my_role() === 'infirmiere')) return true;
    if ($seg[0] === 'staffinscr') { $p = explode('__', $seg[1]); return count($p) === 2 && $p[1] === $UID; }
    return false;
  }
  return $LVL >= LEVELS[$r['write']];
}
/* Rôle donné dans Accès (roles/<compte>) : infirmiere, remplacante… */
function my_role(): string {
  global $UID;
  static $r = null;
  if ($r !== null) return $r;
  $st = db()->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?');
  $st->execute(['roles/' . $UID]);
  $d = json_decode((string)$st->fetchColumn(), true);
  return $r = (is_array($d) ? (string)($d['role'] ?? '') : '');
}
/* Organisatrices des staffs : comptes désignés dans les réglages du centre */
function staff_organiser(array $full): bool {
  global $UID;
  $pre = $full[0] === 'c' ? 'c/' . $full[1] . '/' : '';
  $st = db()->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?');
  $st->execute([$pre . 'staff/_reglages']);
  $d = json_decode((string)$st->fetchColumn(), true);
  return is_array($d) && in_array($UID, (array)($d['organisatrices'] ?? []), true);
}

function run_query($q): array {
  if (!is_object($q)) return ['error' => 'bad_request'];
  $seg = split_path($q->path ?? '');
  if (!may_read($seg)) return ['error' => 'permission_denied'];
  $path = implode('/', $seg);
  if (($q->t ?? '') === 'doc') {
    if (count($seg) % 2) return ['error' => 'invalid_argument'];
    $st = db()->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?'); $st->execute([$path]);
    $d = $st->fetchColumn();
    return $d === false ? ['exists' => false, 'id' => end($seg), 'data' => null] : ['exists' => true, 'id' => end($seg), 'data' => json_decode($d)];
  }
  if (count($seg) % 2 === 0) return ['error' => 'invalid_argument'];
  $st = db()->prepare('SELECT path, data FROM ' . t('docs') . ' WHERE parent = ?'); $st->execute([$path]);
  $docs = [];
  foreach ($st as $r) { $p = explode('/', $r['path']); $docs[] = ['id' => end($p), 'data' => json_decode($r['data'])]; }
  foreach ((array)($q->where ?? []) as $w) {
    if (!is_array($w) || count($w) !== 3) continue;
    [$f, $op, $v] = $w;
    $docs = array_values(array_filter($docs, fn($d) => cmp_op(field($d['data'], (string)$f), (string)$op, $v)));
  }
  if (!empty($q->orderBy) && is_array($q->orderBy)) {
    [$f, $dir] = $q->orderBy + [null, 'asc'];
    $s = $dir === 'desc' ? -1 : 1;
    usort($docs, function ($a, $b) use ($f, $s) {
      $x = field($a['data'], (string)$f); $y = field($b['data'], (string)$f);
      if ($x === null && $y === null) return 0; if ($x === null) return 1; if ($y === null) return -1;
      return ($x <=> $y) * $s;
    });
  }
  if (isset($q->limit) && is_int($q->limit) && $q->limit > 0) $docs = array_slice($docs, 0, $q->limit);
  return ['docs' => $docs];
}

function field($data, string $f) {
  $cur = $data;
  foreach (explode('.', $f) as $k) { if (!is_object($cur) || !property_exists($cur, $k)) return null; $cur = $cur->$k; }
  return $cur;
}
function cmp_op($a, string $op, $b): bool {
  switch ($op) {
    case '==': return $a === $b || (is_int($a) || is_float($a)) && (is_int($b) || is_float($b)) && $a == $b;
    case '!=': return $a !== $b;
    case '<': return $a !== null && $a < $b;
    case '<=': return $a !== null && $a <= $b;
    case '>': return $a !== null && $a > $b;
    case '>=': return $a !== null && $a >= $b;
    case 'in': return is_array($b) && in_array($a, $b, true);
  }
  return false;
}

function deep_merge($a, $b) {
  if (!is_object($a)) $a = new stdClass();
  foreach (get_object_vars($b) as $k => $v) {
    $a->$k = (is_object($v) && isset($a->$k) && is_object($a->$k)) ? deep_merge($a->$k, $v) : $v;
  }
  return $a;
}

function run_write($in): array {
  global $UID;
  $op = (string)($in->op ?? '');
  $seg = split_path($in->path ?? '');
  if (count($seg) % 2) fail('invalid_argument', 400, 'Chemin de document attendu.');
  if (!may_write($seg)) fail('invalid_argument', 403, 'Droits insuffisants.');
  $path = implode('/', $seg);
  $parent = implode('/', array_slice($seg, 0, -1));
  $pdo = db(); $D = t('docs');
  $pdo->beginTransaction();
  try {
    if ($op === 'delete') {
      $pdo->prepare("DELETE FROM $D WHERE path = ?")->execute([$path]);
    } elseif ($op === 'set' || $op === 'update') {
      if (!is_object($in->data ?? null)) fail('invalid_argument', 400);
      $data = $in->data;
      if ($op === 'update') {
        $st = $pdo->prepare("SELECT data FROM $D WHERE path = ? FOR UPDATE"); $st->execute([$path]);
        $cur = $st->fetchColumn();
        $data = deep_merge($cur === false ? new stdClass() : json_decode($cur), $data);
      }
      $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
      if ($json === false || strlen($json) > MAX_DOC) { $pdo->rollBack(); fail('quota_exceeded', 413); }
      $pdo->prepare("INSERT INTO $D (path, parent, data, maj, par) VALUES (?, ?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE data = VALUES(data), maj = NOW(), par = VALUES(par)")
          ->execute([$path, $parent, $json, $UID]);
    } else {
      fail('invalid_argument', 400, 'Opération inconnue.');
    }
    $pdo->exec("UPDATE " . t('meta') . " SET v = LAST_INSERT_ID(v + 1) WHERE k = 'rev'");
    $rev = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    $pdo->commit();
    return ['ok' => true, 'rev' => $rev];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

/* ================= Rédaction par Claude ================= */
function claude_sample(string $prompt): string {
  if ($prompt === '' || mb_strlen($prompt) > 60000) fail('bad_request', 400);
  if (!function_exists('curl_init')) fail('unavailable', 503);
  $ch = curl_init('https://api.anthropic.com/v1/messages');
  curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
    CURLOPT_HTTPHEADER => ['content-type: application/json', 'anthropic-version: 2023-06-01', 'x-api-key: ' . cfgv('ANTHROPIC_API_KEY')],
    CURLOPT_POSTFIELDS => json_encode(['model' => cfgv('ANTHROPIC_MODEL', 'claude-sonnet-5-5'), 'max_tokens' => 2500,
      'messages' => [['role' => 'user', 'content' => $prompt]]], JSON_UNESCAPED_UNICODE),
  ]);
  $body = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($code === 429 || $code === 529) fail('rate_limited', 429);
  $j = json_decode((string)$body, true);
  if ($code !== 200 || !is_array($j)) { error_log('Celene sample : HTTP ' . $code . ' ' . substr((string)$body, 0, 300)); fail('unavailable', 502); }
  $txt = '';
  foreach ($j['content'] ?? [] as $c) if (($c['type'] ?? '') === 'text') $txt .= $c['text'];
  return $txt;
}

/* ================= Envoi de fichier (avec reprise pour les vidéos) ================= */
function serve_file(string $f, string $type, int $size): void {
  header('Content-Type: ' . $type);
  header('Content-Security-Policy: default-src \'none\'; sandbox');
  header('Cache-Control: private, max-age=86400');
  header('Accept-Ranges: bytes');
  $start = 0; $end = $size - 1;
  if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int)$m[2]); }
    else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
  }
  header('Content-Length: ' . ($end - $start + 1));
  $fp = fopen($f, 'rb'); fseek($fp, $start);
  $left = $end - $start + 1;
  while ($left > 0 && !feof($fp)) { $chunk = fread($fp, (int)min(65536, $left)); echo $chunk; $left -= strlen($chunk); flush(); }
  fclose($fp);
  exit;
}

/* ================= Vue réseau (co-fondatrices) ================= */
function doc_get(string $path) {
  $st = db()->prepare('SELECT data FROM ' . t('docs') . ' WHERE path = ?'); $st->execute([$path]);
  $d = $st->fetchColumn(); return $d === false ? null : json_decode($d);
}
function col_get(string $path): array {
  $st = db()->prepare('SELECT path, data FROM ' . t('docs') . ' WHERE parent = ?'); $st->execute([$path]);
  $o = []; foreach ($st as $r) { $p = explode('/', $r['path']); $o[end($p)] = json_decode($r['data']); } return $o;
}
function num_of($v): float { if (is_int($v) || is_float($v)) return (float)$v; $s = str_replace([' ', "\u{a0}", '€'], '', (string)$v); $s = str_replace(',', '.', $s); return is_numeric($s) ? (float)$s : 0.0; }
function m_idx(string $m): int { return (int)substr($m, 0, 4) * 12 + (int)substr($m, 5, 2) - 1; }
function dep_amount($x, string $m): float {
  $a = num_of($x->montant ?? 0); $deb = (string)($x->debut ?? ''); if (!$deb) return 0;
  $i = m_idx($m); $d = m_idx($deb); if ($i < $d) return 0;
  if (!empty($x->fin) && $i > m_idx((string)$x->fin)) return 0;
  $f = $x->frequence ?? 'mensuel';
  if ($f === 'ponctuel') return $i === $d ? $a : 0;
  if ($f === 'trimestriel') return ($i - $d) % 3 === 0 ? $a : 0;
  if ($f === 'annuel') return ($i - $d) % 12 === 0 ? $a : 0;
  return $a;
}
function network(string $mois): array {
  global $CENTRES;
  $annee = substr($mois, 0, 4);
  $equipe = col_get('equipe');
  $defSalles = [['id' => 's1', 'taux' => true], ['id' => 's2', 'taux' => true], ['id' => 's3', 'taux' => true], ['id' => 's4', 'taux' => true], ['id' => 's5', 'taux' => true], ['id' => 's6', 'taux' => true]];
  $out = [];
  foreach ($CENTRES as $id => $c) {
    $base = 'c/' . $id . '/';
    $cfg = doc_get($base . 'config/app');
    $jours = $cfg && !empty($cfg->jours) ? count($cfg->jours) : 6;
    $jIds = $cfg && !empty($cfg->jours) ? array_map(fn($j) => $j->id, $cfg->jours) : ['lun', 'mar', 'mer', 'jeu', 'ven', 'sam'];
    $cIds = $cfg && !empty($cfg->creneaux) ? array_map(fn($x) => $x->id, $cfg->creneaux) : ['am', 'pm'];
    $salles = $cfg && !empty($cfg->salles) ? array_values(array_filter((array)$cfg->salles, fn($r) => !empty($r->taux))) : array_map(fn($r) => (object)$r, $defSalles);
    $type = doc_get($base . 'planning/type');
    $cells = $type && isset($type->cells) ? $type->cells : new stdClass();
    $occ = 0; $tot = 0;
    foreach ($salles as $r) foreach ($jIds as $j) foreach ($cIds as $k) {
      $tot++; $key = $j . '_' . $k . '_' . $r->id;
      $arr = isset($cells->$key) ? (array)$cells->$key : [];
      foreach ($arr as $e) if (substr((string)$e, -1) !== '?') { $occ++; break; }
    }
    $rel = col_get($base . 'releves');
    $recM = 0; $encM = 0; $recY = 0; $moisRel = 0;
    foreach ($rel as $m => $r) {
      $t = $r->totaux ?? null; if (!$t) continue;
      if ($m === $mois) { $recM = num_of($t->total ?? 0); $encM = num_of($t->encaisse ?? 0); }
      if (substr($m, 0, 4) === $annee && $m <= $mois) { $recY += num_of($t->total ?? 0); $moisRel++; }
    }
    $deps = col_get($base . 'depenses');
    $depM = 0; $depY = 0;
    foreach ($deps as $x) {
      $depM += dep_amount($x, $mois);
      for ($k = 1; $k <= (int)substr($mois, 5, 2); $k++) $depY += dep_amount($x, sprintf('%s-%02d', $annee, $k));
    }
    $freq = col_get($base . 'frequentation'); $pat = 0;
    foreach ($freq as $d => $x) if (strpos((string)$d, $mois) === 0) $pat += num_of($x->patients ?? 0);
    $team = 0;
    foreach ($equipe as $p) {
      if (($p->actif ?? true) === false || ($p->categorie ?? '') === 'accueil') continue;
      if (!empty($p->dateSortie) && $p->dateSortie <= date('Y-m-d')) continue;
      $cs = isset($p->centres) && is_array($p->centres) ? $p->centres : null;
      if ($cs === null || !$cs || in_array($id, $cs, true)) $team++;
    }
    $out[] = ['id' => $id, 'nom' => $c['nom'], 'salles' => count($salles), 'occupation' => $tot ? $occ / $tot : null,
      'recettes' => round($recM, 2), 'encaisse' => round($encM, 2), 'depenses' => round($depM, 2), 'resultat' => round($recM - $depM, 2),
      'recettesAnnee' => round($recY, 2), 'depensesAnnee' => round($depY, 2), 'resultatAnnee' => round($recY - $depY, 2),
      'patients' => $pat, 'equipe' => $team, 'releve' => isset($rel[$mois])];
  }
  $rec = col_get('recrutement'); $pipe = ['contact' => 0, 'process' => 0, 'envoi' => 0, 'signes' => 0];
  foreach ($rec as $r) {
    $st = $r->statut ?? '';
    if ($st === '1 - En contact') $pipe['contact']++;
    elseif ($st === '2 - En process') $pipe['process']++;
    elseif ($st === '3b - Contrat à envoyer') $pipe['envoi']++;
    if (!empty($r->dateSignature) && substr((string)$r->dateSignature, 0, 4) === $annee) $pipe['signes']++;
  }
  $actifs = 0;
  foreach ($equipe as $p) if (($p->actif ?? true) !== false && ($p->categorie ?? '') !== 'accueil' && !(!empty($p->dateSortie) && $p->dateSortie <= date('Y-m-d'))) $actifs++;
  return ['mois' => $mois, 'centres' => $out, 'recrutement' => $pipe, 'equipeTotale' => $actifs];
}
