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
  /* une seule synchronisation à la fois : évite de saturer l'hébergement quand plusieurs onglets la lancent */
  $got = (int)db()->query("SELECT GET_LOCK('celene_tt_sync', 0)")->fetchColumn();
  if (!$got) return ['ok' => false, 'busy' => true, 'msg' => 'Une synchronisation est déjà en cours (autre onglet ou automatique). Réessayez dans une minute.'];
  try { return tt_sync_batch($uid, $restart); }
  catch (Throwable $e) { error_log('Celene Teamtailor : ' . $e->getMessage()); return ['ok' => false, 'msg' => 'Erreur pendant l\'import : ' . mb_substr($e->getMessage(), 0, 180)]; }
  finally { db()->query("SELECT RELEASE_LOCK('celene_tt_sync')"); }
}
function tt_sync_batch(string $uid, bool $restart): array {
  $key = secret_get('tt_key');
  if (!$key) return ['ok' => false, 'msg' => 'Teamtailor n\'est pas encore connecté.'];
  $base = tt_base(secret_get('tt_region') ?: 'eu');
  @set_time_limit(60);
  $first = $base . '/v1/job-applications?include=candidate,job,stage&page%5Bsize%5D=30&sort=-created-at';
  $run = json_decode((string)secret_get('tt_run'), true) ?: [];
  if ($restart || empty($run['next'])) $run = ['phase' => 'apps', 'next' => $first, 'candidatures' => 0, 'nouveaux' => 0, 'misAJour' => 0, 'etapesChangees' => 0, 'commentaires' => 0, 'lots' => 0];
  if (($run['phase'] ?? 'apps') === 'notes') return tt_notes_batch($run, $key, $uid);
  if (($run['phase'] ?? 'apps') === 'msgs') return tt_msgs_batch($run, $key, $base);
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
        'email' => $email, 'tel' => trim((string)($c['phone'] ?? '')), 'specialite' => $spe, 'type' => $type];
      foreach ($fill as $k => $v) if ($v !== '' && empty($d[$k])) $d[$k] = $v;
      if ($isNew) {
        $d += ['source' => 'Teamtailor', 'sourceDetail' => $job ?: 'Teamtailor', 'dateContact' => substr((string)($a['attributes']['created-at'] ?? ''), 0, 10) ?: gmdate('Y-m-d'), 'creeLe' => $now];
      }
      /* l'étape ne suit Teamtailor que quand l'étape Teamtailor change : un déplacement fait dans Celene est respecté */
      /* « À recontacter » / « Archivé » posés dans Celene : la personne n'en sort que si Teamtailor la remet en entretien, proposition ou contrat */
      $sticky = !$isNew && in_array($d['etape'] ?? '', ['recontacter', 'archive', 'ancien'], true) && !in_array($et, ['tel', 'presentiel', 'proposition', 'envoye', 'signe'], true);
      if (!$sticky && ($isNew || ($d['ttStage'] ?? null) !== $ttStage)) {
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
  if (!$url) { $run['phase'] = 'msgs'; $run['next'] = 'go'; $run['off'] = 0; $run['ids'] = tt_active_ids(); secret_set('tt_run', json_encode($run));
    return ['ok' => true, 'candidatures' => $run['candidatures'], 'nouveaux' => $run['nouveaux'], 'misAJour' => $run['misAJour'], 'etapesChangees' => $run['etapesChangees'], 'done' => false, 'etape' => 'messages']; }
  $done = false;
  secret_set('tt_run', json_encode($run));
  $res = ['candidatures' => $run['candidatures'], 'nouveaux' => $run['nouveaux'], 'misAJour' => $run['misAJour'], 'etapesChangees' => $run['etapesChangees'], 'done' => $done];
  if ($done) secret_set('tt_info', json_encode(['at' => $now, 'res' => $res + ['personnes' => $run['nouveaux'] + $run['misAJour']]]));
  return ['ok' => true] + $res;
}

