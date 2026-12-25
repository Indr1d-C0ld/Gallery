<?php
/* Evita doppia inclusione (es. api/upload.php -> upload.php) */
if (defined('GALLERY_CONFIG_LOADED')) return;
define('GALLERY_CONFIG_LOADED', 1);

/* =========================================================================
 * Gallery – configurazione globale
 * ---------------------------------------------------------------------------
 * Modifiche 2026-09-10:
 *  - host validato contro allowlist (niente più cache/link poisoning via Host)
 *  - API token letto da secret.php / env, con rifiuto se placeholder
 *  - PDO hardening (WAL, busy_timeout, foreign_keys, fetch assoc)
 *  - helper: require_login(), csrf_token(), csrf_field(), csrf_check()
 * ========================================================================= */

/* --- Segreti fuori dal file versionato (opzionale) -------------------------
 * Crea gallery/secret.php con:
 *   <?php return ['API_TOKEN' => 'xxxxx', 'ALLOWED_HOSTS' => ['tuo.dominio']];
 * secret.php è già negato da .htaccess.
 */
$__secret = [];
if (is_file(__DIR__ . '/secret.php')) {
  $__secret = (array) (include __DIR__ . '/secret.php');
}

/* --- Ora locale ------------------------------------------------------------
 * php.ini non imposta date.timezone, quindi PHP usa UTC. I log di Apache
 * pero' contano i giorni in ora locale, e le statistiche d'uso devono tagliare
 * i giorni nello stesso punto: si prende il fuso del sistema. Di riflesso
 * anche le date mostrate nel pannello sono in ora locale. */
if (get_cfg_var('date.timezone') === false && ($__tz = @readlink('/etc/localtime')) && preg_match('~zoneinfo/(.+)$~', $__tz, $__m)) {
  @date_default_timezone_set($__m[1]);
}

/* --- Host / Base URL ------------------------------------------------------- */
$ALLOWED_HOSTS = $__secret['ALLOWED_HOSTS'] ?? ['tuo-dominio.tld'];

$reqHost = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
$reqHost = strtolower(preg_replace('~[^a-z0-9.\-:]~i', '', $reqHost));
$host    = in_array($reqHost, $ALLOWED_HOSTS, true) ? $reqHost : ($ALLOWED_HOSTS[0] ?? 'localhost');

$scheme = 'https';
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  $scheme = 'http';
}
// dietro un eventuale reverse proxy TLS
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
  $scheme = 'https';
}

/* Percorso nell'indirizzo: '/gallery' se BASE_PATH manca, '' (scritto '/') se
 * Gallery ha un dominio tutto suo. Le altre parti lo leggono da $BASE_URL, con
 * base_path() di _images.php. */
$BASE_PATH = '/' . trim((string) ($__secret['BASE_PATH'] ?? '/gallery'), '/');
if ($BASE_PATH === '/') $BASE_PATH = '';
if (!preg_match('~^(/[A-Za-z0-9_-]+)*$~', $BASE_PATH)) {
  error_log("Gallery: BASE_PATH non valido in secret.php, uso /gallery");
  $BASE_PATH = '/gallery';
}
$BASE_URL = $scheme . '://' . $host . $BASE_PATH;

/* --- Percorsi ------------------------------------------------------------- */
$DB_PATH = $__secret['DB_PATH'] ?? (getenv('GALLERY_DB') ?: __DIR__ . '/gallery.db');
$UPLOADS = __DIR__ . '/uploads';
$THUMBS  = __DIR__ . '/thumbs';

/* Statistiche d'uso (vedi _stats.php): stats_update.php legge ogni notte i
 * log di Apache e scrive $STATS_DB, che il pannello apre in sola lettura. */
$STATS_DB    = $__secret['STATS_DB'] ?? (__DIR__ . '/stats/stats.db');
$ACCESS_LOGS = $__secret['ACCESS_LOGS'] ?? '/var/log/apache2/access.log*';

/* --- Upload ------------------------------------------------------------- */
$USE_THUMBS  = true;
$THUMB_MAX_W = 320;

/* Versioni ridotte in WebP su richiesta: /i/CODICE?w=640 (vedi _images.php).
 * Solo queste larghezze: una richiesta diversa prende la prima che basta. */
$DERIVED_WIDTHS = [480, 640, 960, 1280, 1920];

