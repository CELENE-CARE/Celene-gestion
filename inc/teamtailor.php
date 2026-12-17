<?php
/* Celene — Connexion Teamtailor (lecture seule).
   La clé API est rangée sur le serveur, dans la table des secrets : elle n'est jamais renvoyée au navigateur.
   La synchronisation lit les candidatures Teamtailor et crée ou met à jour les fiches de l'onglet Candidats. */
declare(strict_types=1);

const TT_VERSION = '20240904';
const TT_BASES = ['eu' => 'https://api.teamtailor.com', 'na' => 'https://api.na.teamtailor.com'];
const TT_PAGES_PER_CALL = 5; /* 5 x 30 candidatures par appel : chaque appel reste court (limite de temps OVH) */

function secrets_table(): string {
  $T = t('secrets');
  db()->exec("CREATE TABLE IF NOT EXISTS $T (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL, maj DATETIME NOT NULL) DEFAULT CHARSET=utf8mb4");
  return $T;
}
function secret_get(string $k): ?string {
  $st = db()->prepare('SELECT v FROM ' . secrets_table() . ' WHERE k = ?'); $st->execute([$k]);
  $v = $st->fetchColumn(); return $v === false ? null : (string)$v;
}
function secret_set(string $k, ?string $v): void {
  $T = secrets_table();
  if ($v === null) { db()->prepare("DELETE FROM $T WHERE k = ?")->execute([$k]); return; }
  db()->prepare("INSERT INTO $T (k, v, maj) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE v = VALUES(v), maj = NOW()")->execute([$k, $v]);
}

function tt_since(): string { $v = (string)secret_get('tt_since'); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : gmdate('Y-m-d', strtotime('-6 months')); }
function tt_status(): array {
  $key = secret_get('tt_key');
  $info = json_decode((string)secret_get('tt_info'), true) ?: [];
  return ['configured' => (bool)$key, 'region' => secret_get('tt_region') ?: 'eu',
    'keyEnd' => $key ? substr($key, -4) : '', 'since' => tt_since(), 'lastSync' => $info['at'] ?? '', 'lastResult' => $info['res'] ?? null];
}

function tt_get(string $url, string $key): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Token token=' . $key, 'X-Api-Version: ' . TT_VERSION, 'Accept: application/vnd.api+json']]);
  $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($body === false) return ['ok' => false, 'code' => 0, 'msg' => 'Teamtailor ne répond pas (' . $err . ').'];
  $j = json_decode((string)$body, true);
  if ($code === 401 || $code === 403) return ['ok' => false, 'code' => $code, 'msg' => 'Clé refusée par Teamtailor : vérifiez qu\'elle est complète, de portée « Admin » avec la permission « Lire ».'];
  if ($code === 429) return ['ok' => false, 'code' => $code, 'msg' => 'Teamtailor demande de ralentir : réessayez dans une minute.'];
  if ($code >= 400 || !is_array($j)) return ['ok' => false, 'code' => $code, 'msg' => 'Réponse inattendue de Teamtailor (code ' . $code . ').'];
  return ['ok' => true, 'json' => $j];
}

function tt_base(string $region): string { return (string)(cfgv('TT_BASE_OVERRIDE', '') ?: (TT_BASES[$region] ?? TT_BASES['eu'])); }
function tt_test(string $key, string $region): array {
  $base = tt_base($region);
  $r = tt_get($base . '/v1/job-applications?page%5Bsize%5D=1', $key);
  return $r['ok'] ? ['ok' => true] : $r;
}

/* étape Celene d'après le nom de l'étape Teamtailor */
function tt_etape(string $stage, string $type, bool $rejected): string {
  if ($rejected) return 'archive';
  $s = mb_strtolower($stage . ' ' . $type);
  $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'ç' => 'c']);
  if (preg_match('/hired|embauch|recrut[e]s?\b|signe|contrat signe/', $s)) return 'signe';
  if (preg_match('/contrat/', $s)) return 'envoye';
  if (preg_match('/offre|offer|proposition/', $s)) return 'proposition';
  if (preg_match('/message|sms|whatsapp|echange|e-?mail|ecrit/', $s)) return 'message';
  if (preg_match('/telephon|appel|call|screen|prequalif|qualif|contact|visio/', $s)) return 'tel';
  if (preg_match('/entretien|interview|rencontre|visite|presentiel/', $s)) return 'presentiel';
  return 'recue';
}
const TT_STATUT = ['recue' => '0 - Non Contacté', 'message' => '1 - En contact', 'tel' => '1 - En contact', 'presentiel' => '2 - En process',
  'proposition' => '3b - Contrat à envoyer', 'envoye' => '3b - Contrat à envoyer', 'signe' => '4 - Contrat signé', 'archive' => '3a - Profil refusé'];

