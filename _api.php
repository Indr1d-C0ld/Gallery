<?php
/* =========================================================================
 * Gallery – API JSON (Tranche 5)
 * ---------------------------------------------------------------------------
 * Il token si manda SOLO nell'intestazione X-Api-Token, mai nell'indirizzo:
 * gli indirizzi finiscono nei log di Apache, e con loro il token.
 * Con la regola di gallery.conf installata da apply_root_tasks.sh,
 * /gallery/api/{upload,images,image,telegram}.php non chiedono la Basic
 * Auth: il token (o, per Telegram, il segreto del webhook) e' l'unica chiave.
 *
 * Chi chiama: il token principale di secret.php (API_TOKEN, tutti i permessi)
 * oppure uno di quelli creati nel pannello, con i soli permessi di API_SCOPES
 * che gli sono stati dati. Permesso mancante: 403 con "scope".
 *
 *   POST   api/upload.php                     carica (campo img; folder, title, alt, private=1)
 *   GET    api/images.php?q=&folder=&tag=&page=&per=&trash=1&private=0|1
 *   GET    api/images.php?what=info           chi sono: permessi e limiti; con «leggere», album ed etichette
 *   GET    api/image.php?c=CODICE             dettaglio: etichette, uso, link a scadenza
 *   GET    api/image.php?c=CODICE&file=1     l'immagine stessa, anche privata o nel cestino; thumb=1 o w=LARGHEZZA
 *   POST   api/image.php?c=CODICE  action=update   title, alt, folder, tags, private
 *                                  action=trash    (anche DELETE)   force=1 se in uso
 *                                  action=restore
 *                                  action=share    seconds (60 s – 90 giorni), note
 *                                  action=unshare  token
 * ========================================================================= */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_images.php';
require_once __DIR__ . '/_archive.php';
require_once __DIR__ . '/_stats.php';

function api_out(int $code, array $data): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  header('X-Content-Type-Options: nosniff');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
  exit;
}

function api_fail(int $code, string $msg, array $extra = []): void {
  api_out($code, ['ok' => false, 'error' => $msg] + $extra);
}

function api_token_ok(): bool {
  global $API_TOKEN;
  return $API_TOKEN !== 'metti-qui-un-token-lungo' && strlen((string) $API_TOKEN) >= 16;
}

/* ---------------------------------------------------------------------------
 * Token con permessi
 * ------------------------------------------------------------------------- */

/* chiave => [nome, spiegazione per il pannello] */
const API_SCOPES = [
  'upload'  => ['caricare',    'aggiungere immagini'],
  'read'    => ['leggere',     'elenco, ricerca e dettagli delle immagini pubbliche'],
  'edit'    => ['modificare',  'titoli, testi, album, etichette, cestino e ripristino (comprende leggere)'],
  'share'   => ['condividere', 'creare, vedere e revocare i link a scadenza (comprende leggere)'],
  'private' => ['private',     'le azioni permesse valgono anche per le immagini private'],
];
const TOKEN_DURATIONS = [2592000 => '30 giorni', 7776000 => '90 giorni', 31536000 => '1 anno', 0 => 'senza scadenza'];
const TOKEN_SEEN_SEC  = 60;      // l'ultimo uso si scrive al massimo una volta al minuto

/* Permessi noti, nell'ordine di API_SCOPES; modificare e condividere
 * rispondono con i dati dell'immagine, quindi comprendono leggere.
 * «private» da solo non permette niente. */
function token_scopes(array $in): array {
  if (array_intersect(['edit', 'share'], $in)) $in[] = 'read';
  $out = array_values(array_filter(array_keys(API_SCOPES), fn($s) => in_array($s, $in, true)));
  return $out === ['private'] ? [] : $out;
}

/* Nuovo token; quello in chiaro sta solo nella risposta. null se manca il
 * nome, un permesso, o la durata non e' ammessa. */
function token_create(string $name, array $scopes, int $seconds): ?array {
  $name = mb_substr(trim(preg_replace('~\s+~u', ' ', mb_scrub($name, 'UTF-8'))), 0, 60);
  $scopes = token_scopes($scopes);
  if ($name === '' || !$scopes || !isset(TOKEN_DURATIONS[$seconds])) return null;
  $token = 'gal_' . rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
  $now = time();
  db()->prepare("INSERT INTO api_tokens(name, hash, hint, scopes, created_at, expires_at) VALUES(?,?,?,?,?,?)")
      ->execute([$name, hash('sha256', $token), substr($token, -4), implode(',', $scopes), $now, $seconds ? $now + $seconds : null]);
  return ['id' => (int) db()->lastInsertId(), 'name' => $name, 'token' => $token, 'scopes' => $scopes];
}

function token_row(array $t): array {
  $t['scopes'] = token_scopes(explode(',', (string) $t['scopes']));
  $t['state']  = $t['revoked_at'] !== null ? 'revocato' : ($t['expires_at'] !== null && (int) $t['expires_at'] <= time() ? 'scaduto' : 'attivo');
  return $t;
}