$ALLOWED = [
  'image/jpeg' => 'jpg',
  'image/png'  => 'png',
  'image/gif'  => 'gif',
  'image/webp' => 'webp',
];
$MAX_BYTES  = 20 * 1024 * 1024;  // 20 MB sul file compresso
$MAX_PIXELS = 40 * 1000 * 1000;  // 40 megapixel: tetto sull'immagine DECOMPRESSA

/* Tetto di memoria per le sole richieste di Gallery (php.ini qui e' illimitato).
 *
 * ATTENZIONE, misurato il 2026-09-14: questo NON protegge da immagini-bomba.
 * libgd alloca fuori dalla contabilita' di PHP, quindi memory_limit non la
 * vincola: un PNG di 107 KB che dichiara 30000x30000 ha portato il processo
 * a 1754 MB di RSS pur avendo memory_limit=256M. L'unica difesa reale e' il
 * controllo sui pixel PRIMA della decodifica ($MAX_PIXELS, upload.php:3b).
 * Questo tetto resta utile per le allocazioni lato PHP (lettura file, stringhe,
 * risultati di query) e come rete in caso di codice che sfugga di mano.
 */
if ((int)ini_get('memory_limit') === -1 || (int)ini_get('memory_limit') > 512) {
  @ini_set('memory_limit', '512M');
}

/* --- API token --------------------------------------------------------- */
$API_TOKEN = $__secret['API_TOKEN']
  ?? getenv('GALLERY_API_TOKEN')
  ?: 'metti-qui-un-token-lungo';

/* --- Bot Telegram (facoltativo, vedi _telegram.php) -----------------------
 * Il token lo dà @BotFather; senza, il bot resta spento. Le foto finiscono
 * nell'album $TELEGRAM_ALBUM. TELEGRAM_API cambia solo sul banco di prova. */
$TELEGRAM_BOT_TOKEN = (string) ($__secret['TELEGRAM_BOT_TOKEN'] ?? '');
$TELEGRAM_ALBUM     = (string) ($__secret['TELEGRAM_ALBUM'] ?? 'Telegram');
$TELEGRAM_API       = rtrim((string) ($__secret['TELEGRAM_API'] ?? 'https://api.telegram.org'), '/');

/* --- Difesa in profondità: Apache ha già autenticato, qui si ricontrolla --
 * Vale il nome verificato da Apache oppure una sessione aperta con una passkey
 * e non scaduta (_access.php). */
$ENFORCE_PHP_AUTH = true;   // metti false solo se REMOTE_USER non arriva

function current_user(): ?string {
  require_once __DIR__ . '/_images.php';
  require_once __DIR__ . '/_access.php';
  return apache_user() ?? access_session()['user'] ?? null;
}

function require_login(): void {
  global $ENFORCE_PHP_AUTH;
  if (!$ENFORCE_PHP_AUTH) return;
  if (current_user() === null) {   // per esempio una sessione scaduta poco fa
    http_response_code(401);
    access_page();
  }
}

/* --- CSRF ------------------------------------------------------------- */
function csrf_token(): string {
  global $BASE_PATH;
  if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
      'lifetime' => 0,
      'path'     => $BASE_PATH ?: '/',
      'secure'   => (($_SERVER['HTTPS'] ?? '') === 'on') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
      'httponly' => true,
      'samesite' => 'Strict',
    ]);
    session_start();
  }
  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf'];
}

function csrf_field(): string {
  return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES) . '">';
}

function csrf_check(): void {
  $sent = post_str('csrf');
  if (!hash_equals(csrf_token(), $sent)) {
    http_response_code(419);
    exit('CSRF token non valido: ricarica la pagina.');
  }
}

/* --- DB ------------------------------------------------------------- */
/* Alla prima connessione di ogni richiesta applica le migrazioni mancanti
 * (vedi _migrations.php): e' cosi' che lo schema si aggiorna come www-data.
 * La connessione viene ricordata solo se lo schema e' a posto. */