function tt_specialite(string $job): array {
  $j = strtr(mb_strtolower($job), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ï' => 'i', 'ô' => 'o']);
  $map = [['/gyn/', 'Gynécologue médical'], ['/general/', 'Médecin généraliste'], ['/kine/', 'Kinésithérapeute'], ['/osteo/', 'Ostéopathe'],
    ['/psy/', 'Psychologue'], ['/diet|nutri/', 'Diététicienne'], ['/sage.?femme/', 'Sage-femme'], ['/endoc/', 'Endocrinologue'],
    ['/cardio/', 'Cardiologue'], ['/rhumato/', 'Rhumatologue'], ['/onco/', 'Oncologue'], ['/sexo/', 'Sexologue'], ['/infirm/', 'Infirmière'],
    ['/secret|accueil|assistant/', 'Accueil']];
  $spe = '';
  foreach ($map as [$re, $l]) if (preg_match($re, $j)) { $spe = $l; break; }
  return [$spe ?: trim($job), preg_match('/rempla/', $j) ? 'Rempla' : 'Titulaire'];
}

function tt_sync(string $uid, bool $restart = true): array {
  try { return tt_sync_batch($uid, $restart); }
  catch (Throwable $e) { error_log('Celene Teamtailor : ' . $e->getMessage()); return ['ok' => false, 'msg' => 'Erreur pendant l\'import : ' . mb_substr($e->getMessage(), 0, 180)]; }
}
function tt_sync_batch(string $uid, bool $restart): array {
  $key = secret_get('tt_key');
  if (!$key) return ['ok' => false, 'msg' => 'Teamtailor n\'est pas encore connecté.'];
  $base = tt_base(secret_get('tt_region') ?: 'eu');
  @set_time_limit(60);
  $first = $base . '/v1/job-applications?include=candidate,job,stage&page%5Bsize%5D=30&sort=-created-at';
  $run = json_decode((string)secret_get('tt_run'), true) ?: [];
  if ($restart || empty($run['next'])) $run = ['next' => $first, 'candidatures' => 0, 'nouveaux' => 0, 'misAJour' => 0, 'etapesChangees' => 0, 'lots' => 0];
  $url = $run['next']; $since = tt_since();
  $apps = []; $inc = []; $pages = 0;
  while ($url && $pages < TT_PAGES_PER_CALL) {
    $r = tt_get($url, $key);
    if (!$r['ok']) { if ($pages === 0) return ['ok' => false, 'msg' => $r['msg']]; break; }
    $old = false;
    foreach ((array)($r['json']['data'] ?? []) as $a) { if (substr((string)($a['attributes']['created-at'] ?? ''), 0, 10) < $since) { $old = true; continue; } $apps[] = $a; }
    foreach ((array)($r['json']['included'] ?? []) as $x) $inc[$x['type'] . ':' . $x['id']] = $x['attributes'] ?? [];
    $url = $old ? null : ($r['json']['links']['next'] ?? null); $pages++; /* triées de la plus récente à la plus ancienne : on s'arrête à la date limite */
    if ($url) usleep(250000); /* reste sous la limite de 50 requêtes / 10 s */
  }

  /* une fiche par personne : la candidature la plus récente l'emporte */
  $byCand = [];
  foreach ($apps as $a) {
    $cid = (string)($a['relationships']['candidate']['data']['id'] ?? ''); if ($cid === '') continue;
    $at = (string)($a['attributes']['created-at'] ?? '');
    if (!isset($byCand[$cid]) || strcmp($at, (string)($byCand[$cid]['attributes']['created-at'] ?? '')) > 0) $byCand[(string)$cid] = $a;
  }

  $pdo = db(); $D = t('docs');
  $existing = [];
  $st = $pdo->prepare("SELECT path, data FROM $D WHERE parent = 'recrutement'"); $st->execute();
  foreach ($st as $row) $existing[$row['path']] = json_decode($row['data'], true) ?: [];
  $byEmail = []; $byTt = [];
  foreach ($existing as $p => $d) {
    if (!empty($d['email'])) $byEmail[mb_strtolower(trim((string)$d['email']))] = $p;
    if (!empty($d['ttId'])) $byTt[(string)$d['ttId']] = $p;
  }

  $now = gmdate('Y-m-d\TH:i:s\Z'); $new = 0; $upd = 0; $moved = 0;
  $ins = $pdo->prepare("INSERT INTO $D (path, parent, data, maj, par) VALUES (?, 'recrutement', ?, NOW(), ?) ON DUPLICATE KEY UPDATE data = VALUES(data), maj = NOW(), par = VALUES(par)");
  $pdo->beginTransaction();
  try {
    foreach ($byCand as $cid => $a) {
      $cid = (string)$cid;
      $c = $inc['candidates:' . $cid] ?? [];
      $jid = (string)($a['relationships']['job']['data']['id'] ?? '');
      $sid = (string)($a['relationships']['stage']['data']['id'] ?? '');
      $job = (string)(($inc['jobs:' . $jid] ?? [])['title'] ?? '');
      $stg = $inc['stages:' . $sid] ?? [];
      $stageName = (string)($stg['name'] ?? ''); $stageType = (string)($stg['stage-type'] ?? '');
      $rejected = !empty($a['attributes']['rejected-at']);
      $et = tt_etape($stageName, $stageType, $rejected);
      $ttStage = ($rejected ? 'Refusé · ' : '') . $stageName;
      [$spe, $type] = tt_specialite($job);
      $email = mb_strtolower(trim((string)($c['email'] ?? '')));
      $path = $byTt[$cid] ?? ($email !== '' && isset($byEmail[$email]) ? $byEmail[$email] : 'recrutement/tt-' . preg_replace('/[^A-Za-z0-9_-]/', '', $cid));
      $d = $existing[$path] ?? null; $isNew = $d === null; $d = $d ?? [];
      $fill = ['prenom' => trim((string)($c['first-name'] ?? '')), 'nom' => mb_strtoupper(trim((string)($c['last-name'] ?? ''))),
        'email' => $email, 'telephone' => trim((string)($c['phone'] ?? '')), 'specialite' => $spe, 'type' => $type];
      foreach ($fill as $k => $v) if ($v !== '' && empty($d[$k])) $d[$k] = $v;
      if ($isNew) {
        $d += ['source' => 'Teamtailor', 'sourceDetail' => $job ?: 'Teamtailor', 'dateContact' => substr((string)($a['attributes']['created-at'] ?? ''), 0, 10) ?: gmdate('Y-m-d'), 'creeLe' => $now];
      }
      /* l'étape ne suit Teamtailor que quand l'étape Teamtailor change : un déplacement fait dans Celene est respecté */
      if ($isNew || ($d['ttStage'] ?? null) !== $ttStage) {
        if (!$isNew) $moved++;
        $d['etape'] = $et; $d['statut'] = TT_STATUT[$et];
        if ($et === 'archive' && empty($d['dateArchive'])) $d['dateArchive'] = gmdate('Y-m-d');
        if ($et === 'signe') { $d['contratSigne'] = true; if (empty($d['dateSignature'])) $d['dateSignature'] = gmdate('Y-m-d'); }
      }
      $d['ttId'] = $cid; $d['ttJob'] = $job; $d['ttStage'] = $ttStage; $d['ttMaj'] = $now; $d['maj'] = $now;
      if (!empty($c['links']['careersite-candidate-url'])) $d['ttUrl'] = (string)$c['links']['careersite-candidate-url'];
      $ins->execute([$path, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $uid]);
      $isNew ? $new++ : $upd++;
    }
    $pdo->exec("UPDATE " . t('meta') . " SET v = v + 1 WHERE k = 'rev'");
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  $run['candidatures'] += count($apps); $run['nouveaux'] += $new; $run['misAJour'] += $upd; $run['etapesChangees'] += $moved; $run['lots']++;
  $run['next'] = $url ?: '';
  $done = !$url;
  secret_set('tt_run', json_encode($run));
  $res = ['candidatures' => $run['candidatures'], 'nouveaux' => $run['nouveaux'], 'misAJour' => $run['misAJour'], 'etapesChangees' => $run['etapesChangees'], 'done' => $done];
  if ($done) secret_set('tt_info', json_encode(['at' => $now, 'res' => $res + ['personnes' => $run['nouveaux'] + $run['misAJour']]]));
  return ['ok' => true] + $res;
}
