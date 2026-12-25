<?php
/* =========================================================================
 * Gallery – cio' che si mostra a chi non ha la password del pannello:
 * album condivisi (/a/TOKEN) e pagine delle immagini (/p/CODICE)
 * ---------------------------------------------------------------------------
 * Album condiviso: un link con scadenza, password e ZIP facoltativi.
 *  - Segue l'album: cio' che vi si aggiunge o toglie si vede subito.
 *  - Le private si vedono solo se lo si e' scelto creando il link.
 *  - Le immagini passano da /a/TOKEN/i/ID. L'ID vale solo per quel link e non
 *    lascia risalire al codice permanente: chi ha ricevuto l'album, dopo la
 *    scadenza o la revoca, non puo' continuare da /i/CODICE.
 * Pagina di un'immagine: spenta finche' non la si accende (public_page), perche'
 * mostra titolo e testo, che chi ha solo /i/CODICE non vede.
 * ========================================================================= */
require_once __DIR__ . '/_archive.php';

const ALBUM_DURATIONS = [86400 => '1 giorno', 604800 => '7 giorni', 2592000 => '30 giorni', 7776000 => '90 giorni', 0 => 'senza scadenza'];
const ALBUM_TRIES     = 10;                 // password sbagliate ammesse...
const ALBUM_TRIES_SEC = 900;                // ...ogni 15 minuti, per link
const ALBUM_LOGIN_SEC = 43200;              // la password vale 12 ore
const ZIP_MAX_BYTES   = 2000000000;         // sotto i 2 GB: niente ZIP64

/* ---------------------------------------------------------------------------
 * Link di un album
 * ------------------------------------------------------------------------- */

function album_link_url(string $token): string {
  global $BASE_URL;
  return $BASE_URL . '/a/' . $token;
}

/* $seconds: una delle ALBUM_DURATIONS (0 = senza scadenza). null se l'album
 * non ha immagini o la durata non e' ammessa. */
function album_link_create(string $album, int $seconds, string $password = '', bool $zip = true, bool $private = false): ?array {
  if ($album === '' || !isset(ALBUM_DURATIONS[$seconds])) return null;
  $q = db()->prepare("SELECT 1 FROM images WHERE folder=? AND deleted_at IS NULL LIMIT 1");
  $q->execute([$album]);
  if (!$q->fetchColumn()) return null;
  $rnd = fn(int $n) => rtrim(strtr(base64_encode(random_bytes($n)), '+/', '-_'), '=');
  $token = $rnd(16); $now = time();
  db()->prepare("INSERT INTO album_links(token, album, secret, password, zip, private, created_at, expires_at) VALUES(?,?,?,?,?,?,?,?)")
      ->execute([$token, $album, $rnd(32), $password === '' ? null : password_hash($password, PASSWORD_DEFAULT),
                 (int) $zip, (int) $private, $now, $seconds ? $now + $seconds : null]);
  return album_link($token);
}

function album_link(string $token): ?array {
  $q = db()->prepare("SELECT * FROM album_links WHERE token=?");
  $q->execute([$token]);
  return $q->fetch() ?: null;
}

function album_link_state(array $l): string {
  if ($l['revoked_at'] !== null) return 'revocato';
  return $l['expires_at'] !== null && (int) $l['expires_at'] <= time() ? 'scaduto' : 'attivo';
}

/* Link, piu' recenti prima; $album per uno solo, $active per i soli validi. */
function album_links(?string $album = null, bool $active = false): array {
  $q = db()->prepare("SELECT * FROM album_links" . ($album !== null ? " WHERE album=?" : '') . " ORDER BY created_at DESC, rowid DESC LIMIT 500");
  $q->execute($album !== null ? [$album] : []);
  $out = array_map(fn($l) => $l + ['url' => album_link_url($l['token']), 'state' => album_link_state($l)], $q->fetchAll());
  return $active ? array_values(array_filter($out, fn($l) => $l['state'] === 'attivo')) : $out;
}

function album_link_revoke(string $token): bool {
  $q = db()->prepare("UPDATE album_links SET revoked_at=? WHERE token=? AND revoked_at IS NULL");
  $q->execute([time(), $token]);
  return $q->rowCount() > 0;
}