/* Deuxième temps : les commentaires (notes) Teamtailor, rangés sur la fiche dans ttNotes, sans toucher aux commentaires écrits dans Celene */
function tt_notes_batch(array $run, string $key, string $uid): array {
  $since = tt_since(); $url = $run['next']; $pages = 0; $notes = []; $users = [];
  while ($url && $pages < TT_PAGES_PER_CALL) {
    $r = tt_get($url, $key);
    if (!$r['ok']) { if ($r['code'] === 403 || $r['code'] === 404) { $url = null; break; } if ($pages === 0) return ['ok' => false, 'msg' => 'Commentaires : ' . $r['msg']]; break; }
    foreach ((array)($r['json']['included'] ?? []) as $x) if (($x['type'] ?? '') === 'users') $users[(string)$x['id']] = (string)($x['attributes']['name'] ?? '');
    $old = false;
    foreach ((array)($r['json']['data'] ?? []) as $n) {
      $at = (string)($n['attributes']['created-at'] ?? '');
      if (substr($at, 0, 10) < $since) { $old = true; continue; }
      $cid = (string)($n['relationships']['candidate']['data']['id'] ?? $n['attributes']['candidate-id'] ?? ''); if ($cid === '') continue;
      $txt = trim(strip_tags((string)($n['attributes']['note'] ?? $n['attributes']['body'] ?? $n['attributes']['text'] ?? '')));
      if ($txt === '') continue;
      $uidN = (string)($n['relationships']['user']['data']['id'] ?? $n['attributes']['user-id'] ?? '');
      $notes[$cid][] = ['id' => (string)$n['id'], 'date' => substr($at, 0, 10), 'texte' => mb_substr($txt, 0, 4000), 'par' => $uidN];
    }
    $url = $old ? null : ($r['json']['links']['next'] ?? null); $pages++;
    if ($url) usleep(250000);
  }
  $pdo = db(); $D = t('docs'); $added = 0;
  if ($notes) {
    $byTt = [];
    $st = $pdo->prepare("SELECT path, data FROM $D WHERE parent = 'recrutement'"); $st->execute();
    foreach ($st as $row) { $d = json_decode($row['data'], true) ?: []; if (!empty($d['ttId'])) $byTt[(string)$d['ttId']] = [$row['path'], $d]; }
    $up = $pdo->prepare("UPDATE $D SET data = ?, maj = NOW() WHERE path = ?");
    $pdo->beginTransaction();
    try {
      foreach ($notes as $cid => $list) {
        if (!isset($byTt[$cid])) continue;
        [$path, $d] = $byTt[$cid];
        $cur = []; foreach ((array)($d['ttNotes'] ?? []) as $x) $cur[(string)$x['id']] = $x;
        foreach ($list as $x) { if (!isset($cur[$x['id']])) $added++; $x['par'] = $users[$x['par']] ?? ''; $cur[$x['id']] = $x; }
        $all = array_values($cur); usort($all, fn($a, $b) => strcmp($b['date'], $a['date']));
        $d['ttNotes'] = array_slice($all, 0, 60);
        $up->execute([json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $path]);
      }
      $pdo->exec("UPDATE " . t('meta') . " SET v = v + 1 WHERE k = 'rev'");
      $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  }
  $run['commentaires'] = ($run['commentaires'] ?? 0) + $added; $run['next'] = $url ?: ''; $run['lots']++;
  if (!$url) { $run['phase'] = 'msgs'; $run['next'] = 'go'; $run['off'] = 0; $run['ids'] = tt_active_ids(); secret_set('tt_run', json_encode($run));
    return ['ok' => true, 'candidatures' => $run['candidatures'], 'nouveaux' => $run['nouveaux'], 'misAJour' => $run['misAJour'], 'etapesChangees' => $run['etapesChangees'], 'commentaires' => $run['commentaires'], 'done' => false, 'etape' => 'messages']; }
  $done = false; $now = gmdate('Y-m-d\TH:i:s\Z');
  secret_set('tt_run', json_encode($run));
  $res = ['candidatures' => $run['candidatures'], 'nouveaux' => $run['nouveaux'], 'misAJour' => $run['misAJour'], 'etapesChangees' => $run['etapesChangees'], 'commentaires' => $run['commentaires'], 'done' => $done, 'etape' => 'commentaires'];
  if ($done) secret_set('tt_info', json_encode(['at' => $now, 'res' => $res + ['personnes' => $run['nouveaux'] + $run['misAJour']]]));
  return ['ok' => true] + $res;
}

/* Diagnostic : pour une personne déjà importée, montre ce que Teamtailor renvoie comme commentaires (codes, nombre, noms des champs) */
function tt_diag(string $q): array {
  $key = secret_get('tt_key'); if (!$key) return ['ok' => false, 'msg' => 'Teamtailor non connecté.'];
  $base = tt_base(secret_get('tt_region') ?: 'eu');
  $q = mb_strtolower(trim($q)); $found = null;
  $st = db()->prepare("SELECT data FROM " . t('docs') . " WHERE parent = 'recrutement'"); $st->execute();
  foreach ($st as $row) { $d = json_decode($row['data'], true) ?: []; $n = mb_strtolower(trim(($d['prenom'] ?? '') . ' ' . ($d['nom'] ?? '')));
    if ($q !== '' && strpos($n, $q) !== false) { $found = $d; break; } }
  if (!$found) return ['ok' => true, 'lignes' => ['Aucune fiche Celene ne correspond à « ' . $q . ' ».']];
  $out = ['Fiche trouvée : ' . ($found['prenom'] ?? '') . ' ' . ($found['nom'] ?? '') . ' · identifiant Teamtailor : ' . ($found['ttId'] ?? 'aucun (fiche non importée de Teamtailor)')];
  $out[] = 'Date limite d\'import : ' . tt_since() . ' · commentaires déjà rangés sur la fiche : ' . count((array)($found['ttNotes'] ?? []));
  $run = json_decode((string)secret_get('tt_run'), true) ?: []; $info = json_decode((string)secret_get('tt_info'), true) ?: [];
  $out[] = 'Dernière synchronisation terminée : ' . ($info['at'] ?? 'jamais') . ' · commentaires récupérés alors : ' . ($info['res']['commentaires'] ?? 'aucun champ (synchro faite avant l\'ajout des commentaires)');
  if (empty($found['ttId'])) return ['ok' => true, 'lignes' => $out];
  $cid = rawurlencode((string)$found['ttId']);
  foreach (['notes' => "/v1/notes?filter%5Bcandidate%5D=$cid&page%5Bsize%5D=30", 'activités' => "/v1/activities?filter%5Bcandidate%5D=$cid&page%5Bsize%5D=30", 'notes de la fiche' => "/v1/candidates/$cid/notes", 'activités de la fiche' => "/v1/candidates/$cid/activities", 'messages' => "/v1/messages?filter%5Bcandidate%5D=$cid&page%5Bsize%5D=30", 'messages de la fiche' => "/v1/candidates/$cid/messages"] as $lab => $path) {
    $r = tt_get($base . $path, $key);
    if (!$r['ok']) { $out[] = "$lab : erreur " . $r['code']; continue; }
    $data = (array)($r['json']['data'] ?? []);
    $keys = $data ? implode(', ', array_keys((array)($data[0]['attributes'] ?? []))) : '';
    $types = []; foreach ($data as $x) { $c = (string)($x['attributes']['code'] ?? $x['attributes']['type'] ?? ''); if ($c !== '') $types[$c] = ($types[$c] ?? 0) + 1; }
    $txt = ''; foreach ($data as $x) { foreach (['note', 'body', 'text', 'comment', 'data'] as $f) { $v = $x['attributes'][$f] ?? null; if (is_string($v) && trim(strip_tags($v)) !== '') { $txt = "champ « $f » : " . mb_substr(trim(strip_tags($v)), 0, 60) . '…'; break 2; } } }
    $msgInfo = '';
    foreach ($data as $x) { $code = (string)($x['attributes']['code'] ?? ''); if ($code !== '' && preg_match('/mess|mail|sms|repl|inbox|chat/i', $code)) { $msgInfo .= ' | ' . $code . ' le ' . substr((string)($x['attributes']['created-at'] ?? ''), 0, 16) . ' données : ' . implode(',', array_keys((array)($x['attributes']['data'] ?? []))) . '' . ' · ' . (tt_msg_from_team($x) ? 'envoyé par l\'équipe' : 'écrit par le candidat'); } }
    $out[] = "$lab : " . count($data) . ' élément(s)' . ($keys ? " · champs : $keys" : '') . ($types ? ' · types : ' . json_encode($types, JSON_UNESCAPED_UNICODE) : '') . ($txt ? " · $txt" : '');
    if ($msgInfo) $out[] = '   ↳' . $msgInfo;
    usleep(250000);
  }
  return ['ok' => true, 'lignes' => $out];
}

/* Troisième temps : messages. Un message envoyé par l'équipe porte « last_message_sender_id » ; un message du candidat n'en a pas.
   Si le dernier message vient du candidat, la fiche est marquée « message sans réponse » (ttAttente). */
function tt_msg_from_team(array $act): bool {
  $d = $act['attributes']['data'] ?? null; if (is_string($d)) $d = json_decode($d, true);
  return is_array($d) && !empty($d['last_message_sender_id']);
}
function tt_active_ids(): array {
  $ids = []; $st = db()->prepare("SELECT data FROM " . t('docs') . " WHERE parent = 'recrutement'"); $st->execute();
  foreach ($st as $row) { $d = json_decode($row['data'], true) ?: [];
    if (!empty($d['ttId']) && !in_array($d['etape'] ?? '', ['archive', 'ancien'], true)) $ids[] = (string)$d['ttId']; }
  return $ids;
}
function tt_msgs_batch(array $run, string $key, string $base): array {
  $ids = (array)($run['ids'] ?? []); $off = (int)($run['off'] ?? 0); $chunk = array_slice($ids, $off, 8); $found = []; $notesFound = [];
  foreach ($chunk as $cid) {
    $url = $base . '/v1/candidates/' . rawurlencode($cid) . '/activities?page%5Bsize%5D=30'; $last = null; $p = 0;
    while ($url && $p < 4) {
      $r = tt_get($url, $key); if (!$r['ok']) break;
      foreach ((array)($r['json']['data'] ?? []) as $a) if (($a['attributes']['code'] ?? '') === 'message') {
        $at = (string)($a['attributes']['created-at'] ?? ''); if ($last === null || strcmp($at, $last['at']) > 0) $last = ['at' => $at, 'team' => tt_msg_from_team($a)]; }
      $url = $r['json']['links']['next'] ?? null; $p++; usleep(220000);
    }
    $found[$cid] = $last;
    /* commentaires de ce candidat */
    $nurl = $base . '/v1/notes?filter%5Bcandidate%5D=' . rawurlencode($cid) . '&include=user&page%5Bsize%5D=30'; $q = 0; $ns = [];
    while ($nurl && $q < 3) {
      $r = tt_get($nurl, $key); if (!$r['ok']) break;
      $users = []; foreach ((array)($r['json']['included'] ?? []) as $x) if (($x['type'] ?? '') === 'users') $users[(string)$x['id']] = (string)($x['attributes']['name'] ?? '');
      foreach ((array)($r['json']['data'] ?? []) as $n) {
        $txt = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", (string)($n['attributes']['note'] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($txt === '') continue;
        $uidN = (string)($n['relationships']['user']['data']['id'] ?? $n['attributes']['user-id'] ?? '');
        $ns[] = ['id' => (string)$n['id'], 'date' => substr((string)($n['attributes']['created-at'] ?? ''), 0, 10), 'texte' => mb_substr($txt, 0, 4000), 'par' => $users[$uidN] ?? ''];
      }
      $nurl = $r['json']['links']['next'] ?? null; $q++; usleep(220000);
    }
    $notesFound[$cid] = $ns;
  }
  if ($found) {
    $pdo = db(); $D = t('docs'); $byTt = [];
    $st = $pdo->prepare("SELECT path, data FROM $D WHERE parent = 'recrutement'"); $st->execute();
    foreach ($st as $row) { $d = json_decode($row['data'], true) ?: []; if (!empty($d['ttId'])) $byTt[(string)$d['ttId']] = [$row['path'], $d]; }
    $up = $pdo->prepare("UPDATE $D SET data = ?, maj = NOW() WHERE path = ?");
    foreach ($found as $cid => $last) {
      if (!isset($byTt[$cid])) continue; [$path, $d] = $byTt[$cid];
      $att = $last !== null && !$last['team'];
      $new = $last ? ['dernierMessage' => substr($last['at'], 0, 16), 'attente' => $att] : null;
      $ch = false;
      if (($d['ttMsg'] ?? null) != $new) { $d['ttMsg'] = $new; $ch = true; }
      $ns = $notesFound[$cid] ?? [];
      usort($ns, fn($a, $b) => strcmp($b['date'], $a['date']));
      $oldIds = array_map(fn($x) => (string)$x['id'], (array)($d['ttNotes'] ?? []));
      $newIds = array_map(fn($x) => $x['id'], $ns);
      if ($oldIds != $newIds || ($d['ttNotes'] ?? []) != $ns) { $run['commentaires'] = ($run['commentaires'] ?? 0) + count(array_diff($newIds, $oldIds)); $d['ttNotes'] = array_slice($ns, 0, 60); $ch = true; }
      if (!$ch) continue;
      $up->execute([json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $path]);
    }
    $pdo->exec("UPDATE " . t('meta') . " SET v = v + 1 WHERE k = 'rev'");
  }
  $off += count($chunk); $run['off'] = $off; $run['lots']++;
  $done = $off >= count($ids); $now = gmdate('Y-m-d\TH:i:s\Z');
  if ($done) $run['next'] = '';
  secret_set('tt_run', json_encode($run));
  $res = ['candidatures' => $run['candidatures'], 'nouveaux' => $run['nouveaux'], 'misAJour' => $run['misAJour'], 'etapesChangees' => $run['etapesChangees'], 'commentaires' => $run['commentaires'] ?? 0, 'done' => $done, 'etape' => 'messages', 'verifies' => $off, 'aVerifier' => count($ids)];
  if ($done) secret_set('tt_info', json_encode(['at' => $now, 'res' => $res + ['personnes' => $run['nouveaux'] + $run['misAJour']]]));
  return ['ok' => true] + $res;
}
