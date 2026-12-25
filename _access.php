<?php
/* =========================================================================
 * Gallery – accesso con passkey, accanto alla password di Apache
 * ---------------------------------------------------------------------------
 * La porta resta di Apache: gallery.conf fa entrare chi ha la password
 * (valid-user) OPPURE un cookie che corrisponde a una sessione aperta qui.
 *  - Per ogni sessione c'e' un file vuoto in <cartella del database>/.sessions,
 *    con il nome sha1(cookie): Apache guarda solo se esiste. E' l'impronta di
 *    un valore casuale di 256 bit, quindi leggere i nomi non fa entrare.
 *  - Scadenza e revoca stanno nel database e le ricontrolla require_login():
 *    un file rimasto indietro non basta per entrare.
 *  - Il file "attive" c'e' finche' esiste una passkey: solo allora Apache
 *    mostra entra.php invece della finestra della password.
 *
 * Passkey (WebAuthn livello 2) senza librerie: la firma la verifica openssl.
 *  - impronta, volto o PIN sempre richiesti; nessuna attestazione;
 *  - ES256 e RS256: Android, iOS, macOS, Windows Hello, chiavi USB;
 *  - la chiave pubblica arriva gia' decodificata (SPKI) dal browser: chi la
 *    falsificasse registrerebbe una chiave propria, cosa che chi ha appena
 *    dato la password puo' fare comunque;
 *  - se ne aggiunge una solo dopo la password (password.php): una sessione
 *    rubata non basta per lasciarsi una porta aperta.
 *
 * Di chi e' entrato con la password ci si fida solo di REMOTE_USER, che Apache
 * scrive dopo averla verificata. PHP_AUTH_USER e' cio' che ha mandato il
 * browser; REDIRECT_REMOTE_USER, in una pagina d'errore 401, e' il nome di chi
 * ha SBAGLIATO la password.
 * ========================================================================= */

const SESSION_COOKIE   = 'gallery_s';
const SESSION_DAYS     = 30;
const PASSWORD_FRESH   = 900;          // s: per quanto la password appena data basta ad aggiungere una passkey
const CHALLENGE_TTL    = 300;
const PASSKEY_ALGS     = [-7, -257];   // ES256, RS256
const PASSKEY_MAX      = 20;
const ACCESS_TRIES     = 20;           // tentativi falliti per indirizzo...
const ACCESS_TRIES_SEC = 900;          // ...ogni 15 minuti
const ACCESS_LOG_DAYS  = 180;
const ACCESS_LOG_FAILS = 500;          // chi insiste non riempie il disco

const ACCESS_EVENTS = [
  'passkey'     => 'Accesso con passkey',
  'password'    => 'Password confermata',
  'passkey_add' => 'Passkey aggiunta',
  'passkey_del' => 'Passkey rimossa',
  'logout'      => 'Uscita',
  'revoke'      => 'Sessione chiusa',
  'revoke_all'  => 'Tutte le altre sessioni chiuse',
];

class AccessError extends RuntimeException {}

/* ---------------------------------------------------------------------------
 * Sessioni
 * ------------------------------------------------------------------------- */

function sessions_dir(): string {
  global $DB_PATH;
  return dirname($DB_PATH) . '/.sessions';
}