/* Piu' recenti prima, senza l'impronta. */
function token_list(): array {
  return array_map('token_row', db()->query("SELECT id, name, hint, scopes, created_at, expires_at, last_used_at, revoked_at
    FROM api_tokens WHERE id > 0 ORDER BY id DESC")->fetchAll());
}

function token_revoke(int $id): bool {
  $q = db()->prepare("UPDATE api_tokens SET revoked_at=? WHERE id=? AND id > 0 AND revoked_at IS NULL");
  $q->execute([time(), $id]);
  return $q->rowCount() > 0;
}

/* Come i link: spariscono 30 giorni dopo la fine. */
function tokens_purge(int $days = 30): int {
  $cut = time() - $days * 86400;
  $q = db()->prepare("DELETE FROM api_tokens WHERE id > 0 AND (revoked_at < ? OR expires_at < ?)");
  $q->execute([$cut, $cut]);
  return $q->rowCount();
}

/* Ultimo uso del token principale (0 = mai, da quando si registra). */
function master_token_used(): int {
  return (int) db()->query("SELECT last_used_at FROM api_tokens WHERE id = 0")->fetchColumn();
}

function api_enabled(): bool {
  return api_token_ok() || (bool) array_filter(token_list(), fn($t) => $t['state'] === 'attivo');
}

/* Segna l'ultimo uso. Un database occupato non deve far fallire la chiamata. */
function token_seen(int $id): void {
  try {
    if ($id === 0) db()->exec("INSERT OR IGNORE INTO api_tokens(id, name, hash, hint, scopes, created_at) VALUES(0, 'principale', 'secret.php', '', '', " . time() . ")");
    db()->prepare("UPDATE api_tokens SET last_used_at=? WHERE id=? AND COALESCE(last_used_at,0) < ?")->execute([time(), $id, time() - TOKEN_SEEN_SEC]);
  } catch (Throwable $e) {
    error_log("gallery api: ultimo uso del token non registrato — " . $e->getMessage());
  }
}

/* Riconosce chi chiama e pretende il permesso indicato ('' = basta un token valido). */
function api_auth(string $scope): void {
  global $API_TOKEN, $API_SCOPES_NOW, $API_CALLER;
  $sent = $_SERVER['HTTP_X_API_TOKEN'] ?? '';
  $sent = is_string($sent) ? $sent : '';
  if ($sent !== '' && api_token_ok() && hash_equals((string) $API_TOKEN, $sent)) {
    $API_SCOPES_NOW = array_keys(API_SCOPES);
    $API_CALLER = ['name' => 'principale', 'expires_at' => null];
    token_seen(0);
    return;
  }
  $t = null;
  if ($sent !== '') {
    $q = db()->prepare("SELECT * FROM api_tokens WHERE hash=? AND id > 0");
    $q->execute([hash('sha256', $sent)]);
    if ($t = $q->fetch() ?: null) $t = token_row($t);
  }
  if (!$t) {
    if (!api_enabled()) api_fail(503, 'API spenta: crea un token nel pannello, Strumenti');
    api_fail(401, "token mancante o errato: va nell'intestazione X-Api-Token");
  }
  if ($t['state'] !== 'attivo') api_fail(401, "token {$t['state']}");
  $API_SCOPES_NOW = $t['scopes'];
  $API_CALLER = $t;
  token_seen((int) $t['id']);
  if ($scope !== '') api_need($scope);
}

/* Che cosa serve a un programma per presentarsi: chi e', che cosa puo' fare,
 * quanto grande puo' essere un file, qual e' l'ultima versione dell'app per
 * Android. Album ed etichette solo a chi puo' leggere, e senza «private» si contano le sole pubbliche: il nome di un album
 * tutto privato non deve trapelare. */
function api_info(): array {
  global $API_CALLER, $API_SCOPES_NOW, $MAX_BYTES, $MAX_PIXELS, $ALLOWED, $BASE_URL;
  $exp = $API_CALLER['expires_at'] ?? null;
  $out = ['ok' => true, 'app' => 'gallery', 'version' => GALLERY_VERSION, 'url' => $BASE_URL,
          'token' => ['name' => (string) $API_CALLER['name'], 'scopes' => $API_SCOPES_NOW, 'expires_at' => $exp === null ? null : date('c', (int) $exp)],
          'limits' => ['bytes' => (int) $MAX_BYTES, 'pixels' => (int) $MAX_PIXELS, 'types' => array_keys($ALLOWED)],
          'android' => ['version' => ANDROID_APP_VERSION, 'url' => ANDROID_APP_URL]];
  if (!api_can('read')) return $out;
  $see = api_can('private') ? '' : ' AND i.private=0';
  $out['albums'] = db()->query("SELECT i.folder AS name, COUNT(*) AS n FROM images i
    WHERE i.deleted_at IS NULL AND COALESCE(i.folder,'') <> ''$see GROUP BY i.folder ORDER BY i.folder COLLATE NOCASE")->fetchAll();
  $out['tags'] = db()->query("SELECT t.name, COUNT(*) AS n FROM tags t JOIN image_tags it ON it.tag_id = t.id
    JOIN images i ON i.id = it.image_id AND i.deleted_at IS NULL$see GROUP BY t.id ORDER BY t.name COLLATE NOCASE")->fetchAll();
  return $out;
}

/* Collega l'app Android: un tocco dal telefono apre l'app con indirizzo e
 * token. «intent:» nomina il pacchetto, cosi' un'altra app con lo stesso
 * schema non riceve il token. */
const ANDROID_PACKAGE = 'io.github.indr1dc0ld.gallery';
function android_link(string $token): string {
  global $BASE_URL;
  return 'intent://collega?' . http_build_query(['u' => $BASE_URL, 't' => $token], '', '&', PHP_QUERY_RFC3986)
    . '#Intent;scheme=gallery-app;package=' . ANDROID_PACKAGE . ';end';
}

function api_can(string $scope): bool {
  return in_array($scope, $GLOBALS['API_SCOPES_NOW'] ?? [], true);
}

function api_need(string $scope): void {
  if (!api_can($scope)) api_fail(403, "questo token non ha il permesso «" . API_SCOPES[$scope][0] . "»", ['scope' => $scope]);
}

/* Il comando da root che installa gallery.conf, con il nome di questo sito:
 * senza --host la verifica finale dello script guarderebbe altrove. */
function root_command(): string {
  global $BASE_URL;
  return 'sudo bash ' . __DIR__ . '/apply_root_tasks.sh --yes --host ' . (parse_url($BASE_URL, PHP_URL_HOST) ?: 'localhost');
}

function api_find(string $short): ?array {
  $q = db()->prepare("SELECT * FROM images WHERE short=?");
  $q->execute([$short]);
  $r = $q->fetch();
  // senza il permesso, le private e il cestino e' come se non ci fossero
  if (!$r || (!empty($r['private']) && !api_can('private')) || ($r['deleted_at'] !== null && !api_can('edit'))) return null;
  $r['folder'] = (string) ($r['folder'] ?? '');
  return $r;
}

/* Un'immagine in JSON: gli stessi dati degli snippet piu' stato ed etichette;
 * con $detail anche l'uso (statistiche dai log) e i link a scadenza. */
function api_image(array $r, bool $detail = false): array {
  global $BASE_URL;
  $out = snippet_data($r) + [
    'mime'       => (string) $r['mime'],
    'size'       => (int) $r['size'],
    'created_at' => date('c', (int) $r['created_at']),
    'public'     => empty($r['private']) && $r['deleted_at'] === null,
    'private'    => !empty($r['private']),
    'trashed'    => $r['deleted_at'] !== null,
    'version'    => image_version((string) $r['filename']),   // cambia se il file viene sostituito
    'tags'       => $r['tags'] ?? (tags_for([(int) $r['id']])[(int) $r['id']] ?? []),
  ];
  if (api_can('edit')) $out['delete'] = $BASE_URL . '/delete.php?c=' . $r['short'] . '&k=' . $r['delkey'];
  unset($out['pv']);
  if ($detail) {
    $u = usage_by_image(USAGE_DAYS)[$r['short']] ?? null;
    $out['usage'] = ['stats' => stats_state()['ok'], 'days' => USAGE_DAYS, 'views' => $u['n'] ?? 0, 'sources' => (object) ($u['by'] ?? [])];
    $out['cited_in'] = array_map(fn($d) => ['title' => $d['title'], 'url' => $d['url'], 'source' => $d['source'], 'draft' => $d['draft']], refs_by_image()[$r['short']] ?? []);
    // l'indirizzo di un link apre l'immagine anche se e' privata
    if (api_can('share')) $out['shares'] = array_map(fn($s) => [
      'token' => $s['token'], 'url' => $s['url'], 'state' => $s['state'],
      'expires_at' => date('c', (int) $s['expires_at']), 'note' => $s['note'],
    ], shares_list((string) $r['short']));
  }
  return $out;
}

/* Come tratta Apache /gallery/api/? Una richiesta senza credenziali dal
 * server verso se stesso (127.0.0.1, come live_check.sh):
 *   'basic' = chiede ancora la password (manca la regola di gallery.conf),
 *   'token' = risponde l'API (401 in JSON: serve solo il token),
 *   '?'     = non verificabile. */
function api_apache_state(): string { return apache_state('/api/images.php'); }

function apache_state(string $path): string {
  global $BASE_URL;
  $p = parse_url($BASE_URL);
  $host = $p['host'] ?? 'localhost';
  $port = $p['port'] ?? (($p['scheme'] ?? 'http') === 'https' ? 443 : 80);
  $ch = curl_init($BASE_URL . $path);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 4,
                          CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_RESOLVE => ["$host:$port:127.0.0.1"]]);
  $raw = (string) curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($code === 401 && preg_match('~^www-authenticate:\s*basic~im', $raw)) return 'basic';
  if ($code === 401 && str_contains($raw, '"ok":false')) return 'token';
  return '?';
}