/* Come i link delle immagini: spariscono 30 giorni dopo la fine. */
function album_links_purge(int $days = 30): int {
  $cut = time() - $days * 86400;
  $q = db()->prepare("DELETE FROM album_links WHERE revoked_at < ? OR expires_at < ?");
  $q->execute([$cut, $cut]);
  return $q->rowCount();
}

/* ---- immagini di un link ---- */

function album_link_images(array $link): array {
  $q = db()->prepare("SELECT id, short, filename, mime, size, width, height, title, alt, created_at FROM images
    WHERE folder=? AND deleted_at IS NULL" . ($link['private'] ? '' : ' AND private=0') . " ORDER BY created_at DESC, id DESC");
  $q->execute([$link['album']]);
  return array_map(fn($r) => $r + ['pub' => album_image_id($link, (string) $r['short'])], $q->fetchAll());
}

function album_image_id(array $link, string $short): string {
  return substr(strtr(base64_encode(hash_hmac('sha256', $short, $link['secret'], true)), '+/', '-_'), 0, 12);
}

/* ---- password ---- */

function album_cookie_name(array $link): string { return 'ga_' . substr(hash('sha256', $link['token']), 0, 16); }

/* Scadenza e firma: cambia con il link, non si puo' costruire da fuori. */
function album_cookie_value(array $link, int $until): string {
  return $until . '.' . hash_hmac('sha256', "accesso|$until|{$link['password']}", $link['secret']);
}

function album_unlocked(array $link): bool {
  if ($link['password'] === null) return true;
  $c = in_str($_COOKIE, album_cookie_name($link));
  // solo la parte prima del punto: (int) su "1798236000.3e5…" legge la firma come esponente
  $until = (int) strstr($c, '.', true);
  return $until > time() && hash_equals(album_cookie_value($link, $until), $c);
}

/* 'ok', 'no' (sbagliata) o 'wait' (troppi tentativi). Il tentativo si conta
 * prima di verificare: tante richieste insieme non superano il limite. */
function album_try_password(array $link, string $password): string {
  $now = time(); $old = $now - ALBUM_TRIES_SEC;
  $q = db()->prepare("UPDATE album_links SET tries = CASE WHEN tries_since < :old THEN 1 ELSE tries + 1 END,
                        tries_since = CASE WHEN tries_since < :old THEN :now ELSE tries_since END
                      WHERE token = :t AND (tries < :max OR tries_since < :old)");
  $q->bindValue(':old', $old, PDO::PARAM_INT); $q->bindValue(':now', $now, PDO::PARAM_INT);
  $q->bindValue(':max', ALBUM_TRIES, PDO::PARAM_INT); $q->bindValue(':t', $link['token']);
  $q->execute();
  if (!$q->rowCount()) return 'wait';
  if (!password_verify($password, (string) $link['password'])) return 'no';
  db()->prepare("UPDATE album_links SET tries=0, tries_since=0 WHERE token=?")->execute([$link['token']]);
  return 'ok';
}

/* ---------------------------------------------------------------------------
 * ZIP degli originali: scritto mentre lo si manda, senza file temporanei e
 * senza comprimere (le immagini lo sono gia')
 * ------------------------------------------------------------------------- */

/* Titolo -> nome di file valido ovunque, senza estensione. */
function plain_name(string $s, string $default): string {
  $s = preg_replace('~[\x00-\x1f\x7f/\\\\:*?"<>|]+~u', ' ', mb_scrub($s, 'UTF-8')) ?? '';
  $s = trim(mb_substr(trim(preg_replace('~\s+~u', ' ', $s) ?? ''), 0, 80), ' .');
  return $s === '' ? $default : $s;
}

function image_ext(string $mime): string {
  global $ALLOWED;
  return $ALLOWED[$mime] ?? 'img';
}

/* Nome con cui si scarica: mai il codice permanente. */
function download_name(array $r, string $prefix = ''): string {
  return $prefix . plain_name((string) $r['title'], 'immagine') . '.' . image_ext((string) $r['mime']);
}

function zip_send(array $files, string $name): void {
  $list = [];
  foreach ($files as [$path, $inner, $time]) {
    $size = @filesize($path); $crc = $size === false ? false : @hash_file('crc32b', $path);
    if ($crc !== false) $list[] = [$path, $inner, $size, hexdec($crc), $time];
  }
  if (!$list) { http_response_code(404); exit; }
  $total = 22;
  foreach ($list as [, $inner, $size]) $total += 30 + 46 + 2 * strlen($inner) + $size;
  if ($total > ZIP_MAX_BYTES || count($list) > 65000) { http_response_code(413); exit; }

  @set_time_limit(0);
  @ini_set('zlib.output_compression', '0');
  while (ob_get_level()) ob_end_clean();
  $ascii = preg_replace('~[^A-Za-z0-9 ._-]~', '_', $name);
  header('Content-Type: application/zip');
  header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
  header('Content-Length: ' . $total);
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;

  $dir = ''; $at = 0;
  foreach ($list as [$path, $inner, $size, $crc, $time]) {
    $d = getdate(max($time, 315619200));       // il formato parte dal 1980
    $common = pack('vvvvvVVVvv', 20, 0x0800, 0, $d['hours'] << 11 | $d['minutes'] << 5 | $d['seconds'] >> 1,
                   ($d['year'] - 1980) << 9 | $d['mon'] << 5 | $d['mday'], $crc, $size, $size, strlen($inner), 0);
    echo "PK\x03\x04", $common, $inner;
    // sostituita proprio adesso: meglio un download interrotto che un file guasto
    if (@readfile($path) !== $size) { error_log('gallery: ZIP interrotto, file cambiato: ' . basename($path)); exit; }
    flush();
    $dir .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $at) . $inner;
    $at += 30 + strlen($inner) + $size;
  }
  echo $dir, "PK\x05\x06", pack('vvvvVVv', 0, 0, count($list), count($list), strlen($dir), $at, 0);
  exit;
}

/* ---------------------------------------------------------------------------
 * Pagina di un'immagine
 * ------------------------------------------------------------------------- */

function page_url(string $short): string {
  global $BASE_URL;
  return $BASE_URL . '/p/' . $short;
}

function set_public_page(string $short, bool $on): bool {
  $q = db()->prepare("UPDATE images SET public_page=? WHERE short=? AND deleted_at IS NULL" . ($on ? ' AND private=0' : ''));
  $q->execute([(int) $on, $short]);
  return $q->rowCount() > 0;
}

/* ---------------------------------------------------------------------------
 * Parti comuni alle due pagine
 * ------------------------------------------------------------------------- */

function public_headers(): void {
  header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; "
       . "frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: private, no-cache');
}

/* Titolo, testo e immagine per l'anteprima di chat e social. */
function og_tags(string $title, string $desc, string $url, ?string $image = null, int $w = 0, int $h = 0, string $alt = ''): string {
  $t = ['og:type' => 'website', 'og:title' => $title, 'og:url' => $url];
  if ($desc !== '') $t['og:description'] = mb_strimwidth($desc, 0, 300, '…');
  if ($image !== null) {
    [$pw, $ph] = $w && $h ? thumb_size($w, $h, PREVIEW_SIDE) : [0, 0];
    $t += ['og:image' => $image, 'og:image:type' => 'image/jpeg'] + ($pw ? ['og:image:width' => $pw, 'og:image:height' => $ph] : []);
    if ($alt !== '') $t['og:image:alt'] = $alt;
  }
  $out = '<meta name="twitter:card" content="' . ($image !== null ? 'summary_large_image' : 'summary') . "\">\n";
  if ($desc !== '') $out .= '<meta name="description" content="' . htmlspecialchars($t['og:description'], ENT_QUOTES) . "\">\n";
  foreach ($t as $k => $v) $out .= '<meta property="' . $k . '" content="' . htmlspecialchars((string) $v, ENT_QUOTES) . "\">\n";
  return $out;
}

/* Pagina con un solo messaggio (non trovata, scaduta). */
function public_message(int $code, string $title, string $text): void {
  require_once __DIR__ . '/_theme.php';
  http_response_code($code);
  public_headers();
  theme_head($title);
  echo '<p class="pub-text">' . htmlspecialchars($text, ENT_QUOTES) . '</p>';
  theme_foot(null, 'Gallery', false);
  exit;
}

/* Apache lascia passare /a/ e /p/ senza password? false solo se la chiede
 * di sicuro: manca la regola di gallery.conf. */
function public_paths_open(): bool {
  return apache_state('/p/0') !== 'basic';
}