function db(): PDO {
  global $DB_PATH;
  static $pdo = null;
  if (!$pdo) {
    $conn = new PDO('sqlite:' . $DB_PATH, null, null, [
      PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $conn->exec('PRAGMA busy_timeout = 5000');
    $conn->exec('PRAGMA foreign_keys = ON');
    /* WAL resta scritto nel file: va impostato solo se manca, cioe' su un DB
     * nuovo o appena ripristinato. Li', con piu' richieste insieme, il cambio
     * di modalita' puo' bloccarsi fra due connessioni e SQLite risponde
     * subito "database is locked" senza attendere (busy_timeout non serve):
     * si riprova per qualche istante. Trovato dal banco, 2026-10-08. */
    for ($try = 1; ; $try++) {
      try {
        if (strtolower((string) $conn->query('PRAGMA journal_mode')->fetchColumn()) !== 'wal') {
          $conn->exec('PRAGMA journal_mode = WAL');
        }
        break;
      } catch (PDOException $e) {
        if ($try >= 40 || stripos($e->getMessage(), 'locked') === false) throw $e;
        usleep(random_int(20000, 80000));
      }
    }
    require_once __DIR__ . '/_migrations.php';
    migrate_db($conn);
    $pdo = $conn;
  }
  return $pdo;
}

function shortcode(int $len = 7): string {
  return rtrim(strtr(base64_encode(random_bytes($len)), '+/', '-_'), '=');
}

/* --- Lettura parametri in ingresso ----------------------------------------
 * PHP trasforma ?q[]=a in un array: passandolo a trim()/preg_replace() si
 * ottiene un TypeError non gestito (500) o un warning silenzioso. Questi
 * aiutanti garantiscono sempre il tipo atteso, qualunque cosa arrivi.
 */
function in_str(array $src, string $key, string $default = ''): string {
  $v = $src[$key] ?? null;
  if (is_string($v))               return $v;
  if (is_int($v) || is_float($v))  return (string) $v;
  return $default;                 // array, null, bool, oggetto -> default
}

function get_str(string $key, string $default = ''): string {
  return in_str($_GET, $key, $default);
}

function post_str(string $key, string $default = ''): string {
  return in_str($_POST, $key, $default);
}

function get_int(string $key, int $default = 0, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int {
  $n = (int) in_str($_GET, $key, (string) $default);
  return max($min, min($max, $n));
}

/* Lista di stringhe da un campo POST (es. ids[] delle azioni multiple):
 * qualunque altra cosa arrivi diventa una lista vuota. */
function post_list(string $key, int $max = 500): array {
  $v = $_POST[$key] ?? [];
  if (!is_array($v)) return [];
  return array_slice(array_values(array_filter($v, 'is_string')), 0, $max);
}

/* Limita la pagina richiesta a quelle realmente esistenti e restituisce
 * l'OFFSET da usare. Senza questo, ?p=99999999 produce un OFFSET enorme e
 * SQLite scorre l'intera tabella per restituire zero righe.
 * $page viene corretto per riferimento, cosi' la paginazione mostra il numero
 * giusto invece di una pagina fantasma.
 */
function page_offset(int &$page, int $total, int $per): int {
  $pages = max(1, (int) ceil($total / $per));
  $page  = max(1, min($page, $pages));
  return ($page - 1) * $per;
}

/* --- Cancellazione definitiva --------------------------------------------
 * Dal 2026-10 si arriva qui solo dal cestino (vedi _archive.php): eliminare
 * dal pannello o con il link dell'API sposta nel cestino.
 * Il conteggio dei riferimenti al file resta come difesa: fino alla
 * migrazione v4 "Copia" duplicava la riga (stesso filename, altro codice);
 * ora le copie sono fuse in una riga, ma un DB vecchio non ancora migrato
 * non deve poter perdere un file ancora in uso.
 * Etichette e alias della riga se ne vanno da soli (ON DELETE CASCADE).
 */
function delete_image(string $short): bool {
  $st = db()->prepare("SELECT filename FROM images WHERE short=?");
  $st->execute([$short]);
  $r = $st->fetch();
  if (!$r) return false;

  db()->prepare("DELETE FROM images WHERE short=?")->execute([$short]);

  $c = db()->prepare("SELECT COUNT(*) FROM images WHERE filename=?");
  $c->execute([$r['filename']]);
  if ((int)$c->fetchColumn() === 0) {
    require_once __DIR__ . '/_images.php';
    @unlink(upload_path($r['filename']));
    @unlink(thumb_path($r['filename']));
    remove_derived($r['filename']);
  }
  return true;
}