/* La sessione del cookie, se vale ancora. Una lettura sola per richiesta. */
function access_session(bool $again = false): ?array {
  static $s = false;
  if ($s !== false && !$again) return $s;
  $c = in_str($_COOKIE, SESSION_COOKIE);
  if (!preg_match('~^[a-f0-9]{64}$~D', $c)) return $s = null;
  $q = db()->prepare("SELECT s.*, p.name AS passkey, p.user FROM access_sessions s JOIN passkeys p ON p.id = s.passkey_id
                      WHERE s.hash = ? AND s.expires_at > ?");
  $q->execute([sha1($c), time()]);
  $s = $q->fetch() ?: null;
  if ($s && time() - (int) $s['last_used_at'] > 600) {
    db()->prepare("UPDATE access_sessions SET last_used_at=? WHERE id=?")->execute([time(), $s['id']]);
  }
  return $s;
}

/* Il pannello puo' usare le passkey? '' se si', altrimenti che cosa manca:
 * 'config' (config.php di prima della 1.1.0) o 'apache' (gallery.conf vecchia). */
function access_missing(): string {
  if (!str_contains((string) @file_get_contents(__DIR__ . '/config.php'), 'access_session')) return 'config';
  return apache_state('/entra.php') === 'basic' ? 'apache' : '';
}

/* Il nome verificato da Apache, o null (vedi in cima). */
function apache_user(): ?string {
  $u = $_SERVER['REMOTE_USER'] ?? '';
  return is_string($u) && $u !== '' ? $u : null;
}

function access_cookie(string $value, int $until): void {
  global $BASE_URL;
  setcookie(SESSION_COOKIE, $value, ['expires' => $until, 'path' => base_path() . '/', 'httponly' => true, 'samesite' => 'Lax',
                                     'secure' => str_starts_with($BASE_URL, 'https:')]);
}

/* Allinea i file che guarda Apache al database. I file si elencano PRIMA di
 * leggere il database: una sessione che nasce adesso non viene mai scambiata
 * per una da cancellare. false se la cartella non e' scrivibile. */
function access_sync(): bool {
  $dir = sessions_dir();
  if (!is_dir($dir)) @mkdir($dir, 0750);
  $files = array_diff(@scandir($dir) ?: [], ['.', '..']);
  db()->prepare("DELETE FROM access_sessions WHERE expires_at <= ?")->execute([time()]);
  $want = db()->query("SELECT hash FROM access_sessions")->fetchAll(PDO::FETCH_COLUMN);
  if (db()->query("SELECT 1 FROM passkeys LIMIT 1")->fetchColumn()) $want[] = 'attive';
  $ok = true;
  foreach (array_diff($files, $want) as $f) $ok = @unlink("$dir/$f") && $ok;
  foreach (array_diff($want, $files) as $f) $ok = @touch("$dir/$f") && $ok;
  if (!$ok) error_log("gallery: non riesco a scrivere in $dir: le sessioni con passkey non funzionano");
  return $ok;
}

function access_session_open(array $passkey): void {
  $token = bin2hex(random_bytes(32)); $now = time(); $until = $now + SESSION_DAYS * 86400;
  db()->prepare("INSERT INTO access_sessions(hash, passkey_id, device, ip, created_at, last_used_at, expires_at) VALUES(?,?,?,?,?,?,?)")
      ->execute([sha1($token), $passkey['id'], ua_label(), access_ip(), $now, $now, $until]);
  if (!access_sync()) {
    db()->prepare("DELETE FROM access_sessions WHERE hash=?")->execute([sha1($token)]);
    throw new AccessError('Il server non riesce a salvare la sessione: entra con la password.');
  }
  access_cookie($token, $until);
}

function access_sessions_list(): array {
  $q = db()->prepare("SELECT s.*, p.name AS passkey FROM access_sessions s JOIN passkeys p ON p.id = s.passkey_id
                      WHERE s.expires_at > ? ORDER BY s.last_used_at DESC, s.id DESC");
  $q->execute([time()]);
  return $q->fetchAll();
}

function access_session_close(int $id): bool {
  $q = db()->prepare("SELECT device FROM access_sessions WHERE id=?");
  $q->execute([$id]);
  $device = $q->fetchColumn();
  if ($device === false) return false;
  db()->prepare("DELETE FROM access_sessions WHERE id=?")->execute([$id]);
  access_sync();
  access_log('revoke', true, (string) $device);
  return true;
}

/* Tutte tranne quella di questo dispositivo, se ce n'e' una. */
function access_sessions_close_others(): int {
  $q = db()->prepare("DELETE FROM access_sessions WHERE id <> ?");
  $q->execute([access_session()['id'] ?? 0]);
  access_sync();
  if ($n = $q->rowCount()) access_log('revoke_all', true, "sessioni: $n");
  return $n;
}

function access_logout(): void {
  if ($s = access_session()) {
    db()->prepare("DELETE FROM access_sessions WHERE id=?")->execute([$s['id']]);
    access_sync();
    access_log('logout', true, (string) $s['device']);
  }
  access_cookie('', 1);
  unset($_SESSION['password_at'], $_SESSION['passkey']);
}

/* ---------------------------------------------------------------------------
 * Registro
 * ------------------------------------------------------------------------- */

function access_ip(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? ''); }

/* "Firefox su Android" */
function ua_label(): string {
  $ua = in_str($_SERVER, 'HTTP_USER_AGENT');
  $pick = function (array $m) use ($ua): string { foreach ($m as $k => $v) if (str_contains($ua, $k)) return $v; return ''; };
  $b = $pick(['Firefox/' => 'Firefox', 'FxiOS/' => 'Firefox', 'Edg/' => 'Edge', 'EdgA/' => 'Edge', 'Chrome/' => 'Chrome', 'CriOS/' => 'Chrome', 'Safari/' => 'Safari']) ?: 'browser';
  $o = $pick(['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS' => 'macOS', 'Linux' => 'Linux']);
  return $o === '' ? $b : "$b su $o";
}

function access_log(string $event, bool $ok = true, string $detail = ''): void {
  db()->prepare("INSERT INTO access_log(at, event, ok, ip, device, detail) VALUES(?,?,?,?,?,?)")
      ->execute([time(), $event, (int) $ok, access_ip(), ua_label(), mb_substr($detail, 0, 200)]);
  db()->prepare("DELETE FROM access_log WHERE at < ?")->execute([time() - ACCESS_LOG_DAYS * 86400]);
  if (!$ok) db()->exec("DELETE FROM access_log WHERE ok = 0 AND id NOT IN (SELECT id FROM access_log WHERE ok = 0 ORDER BY id DESC LIMIT " . ACCESS_LOG_FAILS . ")");
}

function access_log_list(int $n = 30): array {
  return db()->query("SELECT * FROM access_log ORDER BY id DESC LIMIT $n")->fetchAll();
}

/* Le firme non si indovinano: il limite serve a non farsi riempire il registro. */
function access_blocked(): bool {
  $q = db()->prepare("SELECT COUNT(*) FROM access_log WHERE ok = 0 AND ip = ? AND at > ?");
  $q->execute([access_ip(), time() - ACCESS_TRIES_SEC]);
  return (int) $q->fetchColumn() >= ACCESS_TRIES;
}

/* ---------------------------------------------------------------------------
 * Passkey
 * ------------------------------------------------------------------------- */

function b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

function b64u_dec(string $s): string {
  $b = preg_match('~^[A-Za-z0-9_-]+$~D', $s) ? base64_decode(strtr($s, '-_', '+/')) : false;
  if ($b === false || $b === '') throw new AccessError('Risposta del dispositivo non leggibile.');
  return $b;
}

/* Indirizzo a cui la passkey e' legata: da ALLOWED_HOSTS, mai da un Host qualunque. */
function passkey_rp(): string { global $BASE_URL; return strtolower((string) parse_url($BASE_URL, PHP_URL_HOST)); }
function passkey_origin(): string {
  global $BASE_URL;
  $p = parse_url($BASE_URL);
  $port = $p['port'] ?? null;
  return "{$p['scheme']}://" . strtolower($p['host']) . ($port && $port !== ['http' => 80, 'https' => 443][$p['scheme']] ? ":$port" : '');
}

/* $here: solo quelle che valgono per questo indirizzo. */
function passkey_list(bool $here = false): array {
  $q = db()->prepare("SELECT p.*, (SELECT COUNT(*) FROM access_sessions s WHERE s.passkey_id = p.id AND s.expires_at > ?) AS sessions
                      FROM passkeys p" . ($here ? " WHERE p.rp_id = ?" : '') . " ORDER BY p.id");
  $q->execute($here ? [time(), passkey_rp()] : [time()]);
  return $q->fetchAll();
}

/* Sfida monouso, legata alla sessione PHP del browser. */
function passkey_challenge(string $for): string {
  csrf_token();                                   // apre la sessione, con i suoi parametri
  $c = b64u(random_bytes(32));
  $_SESSION['passkey'] = ['c' => $c, 'for' => $for, 'at' => time()];
  return $c;
}

function passkey_challenge_take(string $for): string {
  csrf_token();
  $s = $_SESSION['passkey'] ?? null;
  unset($_SESSION['passkey']);
  if (!is_array($s) || $s['for'] !== $for || time() - (int) $s['at'] > CHALLENGE_TTL) throw new AccessError('Richiesta scaduta: riprova.');
  return (string) $s['c'];
}

/* L'elenco delle passkey di Gallery evita che il dispositivo proponga quelle di
 * altri servizi sullo stesso dominio. */
function passkey_ids(): array {
  return array_map(fn($k) => ['type' => 'public-key', 'id' => $k['credential_id']], passkey_list(true));
}

/* Parametri di navigator.credentials.create() e .get(); i campi binari sono base64url. */
function passkey_create_options(string $user): array {
  $h = db()->query("SELECT v FROM settings WHERE k='passkey_user'")->fetchColumn();
  if ($h === false) {
    db()->prepare("INSERT OR IGNORE INTO settings(k, v) VALUES('passkey_user', ?)")->execute([b64u(random_bytes(32))]);
    $h = db()->query("SELECT v FROM settings WHERE k='passkey_user'")->fetchColumn();
  }
  return [
    'challenge' => passkey_challenge('register'),
    'rp' => ['id' => passkey_rp(), 'name' => 'Gallery'],
    'user' => ['id' => $h, 'name' => "Gallery · $user", 'displayName' => "Gallery · $user"],
    'pubKeyCredParams' => array_map(fn($a) => ['type' => 'public-key', 'alg' => $a], PASSKEY_ALGS),
    'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'required'],
    'excludeCredentials' => passkey_ids(),
    'attestation' => 'none',
    'timeout' => CHALLENGE_TTL * 1000,
  ];
}

function passkey_get_options(): array {
  return ['challenge' => passkey_challenge('login'), 'rpId' => passkey_rp(), 'userVerification' => 'required',
          'allowCredentials' => passkey_ids(), 'timeout' => CHALLENGE_TTL * 1000];
}

/* clientDataJSON: tipo di operazione, sfida, indirizzo. */
function passkey_check_client(string $json, string $type, string $challenge): void {
  $d = json_decode($json, true);
  if (!is_array($d) || ($d['type'] ?? '') !== $type || !is_string($d['challenge'] ?? null) || !hash_equals($challenge, $d['challenge'])
      || ($d['origin'] ?? '') !== passkey_origin() || !empty($d['crossOrigin'])) {
    throw new AccessError('La risposta non corrisponde alla richiesta.');
  }
}

/* authenticatorData: indirizzo, presenza e verifica dell'utente; nella
 * registrazione anche l'identificativo della passkey. */
function passkey_auth_data(string $b): array {
  if (strlen($b) < 37 || !hash_equals(hash('sha256', passkey_rp(), true), substr($b, 0, 32))) throw new AccessError('Passkey di un altro indirizzo.');
  $f = ord($b[32]);
  if (($f & 0x05) !== 0x05) throw new AccessError('Il dispositivo non ha verificato la tua identità.');
  $out = ['count' => unpack('N', $b, 33)[1], 'synced' => (int) (($f & 0x10) !== 0), 'id' => ''];
  if (($f & 0x40) && strlen($b) >= 55) {          // aaguid (16), lunghezza (2), id
    $n = unpack('n', $b, 53)[1];
    if ($n > 0 && $n <= 1023 && strlen($b) >= 55 + $n) $out['id'] = substr($b, 55, $n);
  }
  return $out;
}

/* $p: campi mandati dal browser (passkey_js). */
function passkey_register(string $user, array $p, string $name): string {
  $challenge = passkey_challenge_take('register');
  passkey_check_client(b64u_dec(in_str($p, 'client')), 'webauthn.create', $challenge);
  $a = passkey_auth_data(b64u_dec(in_str($p, 'auth')));
  $id = in_str($p, 'id');
  if ($a['id'] === '' || !hash_equals(b64u($a['id']), $id)) throw new AccessError('Risposta del dispositivo incompleta.');
  $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(b64u_dec(in_str($p, 'key'))), 64, "\n") . "-----END PUBLIC KEY-----\n";
  $k = openssl_pkey_get_public($pem);
  $d = $k ? openssl_pkey_get_details($k) : false;
  while (openssl_error_string() !== false);       // svuota la coda degli errori di openssl
  if (!$d || !(($d['type'] === OPENSSL_KEYTYPE_EC && ($d['ec']['curve_name'] ?? '') === 'prime256v1')
            || ($d['type'] === OPENSSL_KEYTYPE_RSA && $d['bits'] >= 2048))) throw new AccessError('Tipo di chiave non supportato.');
  if (count(passkey_list()) >= PASSKEY_MAX) throw new AccessError('Ci sono già ' . PASSKEY_MAX . ' passkey: togline una.');
  $name = mb_substr(trim(preg_replace('~\s+~u', ' ', mb_scrub($name, 'UTF-8')) ?? ''), 0, 60);
  if ($name === '') $name = ua_label();
  $q = db()->prepare("INSERT OR IGNORE INTO passkeys(user, credential_id, public_key, sign_count, rp_id, synced, name, created_at) VALUES(?,?,?,?,?,?,?,?)");
  $q->execute([$user, $id, $pem, $a['count'], passkey_rp(), $a['synced'], $name, time()]);
  if (!$q->rowCount()) throw new AccessError('Questa passkey è già registrata.');
  access_sync();
  access_log('passkey_add', true, $name);
  return $name;
}

/* Verifica una firma e restituisce la passkey usata. */
function passkey_verify(array $p): array {
  $challenge = passkey_challenge_take('login');
  $client = b64u_dec(in_str($p, 'client')); $auth = b64u_dec(in_str($p, 'auth'));
  passkey_check_client($client, 'webauthn.get', $challenge);
  $q = db()->prepare("SELECT * FROM passkeys WHERE credential_id=? AND rp_id=?");
  $q->execute([in_str($p, 'id'), passkey_rp()]);
  $k = $q->fetch();
  if (!$k) throw new AccessError('Questa passkey non è registrata qui: forse è stata rimossa.');
  $a = passkey_auth_data($auth);
  $good = openssl_verify($auth . hash('sha256', $client, true), b64u_dec(in_str($p, 'sig')), $k['public_key'], OPENSSL_ALGO_SHA256) === 1;
  while (openssl_error_string() !== false);
  if (!$good) throw new AccessError('Firma non valida.');
  // Il contatore cresce a ogni uso: se torna indietro la chiave e' stata
  // copiata. Quelle sincronizzate non lo usano, resta 0.
  $q = db()->prepare("UPDATE passkeys SET sign_count=:n, synced=:s, last_used_at=:t WHERE id=:i AND (sign_count < :n OR (sign_count = 0 AND :n = 0))");
  foreach ([':n' => $a['count'], ':s' => $a['synced'], ':t' => time(), ':i' => (int) $k['id']] as $n => $v) $q->bindValue($n, $v, PDO::PARAM_INT);
  $q->execute();
  if (!$q->rowCount()) throw new AccessError('Il contatore di questa passkey è tornato indietro: potrebbe essere stata copiata. Entra con la password e rimuovila.');
  return $k;
}

/* Con la passkey se ne vanno le sue sessioni (ON DELETE CASCADE). */
function passkey_delete(int $id): bool {
  $q = db()->prepare("SELECT name FROM passkeys WHERE id=?");
  $q->execute([$id]);
  $name = $q->fetchColumn();
  if ($name === false) return false;
  db()->prepare("DELETE FROM passkeys WHERE id=?")->execute([$id]);
  access_sync();
  access_log('passkey_del', true, (string) $name);
  return true;
}

/* ---- la password, quando serve davvero ---- */

function password_mark(): void { csrf_token(); $_SESSION['password_at'] = time(); }
function password_is_fresh(): bool { csrf_token(); return time() - (int) ($_SESSION['password_at'] ?? 0) < PASSWORD_FRESH; }

/* Solo un indirizzo dentro Gallery; altrimenti la galleria. */
function access_next(string $to): string {
  $b = base_path() . '/';
  return str_starts_with($to, $b) && !str_starts_with($to, '//') && preg_match('~^/[A-Za-z0-9_\-./?=&%+:]*$~D', $to)
      && !preg_match('~^' . preg_quote($b, '~') . '(entra|password)\.php~', $to) ? $to : $b;
}

/* ---------------------------------------------------------------------------
 * Pagina d'ingresso e parte nel browser
 * ------------------------------------------------------------------------- */

function access_json(int $code, array $data): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

/* Lo stato (200 o 401) lo decide chi chiama. */
function access_page(): never {
  global $BASE_URL;
  require_once __DIR__ . '/_theme.php';
  $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
  $next = access_next(in_str($_SERVER, 'REQUEST_URI'));
  header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; "
       . "connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: no-store');
  $any = (bool) passkey_list(true);
  theme_head('Gallery', 'accesso riservato'); ?>
<div class="pub-login">
  <?php if ($any): ?>
  <p data-passkey-box hidden><button type="button" data-passkey="login" data-url="<?= $e($BASE_URL) ?>/entra.php" data-next="<?= $e($next) ?>">Entra con una passkey</button></p>
  <p class="note" data-passkey-say role="status">Con l'impronta, il volto o il PIN di questo dispositivo.</p>
  <noscript><p class="note">Per usare la passkey serve JavaScript.</p></noscript>
  <?php endif; ?>
  <p><a class="btn ghost" href="<?= $e($BASE_URL) ?>/password.php?next=<?= $e(rawurlencode($next)) ?>">Usa la password</a></p>
</div>
<?php if ($any) passkey_js();
  theme_foot(null, 'Archivio privato', false);
  exit;
}

/* Il dialogo con il dispositivo e' del browser: qui passano solo la sfida, la
 * firma e la chiave pubblica. */
function passkey_js(): void { ?>
<script>
(function () {
  'use strict';
  var btns = document.querySelectorAll('[data-passkey]'), say = document.querySelector('[data-passkey-say]');
  function tell(t, bad) { if (say) { say.textContent = t; say.classList.toggle('pub-bad', !!bad); } }
  if (!btns.length) return;
  if (!window.PublicKeyCredential || !window.isSecureContext) { tell('Questo browser non può usare le passkey qui: servono HTTPS e una versione recente.', true); return; }
  document.querySelectorAll('[data-passkey-box]').forEach(function (n) { n.hidden = false; });
  function enc(b) { return btoa(String.fromCharCode.apply(null, new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
  function dec(s) { return Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), function (c) { return c.charCodeAt(0); }); }
  function ids(l) { l.forEach(function (c) { c.id = dec(c.id); }); }
  async function call(b, f) {
    var t = document.querySelector('input[name="csrf"]');
    if (t) f.csrf = t.value;
    var r = await fetch(b.dataset.url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new URLSearchParams(f) });
    var j = await r.json().catch(function () { return null; });
    if (!j) throw new Error(r.status === 401 || r.status === 419 ? 'Sessione scaduta: ricarica la pagina.' : 'Il server non ha risposto come previsto (errore ' + r.status + ').');
    if (!j.ok) throw new Error(j.error);
    return j;
  }
  async function create(o) {
    o.challenge = dec(o.challenge); o.user.id = dec(o.user.id); ids(o.excludeCredentials);
    var c = await navigator.credentials.create({ publicKey: o }), r = c.response, k = r.getPublicKey && r.getPublicKey();
    if (!k) throw new Error('Questo browser è troppo vecchio per aggiungere una passkey: aggiornalo.');
    return { id: c.id, client: enc(r.clientDataJSON), auth: enc(r.getAuthenticatorData()), key: enc(k) };
  }
  async function get(o) {
    o.challenge = dec(o.challenge); ids(o.allowCredentials);
    var c = await navigator.credentials.get({ publicKey: o }), r = c.response;
    return { id: c.id, client: enc(r.clientDataJSON), auth: enc(r.authenticatorData), sig: enc(r.signature) };
  }
  var why = { NotAllowedError: 'Operazione annullata o scaduta. Riprova quando vuoi.', InvalidStateError: 'Questo dispositivo ha già una passkey per Gallery.',
              SecurityError: 'Le passkey funzionano solo con un nome di dominio in HTTPS.', TypeError: 'Nessuna risposta dal server: riprova.' };
  btns.forEach(function (b) { b.addEventListener('click', async function () {
    var add = b.dataset.passkey === 'register', name = document.getElementById('pk-name');
    btns.forEach(function (x) { x.disabled = true; });
    tell('Segui le indicazioni del dispositivo…');
    try {
      var o = (await call(b, { action: 'options' })).options, f = add ? await create(o) : await get(o);
      f.action = b.dataset.passkey; if (add && name) f.name = name.value;
      await call(b, f);
      if (b.dataset.next === location.pathname + location.search) location.reload(); else location.replace(b.dataset.next);
    } catch (e) { tell(why[e.name] || e.message, true); btns.forEach(function (x) { x.disabled = false; }); }
  }); });
})();
</script>
<?php }
