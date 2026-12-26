<?php
/* =========================================================================
 * bench/tests.php — batteria di prove del banco (la lancia bench/run.sh)
 * ---------------------------------------------------------------------------
 * Lavora SOLO sui percorsi del banco descritti in bench.json; si rifiuta di
 * partire se uno di essi esce dal banco o coincide con il DB reale.
 * Gruppi: migrazioni · integrita' dell'archivio copiato · upload e miniature
 * · difese (bombe, CSRF, auth, parametri ostili) · copia/elimina · statistiche
 * d'uso dai log · API, private, link a scadenza · Telegram e screenshot ·
 * permessi · migrazioni su DB nuovi/vecchi/concorrenti · log degli errori.
 * ========================================================================= */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$C = json_decode((string) @file_get_contents($argv[1] ?? ''), true);
if (!is_array($C)) { fwrite(STDERR, "uso: php tests.php bench.json\n"); exit(2); }
foreach (['www', 'db', 'log'] as $k) {
  if (!str_starts_with($C[$k], $C['bench'] . '/')) { fwrite(STDERR, "percorso fuori dal banco ($k): {$C[$k]}\n"); exit(2); }
}
if (realpath($C['db']) === realpath($C['real_db'])) { fwrite(STDERR, "il DB del banco coincide con quello reale\n"); exit(2); }

$WWW = $C['www'];
$TMP = $C['bench'] . '/img';
require $WWW . '/_migrations.php';          // solo definizioni di funzioni
$EXPECT = range(1, schema_latest());        // versioni attese dopo la migrazione
require $WWW . '/_images.php';              // per le prove unitarie: definizioni, nessun accesso al DB
require $WWW . '/_stats.php';               // idem: lettura dei log e classificazione
require_once $WWW . '/_archive.php';        // idem: nomi di album, termini di ricerca
@mkdir($TMP, 0700, true);
// stesso fuso dell'app (config.php): i giorni dei log finti devono coincidere con i suoi
if (get_cfg_var('date.timezone') === false && ($__tz = @readlink('/etc/localtime')) && preg_match('~zoneinfo/(.+)$~', $__tz, $__m)) {
  date_default_timezone_set($__m[1]);
}

/* ---------- log di Apache finti (statistiche d'uso) ---------- */
const UA_FF = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
const UA_CH = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
/* Una riga nel formato "combined", come la scrive Apache; $ago = giorni fa. */
function alog(int $ago, string $hms, string $target, int $status = 200, string $ref = '-', string $ua = UA_FF, string $user = '-', string $method = 'GET'): string {
  $t = (new DateTimeImmutable('today'))->modify("-$ago days");
  return sprintf('203.0.113.%d - %s [%s:%s %s] "%s %s HTTP/1.1" %d 1234 "%s" "%s"', random_int(1, 250), $user,
    $t->format('d/M/Y'), $hms, $t->format('O'), $method, $target, $status, $ref, $ua) . "\n";
}

/* ---------- strumenti ---------- */
$RESULTS = ['ok' => 0, 'fail' => 0, 'failed' => []];

/* Ogni gruppo gira in un try/catch: un'eccezione diventa una prova fallita
 * e la batteria prosegue con il gruppo successivo. */
function group(string $name, callable $body): void {
  echo "\n[$name]\n";
  try { $body(); }
  catch (Throwable $e) { check("eccezione nel gruppo: " . get_class($e), false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
}

function check(string $name, bool $ok, string $detail = ''): bool {
  global $RESULTS;
  clearstatcache();
  if ($ok) { $RESULTS['ok']++; echo "  ok  $name\n"; }
  else     { $RESULTS['fail']++; $RESULTS['failed'][] = $name; echo "  XX  $name" . ($detail !== '' ? "  — $detail" : '') . "\n"; }
  return $ok;
}

function info(string $msg): void { echo "  ··  $msg\n"; }

/* Client HTTP. 'auth' => credenziali del banco; 'session' => cookie condivisi
 * (un "browser" con la sua sessione PHP e quindi il suo token CSRF). */
function req(string $method, string $path, array $o = []): array {
  global $C;
  static $share = null;
  $share ??= curl_share_init();
  curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE);

  $ch = curl_init($C['base'] . $path);
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT        => 60,
    CURLOPT_HTTPHEADER     => $o['headers'] ?? [],
  ]);
  if (!empty($o['auth']))    curl_setopt($ch, CURLOPT_USERPWD, $C['user'] . ':' . $C['pass']);
  if (!empty($o['session'])) { curl_setopt($ch, CURLOPT_SHARE, $share); curl_setopt($ch, CURLOPT_COOKIEFILE, ''); }
  if (isset($o['post']))     curl_setopt($ch, CURLOPT_POSTFIELDS, $o['post']);
  $raw  = (string) curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $hs   = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
  $h = [];
  foreach (explode("\r\n", substr($raw, 0, $hs)) as $line) {
    if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
  }
  return ['code' => $code, 'h' => $h, 'body' => substr($raw, $hs)];
}

function browser_get(string $path): array { return req('GET', $path, ['auth' => true, 'session' => true]); }
function browser_post(string $path, array $fields): array { return req('POST', $path, ['auth' => true, 'session' => true, 'post' => $fields]); }
function browser_post_json(string $path, array $fields): array {
  $r = req('POST', $path, ['auth' => true, 'session' => true, 'post' => $fields, 'headers' => ['Accept: application/json']]);
  $r['json'] = json_decode($r['body'], true);
  return $r;
}
/* Upload dal caricatore della pagina; restituisce [risposta, json]. */
function upload_json(string $file, string $mime, array $extra = []): array {
  $r = browser_post_json('/gallery/upload.php', ['csrf' => csrf(), 'img' => new CURLFile($file, $mime, basename($file))] + $extra);
  return [$r, $r['json']];
}
/* Campi ids[0], ids[1]... per i POST (curl non accetta array annidati). */
function ids_fields(array $ids, string $key = 'ids'): array {
  $out = [];
  foreach (array_values($ids) as $i => $v) $out["{$key}[$i]"] = $v;
  return $out;
}
/* POST al pannello admin con il token CSRF della sessione del "browser". */
function admin_post(array $fields, string $view = ''): array {
  return browser_post('/gallery/admin/index.php' . ($view !== '' ? "?v=$view" : ''), ['csrf' => csrf()] + $fields);
}
function trash_count_bench(): int { return (int) q1("SELECT COUNT(*) FROM images WHERE deleted_at IS NOT NULL"); }
/* Codici delle immagini mostrate in una pagina (dagli snippet). */
function page_ids(string $path): array {
  return array_column(snips(req('GET', $path, ['auth' => true])['body']), 'id');
}

/* Tutti gli attributi data-snip di una pagina, decodificati. */
function snips(string $html): array {
  preg_match_all('~data-snip="([^"]*)"~', $html, $m);
  return array_values(array_filter(array_map(fn($a) => json_decode(html_entity_decode($a, ENT_QUOTES), true), $m[1])));
}

function csrf(): string {
  $r = browser_get('/gallery/');
  return preg_match('~name="csrf" value="([0-9a-f]{64})"~', $r['body'], $m) ? $m[1] : '';
}

/* DB del banco: connessione nuova a ogni uso, per non tenere lock. */
function db_bench(?string $path = null): PDO {
  global $C;
  $pdo = new PDO('sqlite:' . ($path ?? $C['db']), null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  $pdo->exec('PRAGMA busy_timeout = 5000');
  return $pdo;
}
function q1(string $sql, array $args = [], ?string $path = null) {
  $st = db_bench($path)->prepare($sql); $st->execute($args); return $st->fetchColumn();
}
function table_exists(string $name, ?string $path = null): bool {
  return (bool) q1("SELECT 1 FROM sqlite_master WHERE name=?", [$name], $path);
}
function versions(?string $path = null): array {
  if (!table_exists('schema_version', $path)) return [];
  return db_bench($path)->query("SELECT version FROM schema_version ORDER BY version")->fetchAll(PDO::FETCH_COLUMN);
}
function images_digest(?string $path = null): string {
  $rows = db_bench($path)->query("SELECT id,short,filename,mime,size,width,height,title,alt,delkey,created_at,folder FROM images ORDER BY id")->fetchAll();
  return sha1(json_encode($rows));
}

/* Il server rilegge secret.php a ogni richiesta: cosi' si cambia DB al volo. */
function use_db(string $path): void {
  global $C, $WWW;
  $s = file_get_contents("$WWW/secret.php");
  $s = preg_replace("~'DB_PATH'\s*=>\s*'[^']*'~", "'DB_PATH'       => '" . $path . "'", $s);
  file_put_contents("$WWW/secret.php", $s);
  $eff = json_decode(req('GET', '/__bench/config')['body'], true)['db'] ?? '?';
  if ($eff !== $path) throw new RuntimeException("il server usa ancora $eff invece di $path");
}

function make_img(string $name, int $w, int $h, string $fmt): string {
  global $TMP;
  $im = imagecreatetruecolor($w, $h);
  imagesavealpha($im, true);
  imagefill($im, 0, 0, imagecolorallocatealpha($im, 40, 90, 160, $fmt === 'png' ? 60 : 0));
  imagefilledrectangle($im, 0, 0, intdiv($w, 2), intdiv($h, 2), imagecolorallocate($im, 200, 60, 40));
  $p = "$TMP/$name.$fmt";
  match ($fmt) { 'jpg' => imagejpeg($im, $p, 90), 'png' => imagepng($im, $p), 'gif' => imagegif($im, $p), 'webp' => imagewebp($im, $p, 85) };
  imagedestroy($im);
  return $p;
}

/* Impronta dei soli pixel, per confrontare file con metadati diversi */
function gd_pixels(string $bin): ?string {
  $im = @imagecreatefromstring($bin);
  if (!$im) return null;
  imagesavealpha($im, true);
  ob_start(); imagepng($im);
  return sha1(ob_get_clean());
}

function upload(string $file, string $mime, array $extra = []): array {
  $tok = csrf();
  $r = browser_post('/gallery/upload.php', ['csrf' => $tok, 'img' => new CURLFile($file, $mime, basename($file))] + $extra);
  $short = preg_match('~[?&]ok=([A-Za-z0-9_-]+)~', $r['h']['location'] ?? '', $m) ? $m[1] : null;
  return [$r, $short];
}

function row(string $short, ?string $path = null): ?array {
  $st = db_bench($path)->prepare("SELECT * FROM images WHERE short=?"); $st->execute([$short]);
  return $st->fetch() ?: null;
}

function files_in(string $dir): array { clearstatcache(); return array_values(array_filter(scandir($dir), fn($f) => $f[0] !== '.')); }

function log_size(): int { global $C; clearstatcache(); return is_file($C['log']) ? filesize($C['log']) : 0; }
function log_since(int $off): string { global $C; return is_file($C['log']) ? (string) file_get_contents($C['log'], false, null, $off) : ''; }

/* Stato condiviso fra i gruppi */
$live_shorts = []; $first = ''; $uploaded = []; $n_img = 0; $copy_migrated = false;

/* Fabbrica di immagini con metadati noti (orientamento, GPS EXIF, XMP). */
function fx_tiff(int $orientation, bool $gps): string {
  $e = fn($tag, $type, $cnt, $val) => pack('vvV', $tag, $type, $cnt) . $val;
  $n0 = ($orientation ? 1 : 0) + ($gps ? 1 : 0);
  $gps_off = 8 + 2 + 12 * $n0 + 4;
  $t = "II*\0" . pack('V', 8) . pack('v', $n0);
  if ($orientation) $t .= $e(0x0112, 3, 1, pack('vv', $orientation, 0));
  if ($gps) $t .= $e(0x8825, 4, 1, pack('V', $gps_off));
  $t .= pack('V', 0);
  if ($gps) {
    $d = $gps_off + 2 + 12 * 4 + 4;
    $r = fn($a, $b) => pack('VV', $a, $b);
    $t .= pack('v', 4) . $e(1, 2, 2, "N\0\0\0") . $e(2, 5, 3, pack('V', $d)) . $e(3, 2, 2, "E\0\0\0") . $e(4, 5, 3, pack('V', $d + 24)) . pack('V', 0);
    $t .= $r(37, 1) . $r(24, 1) . $r(1234, 100) . $r(14, 1) . $r(55, 1) . $r(120, 100);
  }
  return $t;
}
function fx_xmp(): string {
  return '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
       . '<rdf:Description rdf:about="" xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:drone-dji="http://www.dji.com/drone-dji/1.0/"'
       . ' exif:GPSLatitude="37,24.2N" exif:GPSLongitude="14,55.1E" xmp:CreatorTool="Prova">'
       . '<drone-dji:GpsLatitude>37.4034</drone-dji:GpsLatitude><drone-dji:GpsLongitude>14.9200</drone-dji:GpsLongitude>'
       . '</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
}
/* Immagine di prova: blocco rosso in alto a sinistra, resto blu. */
function fx_gd(int $w, int $h) {
  $im = imagecreatetruecolor($w, $h);
  imagefill($im, 0, 0, imagecolorallocate($im, 30, 60, 200));
  imagefilledrectangle($im, 0, 0, intdiv($w, 4), intdiv($h, 4), imagecolorallocate($im, 220, 20, 20));
  return $im;
}
function fx_jpeg(int $w, int $h, int $orientation, bool $gps, bool $xmp, ?string $comment = null): string {
  ob_start(); imagejpeg(fx_gd($w, $h), null, 90); $j = ob_get_clean();
  $seg = fn($m, $data) => "\xFF" . chr($m) . pack('n', strlen($data) + 2) . $data;
  $ins = '';
  if ($orientation || $gps) $ins .= $seg(0xE1, "Exif\0\0" . fx_tiff($orientation, $gps));
  if ($xmp) $ins .= $seg(0xE1, "http://ns.adobe.com/xap/1.0/\0" . fx_xmp());
  if ($comment !== null) $ins .= $seg(0xFE, $comment);
  return substr($j, 0, 2) . $ins . substr($j, 2);
}
function fx_png(int $w, int $h, bool $gps, bool $xmp): string {
  $im = fx_gd($w, $h); imagesavealpha($im, true);
  imagefilledrectangle($im, $w - 10, $h - 10, $w - 1, $h - 1, imagecolorallocatealpha($im, 0, 0, 0, 127));
  ob_start(); imagepng($im); $p = ob_get_clean();
  $ch = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
  $ins = '';
  if ($gps) $ins .= $ch('eXIf', fx_tiff(1, true));
  if ($xmp) $ins .= $ch('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . fx_xmp());
  return substr($p, 0, 33) . $ins . substr($p, 33);
}
function fx_webp(int $w, int $h, bool $gps, bool $xmp): string {
  ob_start(); imagewebp(fx_gd($w, $h), null, 85); $b = ob_get_clean();
  $ch = fn($t, $d) => $t . pack('V', strlen($d)) . $d . (strlen($d) & 1 ? "\0" : '');
  if ($gps) $b .= $ch('EXIF', fx_tiff(1, true));
  if ($xmp) $b .= $ch('XMP ', fx_xmp());
  return substr_replace($b, pack('V', strlen($b) - 8), 4, 4);
}
/* CRC di tutti i chunk di un PNG validi? */
function fx_png_crc_ok(string $b): bool {
  $p = 8; $n = strlen($b);
  while ($p + 12 <= $n) {
    $len = unpack('N', substr($b, $p, 4))[1]; $t = substr($b, $p + 4, 4);
    if (unpack('N', substr($b, $p + 8 + $len, 4))[1] !== crc32($t . substr($b, $p + 8, $len))) return false;
    $p += 12 + $len; if ($t === 'IEND') return true;
  }
  return false;
}

/* ======================================================================= */
group('Migrazioni sulla copia del DB reale', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $live_shorts = db_bench()->query("SELECT short FROM images ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  $digest0 = images_digest();
  // La copia puo' essere indietro (codice nuovo non ancora rilasciato: la
  // migrazione deve partire) o gia' allineata (deve restare com'e').
  $v0 = versions();
  $copy_migrated = $v0 !== $EXPECT;
  info('versione della copia: ' . json_encode($v0) . ($copy_migrated ? ' -> la prima richiesta deve migrarla' : ' (gia\' allineata al codice)'));
  $first = $live_shorts[0] ?? '';
  $r = req('GET', "/gallery/i/$first");
  check("prima richiesta (pubblica /i/$first) risponde 200", $r['code'] === 200, "HTTP {$r['code']}");
  check('dopo la prima richiesta: schema_version = ' . json_encode($EXPECT), versions() === $EXPECT, json_encode(versions()));
  check('righe di images invariate (contenuto identico)', images_digest() === $digest0);
  $n_img = (int) q1("SELECT COUNT(*) FROM images");
  check('indice FTS allineato: una voce per immagine', (int) q1("SELECT COUNT(*) FROM images_fts_docsize") === $n_img);
  check('integrity_check del DB', q1("PRAGMA integrity_check") === 'ok');
  try { db_bench()->exec("INSERT INTO images_fts(images_fts, rank) VALUES('integrity-check', 1)"); $fts_ok = true; }
  catch (Throwable $e) { $fts_ok = false; }
  check('integrity-check dell\'indice FTS rispetto a images', $fts_ok);
  req('GET', "/gallery/i/$first"); req('GET', '/gallery/', ['auth' => true]);
  check('richieste successive non rimigrano', versions() === $EXPECT);
  // v3: impronta sha256 di ogni originale presente su disco, giusta
  $bad = []; $n = 0;
  foreach (db_bench()->query("SELECT short, filename, sha256 FROM images") as $row) {
    if (!is_file("$WWW/uploads/{$row['filename']}")) continue;
    $n++;
    if ($row['sha256'] !== hash_file('sha256', "$WWW/uploads/{$row['filename']}")) $bad[] = $row['short'];
  }
  check("impronte sha256 complete e corrette ($n originali)", $n > 0 && !$bad, implode(',', array_slice($bad, 0, 5)));
  // v2: le immagini piu' vecchie, prima assenti dall'indice, ora si trovano
  $oldest = db_bench()->query("SELECT short, title FROM images WHERE COALESCE(title,'') <> '' ORDER BY id LIMIT 1")->fetch();
  if ($oldest) {
    $r = req('GET', '/gallery/?q=' . rawurlencode($oldest['title']), ['auth' => true]);
    check("la ricerca trova l'immagine piu' vecchia (\"{$oldest['title']}\")", str_contains($r['body'], "/i/{$oldest['short']}"));
  }
});

/* ======================================================================= */
group('Archivio copiato: ogni immagine e miniatura servita', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $bad_full = []; $bad_thumb = []; $served = []; $n_priv = 0;
  foreach (db_bench()->query("SELECT short, filename, mime, private FROM images ORDER BY id") as $row) {
    if ((int) $row['private'] === 1) {                                  // le private: mai con il link pubblico
      $n_priv++;
      foreach (['i', 't'] as $k) if (req('GET', "/gallery/$k/{$row['short']}")['code'] !== 404) $served[] = $row['short'];
      continue;
    }
    $r = req('GET', "/gallery/i/{$row['short']}");
    if ($r['code'] !== 200 || $r['body'] !== @file_get_contents("$WWW/uploads/{$row['filename']}") || ($r['h']['content-type'] ?? '') !== $row['mime']) $bad_full[] = $row['short'];
    $t = req('GET', "/gallery/t/{$row['short']}");
    if ($t['code'] !== 200 || !@getimagesizefromstring($t['body'])) $bad_thumb[] = $row['short'];
  }
  check("originali identici ai file ($n_img)", !$bad_full, implode(',', array_slice($bad_full, 0, 5)));
  check("miniature valide ($n_img)", !$bad_thumb, implode(',', array_slice($bad_thumb, 0, 5)));
  check("le private ($n_priv) non si servono in pubblico", !$served, implode(',', $served));
});

/* ======================================================================= */
group('Upload e pipeline delle miniature', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $cases = [
    ['jpg',  'image/jpeg', 1600, 1200, [320, 240]],
    ['png',  'image/png',   640,  480, [320, 240]],
    ['gif',  'image/gif',   300,  200, [300, 200]],
    ['webp', 'image/webp',  500,  500, [320, 320]],
    ['png',  'image/png',  3000,    2, [320, 1]],     // allungata: con il vecchio regen_thumbs -> altezza 0
    ['png',  'image/png',     2, 3000, [1, 320]],
  ];
  $uploaded = [];
  foreach ($cases as $i => [$ext, $mime, $w, $h, $exp]) {
    $f = make_img("case$i", $w, $h, $ext);
    [$r, $short] = upload($f, $mime, ['folder' => 'Banco', 'title' => "prova $i {$w}x{$h}", 'alt' => 'alt di prova']);
    $label = "$ext {$w}×{$h}";
    if (!check("upload $label -> 303", $r['code'] === 303 && $short !== null, "HTTP {$r['code']} " . substr($r['body'], 0, 80))) continue;
    $row = row($short);
    check("  riga DB corretta ($label)", $row && $row['mime'] === $mime && (int)$row['width'] === $w && (int)$row['height'] === $h && $row['folder'] === 'Banco');
    $orig = "$WWW/uploads/{$row['filename']}";
    // il JPEG di GD porta un commento, che la pulizia toglie: li' contano i pixel
    check("  originale salvato senza perdite ($label)", is_file($orig) && ($mime === 'image/jpeg'
      ? gd_pixels((string) file_get_contents($orig)) === gd_pixels((string) file_get_contents($f)) : sha1_file($orig) === sha1_file($f)));
    $tp = "$WWW/thumbs/{$row['filename']}";
    $gi = @getimagesize($tp);
    check("  miniatura {$exp[0]}×{$exp[1]} ($label)", $gi && [$gi[0], $gi[1]] === $exp, $gi ? "{$gi[0]}×{$gi[1]}" : 'assente');
    $t = req('GET', "/gallery/t/$short");
    check("  /t/ risponde 200 in WebP ($label)", $t['code'] === 200 && ($t['h']['content-type'] ?? '') === 'image/webp');
    $uploaded[$short] = $row + ['exp' => $exp, 'label' => $label];
  }
  check('nessun file temporaneo rimasto in thumbs/', !glob("$WWW/thumbs/*.tmp-*"));

  // La stessa immagine allungata attraverso le altre tre strade della pipeline
  $long = array_key_first(array_filter($uploaded, fn($u) => $u['exp'] === [320, 1]));
  if ($long) {
    $tp = "$WWW/thumbs/{$uploaded[$long]['filename']}";

    unlink($tp);
    $t = req('GET', "/gallery/t/$long");
    $gi = @getimagesize($tp);
    check('i.php rigenera al volo la miniatura mancante (320×1)', $t['code'] === 200 && $gi && [$gi[0], $gi[1]] === [320, 1]);

    unlink($tp);
    $r = browser_post('/gallery/admin/index.php', ['csrf' => csrf(), 'act' => 'retthumb', 'short' => $long]);
    $gi = @getimagesize($tp);
    check('admin "Rigenera thumb" (320×1)', $r['code'] === 303 && $gi && [$gi[0], $gi[1]] === [320, 1], "HTTP {$r['code']}");

    unlink($tp);
    $out = shell_exec('cd ' . escapeshellarg($WWW) . ' && php -d error_log=' . escapeshellarg($C['log']) . ' regen_thumbs.php 2>&1');
    $gi = @getimagesize($tp);
    check('regen_thumbs.php da CLI (320×1, prima andava in errore)', $gi && [$gi[0], $gi[1]] === [320, 1], trim((string)$out));
  }

  // Equivalenza: la pipeline unica produce le stesse miniature di prima?
  $before = [];
  foreach ($live_shorts as $s) { $fn = row($s)['filename']; $before[$fn] = @sha1_file("$WWW/thumbs/$fn"); }
  $out = trim((string) shell_exec('cd ' . escapeshellarg($WWW) . ' && php -d error_log=' . escapeshellarg($C['log']) . ' regen_thumbs.php --all 2>&1'));
  check('regen_thumbs.php --all: nessuna miniatura non riuscita', str_contains($out, ' 0 non riuscite'), $out);
  $same = 0; $diffdim = [];
  foreach ($before as $fn => $h) {
    if (@sha1_file("$WWW/thumbs/$fn") === $h) { $same++; continue; }
    $diffdim[] = $fn;
  }
  // Le differenze attese sono miniature fatte da codice piu' vecchio (es. il
  // regen_thumbs.php che troncava le misure: 1 px in meno su un lato).
  info(sprintf('miniature dell\'archivio rigenerate identiche alle esistenti: %d su %d%s',
    $same, count($before), $diffdim ? ' (diverse: ' . implode(', ', array_slice($diffdim, 0, 6)) . (count($diffdim) > 6 ? '…' : '') . ')' : ''));
});

/* ======================================================================= */
group('API', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $f = make_img('api', 400, 300, 'jpg');
  $r = req('POST', '/gallery/api/upload.php', ['auth' => true, 'headers' => ['X-Api-Token: ' . $C['token']], 'post' => ['file' => new CURLFile($f, 'image/jpeg', 'api.jpg'), 'folder' => 'Banco']]);
  $j = json_decode($r['body'], true);
  check('upload API con X-Api-Token -> JSON ok', $r['code'] === 200 && ($j['ok'] ?? false) === true && str_starts_with($j['url'] ?? '', $C['base'] . '/gallery/i/'), "HTTP {$r['code']} " . substr($r['body'], 0, 80));
  check('  JSON API: miniatura /t/, misure, link di cancellazione, duplicate=false',
    str_starts_with($j['thumb'] ?? '', $C['base'] . '/gallery/t/' . ($j['id'] ?? '') . '?v=') && ($j['width'] ?? 0) === 400 && ($j['height'] ?? 0) === 300
    && str_contains($j['delete'] ?? '', '/delete.php?c=') && ($j['duplicate'] ?? null) === false);
  if (!empty($j['id'])) $api_short = $j['id'];
  $r = req('POST', '/gallery/api/upload.php', ['auth' => true, 'headers' => ['X-Api-Token: sbagliato-sbagliato-sbagliato'], 'post' => ['file' => new CURLFile($f, 'image/jpeg', 'api.jpg')]]);
  check('token errato -> 401', $r['code'] === 401);
  $r = req('POST', '/gallery/api/upload.php', ['auth' => true, 'post' => ['file' => new CURLFile($f, 'image/jpeg', 'api.jpg')]]);
  check('senza token -> 401', $r['code'] === 401);
  $r = req('POST', '/gallery/api/upload.php', ['headers' => ['X-Api-Token: ' . $C['token']], 'post' => ['file' => new CURLFile($f, 'image/jpeg', 'api.jpg')]]);
  check('token giusto senza password di Apache (regola della Tranche 5): basta il token', $r['code'] === 200 && (json_decode($r['body'], true)['duplicate'] ?? null) === true, "HTTP {$r['code']}");
  $r = req('POST', '/gallery/api/upload.php?token=' . $C['token'], ['post' => ['file' => new CURLFile($f, 'image/jpeg', 'api.jpg')]]);
  check('token nell\'indirizzo (?token=): 401, vale solo l\'intestazione', $r['code'] === 401 && (json_decode($r['body'], true)['ok'] ?? null) === false);
});

/* ======================================================================= */
group('Difese', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $n_up = count(files_in("$WWW/uploads")); $n_th = count(files_in("$WWW/thumbs"));

  $chunk = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
  $bomb = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 3, 0, 0, 0))
        . $chunk('PLTE', "\0\0\0") . $chunk('IDAT', gzcompress(str_repeat("\0", 300000), 9)) . $chunk('IEND', '');
  file_put_contents("$TMP/bomb.png", $bomb);
  [$r] = upload("$TMP/bomb.png", 'image/png');
  check('immagine-bomba 30000×30000 (' . round(strlen($bomb) / 1024) . ' KB) -> 413', $r['code'] === 413, "HTTP {$r['code']}");

  file_put_contents("$TMP/finta.jpg", "<?php echo 'ciao'; ?>\n");
  [$r] = upload("$TMP/finta.jpg", 'image/jpeg');
  check('file non immagine con estensione .jpg -> 415', $r['code'] === 415, "HTTP {$r['code']}");

  check('nessun file lasciato da upload respinti', count(files_in("$WWW/uploads")) === $n_up && count(files_in("$WWW/thumbs")) === $n_th);

  $f = make_img('csrf', 100, 100, 'jpg');
  $r = browser_post('/gallery/upload.php', ['img' => new CURLFile($f, 'image/jpeg', 'x.jpg')]);
  check('upload senza token CSRF -> 419', $r['code'] === 419, "HTTP {$r['code']}");
  $r = browser_post('/gallery/upload.php', ['csrf' => str_repeat('0', 64), 'img' => new CURLFile($f, 'image/jpeg', 'x.jpg')]);
  check('upload con token CSRF errato -> 419', $r['code'] === 419, "HTTP {$r['code']}");
  $r = browser_post('/gallery/upload.php', ['csrf[]' => 'x', 'img' => new CURLFile($f, 'image/jpeg', 'x.jpg')]);
  check('upload con csrf[] -> 419', $r['code'] === 419, "HTTP {$r['code']}");
  $victim = array_key_first($uploaded);
  $r = browser_post('/gallery/admin/index.php', ['act' => 'delete', 'short' => $victim]);
  check('admin elimina senza CSRF -> 419 e la riga resta', $r['code'] === 419 && row($victim) !== null, "HTTP {$r['code']}");

  foreach (['/gallery/', '/gallery/admin/', '/gallery/upload.php', '/gallery/delete.php', '/gallery/_fpm_check.php'] as $p) {
    $r = req('GET', $p);
    check("senza credenziali $p -> 401", $r['code'] === 401, "HTTP {$r['code']}");
  }
  $r = req('GET', "/gallery/i/$first");
  check('senza credenziali /i/ resta pubblico -> 200', $r['code'] === 200);

  $hostile = [
    ['/gallery/?q[]=a', 200], ['/gallery/?f[]=x', 200], ['/gallery/?p[]=1', 200], ['/gallery/?ok[]=1', 200],
    ['/gallery/?p=99999999', 200], ['/gallery/admin/?q[]=a', 200], ['/gallery/admin/?p=99999999', 200],
    ['/gallery/?q=%22', 200], ['/gallery/?q=folder:%22x', 200], ['/gallery/?q=NEAR(', 200],
    ['/gallery/?q=a*b', 200], ['/gallery/?q=%27%20OR%201=1%20--', 200], ['/gallery/?q=id:', 200],
    ['/gallery/?tag[]=x', 200], ['/gallery/?v=album', 200], ['/gallery/?v[]=1', 200], ['/gallery/?tag=%3Cscript%3E', 200],
  ['/gallery/admin/?v=cestino&q[]=a', 200], ['/gallery/admin/?v=boh', 200], ['/gallery/admin/?v=album', 200], ['/gallery/admin/?v=etichette', 200],
  ['/gallery/delete.php?c[]=a&k[]=b', 400], ['/gallery/i.php?c[]=a', 404], ['/gallery/i.php?c=../../secret', 404],
  ];
  $off = log_size();
  foreach ($hostile as [$p, $exp]) {
    $r = req('GET', $p, ['auth' => true]);
    check("$p -> $exp", $r['code'] === $exp, "HTTP {$r['code']}");
  }
  check('parametri ostili: nessun warning nel log', !preg_match('~PHP (Warning|Notice|Deprecated|Fatal)~', log_since($off)));

  $sid = array_key_first($uploaded);
  foreach (['/gallery/' => 'galleria', '/gallery/admin/' => 'admin'] as $p => $where) {
    $r = req('GET', $p . '?q=' . rawurlencode("id:$sid"), ['auth' => true]);
    check("ricerca id:CODICE in $where trova l'immagine", $r['code'] === 200 && str_contains($r['body'], "/i/$sid"));
  }
  $r = req('GET', '/gallery/?q=' . rawurlencode('prova 4'), ['auth' => true]);
  check('ricerca FTS trova un\'immagine appena caricata', $r['code'] === 200 && str_contains($r['body'], 'prova 4'));
});

/* ======================================================================= */
group('Doppioni, risposta JSON, snippet', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $count = fn() => (int) q1("SELECT COUNT(*) FROM images");
  $f = make_img('json', 700, 300, 'png');

  // a) il caricatore della pagina riceve JSON
  [$r, $j] = upload_json($f, 'image/png', ['folder' => 'Banco', 'title' => 'json prova', 'alt' => 'alt json']);
  $id = $j['id'] ?? '';
  check('caricatore: risposta JSON ok, duplicate=false', $r['code'] === 200 && ($j['ok'] ?? false) === true && ($j['duplicate'] ?? null) === false, "HTTP {$r['code']} " . substr($r['body'], 0, 100));
  check('  JSON: url /i/, miniatura /t/, misure, album, titolo',
    ($j['url'] ?? '') === $C['base'] . "/gallery/i/$id" && str_starts_with($j['thumb'] ?? '', $C['base'] . "/gallery/t/$id?v=")
    && ($j['width'] ?? 0) === 700 && ($j['height'] ?? 0) === 300 && ($j['folder'] ?? '') === 'Banco' && ($j['title'] ?? '') === 'json prova');
  check('  JSON del caricatore senza link di cancellazione (solo API)', !isset($j['delete']));
  check('  impronta salvata nella riga', $id !== '' && (row($id)['sha256'] ?? '') === hash_file('sha256', $f));

  // b) la stessa immagine di nuovo: link esistente, nessun file o riga in piu'
  $n_up = count(files_in("$WWW/uploads")); $rows = $count();
  [$r, $j2] = upload_json($f, 'image/png', ['folder' => 'Banco']);
  check('stessa immagine di nuovo: duplicate=true, stesso link', ($j2['duplicate'] ?? null) === true && ($j2['id'] ?? '') === $id, json_encode($j2));
  check('  nessun file e nessuna riga in piu\'', count(files_in("$WWW/uploads")) === $n_up && $count() === $rows);
  [$r, $s2] = upload($f, 'image/png', ['folder' => 'Banco']);
  check('stessa immagine dal form classico: 303 verso ?ok=ID&dup=1', $r['code'] === 303 && str_contains($r['h']['location'] ?? '', "ok=$id&dup=1"), $r['h']['location'] ?? '');
  $page = req('GET', "/gallery/?ok=$id&dup=1", ['auth' => true]);
  check('  la pagina lo dice e mostra gli snippet', str_contains($page['body'], 'Già in archivio') && in_array($id, array_column(snips($page['body']), 'id'), true));
  check('  ?ok inesistente e dup[] non rompono la pagina',
    req('GET', '/gallery/?ok=nonesiste&dup[]=1', ['auth' => true])['code'] === 200);

  // c) doppione di un'immagine vera dell'archivio copiato
  $real = db_bench()->query("SELECT short, filename, mime, COALESCE(folder,'') AS folder FROM images ORDER BY id LIMIT 1")->fetch();
  copy("$WWW/uploads/{$real['filename']}", "$TMP/vera");
  [$r, $j3] = upload_json("$TMP/vera", $real['mime'], ['folder' => 'Altro album']);
  check("immagine gia' in archivio ({$real['short']}): restituito il suo link", ($j3['duplicate'] ?? null) === true && ($j3['id'] ?? '') === $real['short'], json_encode($j3));

  // d) un doppione di un'immagine nel cestino la ripristina, con il suo link di prima
  admin_post(['act' => 'delete', 'short' => $id]);
  check('immagine nel cestino: /i/ risponde 404', req('GET', "/gallery/i/$id")['code'] === 404 && row($id)['deleted_at'] !== null);
  [$r, $j4] = upload_json($f, 'image/png', ['folder' => 'Banco']);
  check('  ricaricarla la ripristina: stesso link, restored=true', ($j4['id'] ?? '') === $id && ($j4['restored'] ?? null) === true
    && row($id)['deleted_at'] === null && req('GET', "/gallery/i/$id")['code'] === 200, json_encode($j4));
  admin_post(['act' => 'delete', 'short' => $id]);
  [$r] = upload($f, 'image/png');
  check('  anche dal form classico: ?ok=ID&dup=1&restored=1 e la pagina lo dice', str_contains($r['h']['location'] ?? '', "ok=$id&dup=1&restored=1")
    && str_contains(req('GET', "/gallery/?ok=$id&dup=1&restored=1", ['auth' => true])['body'], 'Era nel cestino'));
  [$r, $j5] = upload_json($f, 'image/png');
  check('  ora e\' visibile: doppione normale, restored=false', ($j5['duplicate'] ?? null) === true && ($j5['restored'] ?? null) === false);

  // e) API: anche li' il doppione, con il link di cancellazione
  $r = req('POST', '/gallery/api/upload.php', ['auth' => true, 'headers' => ['X-Api-Token: ' . $C['token']],
    'post' => ['file' => new CURLFile($f, 'image/png', 'x.png')]]);
  $ja = json_decode($r['body'], true);
  check('API: doppione riconosciuto, con link di cancellazione', ($ja['duplicate'] ?? null) === true && ($ja['id'] ?? '') === $id && isset($ja['delete']));

  // f) errori in JSON per il caricatore
  [$r, $je] = upload_json("$TMP/bomb.png", 'image/png');
  check('bomba dal caricatore: 413 con errore JSON leggibile', $r['code'] === 413 && ($je['ok'] ?? null) === false && str_contains($je['error'] ?? '', 'megapixel'), $r['body']);
  [$r, $je] = upload_json("$TMP/finta.jpg", 'image/jpeg');
  check('file non immagine dal caricatore: 415 con errore JSON', $r['code'] === 415 && ($je['ok'] ?? null) === false);
  $r = req('POST', '/gallery/upload.php', ['auth' => true, 'session' => true, 'headers' => ['Accept: application/json'],
    'post' => ['img' => new CURLFile($f, 'image/png', 'x.png')]]);
  check('caricatore senza token CSRF: 419', $r['code'] === 419);

  // g) snippet nella pagina: dati giusti e nessuna iniezione
  $evil_title = '"><img src=x onerror=alert(1)> [a](b)';
  $evil_alt   = "</script><b>alt</b> & ]";
  [$r, $jx] = upload_json(make_img('xss', 333, 111, 'png'), 'image/png', ['title' => $evil_title, 'alt' => $evil_alt, 'folder' => 'Banco']);
  $xid = $jx['id'] ?? '';
  foreach (['/gallery/?f=Banco' => 'galleria', '/gallery/admin/?q=' . rawurlencode("id:$xid") => 'admin'] as $path => $where) {
    $html = req('GET', $path, ['auth' => true])['body'];
    $sn = array_values(array_filter(snips($html), fn($d) => ($d['id'] ?? '') === $xid));
    check("$where: data-snip con titolo e alt esatti, misure e indirizzi",
      $sn && $sn[0]['title'] === $evil_title && $sn[0]['alt'] === $evil_alt && $sn[0]['width'] === 333
      && $sn[0]['url'] === $C['base'] . "/gallery/i/$xid" && str_starts_with($sn[0]['thumb'], $C['base'] . "/gallery/t/$xid?v="));
    check("$where: nessun tag iniettato nell'HTML", !str_contains($html, '<img src=x') && !str_contains($html, '<b>alt</b>'));
    check("$where: selettore del formato presente", str_contains($html, 'data-snip-format'));
  }
});

/* ======================================================================= */
group('Posizione GPS, orientamento, versioni ridotte, cache', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $corner = function ($im): array {       // dove sta il blocco rosso
    $w = imagesx($im); $h = imagesy($im); $c = [];
    foreach (['TL' => [1, 1], 'TR' => [$w - 2, 1], 'BL' => [1, $h - 2], 'BR' => [$w - 2, $h - 2]] as $k => [$x, $y]) {
      $rgb = imagecolorat($im, $x, $y);
      if (($rgb >> 16 & 255) > 150 && ($rgb & 255) < 120) $c[] = $k;
    }
    return $c;
  };
  $stored = fn(string $id) => "$WWW/uploads/" . row($id)['filename'];

  // a) orientamento: le 8 trasformazioni EXIF, codice dell'app
  $bad = [];
  foreach ([1 => 'TL', 2 => 'TR', 3 => 'BR', 4 => 'BL', 5 => 'TL', 6 => 'TR', 7 => 'BR', 8 => 'BL'] as $o => $exp) {
    $im = orient_gd(fx_gd(40, 20), $o);
    $dims = $o >= 5 ? [20, 40] : [40, 20];
    if ($corner($im) !== [$exp] || [imagesx($im), imagesy($im)] !== $dims) $bad[] = $o;
  }
  check('orientamento EXIF 1-8 applicato correttamente', !$bad, 'sbagliati: ' . implode(',', $bad));

  // b) JPEG da telefono: GPS in EXIF e XMP (anche stile drone DJI), foto verticale salvata coricata
  $src = fx_jpeg(1600, 800, 6, true, true);
  file_put_contents("$TMP/telefono.jpg", $src);
  check('  (il file di prova ha davvero GPS e orientamento 6)', has_location("$TMP/telefono.jpg", 'image/jpeg') && image_orientation("$TMP/telefono.jpg", 'image/jpeg') === 6);
  [$r, $j] = upload_json("$TMP/telefono.jpg", 'image/jpeg', ['folder' => 'Banco']);
  $gid = $j['id'] ?? '';
  check('JPEG con GPS: caricato, location_removed=true', ($j['ok'] ?? false) === true && ($j['location_removed'] ?? null) === true, $r['body']);
  $out = (string) @file_get_contents($stored($gid));
  $ex = @exif_read_data($stored($gid), null, true);
  check('  originale salvato senza posizione (EXIF e XMP)', !has_location($stored($gid), 'image/jpeg') && empty($ex['GPS']['GPSLatitude'])
    && !preg_match('~gps(latitude|longitude)~i', $out), json_encode($ex['GPS'] ?? null));
  check('  orientamento conservato, dati compressi identici',
    ($ex['IFD0']['Orientation'] ?? 0) === 6
    && substr($out, strpos($out, "\xFF\xDA")) === substr($src, strpos($src, "\xFF\xDA")));
  check('  impronta del DB = file salvato (non quello inviato)', row($gid)['sha256'] === hash('sha256', $out));
  check('  misure registrate come le mostra il browser: 800×1600', (int) row($gid)['width'] === 800 && (int) row($gid)['height'] === 1600);
  $th = @imagecreatefromstring((string) @file_get_contents("$WWW/thumbs/" . row($gid)['filename']));
  check('  miniatura dritta: 160×320, angolo rosso in alto a destra', $th && [imagesx($th), imagesy($th)] === [160, 320] && $corner($th) === ['TR']);
  $d = req('GET', "/gallery/i/$gid?w=640");
  $dim = @imagecreatefromstring($d['body']);
  check('  versione ridotta dritta: WebP 640×1280, angolo in alto a destra', ($d['h']['content-type'] ?? '') === 'image/webp' && $dim
    && [imagesx($dim), imagesy($dim)] === [640, 1280] && $corner($dim) === ['TR']);
  [$r, $j2] = upload_json("$TMP/telefono.jpg", 'image/jpeg', ['folder' => 'Banco']);
  check('  lo stesso scatto ricaricato e\' riconosciuto come doppione', ($j2['duplicate'] ?? null) === true && ($j2['id'] ?? '') === $gid);
  check('  JSON con larghezze ridotte e versione della pipeline', ($j['sizes'] ?? null) === [480, 640] && ($j['pv'] ?? null) === IMAGE_PIPELINE, json_encode([$j['sizes'] ?? null, $j['pv'] ?? null]));

  // c) PNG con eXIf GPS e XMP: pixel identici, CRC validi
  $png = fx_png(700, 400, true, true);
  file_put_contents("$TMP/gps.png", $png);
  [$r, $jp] = upload_json("$TMP/gps.png", 'image/png', ['folder' => 'Banco']);
  $sp = (string) @file_get_contents($stored($jp['id'] ?? ''));
  $px = 'gd_pixels';
  check('PNG con GPS: posizione tolta, CRC validi, pixel identici', ($jp['location_removed'] ?? null) === true
    && !has_location($stored($jp['id']), 'image/png') && fx_png_crc_ok($sp) && $px($sp) !== null && $px($sp) === $px($png));

  // d) WebP con EXIF GPS e XMP
  file_put_contents("$TMP/gps.webp", fx_webp(800, 500, true, true));
  [$r, $jw] = upload_json("$TMP/gps.webp", 'image/webp', ['folder' => 'Banco']);
  $sw = (string) @file_get_contents($stored($jw['id'] ?? ''));
  check('WebP con GPS: posizione tolta, immagine valida', ($jw['location_removed'] ?? null) === true
    && !has_location($stored($jw['id']), 'image/webp') && $px($sw) === $px((string) file_get_contents("$TMP/gps.webp")) && @imagecreatefromstring($sw));

  // e) posizione in una forma sconosciuta (commento JPEG): il commento se ne va, i pixel no
  file_put_contents("$TMP/commento.jpg", fx_jpeg(600, 300, 0, false, false, 'nota exif:GPSLatitude="37,24N"'));
  [$r, $jc] = upload_json("$TMP/commento.jpg", 'image/jpeg', ['folder' => 'Banco']);
  check('posizione in un commento: tolta', ($jc['location_removed'] ?? null) === true
    && !has_location($stored($jc['id'] ?? ''), 'image/jpeg') && @imagecreatefromstring((string) file_get_contents($stored($jc['id']))));

  // f) file senza posizione: non si tocca nulla
  file_put_contents("$TMP/pulita.jpg", fx_jpeg(500, 300, 0, false, false));
  [$r, $jn] = upload_json("$TMP/pulita.jpg", 'image/jpeg', ['folder' => 'Banco']);
  check('immagine senza posizione: stessi pixel, location_removed=false', ($jn['location_removed'] ?? null) === false
    && $px((string) file_get_contents($stored($jn['id'] ?? ''))) === $px((string) file_get_contents("$TMP/pulita.jpg")));

  // f2) quello che i telefoni nascondono: code, IPTC, autore, animazioni
  $scan = fn(string $b) => substr($b, strpos($b, "\xFF\xDA"), strpos($b, "\xFF\xD9", strpos($b, "\xFF\xDA")) - strpos($b, "\xFF\xDA"));
  $base = fn(int $h) => fx_jpeg(620, $h, 0, false, false);
  $seg = fn($m, $data) => "\xFF" . chr($m) . pack('n', strlen($data) + 2) . $data;
  $iptc = "Photoshop 3.0\0" . "8BIM\x04\x04\0\0" . pack('N', 11) . "\x1C\x02\x5A\0\x06Milano\0";
  $xmpc = "http://ns.adobe.com/xap/1.0/\0<x photoshop:City=\"Milano\"/>";
  $icc = "ICC_PROFILE\0\x01\x01" . str_repeat('p', 40);
  $cases = [
    'foto in movimento (video in coda con le coordinate)' => [$base(301) . pack('N', 16) . 'ftypmp42' . "\0\0\0\0\xA9xyz\0\x12\x15\xC7+45.4642+009.1900/", true, '+45.4642'],
    'seconda immagine in coda con GPS'  => [$base(302) . fx_jpeg(200, 100, 1, true, false), true, "Exif"],
    'IPTC con la citta\''               => [substr_replace($base(303), $seg(0xED, $iptc), 2, 0), true, 'Milano'],
    'XMP con la citta\''                => [substr_replace($base(304), $seg(0xE1, $xmpc), 2, 0), true, 'Milano'],
    'commento con il nome dell\'autore' => [substr_replace($base(305), $seg(0xFE, 'Mario Rossi SN-123'), 2, 0), false, 'Mario Rossi'],
  ];
  foreach ($cases as $name => [$bin, $isLoc, $secret]) {
    file_put_contents("$TMP/nascosto.jpg", $bin);
    [$r, $jx] = upload_json("$TMP/nascosto.jpg", 'image/jpeg', ['folder' => 'Banco']);
    $o = (string) @file_get_contents($stored($jx['id'] ?? ''));
    check("$name: tolta, pixel compressi identici", ($jx['location_removed'] ?? null) === $isLoc && ($jx['metadata_removed'] ?? null) === true
      && !str_contains($o, $secret) && $scan($o) === $scan($bin) && @imagecreatefromstring($o), $r['body']);
  }
  $j = jpeg_clean(substr_replace($base(306), $seg(0xE2, $icc), 2, 0));
  check('profilo colore conservato, pulizia ripetibile', str_contains((string) $j, $icc) && jpeg_clean((string) $j) === $j);
  $im = fx_gd(300, 200); imageinterlace($im, true); ob_start(); imagejpeg($im, null, 85); $prog = ob_get_clean();
  check('JPEG progressivo (piu\' scansioni): pixel identici', $px((string) jpeg_clean($prog . 'coda')) === $px($prog) && !str_contains((string) jpeg_clean($prog . 'coda'), 'coda'));
  $wx = 'VP8X' . pack('V', 10) . "\x0C\0\0\0" . substr(pack('V', 799), 0, 3) . substr(pack('V', 499), 0, 3);
  $w0 = substr_replace(fx_webp(800, 500, true, true), $wx, 12, 0); $w0 = substr_replace($w0, pack('V', strlen($w0) - 8), 4, 4);
  $w1 = (string) webp_clean($w0);
  check('WebP esteso: EXIF e XMP via, indicatori azzerati', !str_contains($w1, 'EXIF') && !str_contains($w1, 'XMP ') && (ord($w1[20]) & 0x0C) === 0 && $px($w1) !== null);
  ob_start(); imagegif(fx_gd(60, 40)); $g0 = ob_get_clean();
  $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\0\0\0"; $note = "\x21\xFE\x05Mario\0";
  $hd = 13 + (3 << ((ord($g0[10]) & 7) + 1));
  $g1 = (string) gif_clean(substr($g0, 0, $hd) . $loop . $note . substr($g0, $hd) . 'coda');
  check('GIF: animazione conservata, commento e coda via', $g1 === substr($g0, 0, $hd) . $loop . substr($g0, $hd));
  check('file malformati: nessun errore, null', jpeg_clean("\xFF\xD8\xFF\xE1\xFF") === null && png_clean("\x89PNG\r\n\x1a\n1234") === null
    && webp_clean('RIFF1234WEBPVP8 ') === null && gif_clean('GIF89a' . str_repeat("\x21", 20)) === null);
  $bad = [];
  foreach ($live_shorts as $s) {
    $rw = row($s); $b0 = (string) file_get_contents($stored($s));
    $c = match ($rw['mime']) { 'image/jpeg' => jpeg_clean($b0), 'image/png' => png_clean($b0), 'image/webp' => webp_clean($b0), default => gif_clean($b0) };
    if ($c === null || $px($c) !== $px($b0)) $bad[] = $s;
  }
  check('archivio: la pulizia lascia identici i pixel di ogni immagine vera', !$bad, implode(',', $bad));

  // g) versioni ridotte su richiesta
  $big = null; $alpha = null; $gif = null; $mid = null;
  foreach ($uploaded as $id => $u) {
    if ($u['label'] === 'jpg 1600×1200') $big = $id;
    if ($u['label'] === 'png 640×480') $alpha = $id;
    if ($u['label'] === 'gif 300×200') $gif = $id;
    if ($u['label'] === 'webp 500×500') $mid = $id;
  }
  $fn = row($big)['filename'];
  $d = req('GET', "/gallery/i/$big?w=640");
  $im = @imagecreatefromstring($d['body']);
  check('?w=640 su 1600×1200: WebP 640×480', ($d['h']['content-type'] ?? '') === 'image/webp' && $im && [imagesx($im), imagesy($im)] === [640, 480]);
  check('  salvata come thumbs/FILE.w640.webp, nome scaricato .w640.webp',
    is_file("$WWW/thumbs/$fn.w640.webp") && str_contains($d['h']['content-disposition'] ?? '', '.w640.webp'));
  clearstatcache(); $m0 = filemtime("$WWW/thumbs/$fn.w640.webp");
  sleep(1);
  req('GET', "/gallery/i/$big?w=640");
  clearstatcache();
  check('  seconda richiesta servita dal disco, non rigenerata', filemtime("$WWW/thumbs/$fn.w640.webp") === $m0);
  $im = @imagecreatefromstring(req('GET', "/gallery/i/$big?w=700")['body']);
  check('?w=700 prende la larghezza ammessa successiva (960×720)', $im && [imagesx($im), imagesy($im)] === [960, 720]);
  $orig = (string) file_get_contents("$WWW/uploads/$fn");
  foreach (['?w=5000' => 'oltre la larghezza massima', '?w=abc' => 'non numerico', '?w[]=1' => 'array', '?w=-5' => 'negativo', '?w=0' => 'zero'] as $q => $why) {
    $d = req('GET', "/gallery/i/$big$q");
    check("?w $why ($q): l'originale", $d['code'] === 200 && $d['body'] === $orig && ($d['h']['content-type'] ?? '') === 'image/jpeg');
  }
  $d = req('GET', "/gallery/i/$gif?w=100");
  check('GIF: sempre l\'originale (GD perderebbe l\'animazione)', ($d['h']['content-type'] ?? '') === 'image/gif');
  check('immagine piu\' stretta della larghezza chiesta (500 px, ?w=640): l\'originale',
    req('GET', "/gallery/i/$mid?w=640")['body'] === file_get_contents("$WWW/uploads/" . row($mid)['filename']));
  // tinta unita: la versione a 480 px pesa piu' dell'originale, quindi si serve l'originale
  $mfn = row($mid)['filename'];
  $d = req('GET', "/gallery/i/$mid?w=480");
  check('  480 su 500 px: mai piu\' pesante dell\'originale', $d['code'] === 200 && strlen($d['body']) <= filesize("$WWW/uploads/$mfn"));
  check('  se la ridotta non conviene resta il segno (file vuoto) e si serve l\'originale',
    filesize("$WWW/thumbs/$mfn.w480.webp") === 0 && $d['body'] === file_get_contents("$WWW/uploads/$mfn"));
  $im = fx_gd(500, 500); mt_srand(7);
  for ($i = 0; $i < 60000; $i++) imagesetpixel($im, mt_rand(0, 499), mt_rand(0, 499), mt_rand(0, 0xFFFFFF));
  imagejpeg($im, "$TMP/rumore.jpg", 95);
  [, $jr] = upload_json("$TMP/rumore.jpg", 'image/jpeg', ['folder' => 'Banco']);
  $im = @imagecreatefromstring(req('GET', "/gallery/i/{$jr['id']}?w=480")['body']);
  check('  immagine ricca di dettaglio: 480 px davvero', $im && imagesx($im) === 480);
  $im = @imagecreatefromstring(req('GET', "/gallery/i/$alpha?w=480")['body']);
  check('PNG trasparente -> WebP con trasparenza', $im && ((imagecolorat($im, 400, 300) >> 24) & 0x7F) > 0);
  $t = req('GET', "/gallery/t/$big?w=640");
  check('/t/ ignora ?w: resta la miniatura, in WebP', ($t['h']['content-type'] ?? '') === 'image/webp' && max(getimagesizefromstring($t['body'])[0], getimagesizefromstring($t['body'])[1]) <= 320);
  check('nessun file temporaneo in thumbs/', !glob("$WWW/thumbs/*.tmp-*") && !glob("$WWW/thumbs/*.clean*"));

  // h) cache: immutabile solo cio' che non puo' cambiare o porta una versione
  $cc = fn(string $p) => req('GET', $p)['h']['cache-control'] ?? '';
  check('cache: originale /i/ un giorno (si puo\' sostituire), con la ?v= giusta immutabile, con una sbagliata no',
    $cc("/gallery/i/$big") === 'public, max-age=86400' && str_contains($cc("/gallery/i/$big?v=" . image_version($fn)), 'immutable')
    && $cc("/gallery/i/$big?v=9") === 'public, max-age=86400');
  check('cache: /t/ senza versione un giorno, con ?v= immutabile',
    $cc("/gallery/t/$big") === 'public, max-age=86400' && str_contains($cc("/gallery/t/$big?v=" . filemtime("$WWW/thumbs/$fn")), 'immutable'));
  check('cache: ?w= senza versione un giorno, con &v= immutabile',
    $cc("/gallery/i/$big?w=640") === 'public, max-age=86400' && str_contains($cc("/gallery/i/$big?w=640&v=1"), 'immutable'));

  // i) snippet: miniatura con versione, che cambia quando la si rigenera
  $snipOf = function (string $id) {
    $html = req('GET', '/gallery/?q=' . rawurlencode("id:$id"), ['auth' => true])['body'];
    return array_values(array_filter(snips($html), fn($d) => ($d['id'] ?? '') === $id))[0] ?? null;
  };
  $s1 = $snipOf($big);
  clearstatcache();
  check('snippet: miniatura con ?v=data della miniatura, larghezze ridotte giuste',
    $s1 && str_ends_with($s1['thumb'], '?v=' . filemtime("$WWW/thumbs/$fn")) && $s1['sizes'] === [480, 640, 960, 1280], json_encode($s1));
  sleep(1);
  browser_post('/gallery/admin/index.php', ['csrf' => csrf(), 'act' => 'retthumb', 'short' => $big]);
  $s2 = $snipOf($big);
  check('  dopo "Rigenera thumb" l\'indirizzo della miniatura cambia', $s1 && $s2 && $s1['thumb'] !== $s2['thumb'], ($s1['thumb'] ?? '') . ' / ' . ($s2['thumb'] ?? ''));

  // j) cestino: i file restano finche' non si elimina per sempre, poi spariscono tutti
  $gfn = row($gid)['filename'];
  req('GET', "/gallery/delete.php?c=$gid&k=" . row($gid)['delkey'], ['auth' => true]);
  check('link di cancellazione dell\'API: nel cestino, /i/ /t/ ?w= rispondono 404, i file restano',
    req('GET', "/gallery/i/$gid")['code'] === 404 && req('GET', "/gallery/t/$gid")['code'] === 404 && req('GET', "/gallery/i/$gid?w=640")['code'] === 404
    && is_file("$WWW/uploads/$gfn") && is_file("$WWW/thumbs/$gfn") && is_file("$WWW/thumbs/$gfn.w640.webp"));
  admin_post(['act' => 'purge', 'short' => $gid], 'cestino');
  check('  eliminata per sempre: riga, originale, miniatura e versioni ridotte spariscono',
    row($gid) === null && !is_file("$WWW/uploads/$gfn") && !is_file("$WWW/thumbs/$gfn") && !glob("$WWW/thumbs/$gfn.w*"));

  // k) tante richieste insieme di versioni non ancora fatte: lock, nessun errore
  $cand = db_bench()->query("SELECT short FROM images WHERE width > 480 AND mime <> 'image/gif' ORDER BY id LIMIT 12")->fetchAll(PDO::FETCH_COLUMN);
  $mh = curl_multi_init(); $hs = [];
  foreach ($cand as $sh) {
    $ch = curl_init($C['base'] . "/gallery/i/$sh?w=480");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true]);
    curl_multi_add_handle($mh, $ch); $hs[] = $ch;
  }
  do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1); } while ($running && $st === CURLM_OK);
  $codes = array_map(fn($ch) => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $hs);
  check(count($cand) . ' versioni ridotte chieste insieme: tutte 200', count(array_filter($codes, fn($c) => $c === 200)) === count($cand), json_encode(array_count_values($codes)));
  check('  lock presente, nessun file temporaneo', is_file("$WWW/thumbs/.gd.lock") && !glob("$WWW/thumbs/*.tmp-*"));

  // l) l'archivio copiato: ogni immagine a ?w=640
  $bad = []; $made = 0; $kept = 0;
  foreach (db_bench()->query("SELECT short, mime, width FROM images WHERE private=0 AND short IN ('" . implode("','", $live_shorts) . "')") as $row) {
    $d = req('GET', "/gallery/i/{$row['short']}?w=640");
    $ct = $d['h']['content-type'] ?? '';
    $wantDerived = (int) $row['width'] > 640 && $row['mime'] !== 'image/gif';
    if ($wantDerived) {
      $gi = @getimagesizefromstring($d['body']);
      $fnl = row($row['short'])['filename']; $size0 = filesize("$WWW/uploads/$fnl");
      if (@filesize("$WWW/thumbs/$fnl.w640.webp") === 0) {            // pesava di piu': originale
        $kept++;
        if ($ct !== $row['mime'] || strlen($d['body']) !== $size0 || str_contains($d['h']['cache-control'] ?? '', 'immutable')) $bad[] = $row['short'];
      } elseif ($ct !== 'image/webp' || !$gi || $gi[0] !== 640 || strlen($d['body']) >= $size0) $bad[] = $row['short']; else $made++;
    } elseif ($ct !== $row['mime']) {
      $bad[] = $row['short'];
    }
  }
  check("archivio: ogni immagine a ?w=640 giusta e mai piu' pesante dell'originale ($made ridotte, $kept lasciate originali)", !$bad, implode(',', array_slice($bad, 0, 5)));

  // m) regen_thumbs --all toglie le versioni ridotte (si rifanno su richiesta)
  $n = count(glob("$WWW/thumbs/*.w*.webp"));
  $out = trim((string) shell_exec('cd ' . escapeshellarg($WWW) . ' && php -d error_log=' . escapeshellarg($C['log']) . ' regen_thumbs.php --all 2>&1'));
  check("regen_thumbs.php --all toglie le $n versioni ridotte", $n > 0 && !glob("$WWW/thumbs/*.w*.webp") && str_contains($out, "$n versioni ridotte tolte"), $out);
});

/* ======================================================================= */
group('Album, etichette, azioni multiple, cestino', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $tagsOf = fn(string $sh) => db_bench()->query("SELECT t.name FROM image_tags it JOIN tags t ON t.id=it.tag_id JOIN images i ON i.id=it.image_id
                                                WHERE i.short=" . db_bench()->quote($sh) . " ORDER BY t.name COLLATE NOCASE")->fetchAll(PDO::FETCH_COLUMN);
  $ids = [];
  foreach ([1, 2, 3, 4] as $k) {
    [, $j] = upload_json(make_img("alb$k", 300 + $k, 200, 'png'), 'image/png', ['folder' => 'Uno', 'title' => "album prova $k"]);
    $ids[] = $j['id'] ?? '';
  }
  check('preparazione: 4 immagini nell\'album Uno', count(array_filter($ids)) === 4);

  // --- azioni multiple
  $r = admin_post(['act' => 'bulk', 'op' => 'tag', 'value' => 'Panorami'] + ids_fields([$ids[0], $ids[1], $ids[2], 'nonesiste']));
  check('multiple: etichetta aggiunta a 3 immagini (codice inesistente ignorato)', $r['code'] === 303
    && $tagsOf($ids[0]) === ['Panorami'] && $tagsOf($ids[2]) === ['Panorami'] && $tagsOf($ids[3]) === []);
  $g = page_ids('/gallery/?tag=Panorami');
  check('  galleria ?tag=: esattamente quelle 3', count($g) === 3 && !array_diff([$ids[0], $ids[1], $ids[2]], $g));
  check('  ricerca tag:panorami (maiuscole indifferenti): le stesse 3', count(page_ids('/gallery/?q=tag:panorami')) === 3);
  $home = req('GET', '/gallery/?f=Uno', ['auth' => true])['body'];
  check('  etichetta visibile tra i filtri e sulle schede', str_contains($home, 'class="chip') && substr_count($home, '>Panorami</a>') >= 3);
  admin_post(['act' => 'bulk', 'op' => 'untag', 'value' => 'panorami'] + ids_fields([$ids[0]]));
  check('multiple: etichetta tolta da una', $tagsOf($ids[0]) === [] && $tagsOf($ids[1]) === ['Panorami']);
  admin_post(['act' => 'bulk', 'op' => 'move', 'value' => 'Due'] + ids_fields([$ids[0], $ids[1]]));
  check('multiple: due spostate nell\'album Due', row($ids[0])['folder'] === 'Due' && row($ids[1])['folder'] === 'Due' && row($ids[2])['folder'] === 'Uno');
  $r = browser_post('/gallery/admin/index.php', ['act' => 'bulk', 'op' => 'trash'] + ids_fields([$ids[3]]));
  check('multiple senza token CSRF: 419, nulla cambia', $r['code'] === 419 && row($ids[3])['deleted_at'] === null);
  admin_post(['act' => 'bulk', 'op' => 'trash', 'ids' => $ids[3]]);
  check('multiple con ids non in forma di lista: ignorato', row($ids[3])['deleted_at'] === null);

  // --- etichette dal foglio di lavoro
  admin_post(['act' => 'meta', 'short' => $ids[3], 'folder' => 'Uno', 'title' => 'x', 'alt' => '', 'tags' => 'città, <b>x</b>, Città ,mare']);
  check('etichette dal modulo: normalizzate, accenti tenuti, doppioni e HTML via', $tagsOf($ids[3]) === ['bxb', 'città', 'mare'], json_encode($tagsOf($ids[3])));
  admin_post(['act' => 'meta', 'short' => $ids[3], 'folder' => 'Uno', 'title' => 'x', 'alt' => '', 'tags' => '']);
  check('  togliendole tutte, le etichette rimaste senza immagini spariscono', !q1("SELECT 1 FROM tags WHERE name='bxb'") && !q1("SELECT 1 FROM tags WHERE name='città'"));
  admin_post(['act' => 'tag_rename', 'from' => 'Panorami', 'to' => 'paesaggi'], 'etichette');
  check('etichetta rinominata', $tagsOf($ids[1]) === ['paesaggi']);
  admin_post(['act' => 'bulk', 'op' => 'tag', 'value' => 'vedute'] + ids_fields([$ids[2], $ids[3]]));
  admin_post(['act' => 'tag_rename', 'from' => 'paesaggi', 'to' => 'Vedute'], 'etichette');
  check('  rinominata con un nome esistente: unite', $tagsOf($ids[1]) === ['vedute'] && $tagsOf($ids[2]) === ['vedute'] && !q1("SELECT 1 FROM tags WHERE name='paesaggi'"));
  admin_post(['act' => 'tag_rename', 'from' => 'vedute', 'to' => ''], 'etichette');
  check('  nome vuoto: eliminata, le immagini restano', $tagsOf($ids[2]) === [] && row($ids[2]) !== null);

  // --- album: descrizione, copertina, ordine, rinomina, unione
  admin_post(['act' => 'album_meta', 'name' => 'Uno', 'description' => "Foto di prova <script>alert(1)</script>\nseconda riga", 'cover' => $ids[3], 'position' => '1'], 'album');
  $al = db_bench()->query("SELECT * FROM albums WHERE name='Uno'")->fetch();
  check('album: descrizione, copertina e posizione salvate', $al && $al['cover'] === $ids[3] && (int) $al['position'] === 1);
  $page = req('GET', '/gallery/?f=Uno', ['auth' => true])['body'];
  check('  descrizione mostrata nell\'album, con escape', str_contains($page, 'Foto di prova &lt;script&gt;') && !str_contains($page, '<script>alert(1)'));
  $home = req('GET', '/gallery/', ['auth' => true])['body'];
  check('  linguette nell\'ordine scelto: Uno prima di Blog', strpos($home, '?f=Uno&') !== false && strpos($home, '?f=Uno&') < strpos($home, '?f=Blog&'));
  $ov = req('GET', '/gallery/?v=album', ['auth' => true])['body'];
  check('  panoramica: copertina scelta', str_contains($ov, 'i.php?c=' . $ids[3] . '&amp;thumb=1'));
  admin_post(['act' => 'album_meta', 'name' => 'Uno', 'description' => 'd', 'cover' => $ids[0], 'position' => 'abc'], 'album');
  $al = db_bench()->query("SELECT * FROM albums WHERE name='Uno'")->fetch();
  check('  copertina di un altro album e posizione non numerica: rifiutate', $al['cover'] === null && $al['position'] === null);
  admin_post(['act' => 'album_meta', 'name' => 'Uno', 'description' => 'Album uno', 'cover' => '', 'position' => '1'], 'album');
  admin_post(['act' => 'album_rename', 'from' => 'Uno', 'to' => 'Uno bis'], 'album');
  check('rinomina: immagini e descrizione passano al nuovo nome', row($ids[2])['folder'] === 'Uno bis'
    && (string) q1("SELECT description FROM albums WHERE name='Uno bis'") === 'Album uno' && !q1("SELECT 1 FROM albums WHERE name='Uno'"));
  admin_post(['act' => 'album_rename', 'from' => 'Due', 'to' => 'Uno bis'], 'album');
  check('rinomina verso un album esistente: uniti', row($ids[0])['folder'] === 'Uno bis' && row($ids[1])['folder'] === 'Uno bis'
    && !in_array('Due', array_column(db_bench()->query("SELECT DISTINCT folder FROM images")->fetchAll(), 'folder'), true));
  check('  la descrizione del destinatario resta', (string) q1("SELECT description FROM albums WHERE name='Uno bis'") === 'Album uno');
  check('  il pannello lo dice: «Due» unito a «Uno bis»', str_contains(browser_get('/gallery/admin/?v=album')['body'], 'Album «Due» unito a «Uno bis»'));
  admin_post(['act' => 'album_rename', 'from' => 'Uno bis', 'to' => ''], 'album');
  check('nome vuoto: immagini senza album, scheda dell\'album tolta', row($ids[0])['folder'] === '' && !q1("SELECT 1 FROM albums WHERE name='Uno bis'"));

  // --- cestino
  $nAll = (int) preg_match('~tutti<span class="n">(\d+)~', req('GET', '/gallery/', ['auth' => true])['body'], $m) ? (int) $m[1] : -1;
  admin_post(['act' => 'bulk', 'op' => 'trash'] + ids_fields([$ids[0], $ids[1]]));
  $home = req('GET', '/gallery/', ['auth' => true])['body'];
  check('cestino: le immagini spariscono da galleria, conteggi e ricerca',
    preg_match('~tutti<span class="n">(\d+)~', $home, $m) && (int) $m[1] === $nAll - 2
    && !array_intersect([$ids[0], $ids[1]], page_ids('/gallery/?f=')) && !array_intersect([$ids[0], $ids[1]], page_ids('/gallery/?q=' . rawurlencode('album prova'))));
  check('  e i loro indirizzi pubblici rispondono 404', req('GET', "/gallery/i/{$ids[0]}")['code'] === 404 && req('GET', "/gallery/t/{$ids[1]}")['code'] === 404);
  db_bench()->prepare("UPDATE images SET deleted_at=? WHERE short=?")->execute([time() - 31 * 86400, $ids[0]]);
  $fn0 = row($ids[0])['filename'];
  $adm = req('GET', '/gallery/admin/', ['auth' => true, 'session' => true])['body'];
  check('dopo 30 giorni l\'apertura del pannello la elimina per sempre', row($ids[0]) === null && !is_file("$WWW/uploads/$fn0") && str_contains($adm, 'oltre 30 giorni'));
  check('  quella entrata ieri resta', row($ids[1])['deleted_at'] !== null);
  admin_post(['act' => 'purge_all'], 'cestino');
  check('"Svuota il cestino": eliminate tutte', trash_count_bench() === 0 && row($ids[1]) === null);
});

/* ======================================================================= */
group('Modifica, cestino, eliminazione definitiva', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $orig = array_key_first($uploaded);
  $fn = row($orig)['filename'];
  $r = admin_post(['act' => 'meta', 'short' => $orig, 'folder' => 'Spostate', 'title' => 'gabbiano solitario', 'alt' => 'x', 'tags' => 'mare, Gabbiani,mare']);
  check('modifica: album, titolo ed etichette salvati', $r['code'] === 303 && row($orig)['folder'] === 'Spostate'
    && db_bench()->query("SELECT group_concat(t.name, ',') FROM image_tags it JOIN tags t ON t.id=it.tag_id JOIN images i ON i.id=it.image_id
                          WHERE i.short='$orig' ORDER BY t.name")->fetchColumn() !== false);
  $r = req('GET', '/gallery/?q=gabbiano', ['auth' => true]);
  check('titolo modificato e ritrovato dalla ricerca FTS', row($orig)['title'] === 'gabbiano solitario' && str_contains($r['body'], 'gabbiano solitario'));
  $key = row($orig)['delkey'];
  $r = req('GET', "/gallery/delete.php?c=$orig&k=" . str_repeat('0', 16), ['auth' => true]);
  check('delete.php con chiave errata -> 403', $r['code'] === 403);
  $r = req('GET', "/gallery/delete.php?c=$orig&k=$key", ['auth' => true]);
  check('delete.php con chiave giusta: nel cestino (riga e file restano, /i/ 404)',
    $r['code'] === 200 && row($orig)['deleted_at'] !== null && is_file("$WWW/uploads/$fn") && req('GET', "/gallery/i/$orig")['code'] === 404);
  $trash = req('GET', '/gallery/admin/index.php?v=cestino', ['auth' => true])['body'];
  check('  il cestino la elenca, con i giorni rimasti e la miniatura', str_contains($trash, ">$orig<") && str_contains($trash, 'ancora 30 giorni') && str_contains($trash, 'src="data:image/'));
  admin_post(['act' => 'restore', 'short' => $orig], 'cestino');
  check('  ripristinata: di nuovo pubblica', row($orig)['deleted_at'] === null && req('GET', "/gallery/i/$orig")['code'] === 200);
  admin_post(['act' => 'purge', 'short' => $orig]);
  check('  "elimina per sempre" non tocca un\'immagine visibile', row($orig) !== null && is_file("$WWW/uploads/$fn"));
  admin_post(['act' => 'delete', 'short' => $orig]);
  admin_post(['act' => 'purge', 'short' => $orig], 'cestino');
  check('  dal cestino, eliminata per sempre: riga, file e miniatura spariscono',
    row($orig) === null && !is_file("$WWW/uploads/$fn") && !is_file("$WWW/thumbs/$fn"));
});

/* ======================================================================= */
group('Statistiche d\'uso: lettura dei log (prove unitarie)', function () {
  $own = ['example.test'];
  $n = fn(string $raw) => stats_norm_ref($raw)['ref'] ?? null;
  check('provenienza: sid, utm e frammento tolti, il resto resta',
    $n('https://forum.example.org/viewtopic.php?f=2&t=12&sid=0123abcd&utm_source=x#p5') === 'forum.example.org/viewtopic.php?f=2&t=12');
  check('  token, chiavi, sessioni ed email tolti',
    $n('https://a.example/p?id=7&token=abc&api_key=k&email=x%40y.z&Session_Id=1&k=del') === 'a.example/p?id=7', (string) $n('https://a.example/p?id=7&token=abc&api_key=k&email=x%40y.z&Session_Id=1&k=del'));
  check('  "https://a, https://b": vale la prima', $n('https://google.com, https:/') === 'google.com/');
  check('  schema non web conservato, porta conservata, host in minuscolo',
    $n('android-app://com.google.android.gm/') === 'android-app://com.google.android.gm/' && $n('http://Host.Example:8080/x') === 'host.example:8080/x');
  check('  assente o illeggibile: nessuna provenienza', $n('-') === null && $n('') === null && $n('nonunurl') === null);
  check('bot: Googlebot, curl, user agent vuoto sì; CUBOT (telefono) e Firefox no',
    stats_is_bot('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)') && stats_is_bot('curl/8.14.1') && stats_is_bot('-')
    && !stats_is_bot('Mozilla/5.0 (Linux; Android 10; CUBOT KINGKONG 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36')
    && !stats_is_bot(UA_FF) && !stats_is_bot(UA_CH));
  check('servizi: TelegramBot, WhatsApp, proxy di Gmail; un browser no',
    stats_service('TelegramBot (like TwitterBot)') === 'Telegram' && stats_service('WhatsApp/2.23.20.0 A') === 'WhatsApp'
    && stats_service('Mozilla/5.0 (Windows NT 5.1; rv:11.0) Gecko Firefox/11.0 (via ggpht.com GoogleImageProxy)') === 'Gmail'
    && stats_service(UA_FF) === null);
  check('codice: /i/ e /t/ anche con ?w= e ?v=, i.php?c=; il resto no',
    stats_request_short('/gallery/i/AbC-_9') === 'AbC-_9' && stats_request_short('/gallery/t/AbC?v=12') === 'AbC'
    && stats_request_short('/gallery/i/AbC?w=640&v=3') === 'AbC' && stats_request_short('/gallery/i.php?thumb=1&c=Xy1') === 'Xy1'
    && stats_request_short('/gallery/i.php?c[]=x') === null && stats_request_short('/gallery/index.php') === null
    && stats_request_short('/gallery/i/a/b') === null && stats_request_short('/gallery/upload.php?c=x') === null);
  $L = fn(...$a) => stats_parse_line(alog(...$a), $own);
  check('riga: HEAD, 500 e pagine che non sono immagini ignorate',
    $L(1, '10:00:00', '/gallery/i/X', 200, '-', UA_FF, '-', 'HEAD') === null && $L(1, '10:00:00', '/gallery/i/X', 500) === null
    && $L(1, '10:00:00', '/gallery/admin/', 200) === null && stats_parse_line("riga illeggibile /gallery/i/X\n", $own) === null);
  $p = $L(1, '10:00:00', '/gallery/i/X', 404, 'https://example.test/forum/viewtopic.php?t=3');
  if ('/gallery/' !== '/') check('riga: 404 da una pagina dello stesso host fuori da /gallery: pagina, non trovata, giorno giusto',
    $p === [stats_day_ago(2), 'X', 'pagina', 'example.test/forum/viewtopic.php?t=3', 0], json_encode($p));
  check('riga: dalle pagine della galleria, o da te senza provenienza: interno',
    ($L(1, '10:00:00', '/gallery/i/X', 200, 'https://example.test/gallery/admin/?q=x')[2] ?? '') === 'interno'
    && ($L(1, '10:00:00', '/gallery/t/X', 304, '-', UA_FF, 'admin')[2] ?? '') === 'interno');
  $p = $L(1, '10:00:00', '/gallery/i/X', 200, 'https://forum.example.org/viewtopic.php?t=9', UA_FF, 'admin');
  check('riga: tu che leggi un post del forum: pagina (è lì che l\'immagine è incollata)', ($p[2] ?? '') === 'pagina');
  check('riga: virgolette con escape nello user agent', ($L(1, '10:00:00', '/gallery/i/X', 200, '-', 'Mozilla/5.0 \"strano\" Firefox/1')[2] ?? '') === 'diretto');
});

/* ======================================================================= */
group('Statistiche d\'uso: job notturno, cruscotto, avviso prima di eliminare', function () use (&$first, $C, $WWW) {
  $sd = $C['stats_db']; $ap = $C['apache'];
  $host = parse_url($C['base'], PHP_URL_HOST) . ':' . parse_url($C['base'], PHP_URL_PORT);
  $run = function (string ...$args) use ($WWW): array {
    exec('umask 002; php ' . escapeshellarg("$WWW/stats_update.php") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
  };
  $sq = function (string $sql, array $args = []) use ($sd) {
    $p = new PDO('sqlite:' . $sd, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    $st = $p->prepare($sql); $st->execute($args); return $st->fetchColumn();
  };
  $rw = fn() => new PDO('sqlite:' . $sd, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $digest = fn() => sha1((string) $sq("SELECT group_concat(day||'|'||short||'|'||src||'|'||ref||'|'||ok||'|'||n, ';') FROM (SELECT * FROM hits ORDER BY day, short, src, ref, ok)"));
  $d = fn(int $ago) => stats_day_ago($ago + 1);
  $adm = fn(string $qs = '') => req('GET', '/gallery/admin/index.php' . ($qs !== '' ? "?$qs" : ''), ['auth' => true, 'session' => true])['body'];

  // --- statistiche reali copiate dal live
  if ($C['stats_copied'] && is_file($sd)) {
    $r = req('GET', '/gallery/admin/?v=cruscotto', ['auth' => true]);
    check('statistiche reali copiate: il cruscotto risponde 200 e le mostra', $r['code'] === 200 && str_contains($r['body'], 'Più viste'), "HTTP {$r['code']}");
  } else {
    info('nessuna statistica reale da copiare: si prova con i log finti');
  }

  // --- senza statistiche: tutto funziona, nessun dato d'uso
  @rename($sd, "$sd.reale");
  $ws = $adm(); $dash = req('GET', '/gallery/admin/?v=cruscotto', ['auth' => true]);
  check('senza file delle statistiche: foglio di lavoro e cruscotto rispondono, con l\'avviso',
    str_contains($ws, 'Statistiche d\'uso non ancora disponibili') && !str_contains($ws, 'class="use') && $dash['code'] === 200
    && str_contains($dash['body'], 'Spazio per album') && !str_contains($dash['body'], 'Più viste'));

  // --- immagini e log finti
  $ids = [];
  foreach (['usoA', 'usoB', 'usoC', 'usoD', 'usoE'] as $k => $name) {
    [, $j] = upload_json(make_img($name, 271 + $k, 181, 'png'), 'image/png', ['folder' => 'Uso', 'title' => "uso $name"]);
    $ids[] = $j['id'] ?? '';
  }
  [$A, $B, $Cc, $D, $E] = $ids;
  check('preparazione: 5 immagini', count(array_filter($ids)) === 5);
  db_bench()->prepare("INSERT INTO short_aliases(short, image_id, created_at) SELECT ?, id, ? FROM images WHERE short=?")->execute(['aliasUSO01', time(), $A]);

  $F = 'https://forum.example.org/viewtopic.php?f=2&t=12&sid=0123456789abcdef';
  $G = "http://$host/gallery/admin/";
  $l1 = '';                                                    // access.log.1: ieri, e la sera dell'altro ieri
  for ($i = 0; $i < 5; $i++) $l1 .= alog(1, "10:0$i:00", "/gallery/i/$A", 200, $F);
  for ($i = 0; $i < 3; $i++) $l1 .= alog(1, "11:0$i:00", "/gallery/t/$A?v=123", 200, '-', 'TelegramBot (like TwitterBot)');
  for ($i = 0; $i < 2; $i++) $l1 .= alog(1, "12:0$i:00", "/gallery/i/$A?w=640", 200, '-', UA_CH);
  for ($i = 0; $i < 4; $i++) $l1 .= alog(1, "13:0$i:00", "/gallery/i.php?c=$A&thumb=1&v=1", 200, $G);
  for ($i = 0; $i < 2; $i++) $l1 .= alog(1, "14:0$i:00", "/gallery/i/$A", 304, '-', UA_FF, 'bench');
  $l1 .= alog(1, '14:30:00', "/gallery/i/$A", 200, 'https://forum.example.org/viewtopic.php?t=99', UA_FF, 'bench');
  for ($i = 0; $i < 3; $i++) $l1 .= alog(1, "15:0$i:00", "/gallery/i/$A", 200, '-', 'curl/8.14.1');
  $l1 .= alog(1, '15:30:00', "/gallery/i/$A", 200, '-', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
  $l1 .= alog(1, '16:00:00', "/gallery/i/$A", 200, $F, UA_FF, '-', 'HEAD');
  $l1 .= alog(1, '16:01:00', "/gallery/i/$A", 500, $F);
  for ($i = 0; $i < 2; $i++) $l1 .= alog(1, "16:1$i:00", '/gallery/i/aliasUSO01', 200, 'https://blog.example.net/post/1#commenti');
  $l1 .= alog(1, '17:00:00', "/gallery/i/$A", 200, '-', 'Mozilla/5.0 \"strano\" Firefox/1');
  $l1 .= alog(1, '17:01:00', "/gallery/i/$A", 200, 'https://google.com, https:/');
  $l1 .= alog(1, '17:02:00', "/gallery/i/$A", 200, '-', 'Mozilla/5.0 (Linux; Android 10; CUBOT KINGKONG 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36');
  $l1 .= alog(1, '17:03:00', "/gallery/i/$A", 200, 'https://evil.example/<script>alert(1)</script>');
  for ($i = 0; $i < 3; $i++) $l1 .= alog(1, "18:0$i:00", "/gallery/i/$B", 404, 'https://forum.example.org/viewtopic.php?t=50');
  for ($i = 0; $i < 3; $i++) $l1 .= alog(1, "18:1$i:00", "/gallery/i/$Cc", 200, $G);
  for ($i = 0; $i < 2; $i++) $l1 .= alog(1, "18:2$i:00", "/gallery/i/$D", 404, '-', UA_CH);
  $l1 .= alog(1, '19:00:00', '/forum/index.php', 200) . alog(1, '19:00:01', '/gallery/', 200, '-', UA_FF, 'bench') . "riga illeggibile /gallery/i/$A\n";
  for ($i = 0; $i < 3; $i++) $l1 .= alog(2, "20:0$i:00", "/gallery/i/$A", 200, 'https://forum.example.org/viewtopic.php?t=7');
  $l2 = '';                                                    // access.log.2.gz: mattina dell'altro ieri e giorni prima
  for ($i = 0; $i < 2; $i++) $l2 .= alog(2, "08:0$i:00", "/gallery/i/$A", 200, 'https://forum.example.org/viewtopic.php?t=7');
  for ($i = 0; $i < 2; $i++) $l2 .= alog(3, "09:0$i:00", "/gallery/i/$B", 200, 'https://forum.example.org/viewtopic.php?t=50');
  for ($i = 0; $i < 7; $i++) $l2 .= alog(40, "09:0$i:00", "/gallery/i/$A", 200, 'https://old.example.com/');
  file_put_contents("$ap/access.log.1", $l1);
  file_put_contents("$ap/access.log.2.gz", gzencode($l2));
  file_put_contents("$ap/access.log", alog(0, '00:30:00', "/gallery/i/$A", 200, $F));

  // --- il job
  [$rc, $out] = $run('--quiet');
  check('stats_update.php: esito 0, una riga di riepilogo', $rc === 0 && str_contains($out, ' ok: 3 log'), $out);
  $lk = dirname($sd) . '/.lock';
  check('  stats.db e .lock con permessi 640, anche con umask 002 (il server web legge, non scrive)',
    is_file($sd) && (fileperms($sd) & 0777) === 0640 && (fileperms($lk) & 0777) === 0640, sprintf('%o %o', @fileperms($sd) & 0777, @fileperms($lk) & 0777));
  check('  nessun file temporaneo rimasto', !glob(dirname($sd) . '/.stats.db.tmp-*'));
  $hit = fn(int $ago, string $short, string $src, string $ref = '', int $ok = 1) => (int) $sq("SELECT n FROM hits WHERE day=? AND short=? AND src=? AND ref=? AND ok=?", [$d($ago), $short, $src, $ref, $ok]);
  check('conteggi: pagina del forum senza sid (5), Telegram (3), senza provenienza (4)',
    $hit(1, $A, 'pagina', 'forum.example.org/viewtopic.php?f=2&t=12') === 5 && $hit(1, $A, 'servizio', 'Telegram') === 3 && $hit(1, $A, 'diretto') === 4,
    $hit(1, $A, 'pagina', 'forum.example.org/viewtopic.php?f=2&t=12') . '/' . $hit(1, $A, 'servizio', 'Telegram') . '/' . $hit(1, $A, 'diretto'));
  check('  interno: dalle pagine della galleria (4) e da te senza provenienza (2)', $hit(1, $A, 'interno') === 6);
  check('  tu dal forum: pagina; bot e curl a parte; HEAD e 500 non contano',
    $hit(1, $A, 'pagina', 'forum.example.org/viewtopic.php?t=99') === 1 && $hit(1, $A, 'bot') === 4 && (int) $sq("SELECT lines FROM days WHERE day=?", [$d(1)]) === 35,
    'righe di ieri: ' . $sq("SELECT lines FROM days WHERE day=?", [$d(1)]));
  check('  nessun sid salvato, frammento tolto, alias contato a parte',
    !$sq("SELECT 1 FROM hits WHERE ref LIKE '%sid=%' OR ref LIKE '%#%'") && $hit(1, 'aliasUSO01', 'pagina', 'blog.example.net/post/1') === 2);
  check('  un giorno diviso fra due log (uno compresso) contato per intero', $hit(2, $A, 'pagina', 'forum.example.org/viewtopic.php?t=7') === 5);
  check('  404 a un\'immagine: contate come "non trovata"', $hit(1, $B, 'pagina', 'forum.example.org/viewtopic.php?t=50', 0) === 3);
  check('  dati dal giorno della prima riga del log più vecchio', $sq("SELECT v FROM meta WHERE k='since'") === $d(40));

  $dg = $digest();
  [$rc] = $run('--quiet');
  check('rilanciato: stesso risultato (idempotente)', $rc === 0 && $digest() === $dg);

  copy("$ap/access.log.1", "$ap/access.log.9");                  // lo stesso log con un altro nome
  [$rc, $out] = $run();
  check('stesso log sotto due nomi (rotazione durante la lettura): contato una volta', $rc === 0 && str_contains($out, 'saltato') && $digest() === $dg, $out);
  unlink("$ap/access.log.9");

  file_put_contents("$ap/access.log.5.gz", gzencode(alog(5, '10:00:00', "/gallery/i/$A", 200, $F)));
  chmod("$ap/access.log.5.gz", 0);
  [$rc, $out] = $run();
  check('un log non leggibile: avviso, gli altri vengono letti', $rc === 0 && str_contains($out, 'non leggibile') && $digest() === $dg, $out);
  unlink("$ap/access.log.5.gz");

  $mt = filemtime($sd);
  [$rc, $out] = $run('--logs', "$ap/nessuno*");
  clearstatcache();
  check('nessun log: esito 1, statistiche intatte', $rc === 1 && str_contains($out, 'nessun log trovato') && filemtime($sd) === $mt && $digest() === $dg, $out);
  file_put_contents("$ap/altro.log", alog(1, '10:00:00', '/forum/index.php', 200) . alog(1, '10:00:01', '/gallery/admin/', 200, '-', UA_FF, 'bench'));
  [$rc, $out] = $run('--logs', "$ap/altro.log");
  check('log senza immagini riconosciute: avviso sul formato, statistiche intatte', $rc === 0 && str_contains($out, 'formato del log') && $digest() === $dg, $out);
  unlink("$ap/altro.log");

  // --- fusione: un giorno completo non viene sostituito da uno parziale
  rename("$ap/access.log.2.gz", "$ap/vecchio.gz");               // il log piu' vecchio esce dalla rotazione
  [$rc, $out] = $run();
  check('log più vecchio uscito: il giorno diviso resta intero, quelli precedenti restano',
    $rc === 0 && $hit(2, $A, 'pagina', 'forum.example.org/viewtopic.php?t=7') === 5 && $hit(40, $A, 'pagina', 'old.example.com/') === 7
    && str_contains($out, 'tenuti dallo storico'), $out);
  file_put_contents("$ap/access.log", alog(0, '00:40:00', "/gallery/i/$A", 200, $F) . alog(0, '00:41:00', "/gallery/i/$A", 200, $F), FILE_APPEND);
  $run('--quiet');
  check('il giorno in corso si completa al giro dopo', $hit(0, $A, 'pagina', 'forum.example.org/viewtopic.php?f=2&t=12') === 3);
  $w = $rw(); $w->prepare("UPDATE days SET lines=1 WHERE day=?")->execute([$d(1)]); $w->prepare("UPDATE hits SET n=999 WHERE day=? AND src='servizio'")->execute([$d(1)]); $w = null;
  $run('--quiet');
  check('un giorno con meno righe di quelle nei log viene ricalcolato', $hit(1, $A, 'servizio', 'Telegram') === 3);
  rename("$ap/vecchio.gz", "$ap/access.log.2.gz");

  // --- file rovinato: il pannello va avanti, il job lo mette da parte e riparte
  copy($sd, "$sd.buono");
  file_put_contents($sd, str_repeat("non sono un database\n", 200));
  $ws = $adm();
  check('statistiche rovinate: il pannello risponde e lo dice', str_contains($ws, 'non si legge') && !str_contains($ws, 'class="use'));
  [$rc, $out] = $run('--quiet');
  check('  il job le mette da parte e le ricostruisce dai log', $rc === 0 && str_contains($out, 'illeggibili') && glob("$sd.rovinato-*")
    && $hit(1, $A, 'servizio', 'Telegram') === 3, $out);
  array_map('unlink', glob("$sd.rovinato-*"));
  rename("$sd.buono", $sd);
  @chmod($sd, 0640);

  // --- pannello: uso nel foglio di lavoro e filtro (A: 3 oggi + 17 ieri + 5 l'altro ieri = 25)
  $ws = $adm('uso=in');
  check('foglio di lavoro: «25 viste · 30 g» sull\'immagine usata, con le provenienze',
    str_contains($ws, '>25 viste · 30 g<') && str_contains($ws, 'forum.example.org/viewtopic.php?f=2&amp;t=12 (8)'));
  $in = page_ids('/gallery/admin/index.php?uso=in'); sort($in); $exp = [$A, $B, $D]; sort($exp);
  check('  filtro «in uso»: le tre richieste da fuori (alias compreso), non quella vista solo dalla galleria', $in === $exp, json_encode($in));
  $mai = page_ids('/gallery/admin/index.php?uso=mai');
  check('  filtro «mai viste»: c\'è quella vista solo dalla galleria, non quella usata', in_array($Cc, $mai, true) && !in_array($A, $mai, true));
  check('  l\'immagine vista solo dalla galleria è segnata «mai vista»',
    (bool) preg_match('~id="img-' . preg_quote($Cc, '~') . '"(?:(?!</article>).)*class="use off"~s', $adm()));
  check('  il pulsante Cestina della scheda chiede conferma con l\'uso', str_contains($adm("scheda=$A"), 'data-confirm="«' . $A . '» è ancora in uso: 25 viste') && str_contains($ws, 'data-in-use="25 viste'));

  // --- avviso prima di eliminare, anche senza JavaScript
  admin_post(['act' => 'delete', 'short' => $A]);
  $ws = $adm();
  check('Cestina su un\'immagine in uso senza conferma: non succede nulla, il pannello mostra l\'avviso',
    row($A)['deleted_at'] === null && str_contains($ws, 'class="warnbox"') && str_contains($ws, 'Sposta comunque nel cestino') && str_contains($ws, '25 viste'));
  check('  l\'avviso si mostra una volta sola', !str_contains($adm(), 'Sposta comunque nel cestino'));
  admin_post(['act' => 'delete', 'short' => $A, 'in_use_ok' => '1']);
  check('  con la conferma: nel cestino', row($A)['deleted_at'] !== null);
  admin_post(['act' => 'restore', 'short' => $A], 'cestino');
  admin_post(['act' => 'delete', 'short' => $Cc]);
  check('  un\'immagine non in uso va nel cestino subito', row($Cc)['deleted_at'] !== null);
  admin_post(['act' => 'restore', 'short' => $Cc], 'cestino');
  admin_post(['act' => 'bulk', 'op' => 'trash'] + ids_fields([$A, $Cc]));
  check('multiple con una in uso, senza conferma: nessuna spostata', row($A)['deleted_at'] === null && row($Cc)['deleted_at'] === null && str_contains($adm(), 'Sposta comunque nel cestino'));
  admin_post(['act' => 'bulk', 'op' => 'trash', 'in_use_ok' => '1'] + ids_fields([$A, $Cc]));
  check('  con la conferma: tutte e due', row($A)['deleted_at'] !== null && row($Cc)['deleted_at'] !== null);
  admin_post(['act' => 'restore'] + ids_fields([$A, $Cc]), 'cestino');

  // --- cestino: immagini ancora richieste
  admin_post(['act' => 'delete', 'short' => $B, 'in_use_ok' => '1']);
  $tr = $adm('v=cestino');
  check('cestino: l\'immagine ancora richiesta è segnata, la conferma lo dice', str_contains($tr, 'ancora richiesta: 5 richieste') && str_contains($tr, 'Chi la cerca troverà un&#039;immagine mancante'));
  admin_post(['act' => 'purge', 'short' => $B], 'cestino');
  check('  elimina per sempre senza conferma: resta, con l\'avviso', row($B) !== null && str_contains($adm('v=cestino'), 'Elimina comunque per sempre'));
  admin_post(['act' => 'purge', 'short' => $B, 'in_use_ok' => '1'], 'cestino');
  check('  con la conferma: eliminata', row($B) === null);
  admin_post(['act' => 'delete', 'short' => $D, 'in_use_ok' => '1']);
  admin_post(['act' => 'delete', 'short' => $E]);
  db_bench()->prepare("UPDATE images SET deleted_at=? WHERE short IN (?,?)")->execute([time() - 31 * 86400, $D, $E]);
  $tr = $adm('v=cestino');
  check('dopo 30 giorni: eliminata quella mai richiesta, tenuta quella ancora richiesta', row($E) === null && row($D) !== null && str_contains($tr, 'tenuta: ancora richiesta'));
  admin_post(['act' => 'purge_all'], 'cestino');
  check('  svuota il cestino senza conferma: resta, con l\'avviso', row($D) !== null && str_contains($adm('v=cestino'), 'Svuota comunque il cestino'));

  // --- cruscotto
  check('viste: solo le immagini servite; le 404 a parte', !array_sum(usage_by_src(USAGE_DAYS, 0)) || usage_by_src(USAGE_DAYS)['pagina'] === (int) $sq("SELECT SUM(n) FROM hits WHERE src='pagina' AND ok=1 AND day>=?", [stats_day_ago(USAGE_DAYS)]));
  $r = req('GET', '/gallery/admin/index.php?v=cruscotto', ['auth' => true]);
  $b = $r['body'];
  check('cruscotto: 200, le sezioni ci sono', $r['code'] === 200 && str_contains($b, 'Più viste') && str_contains($b, 'Viste al giorno')
    && str_contains($b, 'Da dove arrivano') && str_contains($b, 'Spazio per album') && str_contains($b, 'Caricamenti nel tempo'));
  check('  la più vista con le sue 25 viste', (bool) preg_match('~<code>' . preg_quote($A, '~') . '</code>.*?<td class="num">25</td>~s', $b));
  $lost = (int) $sq("SELECT SUM(n) FROM hits WHERE ok=0 AND src IN ('" . implode("','", USAGE_SRC) . "') AND day>=?", [stats_day_ago(USAGE_DAYS)]);
  $rowOf = fn(string $c, string $part) => preg_match('~<code>' . preg_quote($c, '~') . '</code>.*?<td class="num">(\d+)</td>~s', $part, $m) ? (int) $m[1] : null;
  $topPart = (string) strstr(strstr($b, 'Più viste'), 'Viste al giorno', true); $lostPart = (string) strstr($b, 'id="mancanti"');
  check('  viste servite e richieste andate a vuoto della stessa immagine: separate (2 e 3)', $rowOf($B, $topPart) === 2 && $rowOf($B, $lostPart) === 3
    && str_contains($b, ">$lost richieste a immagini mancanti"), json_encode([$rowOf($B, $topPart), $rowOf($B, $lostPart), $lost]));
  check('  provenienze: il forum con collegamento (senza referrer), Telegram',
    str_contains($b, 'href="https://forum.example.org/viewtopic.php?f=2&amp;t=12" target="_blank" rel="noopener noreferrer"') && str_contains($b, '>Telegram<'));
  check('  richieste a immagini che non ci sono più: eliminata e nel cestino', str_contains($b, 'Richieste a immagini che non ci sono più')
    && (bool) preg_match('~<code>' . preg_quote($B, '~') . '</code></td>\s*<td>eliminata~', $b) && str_contains($b, '>nel cestino</a>'));
  check('  una provenienza con HTML esce come testo', !str_contains($b, '<script>alert(1)') && str_contains($b, '&lt;script&gt;alert(1)'));
  $w = $rw(); $w->exec("UPDATE meta SET v='" . (time() - 3 * 86400) . "' WHERE k='updated_at'"); $w = null;
  check('statistiche vecchie di 3 giorni: il pannello avvisa che il job non gira', str_contains(req('GET', '/gallery/admin/?v=cruscotto', ['auth' => true])['body'], 'Statistiche d\'uso ferme al'));
  $run('--quiet');

  // --- senza statistiche non si blocca nulla
  rename($sd, "$sd.via");
  admin_post(['act' => 'delete', 'short' => $A]);
  check('senza statistiche Cestina non chiede nulla (nessun dato, nessun blocco)', row($A)['deleted_at'] !== null);
  admin_post(['act' => 'restore', 'short' => $A], 'cestino');
  rename("$sd.via", $sd);

  // --- dal web: niente
  check('stats/ e stats.db non si servono, _stats.php nemmeno', in_array(req('GET', '/gallery/stats/stats.db')['code'], [401, 404], true)
    && req('GET', '/gallery/stats/stats.db', ['auth' => true])['code'] === 404 && req('GET', '/gallery/stats/', ['auth' => true])['code'] === 404
    && req('GET', '/gallery/_stats.php', ['auth' => true])['code'] === 403);
  $r = req('GET', '/gallery/stats_update.php', ['auth' => true]);
  check('stats_update.php dal web: 403, solo da riga di comando', $r['code'] === 403 && str_contains($r['body'], 'solo CLI'));

  // --- pulizia: torna la copia delle statistiche reali (per --serve e per i gruppi seguenti)
  if (is_file("$sd.reale")) rename("$sd.reale", $sd); else @unlink($sd);
});

/* ======================================================================= */
group('API completa, immagini private, link a scadenza', function () use (&$first, $C, $WWW) {
  $api = function (string $method, string $path, $post = null, bool $token = true) use ($C): array {
    $o = ['headers' => $token ? ['X-Api-Token: ' . $C['token']] : []];
    if ($post !== null) $o['post'] = $post;
    $r = req($method, '/gallery/api/' . $path, $o);
    $r['json'] = json_decode($r['body'], true);
    return $r;
  };
  $adm = fn(string $qs = '') => req('GET', '/gallery/admin/index.php' . ($qs !== '' ? "?$qs" : ''), ['auth' => true, 'session' => true])['body'];

  // --- elenco e ricerca
  $r = $api('GET', 'images.php', null, false);
  check('senza token: 401 in JSON dall\'app (Apache non chiede la password)', $r['code'] === 401 && ($r['json']['ok'] ?? null) === false
    && !isset($r['h']['www-authenticate']));
  $r = $api('GET', 'images.php?per=2');
  check('elenco: 200, 2 per pagina, totale e pagine, campi della risposta', $r['code'] === 200 && count($r['json']['images'] ?? []) === 2
    && ($r['json']['total'] ?? 0) > 2 && ($r['json']['pages'] ?? 0) >= 2
    && !array_diff(['id', 'url', 'thumb', 'width', 'height', 'mime', 'size', 'public', 'private', 'trashed', 'tags', 'delete'], array_keys($r['json']['images'][0] ?? [])),
    substr($r['body'], 0, 120));
  $r = $api('GET', 'images.php?q=' . rawurlencode("id:$first"));
  check('ricerca id:CODICE: proprio quella', ($r['json']['images'][0]['id'] ?? '') === $first && ($r['json']['total'] ?? 0) === 1);
  check('elenco: POST rifiutato (405)', $api('POST', 'images.php', ['x' => '1'])['code'] === 405);

  // --- dettaglio, modifica, cestino, ripristino
  [, $j] = upload_json(make_img('api5', 901, 601, 'jpg'), 'image/jpeg', ['folder' => 'Banco']);
  $S = $j['id'] ?? '';
  check('preparazione: immagine larga 901 px', $S !== '');
  check('dettaglio di un codice inesistente: 404 in JSON', $api('GET', 'image.php?c=nonesiste99')['code'] === 404);
  $r = $api('GET', "image.php?c=$S");
  check('dettaglio: uso, link a scadenza, etichette', $r['code'] === 200 && isset($r['json']['image']['usage'], $r['json']['image']['shares'])
    && ($r['json']['image']['public'] ?? null) === true);
  $r = $api('POST', "image.php?c=$S", ['action' => 'update', 'title' => 'molo di sera', 'folder' => 'API Prova', 'tags' => 'mare, sera']);
  check('modifica: titolo, album, etichette', $r['code'] === 200 && row($S)['title'] === 'molo di sera' && row($S)['folder'] === 'API Prova'
    && ($r['json']['image']['tags'] ?? []) === ['mare', 'sera'], json_encode($r['json']['image']['tags'] ?? null));
  $r = $api('POST', "image.php?c=$S", ['action' => 'update', 'alt' => 'solo alt']);
  check('  i campi non mandati restano', row($S)['title'] === 'molo di sera' && row($S)['alt'] === 'solo alt');
  $api('POST', "image.php?c=$S", ['action' => 'update', 'private' => '1']);
  check('privata via API: /i/ e /t/ rispondono 404', (int) row($S)['private'] === 1 && req('GET', "/gallery/i/$S")['code'] === 404 && req('GET', "/gallery/t/$S")['code'] === 404);
  check('  view.php (dietro login) la mostra; senza login 401', req('GET', "/gallery/view.php?c=$S", ['auth' => true])['code'] === 200
    && req('GET', "/gallery/view.php?c=$S&thumb=1", ['auth' => true])['code'] === 200 && req('GET', "/gallery/view.php?c=$S")['code'] === 401);
  check('  private=1 nel filtro dell\'elenco', in_array($S, array_column($api('GET', 'images.php?private=1&per=100')['json']['images'] ?? [], 'id'), true));
  $api('POST', "image.php?c=$S", ['action' => 'update', 'private' => '0']);
  check('di nuovo pubblica: /i/ 200', req('GET', "/gallery/i/$S")['code'] === 200);
  $r = $api('DELETE', "image.php?c=$S");
  check('DELETE: nel cestino, /i/ 404', $r['code'] === 200 && ($r['json']['image']['trashed'] ?? null) === true && req('GET', "/gallery/i/$S")['code'] === 404);
  check('  trash=1 la elenca', in_array($S, array_column($api('GET', 'images.php?trash=1&per=100')['json']['images'] ?? [], 'id'), true));
  $api('POST', "image.php?c=$S", ['action' => 'restore']);
  check('  action=restore: di nuovo pubblica', req('GET', "/gallery/i/$S")['code'] === 200);
  check('azione sconosciuta: 400', $api('POST', "image.php?c=$S", ['action' => 'boh'])['code'] === 400);

  // --- link a scadenza via API
  $r = $api('POST', "image.php?c=$S", ['action' => 'share', 'seconds' => '120']);
  $tok = basename((string) ($r['json']['share']['url'] ?? ''));
  check('link a scadenza: 201, /i/TOKEN di 22 caratteri', $r['code'] === 201 && strlen($tok) === 22, substr($r['body'], 0, 120));
  $api('POST', "image.php?c=$S", ['action' => 'update', 'private' => '1']);
  $g = req('GET', "/gallery/i/$tok");
  check('  funziona anche con l\'immagine privata, senza login', $g['code'] === 200 && str_starts_with($g['h']['content-type'] ?? '', 'image/'));
  preg_match('~max-age=(\d+)~', $g['h']['cache-control'] ?? '', $m);
  check('  cache privata e non oltre la scadenza; noindex', str_starts_with($g['h']['cache-control'] ?? '', 'private') && (int) ($m[1] ?? 999) <= 120
    && str_contains($g['h']['x-robots-tag'] ?? '', 'noindex'), $g['h']['cache-control'] ?? '');
  check('  /t/TOKEN e la versione ridotta ?w=480 (WebP)', req('GET', "/gallery/t/$tok")['code'] === 200
    && (req('GET', "/gallery/i/$tok?w=480")['h']['content-type'] ?? '') === 'image/webp');
  check('  il codice dell\'immagine privata resta 404', req('GET', "/gallery/i/$S")['code'] === 404);
  check('  compare nel dettaglio', in_array($tok, array_column($api('GET', "image.php?c=$S")['json']['image']['shares'] ?? [], 'token'), true));
  db_bench()->prepare("UPDATE shares SET expires_at=? WHERE token=?")->execute([time() - 5, $tok]);
  check('scaduto: 410', req('GET', "/gallery/i/$tok")['code'] === 410);
  $r = $api('POST', "image.php?c=$S", ['action' => 'share', 'seconds' => '999999999']);
  $tok2 = basename((string) ($r['json']['share']['url'] ?? ''));
  check('durata oltre 90 giorni: ridotta a 90', (int) q1("SELECT expires_at - created_at FROM shares WHERE token=?", [$tok2]) === 90 * 86400);
  $api('POST', "image.php?c=$S", ['action' => 'unshare', 'token' => $tok2]);
  check('unshare: revocato, 404', req('GET', "/gallery/i/$tok2")['code'] === 404);
  check('  unshare di un token di un\'altra immagine: 404', $api('POST', "image.php?c=$first", ['action' => 'unshare', 'token' => $tok2])['code'] === 404);
  $api('DELETE', "image.php?c=$S");
  check('nessun link per un\'immagine nel cestino (409)', $api('POST', "image.php?c=$S", ['action' => 'share'])['code'] === 409);
  $api('POST', "image.php?c=$S", ['action' => 'restore']);

  // --- avviso "in uso" anche via API (statistiche finte: una pagina la mostra)
  $sd = $C['stats_db']; $ap = $C['apache'];
  if (is_file($sd)) rename($sd, "$sd.t5");
  $api('POST', "image.php?c=$S", ['action' => 'update', 'private' => '0']);
  $r = $api('POST', "image.php?c=$S", ['action' => 'share', 'seconds' => '3600']);
  $tok3 = basename((string) ($r['json']['share']['url'] ?? ''));
  file_put_contents("$ap/access.log", alog(1, '10:00:00', "/gallery/i/$S", 200, 'https://forum.example.org/viewtopic.php?t=5')
    . alog(1, '10:05:00', "/gallery/i/$tok3", 200, 'https://chat.example.net/stanza'));
  exec('php ' . escapeshellarg("$WWW/stats_update.php") . ' --quiet 2>&1', $out, $rc);
  $r = $api('GET', "image.php?c=$S");
  check('le viste di un link a scadenza contano per la sua immagine', ($r['json']['image']['usage']['views'] ?? 0) === 2, json_encode($r['json']['image']['usage'] ?? null));
  $r = $api('DELETE', "image.php?c=$S");
  check('DELETE di un\'immagine in uso: 409 con la spiegazione, resta', $r['code'] === 409 && str_contains($r['json']['in_use'] ?? '', '2 viste') && row($S)['deleted_at'] === null);
  $r = $api('POST', "image.php?c=$S", ['action' => 'update', 'private' => '1']);
  check('  anche renderla privata: 409', $r['code'] === 409 && (int) row($S)['private'] === 0);
  admin_post(['act' => 'private', 'short' => $S, 'on' => '1']);
  check('  e dal pannello: avviso, nulla cambia', (int) row($S)['private'] === 0 && str_contains($adm(), 'Rendi comunque privata'));
  $r = $api('DELETE', "image.php?c=$S&force=1");
  check('  con force=1: nel cestino', $r['code'] === 200 && row($S)['deleted_at'] !== null);
  $api('POST', "image.php?c=$S", ['action' => 'restore']);
  @unlink($sd); @unlink("$ap/access.log");
  if (is_file("$sd.t5")) rename("$sd.t5", $sd);

  // --- private e link dal pannello
  [, $j] = upload_json(make_img('priv5', 333, 222, 'png'), 'image/png', ['folder' => 'Banco', 'private' => '1']);
  $P = $j['id'] ?? '';
  check('caricata come privata: JSON lo dice, /i/ 404', $P !== '' && ($j['private'] ?? null) === true && (int) row($P)['private'] === 1 && req('GET', "/gallery/i/$P")['code'] === 404);
  $ws = $adm('q=' . rawurlencode("id:$P") . "&scheda=$P");
  check('foglio di lavoro: «privata», provino da view.php, nessuno snippet pubblico',
    str_contains($ws, 'class="use priv"') && str_contains($ws, "view.php?c=$P&amp;thumb=1") && str_contains($ws, 'data-private="' . $P . '"')
    && !str_contains($ws, '&quot;id&quot;:&quot;' . $P . '&quot;') && str_contains($ws, 'Rendi pubblica'));
  $gal = req('GET', '/gallery/?q=' . rawurlencode("id:$P"), ['auth' => true])['body'];
  check('galleria: «privata», provino e immagine piena da view.php', str_contains($gal, 'class="use priv"') && str_contains($gal, "data-full=\"{$C['base']}/gallery/view.php?c=$P\""));
  admin_post(['act' => 'share', 'short' => $P, 'dur' => '3600']);
  $ws = $adm();
  check('Link a scadenza dal pannello: il link compare una volta, da copiare', (bool) preg_match('~<code class="sharelink">' . preg_quote($C['base'], '~') . '/gallery/i/([A-Za-z0-9_-]{22})</code>~', $ws, $mm)
    && str_contains($ws, 'data-copy="') && !str_contains($adm(), 'class="flash sharebox"'));
  $ptok = $mm[1] ?? '';
  check('  la privata si apre con il link, senza login', req('GET', "/gallery/i/$ptok")['code'] === 200);
  check('  durata non prevista: rifiutata', (admin_post(['act' => 'share', 'short' => $P, 'dur' => '42']) || true) && (int) q1("SELECT COUNT(*) FROM shares s JOIN images i ON i.id=s.image_id WHERE i.short=?", [$P]) === 1);
  $lk = $adm('v=link');
  check('vista Link: il link attivo, con l\'immagine', str_contains($lk, ">$P</code>") && str_contains($lk, "/gallery/i/$ptok") && str_contains($lk, '>attivo · fra'));
  admin_post(['act' => 'share_revoke', 'token' => $ptok], 'link');
  check('  revocato: 404 e «revocato» nella vista', req('GET', "/gallery/i/$ptok")['code'] === 404 && str_contains($adm('v=link'), '>revocato<'));
  db_bench()->prepare("UPDATE shares SET revoked_at=? WHERE token=?")->execute([time() - 31 * 86400, $ptok]);
  $adm('v=link');
  check('  revocato da oltre 30 giorni: sparisce', !q1("SELECT 1 FROM shares WHERE token=?", [$ptok]));
  admin_post(['act' => 'private', 'short' => $P, 'on' => '0']);
  check('Rendi pubblica: /i/ 200', (int) row($P)['private'] === 0 && req('GET', "/gallery/i/$P")['code'] === 200);
  admin_post(['act' => 'bulk', 'op' => 'private'] + ids_fields([$P, $S]));
  check('multiple: rese private (nessuna in uso: niente avviso)', (int) row($P)['private'] === 1 && (int) row($S)['private'] === 1);
  admin_post(['act' => 'bulk', 'op' => 'public'] + ids_fields([$P, $S]));
  check('  rese pubbliche', (int) row($P)['private'] === 0 && (int) row($S)['private'] === 0);
  $r = $api('POST', "image.php?c=$P", ['action' => 'share', 'seconds' => '600']);
  admin_post(['act' => 'delete', 'short' => $P]);
  admin_post(['act' => 'purge', 'short' => $P], 'cestino');
  check('eliminata per sempre: i suoi link se ne vanno con lei', row($P) === null && !q1("SELECT COUNT(*) FROM shares WHERE token=?", [basename((string) ($r['json']['share']['url'] ?? 'x'))]));
});

/* ======================================================================= */
group('Telegram, screenshot dal desktop', function () use (&$first, $C, $WWW, $TMP) {
  $tgd = $C['tg_dir'];
  $secret = substr(hash_hmac('sha256', 'gallery-telegram-webhook', $C['tg_token']), 0, 48);
  $tg = fn(array $u, ?string $sec = null) => req('POST', '/gallery/api/telegram.php', ['post' => json_encode($u),
          'headers' => array_merge(['Content-Type: application/json'], $sec === '' ? [] : ['X-Telegram-Bot-Api-Secret-Token: ' . ($sec ?? $secret)])]);
  $msg = fn(int $from, array $extra) => ['update_id' => random_int(1, 1 << 30), 'message' => ['message_id' => random_int(1, 1 << 20),
          'from' => ['id' => $from, 'first_name' => 'Prova', 'last_name' => 'Banco'], 'chat' => ['id' => $from, 'type' => 'private'], 'date' => time()] + $extra];
  $calls = fn() => array_map(fn($l) => json_decode($l, true), is_file("$tgd/calls.jsonl") ? file("$tgd/calls.jsonl", FILE_IGNORE_NEW_LINES) : []);
  $reply = function () use ($calls): string {
    foreach (array_reverse($calls()) as $c) if ($c['method'] === 'sendMessage') return (string) ($c['params']['text'] ?? '');
    return '';
  };
  $files = [];
  $addFile = function (string $id, string $src) use ($tgd, &$files): void {
    @mkdir("$tgd/files/photos", 0700, true);
    copy($src, "$tgd/files/photos/$id.bin");
    $files[$id] = ['path' => "photos/$id.bin", 'size' => filesize($src)];
    file_put_contents("$tgd/files.json", json_encode($files));
  };
  $adm = fn(string $qs = '') => req('GET', '/gallery/admin/index.php' . ($qs !== '' ? "?$qs" : ''), ['auth' => true, 'session' => true])['body'];
  $count = fn() => (int) q1("SELECT COUNT(*) FROM images");
  $ME = 777001;

  // --- webhook: solo con il segreto giusto
  check('webhook senza segreto: 403', $tg($msg($ME, ['text' => 'ciao']), '')['code'] === 403);
  check('  segreto sbagliato: 403; GET: 403', $tg($msg($ME, ['text' => 'ciao']), str_repeat('x', 48))['code'] === 403
    && req('GET', '/gallery/api/telegram.php')['code'] === 403);
  check('  nessuna risposta mandata a Telegram per richieste non firmate', !array_filter($calls(), fn($c) => $c['method'] === 'sendMessage'));

  // --- pannello: stato, collegamento del webhook
  $st = $adm('v=strumenti');
  check('Strumenti: bot riconosciuto, webhook non collegato, API col solo token', str_contains($st, '@banco_gallery_bot')
    && str_contains($st, 'Webhook <b>non collegato</b>') && str_contains($st, "L'API risponde con il solo token"));
  admin_post(['act' => 'tg_webhook', 'on' => '1'], 'strumenti');
  $w = json_decode((string) @file_get_contents("$tgd/webhook.json"), true) ?: [];
  check('Collega il webhook: indirizzo, segreto, solo messaggi', ($w['url'] ?? '') === $C['base'] . '/gallery/api/telegram.php'
    && ($w['secret_token'] ?? '') === $secret && ($w['allowed_updates'] ?? []) === ['message'], json_encode($w));
  check('  Strumenti lo mostra collegato', str_contains($adm('v=strumenti'), 'Webhook collegato'));

  // --- sconosciuti e collegamento con codice
  $n0 = $count();
  $tg($msg($ME, ['photo' => [['file_id' => 'nessuno', 'file_size' => 10]]]));
  check('utente non collegato: risposta con le istruzioni, niente caricato', str_contains($reply(), '/collega CODICE') && $count() === $n0);
  admin_post(['act' => 'tg_pair'], 'strumenti');
  $st = $adm('v=strumenti');
  check('codice di collegamento: mostrato una volta', (bool) preg_match('~/collega ([A-Z2-9]{8})</code>~', $st, $m) && !str_contains($adm('v=strumenti'), '/collega ' . $m[1]));
  $code = $m[1] ?? '';
  $tg($msg($ME, ['text' => '/collega SBAGLIAT']));
  check('  codice sbagliato: rifiutato', str_contains($reply(), 'Codice non valido') && !q1("SELECT 1 FROM telegram_users WHERE tg_id=?", [$ME]));
  $tg($msg($ME, ['text' => '/collega ' . strtolower($code)]));
  check('  codice giusto (anche minuscolo): collegato', str_contains($reply(), 'Collegato') && q1("SELECT name FROM telegram_users WHERE tg_id=?", [$ME]) === 'Prova Banco');
  $tg($msg(777002, ['text' => "/collega $code"]));
  check('  monouso: un secondo utente con lo stesso codice no', str_contains($reply(), 'Codice non valido') && !q1("SELECT 1 FROM telegram_users WHERE tg_id=777002"));
  admin_post(['act' => 'tg_pair'], 'strumenti');
  preg_match('~/collega ([A-Z2-9]{8})</code>~', $adm('v=strumenti'), $m2);
  db_bench()->exec("UPDATE settings SET v = substr(v, 1, instr(v, ':')) || '" . (time() - 1) . "' WHERE k='tg_pair'");
  $tg($msg(777003, ['text' => '/collega ' . ($m2[1] ?? '')]));
  check('  codice scaduto: rifiutato', str_contains($reply(), 'Codice non valido') && !q1("SELECT 1 FROM telegram_users WHERE tg_id=777003"));
  check('  Strumenti elenca chi è collegato', str_contains($adm('v=strumenti'), 'Prova Banco <span class="note">id 777001'));

  // --- foto
  $addFile('foto1', make_img('tgfoto', 640, 480, 'jpg'));
  $addFile('foto1s', make_img('tgfotos', 90, 67, 'jpg'));
  $n0 = $count();
  $tg($msg($ME, ['photo' => [['file_id' => 'foto1s', 'file_size' => 900], ['file_id' => 'foto1', 'file_size' => 9000]], 'caption' => 'Tramonto dal molo']));
  $new = db_bench()->query("SELECT * FROM images ORDER BY id DESC LIMIT 1")->fetch();
  check('foto: caricata (la misura più grande) nell\'album Telegram, didascalia come titolo', $count() === $n0 + 1 && $new['folder'] === 'Telegram'
    && $new['title'] === 'Tramonto dal molo' && (int) $new['width'] === 640, json_encode([$new['folder'] ?? null, $new['title'] ?? null, $new['width'] ?? null]));
  check('  risposta: il link', $reply() === $C['base'] . '/gallery/i/' . $new['short'], $reply());
  check('  file leggibile dal backup (non 0600 come un temporaneo)', (fileperms("$WWW/uploads/{$new['filename']}") & 0044) === 0044
    && req('GET', "/gallery/i/{$new['short']}")['code'] === 200);
  $tg($msg($ME, ['photo' => [['file_id' => 'foto1', 'file_size' => 9000]]]));
  check('  la stessa foto di nuovo: link esistente, nessun doppione', $count() === $n0 + 1 && str_contains($reply(), 'già in archivio') && str_contains($reply(), $new['short']));
  $gps = "$TMP/tg-gps.jpg";
  file_put_contents($gps, fx_jpeg(500, 400, 1, true, true));
  $addFile('doc1', $gps);
  $tg($msg($ME, ['document' => ['file_id' => 'doc1', 'mime_type' => 'image/jpeg', 'file_size' => filesize($gps), 'file_name' => 'scatto.jpg']]));
  $doc = db_bench()->query("SELECT * FROM images ORDER BY id DESC LIMIT 1")->fetch();
  check('immagine come file (originale): posizione GPS tolta, e lo dice', $count() === $n0 + 2 && !has_location("$WWW/uploads/{$doc['filename']}", 'image/jpeg')
    && str_contains($reply(), 'posizione GPS tolta'));
  $tg($msg($ME, ['document' => ['file_id' => 'pdf1', 'mime_type' => 'application/pdf', 'file_size' => 1000]]));
  check('un PDF: «mandami un\'immagine», niente caricato', str_contains($reply(), "Mandami un'immagine") && $count() === $n0 + 2);
  $tg($msg($ME, ['photo' => [['file_id' => 'grande', 'file_size' => 30 * 1048576]]]));
  check('troppo grande: rifiutata prima di scaricarla', str_starts_with($reply(), 'Troppo grande') && !array_filter($calls(), fn($c) => ($c['params']['file_id'] ?? '') === 'grande'));
  $tg($msg($ME, ['photo' => [['file_id' => 'sparito', 'file_size' => 100]]]));
  check('file che Telegram non trova: «non riesco a scaricare»', str_contains($reply(), 'Non riesco a scaricare'));
  file_put_contents("$TMP/finto.jpg", 'non sono un JPEG');
  $addFile('rotto', "$TMP/finto.jpg");
  $tg($msg($ME, ['photo' => [['file_id' => 'rotto', 'file_size' => 16]]]));
  check('file che non è un\'immagine: «non caricata» con il motivo', str_starts_with($reply(), 'Non caricata: unsupported mime') && $count() === $n0 + 2, $reply());
  $tg($msg($ME, ['text' => 'ciao']));
  check('un messaggio di testo: le istruzioni', str_contains($reply(), 'Mandami una foto'));
  check('nessuna risposta contiene il token del bot', !array_filter($calls(), fn($c) => str_contains(json_encode($c['params'] ?? []), $C['tg_token'])));

  // --- scollegare
  admin_post(['act' => 'tg_user_remove', 'tg_id' => (string) $ME], 'strumenti');
  $tg($msg($ME, ['photo' => [['file_id' => 'foto1', 'file_size' => 9000]]]));
  check('utente scollegato: torna a ricevere le istruzioni', str_contains($reply(), '/collega CODICE'));
  admin_post(['act' => 'tg_webhook', 'on' => '0'], 'strumenti');
  check('Scollega il webhook', !is_file("$tgd/webhook.json"));
  $sec = file_get_contents("$WWW/secret.php");
  file_put_contents("$WWW/secret.php", preg_replace("~\n\s*'TELEGRAM_BOT_TOKEN'[^\n]*~", '', $sec));
  check('senza token del bot: webhook 503, Strumenti spiega come accenderlo', $tg($msg($ME, ['text' => 'x']))['code'] === 503
    && str_contains($adm('v=strumenti'), '@BotFather'));
  file_put_contents("$WWW/secret.php", $sec);

  // --- ShareX: il file scaricato, usato come lo userebbe ShareX
  check('configurazioni: solo dietro login', req('GET', '/gallery/admin/tools.php?f=sharex')['code'] === 401 && browser_get('/gallery/admin/tools.php?f=sharex')['code'] === 405
    && browser_post('/gallery/admin/tools.php', ['f' => 'sharex'])['code'] === 419);
  $r = browser_post('/gallery/admin/tools.php', ['csrf' => csrf(), 'f' => 'sharex', 'album' => 'Desktop']);
  $sx = json_decode($r['body'], true);
  check('ShareX (.sxcu): indirizzo, token in intestazione, campo img, album', ($sx['RequestURL'] ?? '') === $C['base'] . '/gallery/api/upload.php'
    && str_starts_with($sx['Headers']['X-Api-Token'] ?? '', 'gal_') && !str_contains($r['body'], $C['token']) && ($sx['FileFormName'] ?? '') === 'img' && ($sx['Arguments']['folder'] ?? '') === 'Desktop'
    && ($sx['URL'] ?? '') === '{json:url}' && str_contains($r['h']['content-disposition'] ?? '', 'Gallery.sxcu') && ($r['h']['cache-control'] ?? '') === 'no-store');
  $h = []; foreach ($sx['Headers'] ?? [] as $k => $v) $h[] = "$k: $v";
  $up = req('POST', '/gallery/api/upload.php', ['headers' => $h, 'post' => ['img' => new CURLFile(make_img('sharex', 222, 111, 'png'), 'image/png', 'Screenshot.png')] + ($sx['Arguments'] ?? [])]);
  $uj = json_decode($up['body'], true);
  check('  caricamento come ShareX (solo token, niente password): link e cancellazione', $up['code'] === 200 && str_starts_with($uj['url'] ?? '', $C['base'] . '/gallery/i/')
    && isset($uj['thumb'], $uj['delete']) && row($uj['id'])['folder'] === 'Desktop', substr($up['body'], 0, 100));

  // --- Flameshot: lo script scaricato, con flameshot e gli appunti finti
  $r = browser_post('/gallery/admin/tools.php', ['csrf' => csrf(), 'f' => 'flameshot', 'album' => 'Desktop']);
  $sh = "$TMP/gallery-screenshot.sh";
  file_put_contents($sh, $r['body']);
  exec('bash -n ' . escapeshellarg($sh) . ' 2>&1', $o, $rc);
  check('Flameshot: script valido, con indirizzo e token', $rc === 0 && str_contains($r['body'], $C['base'] . '/gallery/api/upload.php') && preg_match("~TOKEN='gal_[A-Za-z0-9_-]{32}'~", $r['body']) && !str_contains($r['body'], $C['token']));
  $bin = "$TMP/finti-bin"; @mkdir($bin);
  $png = make_img('flameshot', 321, 123, 'png');
  file_put_contents("$bin/flameshot", "#!/bin/sh\n[ \"\$FINTO_ESC\" = 1 ] && exit 1\ncat " . escapeshellarg($png) . "\n");
  file_put_contents("$bin/xclip", "#!/bin/sh\ncat > " . escapeshellarg("$TMP/appunti.txt") . "\n");
  file_put_contents("$bin/notify-send", "#!/bin/sh\nexit 0\n");
  array_map(fn($f) => chmod("$bin/$f", 0755), ['flameshot', 'xclip', 'notify-send']);
  @unlink("$TMP/appunti.txt");
  $env = 'env -u WAYLAND_DISPLAY PATH=' . escapeshellarg("$bin:" . getenv('PATH')) . ' ';
  exec($env . 'bash ' . escapeshellarg($sh) . ' 2>&1', $o2, $rc);
  $clip = (string) @file_get_contents("$TMP/appunti.txt");
  check('  cattura → caricamento → link negli appunti', $rc === 0 && str_starts_with($clip, $C['base'] . '/gallery/i/')
    && row(basename($clip))['folder'] === 'Desktop', "rc=$rc " . implode(' ', $o2));
  $n0 = $count();
  exec($env . 'FINTO_ESC=1 bash ' . escapeshellarg($sh) . ' 2>&1', $o3, $rc);
  check('  cattura annullata (Esc): esce senza caricare nulla', $rc === 0 && $count() === $n0);
});

/* ======================================================================= */
group('Permessi (simulati sul banco)', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  // 1) Codice non scrivibile, come sul live: l'app deve funzionare lo stesso.
  $writable = ["$WWW/uploads", "$WWW/thumbs"];
  shell_exec('chmod -R a-w ' . escapeshellarg($WWW) . ' && chmod u+w ' . implode(' ', array_map('escapeshellarg', $writable))
    . ' && find ' . implode(' ', array_map('escapeshellarg', $writable)) . ' -type f -exec chmod u+w {} +');
  $f = make_img('ro', 800, 600, 'jpg');
  [$r, $s] = upload($f, 'image/jpeg', ['folder' => 'Banco']);
  check('codice in sola lettura: upload funziona', $r['code'] === 303 && $s && is_file("$WWW/thumbs/" . row($s)['filename']), "HTTP {$r['code']}");
  $r = browser_post('/gallery/admin/index.php', ['csrf' => csrf(), 'act' => 'meta', 'short' => (string)$s, 'folder' => 'Banco', 'title' => 'ro', 'alt' => '']);
  check('codice in sola lettura: modifica da admin funziona', $r['code'] === 303 && row((string)$s)['title'] === 'ro');
  check('codice in sola lettura: /i/ e /t/ funzionano', req('GET', "/gallery/i/$s")['code'] === 200 && req('GET', "/gallery/t/$s")['code'] === 200);
  shell_exec('chmod -R u+w ' . escapeshellarg($WWW));

  // 2) DB non scrivibile: l'upload deve fallire pulito, senza file orfani.
  $n_up = count(files_in("$WWW/uploads")); $n_th = count(files_in("$WWW/thumbs"));
  $db_mode = fn(int $m) => array_map(fn($f) => is_file($f) && chmod($f, $m), [$C['db'], $C['db'] . '-wal', $C['db'] . '-shm']);
  $db_mode(0444);
  $off = log_size();
  [$r] = upload(make_img('rodb', 300, 300, 'png'), 'image/png');
  check('DB in sola lettura: upload -> 500 pulito', $r['code'] === 500, "HTTP {$r['code']}");
  check('DB in sola lettura: nessun file orfano', count(files_in("$WWW/uploads")) === $n_up && count(files_in("$WWW/thumbs")) === $n_th);
  check('DB in sola lettura: errore registrato nel log', str_contains(log_since($off), 'insert fallito'));
  check('DB in sola lettura: la consegna immagini continua (200)', req('GET', "/gallery/i/$first")['code'] === 200);
  $db_mode(0644);
});

/* ======================================================================= */
group('Migrazioni su database diversi', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  // a) installazione nuova: DB che non esiste
  $fresh = $C['bench'] . '/db/nuovo.db';
  use_db($fresh);
  $r = req('GET', '/gallery/', ['auth' => true]);
  check('DB nuovo: la prima pagina risponde 200', $r['code'] === 200, "HTTP {$r['code']}");
  check('DB nuovo: schema creato (images, images_fts, schema_version completa)',
    table_exists('images', $fresh) && table_exists('images_fts', $fresh) && versions($fresh) === $EXPECT);
  [$r, $s] = upload(make_img('nuovo', 200, 100, 'jpg'), 'image/jpeg', ['title' => 'airone cenerino']);
  $r = req('GET', '/gallery/?q=airone', ['auth' => true]);
  check('DB nuovo: upload e ricerca FTS', $s && str_contains($r['body'], 'airone cenerino'));

  // b) DB vecchio: senza colonna folder e senza FTS, con righe gia' presenti
  $old = $C['bench'] . '/db/vecchio.db';
  $o = db_bench($old);
  $o->exec("CREATE TABLE images (id INTEGER PRIMARY KEY, short TEXT UNIQUE NOT NULL, filename TEXT NOT NULL,
    mime TEXT NOT NULL, size INTEGER NOT NULL, width INTEGER, height INTEGER, title TEXT, alt TEXT,
    delkey TEXT NOT NULL, created_at INTEGER NOT NULL)");
  foreach (['tramonto rosso', 'faro di notte', 'porto vecchio'] as $k => $t) {
    $o->prepare("INSERT INTO images(short,filename,mime,size,width,height,title,alt,delkey,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)")
      ->execute(["old$k", "old$k.jpg", 'image/jpeg', 1, 1, 1, $t, null, 'k', time()]);
  }
  $o = null;
  use_db($old);
  $r = req('GET', '/gallery/?q=tramonto', ['auth' => true]);
  $cols = array_column(db_bench($old)->query("PRAGMA table_info(images)")->fetchAll(), 'name');
  check('DB vecchio: colonna folder aggiunta', in_array('folder', $cols, true));
  check('DB vecchio: indice FTS popolato con le righe esistenti', (int) q1("SELECT COUNT(*) FROM images_fts_docsize", [], $old) === 3);
  check('DB vecchio: la ricerca trova le righe preesistenti', $r['code'] === 200 && str_contains($r['body'], 'tramonto rosso'));
  check('DB vecchio: schema_version completa', versions($old) === $EXPECT);

  // d) DB con copie (prima della v4): una riga sola, album delle copie -> etichette,
  //    codici delle copie -> alias che continuano a funzionare
  $cp = $C['bench'] . '/db/copie.db';
  $o = db_bench($cp);
  $o->exec("CREATE TABLE images (id INTEGER PRIMARY KEY, short TEXT UNIQUE NOT NULL, filename TEXT NOT NULL,
    mime TEXT NOT NULL, size INTEGER NOT NULL, width INTEGER, height INTEGER, title TEXT, alt TEXT,
    delkey TEXT NOT NULL, created_at INTEGER NOT NULL, folder TEXT DEFAULT '')");
  copy("$WWW/uploads/" . row($first)['filename'], "$WWW/uploads/copiaA.jpg");
  copy("$WWW/uploads/" . row($first)['filename'], "$WWW/uploads/unico.jpg");
  $ins = $o->prepare("INSERT INTO images(short,filename,mime,size,width,height,title,alt,delkey,created_at,folder) VALUES(?,?,?,?,?,?,?,?,?,?,?)");
  foreach ([['copiaAAA1', 'copiaA.jpg', 'Blog', 1000], ['copiaBBB2', 'copiaA.jpg', 'Forum', 2000],
            ['copiaCCC3', 'copiaA.jpg', 'Blog', 3000], ['unicoDDD4', 'unico.jpg', '', 4000]] as [$sh, $fn, $fo, $t]) {
    $ins->execute([$sh, $fn, row($first)['mime'], 1, 10, 10, "t $sh", null, 'k', $t, $fo]);
  }
  $o = null;
  use_db($cp);
  $r = req('GET', '/gallery/', ['auth' => true]);
  check('DB con copie: migrato, pagina 200', $r['code'] === 200 && versions($cp) === $EXPECT);
  $left = db_bench($cp)->query("SELECT short FROM images ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  check('  copie fuse: resta una riga per file (la piu\' vecchia)', $left === ['copiaAAA1', 'unicoDDD4'], json_encode($left));
  check('  i codici delle copie sono alias dell\'originale',
    db_bench($cp)->query("SELECT group_concat(short) FROM (SELECT short FROM short_aliases ORDER BY short)")->fetchColumn() === 'copiaBBB2,copiaCCC3');
  check('  l\'album diverso della copia e\' diventato un\'etichetta',
    db_bench($cp)->query("SELECT group_concat(t.name) FROM image_tags it JOIN tags t ON t.id=it.tag_id")->fetchColumn() === 'Forum');
  $a = req('GET', '/gallery/i/copiaAAA1'); $b = req('GET', '/gallery/i/copiaBBB2');
  check('  /i/ con il codice di una copia: stessa immagine; /t/ anche', $b['code'] === 200 && $b['body'] === $a['body'] && req('GET', '/gallery/t/copiaCCC3')['code'] === 200);
  admin_post(['act' => 'delete', 'short' => 'copiaAAA1']);
  check('  originale nel cestino: anche gli alias rispondono 404', req('GET', '/gallery/i/copiaBBB2')['code'] === 404);
  admin_post(['act' => 'purge', 'short' => 'copiaAAA1'], 'cestino');
  check('  eliminata per sempre: alias ed etichette se ne vanno con lei',
    !db_bench($cp)->query("SELECT COUNT(*) FROM short_aliases")->fetchColumn() && !db_bench($cp)->query("SELECT COUNT(*) FROM image_tags")->fetchColumn()
    && !is_file("$WWW/uploads/copiaA.jpg") && is_file("$WWW/uploads/unico.jpg"));

  // c) richieste concorrenti sul primo avvio: una sola migrazione, nessun errore.
  //    Cinque DB nuovi, 16 richieste insieme ciascuno (le gare sono casuali).
  $bad = []; $multi = [];
  for ($round = 1; $round <= 5; $round++) {
    $conc = $C['bench'] . "/db/concorrente$round.db";
    use_db($conc);
    $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 16; $i++) {
      $ch = curl_init($C['base'] . ($i % 2 ? '/gallery/' : "/gallery/i/$first"));
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $C['user'] . ':' . $C['pass'], CURLOPT_TIMEOUT => 30]);
      curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1); } while ($running && $st === CURLM_OK);
    foreach ($hs as $ch) {
      $c = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
      if ($c >= 500 || $c === 0) $bad[] = "giro $round: HTTP $c";
    }
    if (versions($conc) !== $EXPECT) $multi[] = "giro $round: " . json_encode(versions($conc));
  }
  check('5×16 richieste concorrenti su DB nuovi: nessun errore', !$bad, implode(', ', $bad));
  check('5×16 richieste concorrenti: ogni versione registrata una volta sola', !$multi, implode(', ', $multi));

  use_db($C['db']);
  check('banco riportato sulla copia del DB reale', req('GET', "/gallery/i/$first")['code'] === 200);
});

/* ======================================================================= */
group('Nomi accentati, ricerca, conferme, griglia', function () use ($C, $WWW, $TMP) {
  $ids = [];
  foreach (['Città d\'arte' => 'Tramonto sul mare', 'Übung' => 'alba', '写真' => 'perché no'] as $f => $t) {
    file_put_contents("$TMP/acc.jpg", fx_jpeg(1500 + count($ids), 500, 0, false, false));
    [, $j] = upload_json("$TMP/acc.jpg", 'image/jpeg', ['folder' => $f, 'title' => $t]);
    check("album «{$f}»: nome intatto", ($j['folder'] ?? '') === $f, json_encode($j));
    $ids[] = $j['id'] ?? '';
  }
  check('album: tag HTML e barre via, 64 caratteri senza spezzarli', norm_folder('<b>a/b</b>') === 'babb' && norm_folder(str_repeat('è', 80)) === str_repeat('è', 64) && norm_folder("\xFF\xFE") === '');
  check('  la pagina dell\'album si apre', page_ids('/gallery/?f=' . rawurlencode('Città d\'arte')) === [$ids[0]]);
  admin_post(['act' => 'bulk', 'op' => 'tag', 'value' => 'vacanza al sole'] + ids_fields([$ids[1]]));
  $has = fn(string $q, int $i) => in_array($ids[$i], page_ids('/gallery/?q=' . rawurlencode($q)), true);
  foreach (['tram' => 0, 'citta' => 0, 'title:"tramonto sul"' => 0, 'mare tram' => 0, 'folder:Citt' => 0, 'vacan' => 1, 'sole' => 1, 'tag:"vacanza al sole"' => 1, 'perche' => 2] as $q => $i)
    check("ricerca «{$q}»: trovata", $has($q, $i));
  check('ricerca «alba tram»: nessuna (servono tutte le parole)', !$has('alba tram', 0) && !$has('alba tram', 1));
  $bad = [];
  foreach (['"', '*', '%', '(', 'folder:"', 'title:', 'AND', 'NEAR(', "a\"b", '_'] as $q) {
    $r = req('GET', '/gallery/?q=' . rawurlencode($q), ['auth' => true]);
    if ($r['code'] !== 200 || ($q === '%' && snips($r['body']))) $bad[] = $q;
  }
  check('ricerche strane: 200, e la punteggiatura da sola non trova tutto', !$bad, implode(' ', $bad));
  // senza FTS5
  $w = db_bench(); $w->exec('BEGIN');
  $GLOBALS['DB_PATH'] = $C['db'];
  [$sql, $a] = search_term('', '100%', false);
  $q = $w->prepare("SELECT COUNT(*) FROM images i WHERE $sql"); $q->execute($a);
  check('senza FTS5: «%» cercato alla lettera', (int) $q->fetchColumn() === 0);
  [$sql, $a] = search_term('title', 'ramon', false);
  $q = $w->prepare("SELECT COUNT(*) FROM images i WHERE $sql"); $q->execute($a);
  check('  e il campo indicato rispettato', (int) $q->fetchColumn() >= 1);
  $w->exec('ROLLBACK'); $w = null;

  $r = admin_post(['act' => 'meta', 'short' => $ids[0], 'title' => 'Tramonto', 'alt' => '', 'folder' => 'Città d\'arte']);
  check('salva: torna alla riga, con la conferma', str_ends_with($r['h']['location'] ?? '', '#img-' . $ids[0]) && str_contains(browser_get('/gallery/admin/index.php')['body'], "Salvata: {$ids[0]}"));
  admin_post(['act' => 'retthumb', 'short' => $ids[0]]);
  check('rigenera miniatura: conferma', str_contains(browser_get('/gallery/admin/index.php')['body'], "Miniatura rigenerata: {$ids[0]}"));
  $b = browser_get('/gallery/?q=' . rawurlencode("id:{$ids[0]}"))['body'];
  check('griglia: srcset, sizes in proporzione (3:1 -> 870px), immagine raggiungibile da tastiera, «1 fotogramma»',
    str_contains($b, '&amp;w=960 960w') && str_contains($b, 'sizes="870px"') && str_contains($b, 'tabindex="0" role="button"') && str_contains($b, '>1 fotogramma '));
});

/* ======================================================================= */
group('Pannello: griglia, scheda, sostituzione a link invariato', function () use ($C, $WWW, $TMP) {
  $adm  = '/gallery/admin/index.php';
  $post = fn(array $f, string $qs = '') => browser_post_json($adm . $qs, ['csrf' => csrf()] + $f);
  $noise = function (string $name, int $w, int $h, int $seed) use ($TMP): string {       // dettaglio: le ridotte convengono
    $im = imagecreatetruecolor($w, $h); mt_srand($seed);
    for ($i = 0; $i < 30000; $i++) imagefilledrectangle($im, $x = mt_rand(0, $w), $y = mt_rand(0, $h), $x + 3, $y + 3, mt_rand(0, 0xFFFFFF));
    imagejpeg($im, "$TMP/$name.jpg", 90);
    return "$TMP/$name.jpg";
  };
  [, $j] = upload_json($noise('pan1', 900, 600, 1), 'image/jpeg', ['folder' => 'Pannello', 'title' => 'Prima "<b>']);
  $S = $j['id'] ?? '';
  [, $j] = upload_json($noise('pan2', 700, 500, 2), 'image/jpeg', ['folder' => 'Pannello', 'alt' => 'c\'è']);
  $T = $j['id'] ?? '';

  // --- scheda e griglia
  $r = browser_get("$adm?scheda=$S&parte=1");
  check('scheda da sola: 200, solo il suo HTML, con i dati protetti', $r['code'] === 200 && !str_contains($r['body'], '<html') && str_contains($r['body'], "data-sheet=\"$S\"")
    && str_contains($r['body'], 'Prima &quot;&lt;b&gt;') && !str_contains($r['body'], '<b>'));
  check('  codice inesistente: 404', browser_get("$adm?scheda=nonesiste&parte=1")['code'] === 404);
  check('  senza login: 401', req('GET', "$adm?scheda=$S&parte=1")['code'] === 401);
  $r = browser_get("$adm?scheda=$S");
  check('scheda dentro la pagina (senza JavaScript): griglia e moduli insieme', $r['code'] === 200 && str_contains($r['body'], "id=\"img-$T\"") && str_contains($r['body'], 'name="act" value="meta"'));
  check('  parametri ostili: 200', browser_get("$adm?scheda[]=x&uso[]=alt")['code'] === 200 && browser_get("$adm?scheda=" . rawurlencode("'\"><script>"))['code'] === 200);
  $al = page_ids("$adm?uso=alt&q=folder:Pannello");
  check('filtro «senza alt»: solo quella che non ce l\'ha', $al === [$S], json_encode($al));

  // --- salvataggio senza ricaricare
  $r = $post(['act' => 'meta', 'short' => $S, 'title' => 'Nuovo', 'alt' => "riga uno\r\n  riga due", 'folder' => 'Pannello', 'tags' => 'x, y'], "?uso=alt&scheda=$S");
  $k = $r['json'];
  check('salva in JSON: 200, messaggio, tessera e scheda aggiornate', $r['code'] === 200 && ($k['ok'] ?? null) === true && str_contains($k['message'], "Salvata: $S")
    && str_contains($k['cards'][$S] ?? '', 'Nuovo') && !str_contains($k['cards'][$S], 'senza alt') && str_contains($k['sheet'], 'riga uno riga due'), substr($r['body'], 0, 300));
  check('  scritto davvero, a capo compresi in una riga', row($S)['alt'] === 'riga uno riga due' && row($S)['title'] === 'Nuovo');
  check('  il conteggio «senza alt» e\' quello vero', ($k['counts']['noalt'] ?? -1) === (int) q1("SELECT COUNT(*) FROM images WHERE deleted_at IS NULL AND TRIM(COALESCE(alt,''))=''"));
  check('  il messaggio non ricompare nella pagina', !str_contains(browser_get($adm)['body'], 'class="flash toast"'));
  $r = browser_post_json($adm, ['csrf' => 'x', 'act' => 'meta', 'short' => $S, 'title' => 'no']);
  check('  CSRF errato: 419, nulla cambia', $r['code'] === 419 && row($S)['title'] === 'Nuovo');
  $r = $post(['act' => 'meta', 'short' => 'nonesiste', 'title' => 'x']);
  check('  immagine inesistente: ok=false', $r['code'] === 422 && ($r['json']['ok'] ?? null) === false);
  $r = $post(['act' => 'delete', 'short' => $T]);
  check('cestina in JSON: segnata come tolta', ($r['json']['gone'] ?? null) === [$T] && ($r['json']['counts']['cestino'] ?? 0) === trash_count_bench());
  $r = $post(['act' => 'restore'] + ids_fields([$T]));
  check('  annulla: torna, con la sua tessera', isset($r['json']['cards'][$T]) && row($T)['deleted_at'] === null);
  $r = $post(['act' => 'bulk', 'op' => 'tag', 'value' => 'insieme'] + ids_fields([$S, $T]));
  check('azione su piu\' immagini in JSON: tutte le tessere', count($r['json']['cards'] ?? []) === 2);
  $r = $post(['act' => 'share', 'short' => $S, 'dur' => '3600']);
  check('link a scadenza in JSON: nella scheda', str_contains($r['json']['sheet'] ?? '', 'class="sharelink"'));
  preg_match('~/gallery/i/([A-Za-z0-9_-]{22})<~', $r['json']['sheet'] ?? '', $mm); $tok = $mm[1] ?? 'x';

  // --- sostituzione
  $before = row($S); $url = "/gallery/i/$S";
  $old = req('GET', $url); req('GET', "$url?w=480"); $tOld = snips(browser_get("$adm?q=id:$S")['body'])[0];
  $put = fn(string $s, string $file, string $mime = 'image/jpeg') => $post(['act' => 'replace', 'short' => $s, 'img' => new CURLFile($file, $mime, basename($file))]);
  $new = $noise('pan3', 1000, 400, 3);
  $r = $put($S, $new); $a = row($S); $now = req('GET', $url);
  check('sostituisci: stesso link, immagine nuova', ($r['json']['ok'] ?? null) === true && $now['code'] === 200 && $now['body'] === file_get_contents("$WWW/uploads/{$a['filename']}")
    && $now['body'] !== $old['body'] && getimagesizefromstring($now['body'])[0] === 1000, substr($r['body'], 0, 300));
  check('  ETag diverso, misure peso e impronta aggiornati', $now['h']['etag'] !== $old['h']['etag'] && [(int) $a['width'], (int) $a['height'], (int) $a['size']] === [1000, 400, strlen($now['body'])] && $a['sha256'] === hash('sha256', $now['body']));
  check('  titolo, testo, album, etichette, data e chiave restano', [$a['title'], $a['alt'], $a['folder'], $a['created_at'], $a['delkey']] === [$before['title'], $before['alt'], $before['folder'], $before['created_at'], $before['delkey']]
    && str_contains($r['json']['sheet'], 'insieme, x, y'));
  check('  avvisa che le misure sono cambiate', str_contains($r['json']['message'] ?? '', 'misure diverse'));
  $d = getimagesizefromstring(req('GET', "$url?w=480")['body']);
  check('  versione ridotta e miniatura della nuova', [$d[0], $d[1]] === [480, 192] && getimagesizefromstring(req('GET', "/gallery/t/$S")['body'])[1] === 128);
  $tNew = snips(browser_get("$adm?q=id:$S")['body'])[0];
  check('  snippet: stesso URL, versioni nuove', $tNew['url'] === $tOld['url'] && $tNew['thumb'] !== $tOld['thumb'] && $tNew['pv'] !== $tOld['pv']);
  $cc = req('GET', "$url?v=" . $tOld['pv'])['h']['cache-control'];
  check('  con la versione vecchia nell\'indirizzo niente cache di un anno', !str_contains($cc, 'immutable') && str_contains(req('GET', "$url?v=" . $tNew['pv'])['h']['cache-control'], 'immutable'), $cc);
  check('  il link a scadenza gia\' dato mostra la nuova', req('GET', "/gallery/i/$tok")['body'] === $now['body']);
  check('  si trova ancora per codice', page_ids("$adm?q=id:$S") === [$S]);
  check('  la versione di prima e\' conservata, non pubblica', is_file("$WWW/uploads/{$before['filename']}") && str_contains($r['json']['sheet'], 'Versione precedente'));

  $r = $put($S, $new);
  check('stessa immagine: rifiutata, nulla cambia', ($r['json']['ok'] ?? null) === false && row($S)['filename'] === $a['filename']);
  file_put_contents("$TMP/finta.jpg", '<?php echo 1;');
  $r = $put($S, "$TMP/finta.jpg");
  check('file che non e\' un\'immagine: rifiutato, nulla cambia', ($r['json']['ok'] ?? null) === false && row($S)['filename'] === $a['filename'] && req('GET', $url)['body'] === $now['body']);
  $r = $post(['act' => 'replace', 'short' => $S]);
  check('nessun file: lo dice', ($r['json']['ok'] ?? null) === false && str_contains($r['json']['message'] ?? '', 'scegli'));
  $big = "$TMP/enorme.jpg"; file_put_contents($big, str_repeat('x', 21 * 1024 * 1024));
  $r = $put($S, $big);
  check('oltre il limite del server: lo dice, nulla cambia', ($r['json']['ok'] ?? null) === false && str_contains($r['json']['message'] ?? '', 'grande') && row($S)['filename'] === $a['filename'], substr($r['body'], 0, 200));
  @unlink($big);

  $r = $post(['act' => 'version_restore', 'short' => $S]);
  check('rimetti la precedente: di nuovo quella di prima, identica', ($r['json']['ok'] ?? null) === true && req('GET', $url)['body'] === $old['body'] && row($S)['filename'] === $before['filename']);
  check('  e quella tolta diventa la precedente', q1("SELECT filename FROM image_previous WHERE image_id=?", [$a['id']]) === $a['filename']);
  file_put_contents("$TMP/gps_new.jpg", fx_jpeg(640, 480, 6, true, false));
  $r = $put($S, "$TMP/gps_new.jpg"); $c2 = row($S);
  check('sostituita con una foto con posizione e ruotata: ripulita, misure girate', ($r['json']['ok'] ?? null) === true && !has_location("$WWW/uploads/{$c2['filename']}", 'image/jpeg') && [(int) $c2['width'], (int) $c2['height']] === [480, 640], substr($r['body'], 0, 200));
  check('  si conserva una sola versione: i file della seconda sono spariti', !is_file("$WWW/uploads/{$a['filename']}") && !is_file("$WWW/thumbs/{$a['filename']}") && !glob("$WWW/thumbs/{$a['filename']}.w*"));
  imagepng(imagecreatetruecolor(300, 200), "$TMP/altra.png");
  $r = $put($S, "$TMP/altra.png", 'image/png');
  check('sostituita con un altro formato: tipo e nome giusti', row($S)['mime'] === 'image/png' && str_ends_with(row($S)['filename'], '.png') && req('GET', $url)['h']['content-type'] === 'image/png');
  $r = $post(['act' => 'version_drop', 'short' => $S]);
  check('elimina la precedente: file e riga via, l\'attuale resta', ($r['json']['ok'] ?? null) === true && !is_file("$WWW/uploads/{$c2['filename']}") && !str_contains($r['json']['sheet'], 'Versione precedente') && req('GET', $url)['code'] === 200);
  check('  e non si puo\' piu\' rimettere', ($post(['act' => 'version_restore', 'short' => $S])['json']['ok'] ?? null) === false);

  // --- scadenza e cestino portano via anche la precedente
  $put($S, $new); $p1 = q1("SELECT filename FROM image_previous WHERE image_id=?", [$a['id']]);
  db_bench()->prepare("UPDATE image_previous SET replaced_at=? WHERE image_id=?")->execute([time() - 31 * 86400, $a['id']]);
  browser_get($adm);
  check('dopo 30 giorni la precedente se ne va da sola', $p1 && !is_file("$WWW/uploads/$p1") && !q1("SELECT 1 FROM image_previous WHERE image_id=?", [$a['id']]));
  $put($S, $noise('pan4', 500, 500, 4)); $cur = row($S)['filename']; $p2 = q1("SELECT filename FROM image_previous WHERE image_id=?", [$a['id']]);
  $post(['act' => 'delete', 'short' => $S]);
  check('nel cestino non si sostituisce', ($put($S, $new)['json']['ok'] ?? null) === false && row($S)['filename'] === $cur);
  admin_post(['act' => 'purge', 'short' => $S], 'cestino');
  check('eliminata per sempre: via tutte e due le versioni', row($S) === null && $p2 && !is_file("$WWW/uploads/$cur") && !is_file("$WWW/uploads/$p2") && !glob("$WWW/thumbs/$S.*"), json_encode(glob("$WWW/*/$S.*")));

  // --- senza JavaScript
  $r = browser_post("$adm?scheda=$T", ['csrf' => csrf(), 'act' => 'replace', 'short' => $T, 'img' => new CURLFile($new, 'image/jpeg', 'n.jpg')]);
  check('sostituisci senza JavaScript: ritorno alla scheda, con la conferma', $r['code'] === 303 && str_contains($r['h']['location'], "scheda=$T") && str_contains(browser_get($adm)['body'], "Sostituita: $T"), $r['h']['location'] ?? '');
  check('nessun file temporaneo o orfano', !glob("$WWW/thumbs/*.tmp-*") && !glob("$WWW/uploads/*.clean*"));
});

/* ======================================================================= */
group('Pannello: ritaglio e zone coperte', function () use ($C, $WWW, $TMP) {
  $adm = '/gallery/admin/index.php';
  $v   = fn(string $s) => image_version(row($s)['filename']);
  $edit = fn(string $s, array $f) => browser_post_json($adm, ['csrf' => csrf(), 'act' => 'edit', 'short' => $s, 'v' => $v($s)] + $f);
  $up  = function (string $name, string $bin, string $mime) use ($TMP): string {
    file_put_contents("$TMP/$name", $bin);
    [, $j] = upload_json("$TMP/$name", $mime, ['folder' => 'Editor', 'title' => $name, 'alt' => 'prova']);
    return $j['id'] ?? '';
  };
  $enc = function ($im, string $fn, ...$a): string { ob_start(); $fn($im, null, ...$a); return ob_get_clean(); };
  $now = fn(string $s) => req('GET', "/gallery/i/$s")['body'];
  $px  = function ($im, int $x, int $y): array { $c = imagecolorsforindex($im, imagecolorat($im, $x, $y)); return [$c['red'], $c['green'], $c['blue'], $c['alpha']]; };
  // a riquadri: ogni 10 pixel un colore diverso, con un angolo trasparente
  $tiles = function (int $w, int $h): GdImage {
    $im = imagecreatetruecolor($w, $h); imagealphablending($im, false); imagesavealpha($im, true); mt_srand(7);
    for ($y = 0; $y < $h; $y += 10) for ($x = 0; $x < $w; $x += 10)
      imagefilledrectangle($im, $x, $y, $x + 9, $y + 9, imagecolorallocatealpha($im, mt_rand(60, 255), mt_rand(60, 255), mt_rand(60, 255), $x < 20 && $y < 20 ? 100 : 0));
    return $im;
  };

  // --- PNG: pixel esatti
  $o = $tiles(300, 200); $P = $up('ed.png', $enc($o, 'imagepng'), 'image/png'); $before = row($P); $old = $now($P);
  $r = $edit($P, ['cover' => '40,30,50,20;100,100,1,1']); $a = row($P);
  $n = imagecreatefromstring($now($P));
  check('copri: 200, stesso link, due zone', ($r['json']['ok'] ?? null) === true && str_contains($r['json']['message'], '2 zone coperte') && str_contains($r['json']['message'], 'originale eliminato'), substr($r['body'], 0, 300));
  $bad = 0;
  for ($y = 0; $y < 200; $y++) for ($x = 0; $x < 300; $x++) {
    $in = ($x >= 40 && $x < 90 && $y >= 30 && $y < 50) || ($x === 100 && $y === 100);
    if ($px($n, $x, $y) !== ($in ? [0, 0, 0, 0] : $px($o, $x, $y))) $bad++;
  }
  check('  PNG: nero pieno dentro, tutto identico fuori, trasparenza compresa', $bad === 0, "$bad pixel");
  check('  l\'originale non e\' piu\' sul disco, ne\' miniature ne\' riga', !is_file("$WWW/uploads/{$before['filename']}") && !is_file("$WWW/thumbs/{$before['filename']}") && !glob("$WWW/thumbs/{$before['filename']}.w*")
    && !q1("SELECT 1 FROM image_previous WHERE image_id=?", [$a['id']]) && !str_contains($r['json']['sheet'], 'Versione precedente'));
  check('  titolo, testo, album e data restano', [$a['title'], $a['alt'], $a['folder'], $a['created_at']] === [$before['title'], $before['alt'], $before['folder'], $before['created_at']]);
  check('  la miniatura e\' quella nuova', $px(imagecreatefromstring(req('GET', "/gallery/t/$P")['body']), 60, 40)[0] < 20);
  $all = ''; foreach (array_merge(glob("$WWW/uploads/*"), glob("$WWW/thumbs/*")) as $f) if (is_file($f) && hash_file('sha256', $f) === $before['sha256']) $all .= $f;
  check('  nessuna copia dell\'originale in uploads o thumbs', $all === '', $all);

  // --- ritaglio
  $r = $edit($P, ['crop' => '10,20,120,90', 'keep' => '1']); $n = imagecreatefromstring($now($P)); $c = row($P);
  check('ritaglia: misure, contenuto, originale conservato', [imagesx($n), imagesy($n), (int) $c['width'], (int) $c['height']] === [120, 90, 120, 90] && $px($n, 0, 0) === $px($o, 10, 20) && $px($n, 119, 89) === $px($o, 129, 109)
    && $px($n, 30, 10) === [0, 0, 0, 0] && str_contains($r['json']['message'], 'conservato 30 giorni') && str_contains($r['json']['sheet'], 'Versione precedente'), $r['json']['message'] ?? '');
  check('  si rimette', ($_ = browser_post_json($adm, ['csrf' => csrf(), 'act' => 'version_restore', 'short' => $P]))['json']['ok'] === true && row($P)['filename'] === $a['filename']);
  $r = $edit($P, ['crop' => '100,50,100,100', 'cover' => '150,100,500,500']); $n = imagecreatefromstring($now($P));
  check('insieme: prima copre, poi ritaglia; il riquadro che esce dai bordi si taglia', imagesx($n) === 100 && $px($n, 49, 49) === $px($o, 149, 99) && $px($n, 50, 50) === [0, 0, 0, 0] && $px($n, 99, 99) === [0, 0, 0, 0]);
  check('  la precedente gia\' conservata e\' sparita con l\'originale', count(glob("$WWW/uploads/$P.*")) === 1, json_encode(glob("$WWW/uploads/$P.*")));

  // --- richieste sbagliate
  $f = row($P)['filename'];
  foreach (['nessuna modifica' => [], 'ritaglio intero' => ['crop' => '0,0,100,100'], 'forma sbagliata' => ['cover' => '1,2,3'], 'testo' => ['cover' => 'a,b,c,d'],
            'due ritagli' => ['crop' => '0,0,5,5;1,1,5,5'], 'fuori dall\'immagine' => ['cover' => '500,500,10,10'], 'larghezza zero' => ['cover' => '5,5,0,10'],
            'troppi riquadri' => ['cover' => implode(';', array_fill(0, 501, '1,1,1,1'))], 'versione vecchia' => ['v' => '1', 'cover' => '1,1,5,5']] as $what => $q) {
    $r = browser_post_json($adm, $q + ['csrf' => csrf(), 'act' => 'edit', 'short' => $P, 'v' => $v($P)]);
    check("rifiutata, nulla cambia: $what", $r['code'] === 422 && ($r['json']['ok'] ?? null) === false && str_contains($r['json']['message'], 'Non modificata') && row($P)['filename'] === $f, substr($r['body'], 0, 200));
  }
  check('CSRF errato: 419', browser_post_json($adm, ['csrf' => 'x', 'act' => 'edit', 'short' => $P, 'v' => $v($P), 'cover' => '1,1,5,5'])['code'] === 419 && row($P)['filename'] === $f);
  check('codice inesistente: ok=false', ($_ = browser_post_json($adm, ['csrf' => csrf(), 'act' => 'edit', 'short' => 'nonesiste', 'v' => '1', 'cover' => '1,1,5,5']))['json']['ok'] === false);

  // --- JPEG coricato: le coordinate sono quelle dell'immagine come si vede
  $im = imagecreatetruecolor(400, 200); imagefill($im, 0, 0, 0xFFFFFF);
  $j = $enc($im, 'imagejpeg', 95); $ex = "Exif\0\0" . fx_tiff(6, false);
  $J = $up('cor.jpg', "\xFF\xD8\xFF\xE1" . pack('n', strlen($ex) + 2) . $ex . substr($j, 2), 'image/jpeg');
  check('JPEG ruotato: in archivio 200×400', [(int) row($J)['width'], (int) row($J)['height']] === [200, 400]);
  $edit($J, ['cover' => '0,0,60,80']); $n = imagecreatefromstring($now($J));
  check('  coperto in alto a sinistra di cio\' che si vede, orientamento nei pixel', [imagesx($n), imagesy($n)] === [200, 400] && max($px($n, 20, 20)) < 12 && min($px($n, 190, 20)[0], $px($n, 20, 390)[0], $px($n, 190, 390)[0]) > 243
    && image_orientation("$WWW/uploads/" . row($J)['filename'], 'image/jpeg') === 1);

  // --- profilo colore, formati
  $icc = str_repeat("\0", 16) . 'RGB XYZ ' . str_repeat("\7", 200); $cmyk = substr_replace($icc, 'CMYK', 16, 4);
  $seg = fn(string $i) => "\xFF\xE2" . pack('n', strlen($i) + 16) . "ICC_PROFILE\0\1\1" . $i;
  $jpg = $enc($im, 'imagejpeg', 90);
  $K = $up('icc.jpg', substr($jpg, 0, 20) . $seg($icc) . substr($jpg, 20), 'image/jpeg'); $edit($K, ['cover' => '1,1,50,50']);
  check('JPEG: profilo colore conservato', str_contains($now($K), $icc) && row($K)['mime'] === 'image/jpeg' && imagecreatefromstring($now($K)) !== false);
  check('  un profilo non RGB non si copia', carry_profile(substr($jpg, 0, 20) . $seg($cmyk) . substr($jpg, 20), $jpg, 'image/jpeg') === $jpg);
  $chunk = fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
  $png = $enc($tiles(80, 60), 'imagepng'); $ic = $chunk('iCCP', "x\0\0" . gzcompress($icc));
  $K = $up('icc.png', substr($png, 0, 33) . $ic . substr($png, 33), 'image/png'); $edit($K, ['crop' => '5,5,40,40']);
  check('PNG: profilo colore conservato, file valido', str_contains($now($K), $ic) && fx_png_crc_ok($now($K)) && imagesx(imagecreatefromstring($now($K))) === 40);
  foreach (['senza perdita' => IMG_WEBP_LOSSLESS, 'con perdita' => 80] as $what => $qual) {
    $w = $enc($tiles(80, 60), 'imagewebp', $qual); $gen = carry_profile('RIFF____WEBPICCP' . pack('V', strlen($icc)) . $icc, $w, 'image/webp');
    $K = $up("icc$qual.webp", $gen, 'image/webp'); $edit($K, ['cover' => '30,30,20,20']); $b = $now($K); $n = @imagecreatefromstring($b);
    check("WebP $what: resta tale, con profilo e trasparenza", $n && row($K)['mime'] === 'image/webp' && str_contains($b, $icc) && (str_contains($b, 'VP8L') === ($qual === IMG_WEBP_LOSSLESS)) && max(array_slice($px($n, 40, 40), 0, 3)) < 8 && $px($n, 5, 5)[3] > 60, $K);
  }
  $g = imagecreatetruecolor(60, 40); imagefilledrectangle($g, 0, 0, 30, 40, 0xFF0000); imagetruecolortopalette($g, false, 16); $gif = $enc($g, 'imagegif');
  $K = $up('ferma.gif', $gif, 'image/gif'); $edit($K, ['cover' => '0,0,10,10']);
  check('GIF ferma: diventa PNG, stesso link', row($K)['mime'] === 'image/png' && $px(imagecreatefromstring($now($K)), 5, 5) === [0, 0, 0, 0] && $px(imagecreatefromstring($now($K)), 20, 20) === [255, 0, 0, 0]);
  $hl = 13 + (3 << ((ord($gif[10]) & 7) + 1)); $fr = "\x21\xF9\x04\x00\x05\x00\x00\x00" . substr($gif, strpos($gif, "\x2C", $hl), -1);
  $K = $up('mossa.gif', 'GIF89a' . substr($gif, 6, $hl - 6) . $fr . $fr . ';', 'image/gif'); $f = row($K)['filename'] ?? ''; $r = $edit($K, ['cover' => '0,0,10,10']);
  check('GIF animata: rifiutata, nulla cambia', $f !== '' && ($r['json']['ok'] ?? null) === false && str_contains($r['json']['message'], 'animazione') && row($K)['filename'] === $f, $r['body']);

  // --- privata, cestino, pagina
  $K = $up('priv.png', $enc($tiles(90, 70), 'imagepng'), 'image/png'); browser_post_json($adm, ['csrf' => csrf(), 'act' => 'private', 'short' => $K, 'on' => '1', 'in_use_ok' => '1']);
  $edit($K, ['cover' => '0,0,10,10']);
  check('privata: si modifica e resta privata', (int) row($K)['private'] === 1 && image_rev(row($K)['filename']) > 0 && req('GET', "/gallery/i/$K")['code'] === 404);
  browser_post_json($adm, ['csrf' => csrf(), 'act' => 'delete', 'short' => $K]);
  check('nel cestino non si modifica', ($edit($K, ['cover' => '0,0,5,5'])['json']['ok'] ?? null) === false);
  $h = browser_get("$adm?scheda=$P")['body'];
  check('pagina: pulsante nella scheda, una sola finestra dell\'editor', substr_count($h, '<dialog') === 1 && str_contains($h, "data-edit=\"$P\"") && !str_contains(browser_get("$adm?v=link")['body'], '<dialog'));
  check('nessun file temporaneo', !glob("$C[bench]/tmp/gal*") && !glob("$WWW/thumbs/*.tmp-*"), json_encode(glob("$C[bench]/tmp/*")));
});

group('Album condivisi e pagine pubbliche', function () use ($C, $WWW, $TMP) {
  $up = function (string $n, array $o) { [, $j] = upload_json(make_img($n, $o['w'] ?? 900, $o['h'] ?? 600, $o['fmt'] ?? 'jpg'), 'image/' . (($o['fmt'] ?? 'jpg') === 'jpg' ? 'jpeg' : $o['fmt']), ['folder' => $o['folder'] ?? 'Vacanze', 'title' => $o['title'] ?? '', 'alt' => $o['alt'] ?? '']); return $j['id'] ?? ''; };
  $A = $up('ac1', ['title' => 'Molo: "sera" / 1', 'alt' => 'Il molo al tramonto']);
  $B = $up('ac2', ['w' => 1500, 'h' => 700, 'fmt' => 'png', 'title' => 'Tetti è così']);
  $P = $up('ac3', ['w' => 640, 'title' => 'Segreta']);
  $X = $up('ac4', ['w' => 500, 'folder' => 'Altro album', 'title' => 'Estranea']);
  admin_post(['act' => 'private', 'short' => $P, 'on' => '1']);
  admin_post(['act' => 'album_meta', 'name' => 'Vacanze', 'description' => "Tre giorni <b>al mare</b>", 'cover' => $A, 'position' => '']);
  $mk = function (array $o = []) {
    $r = admin_post($o + ['act' => 'album_share', 'name' => 'Vacanze', 'dur' => '604800', 'zip' => '1'], 'album');
    return (string) q1("SELECT token FROM album_links ORDER BY rowid DESC LIMIT 1");
  };
  $n0 = (int) q1("SELECT COUNT(*) FROM album_links");
  $T = $mk(); $U = "/gallery/a/$T";
  check('link creato dal pannello: 22 caratteri, e mostrato', strlen($T) === 22 && str_contains(browser_get('/gallery/admin/index.php?v=album')['body'], $U));
  admin_post(['act' => 'album_share', 'name' => 'Inesistente', 'dur' => '604800']); admin_post(['act' => 'album_share', 'name' => 'Vacanze', 'dur' => '12345']); admin_post(['act' => 'album_share', 'name' => '', 'dur' => '0']);
  check('album inesistente, durata non ammessa, «senza album»: nessun link', (int) q1("SELECT COUNT(*) FROM album_links") === $n0 + 1);
  check('senza CSRF: 419', browser_post('/gallery/admin/index.php', ['act' => 'album_share', 'name' => 'Vacanze', 'dur' => '0'])['code'] === 419);

  // --- pagina, senza credenziali
  $r = req('GET', $U); $h = $r['body'];
  check('pagina dell\'album senza password del pannello: 200', $r['code'] === 200);
  check('  titoli e descrizione, con l\'HTML neutralizzato', str_contains($h, 'Tetti è così') && str_contains($h, '&lt;b&gt;al mare') && !str_contains($h, '<b>al mare'));
  check('  né la privata né le immagini di altri album', !str_contains($h, 'Segreta') && !str_contains($h, 'Estranea') && str_contains($h, '2 immagini'));
  check('  nessun codice permanente nella pagina', !preg_match('~' . preg_quote($A, '~') . '|' . preg_quote($B, '~') . '|' . preg_quote($P, '~') . '~', $h) && !str_contains($h, $C['base'] . '/gallery/i/') && !str_contains($h, '"/gallery/i/'));
  check('  intestazioni: CSP, noindex, niente cache condivisa', str_contains($r['h']['content-security-policy'] ?? '', "default-src 'none'") && str_contains($r['h']['x-robots-tag'] ?? '', 'noindex') && str_contains($r['h']['cache-control'] ?? '', 'private'));
  check('  nessun collegamento o modulo del pannello', !str_contains($h, '/admin') && !str_contains($h, 'name="csrf"'));
  check('  anteprima per le chat: titolo, testo, immagine', str_contains($h, 'property="og:title" content="Vacanze"') && str_contains($h, "$U/o?") && str_contains($h, 'og:image:width'));
  preg_match_all('~' . preg_quote($U, '~') . '/i/([A-Za-z0-9_-]{12})\?v=~', $h, $m); $ids = array_values(array_unique($m[1]));
  check('  due immagini, con indirizzi propri del link', count($ids) === 2);
  $r = req('GET', "$U/i/{$ids[0]}");
  check('originale: identico al file, nome leggibile, senza codice', $r['code'] === 200 && in_array(sha1($r['body']), [sha1_file("$WWW/uploads/" . row($A)['filename']), sha1_file("$WWW/uploads/" . row($B)['filename'])], true)
    && !str_contains($r['h']['content-disposition'] ?? '', $A) && !str_contains($r['h']['content-disposition'] ?? '', $B), $r['h']['content-disposition'] ?? '');
  check('  in memoria al massimo un\'ora, solo per questa pagina', preg_match('~private, max-age=(\d+)~', $r['h']['cache-control'] ?? '', $mm) && $mm[1] <= 3600 && ($r['h']['cross-origin-resource-policy'] ?? '') === 'same-origin');
  check('miniatura e versione ridotta', str_starts_with(req('GET', "$U/t/{$ids[0]}")['h']['content-type'] ?? '', 'image/') && str_starts_with(req('GET', "$U/i/{$ids[0]}?w=480")['h']['content-type'] ?? '', 'image/'));
  check('304 con lo stesso ETag', req('GET', "$U/i/{$ids[0]}", ['headers' => ['If-None-Match: ' . ($r['h']['etag'] ?? '')]])['code'] === 304);
  $o = req('GET', "$U/o"); $gi = @getimagesizefromstring($o['body']);
  check('anteprima: JPEG', $o['code'] === 200 && ($gi['mime'] ?? '') === 'image/jpeg' && max($gi[0], $gi[1]) <= 1200);
  $T2 = $mk(['private' => '1', 'dur' => '0']);
  $h2 = req('GET', "/gallery/a/$T2")['body'];
  check('con «anche le private»: tre immagini', str_contains($h2, 'Segreta') && str_contains($h2, '3 immagini'));
  check('  senza scadenza', q1("SELECT expires_at FROM album_links WHERE token=?", [$T2]) === null);
  check('gli indirizzi di un link non valgono per un altro', req('GET', "/gallery/a/$T2/i/{$ids[0]}")['code'] === 404);
  preg_match('~/i/([A-Za-z0-9_-]{12})\?v=[^"]*" data-title="Segreta"~', $h2, $m);
  check('  la privata si vede solo dal link che la comprende', !empty($m[1]) && req('GET', "/gallery/a/$T2/i/{$m[1]}")['code'] === 200 && req('GET', "$U/i/{$m[1]}")['code'] === 404 && req('GET', "/gallery/i/$P")['code'] === 404);
  check('un codice permanente non vale come indirizzo', req('GET', "$U/i/" . str_pad($A, 12, 'A'))['code'] === 404);

  // --- ZIP
  $r = req('GET', "$U/zip"); $zf = "$TMP/album.zip"; file_put_contents($zf, $r['body']);
  check('ZIP: 200, lunghezza dichiarata esatta', $r['code'] === 200 && (int) ($r['h']['content-length'] ?? 0) === strlen($r['body']) && str_contains($r['h']['content-disposition'] ?? '', 'Vacanze.zip'));
  $z = new ZipArchive(); $okz = $z->open($zf, ZipArchive::CHECKCONS) === true; $names = []; $sums = [];
  for ($i = 0; $okz && $i < $z->numFiles; $i++) { $names[] = $z->getNameIndex($i); $sums[] = sha1((string) $z->getFromIndex($i)); }
  $want = [sha1_file("$WWW/uploads/" . row($A)['filename']), sha1_file("$WWW/uploads/" . row($B)['filename'])]; sort($want); $got = $sums; sort($got);
  check('  si apre, contiene i due originali identici', $okz && $got === $want, json_encode($names));
  check('  nomi leggibili, accenti compresi, senza caratteri vietati né codici', in_array('001 - Tetti è così.png', $names, true) && in_array('002 - Molo sera 1.jpg', $names, true), json_encode($names, JSON_UNESCAPED_UNICODE));
  exec('unzip -t ' . escapeshellarg($zf) . ' 2>&1', $uo, $rc); if ($rc !== 127) check('  «unzip -t» non trova errori', $rc === 0, implode(' ', array_slice($uo, -2)));
  $T3 = $mk(['zip' => '0']);
  check('link senza ZIP: niente pulsante, 404', !str_contains(req('GET', "/gallery/a/$T3")['body'], '/zip') && req('GET', "/gallery/a/$T3/zip")['code'] === 404);

  // --- password
  $W = $mk(['password' => 'pesce-lesso 7']); $V = "/gallery/a/$W";
  $r = req('GET', $V);
  check('con password: la pagina la chiede e non dice di che album si tratta', $r['code'] === 200 && str_contains($r['body'], 'type="password"') && !str_contains($r['body'], 'Vacanze') && !str_contains($r['body'], 'Tetti') && !str_contains($r['body'], 'og:image'));
  $l = db_bench()->query("SELECT * FROM album_links WHERE token=" . db_bench()->quote($W))->fetch();
  $id = substr(strtr(base64_encode(hash_hmac('sha256', $A, $l['secret'], true)), '+/', '-_'), 0, 12);
  check('  immagini, miniature, anteprima e ZIP chiusi: 403', array_unique(array_map(fn($p) => req('GET', "$V$p")['code'], ["/i/$id", "/t/$id", '/o', '/zip'])) === [403]);
  check('  la password è conservata solo cifrata', !str_contains(json_encode($l), 'pesce') && password_verify('pesce-lesso 7', $l['password']));
  $r = req('POST', $V, ['post' => ['password' => 'sbagliata']]);
  check('  sbagliata: 403, nessun cookie', $r['code'] === 403 && !isset($r['h']['set-cookie']) && str_contains($r['body'], 'sbagliata'));
  $r = req('POST', $V, ['post' => ['password' => 'pesce-lesso 7']]); $ck = explode(';', $r['h']['set-cookie'] ?? '')[0];
  check('  giusta: 303 e cookie limitato a questo album', $r['code'] === 303 && preg_match('~path=' . preg_quote($V, '~') . '(;|$)~i', $r['h']['set-cookie'] ?? '') && stripos($r['h']['set-cookie'], 'httponly') !== false);
  check('  con il cookie si vede tutto', str_contains(req('GET', $V, ['headers' => ["Cookie: $ck"]])['body'], 'Tetti') && req('GET', "$V/i/$id", ['headers' => ["Cookie: $ck"]])['code'] === 200 && req('GET', "$V/zip", ['headers' => ["Cookie: $ck"]])['code'] === 200);
  $e = time() + 1000; while (!preg_match('~^\d*e\d~', $es = hash_hmac('sha256', "accesso|$e|{$l['password']}", $l['secret']))) $e++;
  check('  firma che sembra un esponente (3e5…): il cookie vale lo stesso', req('GET', "$V/i/$id", ['headers' => ['Cookie: ga_' . substr(hash('sha256', $W), 0, 16) . "=$e.$es"]])['code'] === 200, "$e.$es");
  [$cn, $cv] = explode('=', $ck, 2); [$exp, $sig] = explode('.', urldecode($cv), 2);
  check('  cookie ritoccato o scaduto: chiuso', req('GET', "$V/i/$id", ['headers' => ["Cookie: $cn=" . ($exp + 9999) . ".$sig"]])['code'] === 403 && req('GET', "$V/i/$id", ['headers' => ["Cookie: $cn=1.$sig"]])['code'] === 403
    && req('GET', "$V/i/$id", ['headers' => ["Cookie: {$cn}[]=x"]])['code'] === 403);
  for ($i = 0; $i < 10; $i++) $r = req('POST', $V, ['post' => ['password' => "no$i"]]);
  $r2 = req('POST', $V, ['post' => ['password' => 'pesce-lesso 7']]);
  check('  dopo 10 errori: 429 anche con quella giusta', $r['code'] === 403 && $r2['code'] === 429 && isset($r2['h']['retry-after']), "{$r['code']} {$r2['code']}");
  check('  chi era già entrato continua', req('GET', "$V/i/$id", ['headers' => ["Cookie: $ck"]])['code'] === 200);
  db_bench()->prepare("UPDATE album_links SET tries_since=? WHERE token=?")->execute([time() - 901, $W]);
  check('  dopo un quarto d\'ora si riprova', req('POST', $V, ['post' => ['password' => 'pesce-lesso 7']])['code'] === 303);
  check('password oltre 72 caratteri: rifiutata, non troncata', (function () use ($mk, $W) { return $mk(['password' => str_repeat('a', 73)]) === $W; })());
  check('parametri ostili: nessun errore 500', !array_filter(["/gallery/album.php?k[]=1", "$U?p[]=1", "$U?p=-5", "$U?m=xx", "/gallery/page.php?c[]=1", "$U/i/{$ids[0]}?w[]=3"], fn($p) => req('GET', $p)['code'] >= 500) && req('POST', $V, ['post' => ['password[]' => 'x']])['code'] === 403);

  // --- l'album cambia, il link segue
  $Y = $up('ac5', ['w' => 700, 'title' => 'Arrivata dopo']);
  check('un\'immagine aggiunta si vede subito', str_contains(req('GET', $U)['body'], 'Arrivata dopo'));
  admin_post(['act' => 'delete', 'short' => $Y, 'in_use_ok' => '1']);
  check('  nel cestino: sparisce', !str_contains(req('GET', $U)['body'], 'Arrivata dopo'));
  admin_post(['act' => 'album_rename', 'from' => 'Vacanze', 'to' => 'Vacanze 2026']);
  check('album rinominato: il link vale ancora, col nome nuovo', str_contains(req('GET', $U)['body'], 'Vacanze 2026'));
  admin_post(['act' => 'album_rename', 'from' => 'Vacanze 2026', 'to' => 'Altro album']);
  check('album unito a un altro: i suoi link si revocano, non mostrano l\'altro', req('GET', $U)['code'] === 404 && req('GET', "$U/i/{$ids[0]}")['code'] === 404 && req('GET', "/gallery/a/$T2")['code'] === 404);

  // --- scadenza e revoca
  admin_post(['act' => 'album_share', 'name' => 'Altro album', 'dur' => '86400', 'zip' => '1'], 'album'); $T4 = (string) q1("SELECT token FROM album_links ORDER BY rowid DESC LIMIT 1"); $U4 = "/gallery/a/$T4";
  preg_match('~/i/([A-Za-z0-9_-]{12})~', req('GET', $U4)['body'], $m); $id4 = $m[1] ?? '';
  db_bench()->prepare("UPDATE album_links SET expires_at=? WHERE token=?")->execute([time() + 50, $T4]);
  check('vicino alla scadenza la memoria del browser si accorcia', preg_match('~max-age=(\d+)~', req('GET', "$U4/i/$id4")['h']['cache-control'] ?? '', $mm) && $mm[1] <= 50);
  db_bench()->prepare("UPDATE album_links SET expires_at=? WHERE token=?")->execute([time() - 1, $T4]);
  check('scaduto: 410 per pagina, immagini e ZIP', array_unique(array_map(fn($p) => req('GET', "$U4$p")['code'], ['', "/i/$id4", "/t/$id4", '/o', '/zip'])) === [410]);
  check('link sconosciuto: 404', req('GET', '/gallery/a/' . str_repeat('A', 22))['code'] === 404);
  admin_post(['act' => 'album_share', 'name' => 'Altro album', 'dur' => '0'], 'album'); $T5 = (string) q1("SELECT token FROM album_links ORDER BY rowid DESC LIMIT 1");
  $v = browser_get('/gallery/admin/index.php?v=link')['body'];
  check('vista Link: attivi, scaduti e revocati', str_contains($v, $T5) && str_contains($v, $T4) && str_contains($v, 'revocato') && str_contains($v, 'scaduto'));
  admin_post(['act' => 'album_unshare', 'token' => $T5], 'link');
  check('revocato dal pannello: 404', req('GET', "/gallery/a/$T5")['code'] === 404);
  db_bench()->prepare("UPDATE album_links SET expires_at=? WHERE token=?")->execute([time() - 31 * 86400, $T4]); browser_get('/gallery/admin/index.php');
  check('scaduto da oltre 30 giorni: tolto dall\'elenco; gli altri restano', !q1("SELECT 1 FROM album_links WHERE token=?", [$T4]) && q1("SELECT 1 FROM album_links WHERE token=?", [$T5]));

  // --- pagina di un'immagine
  check('pagina pubblica: spenta finché non la si accende', req('GET', "/gallery/p/$A")['code'] === 404 && req('GET', "/gallery/p/$A.jpg")['code'] === 404 && !str_contains(req('GET', "/gallery/p/$A")['body'], 'Molo'));
  $r = browser_post_json('/gallery/admin/index.php', ['csrf' => csrf(), 'act' => 'page', 'short' => $A, 'on' => '1']);
  check('  accesa dalla scheda, che mostra il link', ($r['json']['ok'] ?? false) && str_contains($r['json']['sheet'] ?? '', "/gallery/p/$A"), substr($r['body'], 0, 150));
  $r = req('GET', "/gallery/p/$A"); $h = $r['body'];
  check('  200 senza password: titolo e testo, con gli apici neutralizzati', $r['code'] === 200 && str_contains($h, 'Molo: &quot;sera&quot;') && str_contains($h, 'Il molo al tramonto') && !str_contains($h, '/admin'));
  check('  anteprima: og:title, og:description, og:image con misure', str_contains($h, 'og:title') && str_contains($h, 'property="og:description" content="Il molo al tramonto"') && preg_match('~og:image" content="[^"]*/p/' . preg_quote($A, '~') . '\.jpg~', $h) && str_contains($h, 'og:image:width" content="900"') && str_contains($h, 'summary_large_image'));
  check('  non dice in quale album sta', !str_contains($h, 'Altro album'));
  $o = req('GET', "/gallery/p/$A.jpg"); check('  /p/CODICE.jpg: JPEG', $o['code'] === 200 && (@getimagesizefromstring($o['body'])['mime'] ?? '') === 'image/jpeg');
  [, $j] = upload_json(make_img('trasp', 1600, 900, 'png'), 'image/png', ['title' => 'Trasparente']); $Q = $j['id'];
  $png = imagecreatetruecolor(1600, 900); imagesavealpha($png, true); imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127)); imagepng($png, "$WWW/uploads/" . row($Q)['filename']);
  admin_post(['act' => 'page', 'short' => $Q, 'on' => '1']); $im = @imagecreatefromstring(req('GET', "/gallery/p/$Q.jpg")['body']);
  check('  trasparenza su fondo bianco, 1200 px di lato', $im && imagesx($im) === 1200 && (imagecolorat($im, 600, 300) & 0xFFFFFF) === 0xFFFFFF);
  $pv = "$WWW/thumbs/" . row($A)['filename'] . '.og.jpg'; $had = is_file($pv);
  admin_post(['act' => 'delete', 'short' => $A, 'in_use_ok' => '1']); $c1 = req('GET', "/gallery/p/$A")['code'];
  admin_post(['act' => 'purge', 'short' => $A, 'in_use_ok' => '1']); clearstatcache();
  check('  nel cestino: 404; eliminata: sparisce anche l\'anteprima', $c1 === 404 && $had && !is_file($pv));
  admin_post(['act' => 'private', 'short' => $Q, 'on' => '1', 'in_use_ok' => '1']); $c1 = req('GET', "/gallery/p/$Q")['code']; admin_post(['act' => 'page', 'short' => $Q, 'on' => '1']); $on = (int) row($Q)['public_page'];
  admin_post(['act' => 'private', 'short' => $Q, 'on' => '0']);
  check('  resa privata: 404, non si può accendere, non torna da sola', $c1 === 404 && $on === 0 && req('GET', "/gallery/p/$Q")['code'] === 404);

  // --- statistiche
  $own = ['esempio.test'];
  $ln = fn($ref, $u = '-') => stats_parse_line(trim(alog(1, '10:00:00', '/gallery/i/AAAAAAA', 200, $ref, UA_FF, $u)), $own);
  check('statistiche: vista dalla pagina pubblica = in uso; dal pannello e per te = interno', ($ln('https://esempio.test/gallery/p/AAAAAAA')[2] ?? '') === 'pagina'
    && ($ln('https://esempio.test/gallery/')[2] ?? '') === 'interno' && ($ln('https://esempio.test/gallery/p/AAAAAAA', 'admin')[2] ?? '') === 'interno');
});

/* ======================================================================= */
group("Token dell'API con permessi", function () use ($C, $WWW) {
  $new = function (string $name, array $scopes, string $dur = '0'): array {
    $r = admin_post(['act' => 'token_new', 'name' => $name, 'dur' => $dur] + ids_fields($scopes, 'scope'), 'strumenti');
    $r = browser_get('/gallery/admin/index.php?v=strumenti');
    preg_match('~<code class="sharelink">(gal_[A-Za-z0-9_-]{32})</code>~', $r['body'], $m);
    return [$m[1] ?? '', (int) q1("SELECT MAX(id) FROM api_tokens")];
  };
  $api = function (string $tok, string $method, string $path, ?array $post = null): array {
    $r = req($method, '/gallery/api/' . $path, ['headers' => ["X-Api-Token: $tok"]] + ($post !== null ? ['post' => $post] : []));
    $r['json'] = json_decode($r['body'], true); return $r;
  };
  $send = fn(string $tok, string $f, array $x = []) => $api($tok, 'POST', 'upload.php', ['img' => new CURLFile($f, 'image/png', 'a.png')] + $x);
  $n = fn() => (int) q1("SELECT COUNT(*) FROM api_tokens WHERE id > 0");

  // --- creazione
  $n0 = $n();
  [$up, $upId] = $new('Solo <b>caricare</b>', ['upload']);
  $v = browser_get('/gallery/admin/index.php?v=strumenti')['body'];
  check('creato dal pannello e mostrato una volta sola', $up !== '' && !str_contains($v, $up) && str_contains($v, 'Solo &lt;b&gt;caricare') && str_contains($v, '…' . substr($up, -4)));
  $l = db_bench()->query("SELECT * FROM api_tokens WHERE id=$upId")->fetch();
  check("  nel database c'è solo l'impronta", $l['hash'] === hash('sha256', $up) && !str_contains(json_encode($l), substr($up, 0, 20)));
  $n1 = $n(); $new('', ['upload']); $new('x', []); $new('x', ['private']); $new('x', ['inventato']); $new('x', ['upload'], '5');
  check('senza nome, senza permessi, permesso inventato, durata non ammessa: niente token', $n1 === $n0 + 1 && $n() === $n1);
  check('senza CSRF: 419', browser_post('/gallery/admin/index.php', ['act' => 'token_new', 'name' => 'x', 'scope[0]' => 'upload', 'dur' => '0'])['code'] === 419 && $n() === $n1);
  [$rd, $rdId] = $new('Lettura', ['read'], '2592000'); [$ed] = $new('Modifica', ['edit']); [$sh] = $new('Condivide', ['share']);
  [$all] = $new('Tutto', ['upload', 'read', 'edit', 'share', 'private']); [$upr] = $new('Legge le private', ['read', 'private']);
  check('modificare e condividere comprendono leggere', q1("SELECT scopes FROM api_tokens WHERE hash=?", [hash('sha256', $ed)]) === 'read,edit' && q1("SELECT scopes FROM api_tokens WHERE hash=?", [hash('sha256', $sh)]) === 'read,share');

  // --- solo caricare
  $f = make_img('tok1', 333, 222, 'png');
  $r = $send($up, $f, ['title' => 'Da token', 'folder' => 'Token']); $A = $r['json']['id'] ?? '';
  check('caricare: 200, con la chiave per cancellarla', $r['code'] === 200 && $A !== '' && isset($r['json']['delete']), substr($r['body'], 0, 120));
  $r = $send($up, $f);
  check('  la stessa di nuovo: il link sì, la chiave di cancellazione no', ($r['json']['duplicate'] ?? false) && ($r['json']['id'] ?? '') === $A && isset($r['json']['url']) && !isset($r['json']['delete']));
  check('  il token principale la riceve ancora', isset($send($C['token'], $f)['json']['delete']));
  $deny = fn(array $r, string $s) => $r['code'] === 403 && ($r['json']['scope'] ?? '') === $s && !isset($r['json']['image']);
  check('  non legge, non modifica, non condivide: 403 con il permesso che manca', $deny($api($up, 'GET', 'images.php'), 'read') && $deny($api($up, 'GET', "image.php?c=$A"), 'read')
    && $deny($api($up, 'POST', "image.php?c=$A", ['action' => 'update', 'title' => 'no']), 'read') && $deny($api($up, 'DELETE', "image.php?c=$A"), 'read') && row($A)['title'] === 'Da token' && row($A)['deleted_at'] === null);

  // --- private e cestino
  $r = $send($up, $pf = make_img('tok2', 334, 222, 'png'), ['title' => 'Riservatissima', 'private' => '1']); $P = $r['json']['id'] ?? '';
  check('caricare come privata si può', $r['code'] === 200 && (int) row($P)['private'] === 1);
  $r = $send($up, $pf);
  check('  doppione di una privata: né titolo né indirizzi né chiave', $r['code'] === 200 && ($r['json']['id'] ?? '') === $P && !array_intersect(['url', 'title', 'folder', 'delete'], array_keys($r['json'])), $r['body']);
  $T = $send($up, make_img('tok3', 335, 222, 'png'), ['title' => 'Cestinata'])['json']['id']; $api($all, 'DELETE', "image.php?c=$T");
  $ids = fn(string $tok, string $q = '') => array_column($api($tok, 'GET', "images.php?per=100&$q")['json']['images'] ?? [], 'id');
  check('leggere: le pubbliche sì, private e cestino no', in_array($A, $ids($rd, 'folder=Token'), true) && !in_array($P, $ids($rd, 'q=Riservatissima'), true) && $api($rd, 'GET', "image.php?c=$P")['code'] === 404
    && $api($rd, 'GET', "image.php?c=$T")['code'] === 404 && $deny($api($rd, 'GET', 'images.php?private=1'), 'private') && $deny($api($rd, 'GET', 'images.php?trash=1'), 'edit'));
  check('  il totale non conta le private', $api($rd, 'GET', 'images.php')['json']['total'] === (int) q1("SELECT COUNT(*) FROM images WHERE private=0 AND deleted_at IS NULL"));
  $r = $api($rd, 'GET', "image.php?c=$A");
  check('  il dettaglio non dà chiavi di cancellazione né link a scadenza', $r['code'] === 200 && !isset($r['json']['image']['delete']) && !isset($r['json']['image']['shares']) && isset($r['json']['image']['usage']));
  check('leggere + private: le vede', in_array($P, $ids($upr, 'q=Riservatissima'), true) && in_array($P, $ids($upr, 'private=1'), true) && $api($upr, 'GET', "image.php?c=$P")['code'] === 200);

  // --- presentarsi (?what=info), per l'app
  $i = $api($up, 'GET', 'images.php?what=info')['json'];
  check('info: chi è, permessi e limiti; con il solo caricare niente album né etichette', ($i['app'] ?? '') === 'gallery' && $i['version'] === GALLERY_VERSION && $i['token'] === ['name' => 'Solo <b>caricare</b>', 'scopes' => ['upload'], 'expires_at' => null]
    && $i['limits']['bytes'] === 20971520 && in_array('image/webp', $i['limits']['types'], true) && !isset($i['albums']) && !isset($i['tags']), json_encode($i));
  check('  info: l\'ultima versione dell\'app per Android e dove si scarica', ($i['android'] ?? null) === ['version' => ANDROID_APP_VERSION, 'url' => ANDROID_APP_URL] && str_starts_with(ANDROID_APP_URL, 'https://'));
  $send($up, make_img('tok4', 336, 222, 'png'), ['folder' => 'Album segreto', 'private' => '1']);
  $al = fn(string $tok) => array_column($api($tok, 'GET', 'images.php?what=info')['json']['albums'] ?? [], 'n', 'name');
  check('  leggere: gli album, ma non il nome di uno tutto privato', isset($al($rd)['Token']) && !isset($al($rd)['Album segreto']) && ($al($all)['Album segreto'] ?? 0) === 1 && strtotime($api($rd, 'GET', 'images.php?what=info')['json']['token']['expires_at']) > time());
  check('  senza token: 401; POST: 405', $api('', 'GET', 'images.php?what=info')['code'] === 401 && $api($up, 'POST', 'images.php?what=info', ['x' => '1'])['code'] === 405);
  admin_post(['act' => 'token_new', 'name' => 'Telefono', 'dur' => '0'] + ids_fields(['upload', 'read', 'edit', 'share', 'private'], 'scope'), 'strumenti');
  $v = browser_get('/gallery/admin/index.php?v=strumenti')['body']; preg_match('~href="intent://collega\?u=([^"&]+)&amp;t=(gal_[\w-]{32})#Intent;scheme=gallery-app;package=io\.github\.indr1dc0ld\.gallery;end"~', $v, $m);
  check('  collegare il telefono: il collegamento porta indirizzo e un token che funziona, una volta sola', rawurldecode($m[1] ?? '') . '/' === $C['base'] . '/gallery/' && count($api($m[2] ?? '', 'GET', 'images.php?what=info')['json']['token']['scopes'] ?? []) === 5
    && str_contains($v, 'Collega questo telefono') && !str_contains(browser_get('/gallery/admin/index.php?v=strumenti')['body'], 'intent://collega'), $m[0] ?? 'manca');

  // --- il file (file=1), per l'app: gli stessi permessi del dettaglio
  $F = $send($all, make_img('tok5', 1100, 420, 'png'), ['title' => 'Larga', 'folder' => 'Token'])['json']['id'];
  $get = fn(string $tok, string $c, string $x = '') => $api($tok, 'GET', "image.php?c=$c&file=1$x"); $disk = fn(string $c) => file_get_contents("$WWW/uploads/" . row($c)['filename']);
  $kind = fn(array $r) => $r['code'] === 200 ? (getimagesizefromstring($r['body']) ?: [0, 0, 'mime' => '?']) : [0, 0, 'mime' => $r['code']];
  check('file: originale, versione ridotta e miniatura', $get($rd, $F)['body'] === $disk($F) && ($k = $kind($get($rd, $F, '&w=600')))[0] === 640 && $k['mime'] === 'image/webp' && $kind($get($rd, $F, '&thumb=1'))[0] === 320);
  check('  privata: solo con il permesso; per gli altri non esiste', $get($upr, $P)['body'] === $disk($P) && $kind($get($upr, $P, '&thumb=1'))[0] > 0 && $get($rd, $P)['code'] === 404 && $get($rd, $P, '&thumb=1')['code'] === 404);
  check('  nel cestino: solo a chi può modificare', $get($all, $T)['body'] === $disk($T) && $get($rd, $T)['code'] === 404);
  check('  senza leggere: 403; senza token: 401', $deny($get($up, $F), 'read') && $get('', $F)['code'] === 401);
  check('  non conta come immagine in uso', stats_parse_line(trim(alog(1, '10:00:00', "/gallery/api/image.php?c=$F&file=1", 200, '-', UA_FF)), ['esempio.test']) === null);
  $v0 = $api($rd, 'GET', "image.php?c=$F")['json']['image']['version'] ?? ''; db_bench()->prepare("UPDATE images SET filename=replace(filename, '.png', '.r1766650000.png') WHERE short=?")->execute([$F]);
  $v1 = $api($rd, 'GET', "images.php?q=id:$F")['json']['images'][0]['version'] ?? ''; db_bench()->prepare("UPDATE images SET filename=replace(filename, '.r1766650000', '') WHERE short=?")->execute([$F]);
  check('  la versione cambia se il file viene sostituito', $v0 !== '' && $v1 !== $v0 && str_contains($v1, '1766650000'), "$v0 / $v1");

  $st = db_bench()->prepare("SELECT short FROM images WHERE folder='Token' AND deleted_at IS NULL AND private=0 ORDER BY id DESC"); $st->execute(); $want = $st->fetchAll(PDO::FETCH_COLUMN);
  db_bench()->exec("UPDATE images SET created_at=1766650000 WHERE folder='Token'"); $seen = [];
  for ($n = 1; $n <= count($want); $n++) $seen[] = $api($rd, 'GET', "images.php?folder=Token&per=1&page=$n")['json']['images'][0]['id'] ?? '';
  check('elenco: a parità di data le pagine non saltano e non ripetono', count($want) > 1 && $seen === $want, implode(' ', $seen) . ' / ' . implode(' ', $want));

  // --- modificare
  $r = $api($ed, 'POST', "image.php?c=$A", ['action' => 'update', 'title' => 'Cambiato']);
  check('modificare: titolo cambiato', $r['code'] === 200 && row($A)['title'] === 'Cambiato' && isset($r['json']['image']['delete']));
  $r = $api($ed, 'POST', "image.php?c=$A", ['action' => 'update', 'title' => 'Ancora', 'private' => '1']);
  check('  non tocca lo stato di privata, e non lascia a metà', $deny($r, 'private') && row($A)['title'] === 'Cambiato' && (int) row($A)['private'] === 0 && $api($ed, 'POST', "image.php?c=$P", ['action' => 'update', 'private' => '0'])['code'] === 404 && (int) row($P)['private'] === 1);
  check('  cestina, vede il cestino, ripristina; non carica e non condivide', $api($ed, 'DELETE', "image.php?c=$A")['code'] === 200 && in_array($A, $ids($ed, 'trash=1'), true)
    && $api($ed, 'POST', "image.php?c=$A", ['action' => 'restore'])['code'] === 200 && row($A)['deleted_at'] === null && $deny($send($ed, $f), 'upload') && $deny($api($ed, 'POST', "image.php?c=$A", ['action' => 'share']), 'share'));

  // --- condividere
  $r = $api($sh, 'POST', "image.php?c=$A", ['action' => 'share', 'seconds' => '3600']); $st = $r['json']['share']['token'] ?? '';
  check('condividere: crea, vede e revoca; non modifica', $r['code'] === 201 && in_array($st, array_column($api($sh, 'GET', "image.php?c=$A")['json']['image']['shares'] ?? [], 'token'), true)
    && $deny($api($sh, 'POST', "image.php?c=$A", ['action' => 'update', 'title' => 'x']), 'edit') && $deny($api($sh, 'DELETE', "image.php?c=$A"), 'edit') && $api($sh, 'POST', "image.php?c=$P", ['action' => 'share'])['code'] === 404
    && $api($sh, 'POST', "image.php?c=$A", ['action' => 'unshare', 'token' => $st])['code'] === 200);

  // --- uso, scadenza, revoca
  check('ultimo uso segnato, anche per quello principale', abs(time() - (int) q1("SELECT last_used_at FROM api_tokens WHERE id=?", [$rdId])) < 120 && abs(time() - (int) q1("SELECT last_used_at FROM api_tokens WHERE id=0")) < 120);
  db_bench()->exec("UPDATE api_tokens SET expires_at=" . (time() - 1) . " WHERE id=$rdId"); $r = $api($rd, 'GET', 'images.php');
  check('scaduto: 401, e lo dice', $r['code'] === 401 && str_contains($r['json']['error'], 'scaduto'));
  admin_post(['act' => 'token_revoke', 'id' => (string) $upId], 'strumenti'); $r = $send($up, $f);
  check('revocato: 401; gli altri continuano', $r['code'] === 401 && str_contains($r['json']['error'], 'revocato') && $api($all, 'GET', 'images.php')['code'] === 200);
  admin_post(['act' => 'token_revoke', 'id' => '0'], 'strumenti'); $r = browser_get('/gallery/admin/index.php?v=strumenti');
  check('la riga del token principale non è un token: non si revoca, non apre niente', str_contains($r['body'], 'non trovato') && $api('secret.php', 'GET', 'images.php')['code'] === 401);
  db_bench()->exec("UPDATE api_tokens SET revoked_at=" . (time() - 31 * 86400) . " WHERE id=$upId"); browser_get('/gallery/admin/index.php');
  check('revocato da oltre 30 giorni: tolto; resta la riga dell\'ultimo uso', !q1("SELECT 1 FROM api_tokens WHERE id=?", [$upId]) && q1("SELECT 1 FROM api_tokens WHERE id=0"));

  // --- senza token principale
  $sec = file_get_contents("$WWW/secret.php"); file_put_contents("$WWW/secret.php", str_replace($C['token'], '', $sec));
  check('senza API_TOKEN i token del pannello funzionano, il vecchio no', $api($all, 'GET', 'images.php')['code'] === 200 && $api($C['token'], 'GET', 'images.php')['code'] === 401 && $api('', 'GET', 'images.php')['code'] === 401);
  db_bench()->exec("UPDATE api_tokens SET revoked_at=" . time() . " WHERE id > 0 AND revoked_at IS NULL");
  check('  nessun token attivo: 503, e il pannello permette di crearne', $api($all, 'GET', 'images.php')['code'] === 401 && $api('x', 'GET', 'images.php')['code'] === 503 && str_contains(browser_get('/gallery/admin/index.php?v=strumenti')['body'], 'Crea il token'));
  file_put_contents("$WWW/secret.php", $sec);

  // --- piccole correzioni
  check('tempi arrotondati, non troncati', [time_left(time() + 2592000 - 5), time_left(time() + 86400 - 5), time_left(time() + 3600 - 5), time_left(time() + 172800 - 5), time_left(time() - 30), time_left(time() + 604800 - 5)]
    === ['fra 30 giorni', 'fra 24 ore', 'fra 1 ora', 'fra 2 giorni', 'da 1 min', 'fra 7 giorni']);
  $v = browser_get('/gallery/admin/index.php?v=album')['body'] . browser_get('/gallery/')['body'];
  check('«1 immagine», non «1 immagini»', !preg_match('~(?<![0-9.,])1 immagini~', $v) && str_contains($v, '1 immagine'));
});

/* ======================================================================= */
group('Integrità degli originali', function () use ($C, $WWW, $TMP) {
  $up = function (string $n, int $w) { [, $j] = upload_json(make_img($n, $w, 300, 'png'), 'image/png', ['folder' => 'Integrità', 'title' => $n]); return $j['id']; };
  $run = function (string ...$a) use ($WWW): array { exec('php ' . escapeshellarg("$WWW/check_files.php") . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1', $o, $rc); clearstatcache(); return [$rc, implode("\n", $o)]; };
  $js = "$WWW/stats/files.json"; $res = fn() => json_decode((string) @file_get_contents($js), true);
  $file = fn(string $s) => "$WWW/uploads/" . row($s)['filename'];
  $panel = fn(string $v = '') => browser_get('/gallery/admin/index.php' . ($v ? "?v=$v" : ''))['body'];
  @unlink($js);
  check('mai girato: il cruscotto dice come avviarlo', str_contains($panel('cruscotto'), 'check_files.php') && !str_contains($panel(), 'file originali'));
  [$rc0] = $run('--dry-run'); check('--dry-run non scrive', !is_file($js), (string) $rc0);

  // le prove precedenti lasciano file di proposito diversi: si parte da un archivio coerente
  foreach (db_bench()->query("SELECT id, filename FROM images")->fetchAll() as $r) { $p = "$WWW/uploads/{$r['filename']}"; if (is_file($p)) db_bench()->prepare("UPDATE images SET sha256=? WHERE id=?")->execute([hash_file('sha256', $p), $r['id']]); else db_bench()->prepare("DELETE FROM images WHERE id=?")->execute([$r['id']]); }
  foreach (db_bench()->query("SELECT image_id, filename FROM image_previous")->fetchAll() as $r) { $p = "$WWW/uploads/{$r['filename']}"; if (is_file($p)) db_bench()->prepare("UPDATE image_previous SET sha256=? WHERE image_id=?")->execute([hash_file('sha256', $p), $r['image_id']]); else db_bench()->prepare("DELETE FROM image_previous WHERE image_id=?")->execute([$r['image_id']]); }
  $A = $up('int1', 501); $B = $up('int2', 502); $K = $up('int3', 503); $P = $up('int4', 504);
  admin_post(['act' => 'delete', 'short' => $K, 'in_use_ok' => '1']);
  browser_post('/gallery/admin/index.php', ['csrf' => csrf(), 'act' => 'replace', 'short' => $P, 'img' => new CURLFile(make_img('int5', 505, 300, 'png'), 'image/png', 'n.png')]);
  $prev = q1("SELECT p.filename FROM image_previous p JOIN images i ON i.id=p.image_id WHERE i.short=?", [$P]);
  $n = (int) q1("SELECT (SELECT COUNT(*) FROM images) + (SELECT COUNT(*) FROM image_previous)");
  [$rc, $out] = $run(); $j = $res();
  check('tutto a posto: esito 0, cestino e versioni precedenti compresi', $rc === 0 && ($j['files'] ?? 0) === $n && $j['problems'] === [] && $j['db'] === 'ok' && $prev, "$rc $out");
  check('  risultato leggibile dal server web, non da altri', (fileperms($js) & 0777) === 0640);
  $v = $panel('cruscotto'); check('  il cruscotto lo dice', str_contains($v, 'Tutti gli originali sono quelli caricati') && str_contains($v, "$n file"));

  // --- le copie di sicurezza: due istantanee, la piu' recente gia' rovinata
  $bk = "$TMP/copie"; foreach (['2026-01-01', '2026-01-02'] as $d) @mkdir("$bk/$d/uploads", 0700, true);
  foreach ([$A, $B, $K] as $s) copy($file($s), "$bk/2026-01-01/uploads/" . basename($file($s)));
  file_put_contents("$bk/2026-01-02/uploads/" . basename($file($A)), 'rovinata anche qui');
  $good = sha1_file($file($A)); $fa = $file($A);

  // --- danni: un byte cambiato con data e dimensione uguali, un file sparito, uno del cestino, uno precedente
  $mt = filemtime($fa); $bin = file_get_contents($fa); $bin[100] = chr(ord($bin[100]) ^ 1); file_put_contents($fa, $bin); touch($fa, $mt);
  unlink($file($B)); file_put_contents($file($K), ''); unlink("$WWW/uploads/$prev");
  file_put_contents("$WWW/uploads/estraneo.png", 'x'); touch("$WWW/uploads/estraneo.png", time() - 7200); file_put_contents("$WWW/uploads/appena.png", 'x');
  [$rc, $out] = $run('--quiet'); $j = $res(); $st = array_column($j['problems'], 'state', 'filename');
  check('danni trovati: esito 3', $rc === 3 && count($j['problems']) === 4, $out);
  check('  un solo bit cambiato: alterato', ($st[basename($fa)] ?? '') === 'alterato');
  check('  sparito: mancante; svuotato nel cestino: alterato; versione precedente: mancante', ($st[row($B)['filename']] ?? '') === 'mancante' && ($st[row($K)['filename']] ?? '') === 'alterato' && ($st[$prev] ?? '') === 'mancante' && in_array('versione precedente', array_column($j['problems'], 'what'), true));
  check('  un file estraneo è segnalato, uno appena scritto no', $j['extra'] === ['estraneo.png']);
  check('  --quiet: una riga per problema più il riepilogo, con la data', count(explode("\n", $out)) === 5 && preg_match('~^\d{4}-\d\d-\d\d \d\d:\d\d ~', $out));
  $v = $panel(); check('avviso in ogni vista del pannello', str_contains($v, '4 file originali sono mancanti o rovinati') && str_contains($panel('album'), 'mancanti o rovinati'));
  $v = $panel('cruscotto'); check('  il cruscotto elenca i file e il comando per recuperarli', str_contains($v, basename($fa)) && str_contains($v, '--restore') && !str_contains($v, 'Tutti gli originali'));
  check('  chi non ha la password non ne sa nulla', req('GET', '/gallery/check_files.php')['code'] !== 200 && req('GET', '/gallery/stats/files.json')['code'] !== 200);
  $s0 = $j['problems'][0]['since']; $j['problems'][0]['since'] = $s0 - 86400 * 3; file_put_contents($js, json_encode($j)); $run(); $j2 = $res();
  check('  al controllo dopo resta la data in cui il danno è comparso', in_array($s0 - 86400 * 3, array_column($j2['problems'], 'since'), true));

  // --- recupero
  [$rc, $out] = $run('--from', $bk);
  check('--from: dice da quale copia, senza toccare niente', $rc === 3 && str_contains($out, '2026-01-01/uploads/' . basename($fa)) && str_contains($out, 'nessuna copia integra') && !is_file($file($B)) && sha1_file($fa) !== $good, $out);
  [$rc, $out] = $run('--from', $bk, '--restore');
  check('--restore: tornano identici; senza copia integra resta segnalato', sha1_file($fa) === $good && is_file($file($B)) && hash_file('sha256', $file($K)) === row($K)['sha256'] && $rc === 3 && count($res()['problems']) === 1, $out);
  check('  il file rovinato resta accanto, niente temporanei', count(glob("$fa.rovinato-*")) === 1 && !glob("$WWW/uploads/.recupero-*") && (fileperms($fa) & 0777) === 0644);
  check('  l\'immagine si vede di nuovo', sha1(req('GET', "/gallery/i/$A")['body']) === $good);
  check('--restore senza --from, cartella inesistente: esito 1', $run('--restore')[0] === 1 && $run('--from', "$TMP/non-c-e")[0] === 1);

  // --- il pannello non resta indietro
  check('un problema risolto dopo il controllo non si mostra più', str_contains($panel(), 'mancante o rovinato') && (function () use ($P, $panel) { admin_post(['act' => 'delete', 'short' => $P, 'in_use_ok' => '1']); admin_post(['act' => 'purge', 'short' => $P, 'in_use_ok' => '1']); return !str_contains($panel(), 'mancante o rovinato'); })());
  $j = $res(); $j['checked_at'] = time() - 40 * 3600; $j['problems'] = []; file_put_contents($js, json_encode($j));
  check('controllo fermo da 40 ore: il cruscotto avvisa', str_contains($panel('cruscotto'), 'non gira da 40 ore'));
  file_put_contents($js, '{rotto'); check('risultato illeggibile: il pannello funziona', browser_get('/gallery/admin/index.php?v=cruscotto')['code'] === 200);
  foreach (['estraneo.png', 'appena.png'] as $f) @unlink("$WWW/uploads/$f"); array_map('unlink', glob("$WWW/uploads/*.rovinato-*")); @unlink($js);
  // --- token revocato
  admin_post(['act' => 'token_new', 'name' => 'Da revocare', 'scope[0]' => 'read', 'dur' => '7776000'], 'strumenti'); admin_post(['act' => 'token_revoke', 'id' => (string) q1("SELECT MAX(id) FROM api_tokens")], 'strumenti');
  check('token revocato: la data della revoca, non «scade fra»', preg_match('~Da revocare</b>.*?</tr>~s', $panel('strumenti'), $m) && str_contains($m[0], 'il ' . date('d/m/Y')) && !str_contains($m[0], 'scade'));
});

/* ======================================================================= */
group('Numero di versione', function () use ($WWW) {
  preg_match('~^## (\d+\.\d+\.\d+) — \d{4}-\d{2}-\d{2} — ~m', (string) file_get_contents("$WWW/CHANGELOG.md"), $m, PREG_OFFSET_CAPTURE);
  $first = strpos((string) file_get_contents("$WWW/CHANGELOG.md"), "\n## ") + 1;
  check('la stessa nel codice e nella prima voce del CHANGELOG', ($m[1][0] ?? '') === GALLERY_VERSION && $m[0][1] === $first, GALLERY_VERSION . ' / ' . ($m[1][0] ?? '-'));
  preg_match('~versionName = "([\d.]+)"~', (string) @file_get_contents("$WWW/app-android/app/build.gradle.kts"), $a);
  check('  quella dell\'app per Android è la stessa dei suoi sorgenti', ($a[1] ?? '') === ANDROID_APP_VERSION, ANDROID_APP_VERSION . ' / ' . ($a[1] ?? '-'));
  check('  si vede nel pannello', str_contains(browser_get('/gallery/admin/')['body'], 'Pannello admin · ' . GALLERY_VERSION) && str_contains(browser_get('/gallery/admin/?v=cruscotto')['body'], 'Gallery ' . GALLERY_VERSION));
  $out = req('GET', '/gallery/p/nonesiste')['body'] . req('GET', '/gallery/a/' . str_repeat('A', 22))['body'];
  check('  non sulle pagine aperte a tutti', $out !== '' && !str_contains($out, GALLERY_VERSION));
});

/* ======================================================================= */
group('Percorso configurabile (BASE_PATH)', function () use ($WWW, $TMP) {
  $d = "$TMP/percorso"; mkdir($d); copy("$WWW/config.sample.php", "$d/config.php"); copy("$WWW/apply_root_tasks.sh", "$d/apply_root_tasks.sh");
  $sec = fn(?string $p) => file_put_contents("$d/secret.php", '<?php return ' . var_export(['ALLOWED_HOSTS' => ['foto.test']] + ($p === null ? [] : ['BASE_PATH' => $p]), true) . ';');
  $url = function (?string $p) use ($d, $sec): string { $sec($p); return (string) shell_exec('php -d error_log=/dev/null -r ' . escapeshellarg('require $argv[1]; echo $BASE_URL;') . ' ' . escapeshellarg("$d/config.php") . ' 2>/dev/null'); };
  $got = array_map($url, [null, '/foto', 'foto/', '/a/b-c', '/', '']);
  check('assente: /gallery; barre in più o in meno non contano; «/» = dominio intero',
    $got === ['http://foto.test/gallery', 'http://foto.test/foto', 'http://foto.test/foto', 'http://foto.test/a/b-c', 'http://foto.test', 'http://foto.test'], json_encode($got));
  check('  valore non valido: resta /gallery', array_map($url, ['/a b', '/x"><i>', '/a/../b', '/a.b']) === array_fill(0, 4, 'http://foto.test/gallery'));
  $conf = function (?string $p, string $o = '') use ($d, $sec): array { $p === null ? @unlink("$d/secret.php") : $sec($p); exec('bash ' . escapeshellarg("$d/apply_root_tasks.sh") . " --print-conf $o 2>&1", $x, $rc); return [$rc, implode("\n", $x)]; };
  [$rc, $c] = $conf('/mie/foto');
  check('conf di Apache: cartella, Alias e percorso scelti', $rc === 0 && str_contains($c, "Alias /mie/foto $d\n") && str_contains($c, "<Directory $d>") && str_contains($c, 'RewriteBase /mie/foto/')
    && substr_count($c, 'm#^/mie/foto/') === 4 && str_contains($c, 'ErrorDocument 401 /mie/foto/entra.php') && substr_count($c, "-f '$d/.sessions/") === 2 && !str_contains($c, '@') && !str_contains($c, 'm#^/' . 'gallery'), $c);
  [$rc, $c] = $conf('/');
  check('  dominio intero: nessun Alias', $rc === 0 && !str_contains($c, "\nAlias") && str_contains($c, "RewriteBase /\n") && substr_count($c, 'm#^/') === 4 && str_contains($c, 'ErrorDocument 401 /entra.php'), $c);
  check('  --path alla prima installazione; se contraddice secret.php si ferma', str_contains($conf(null, '--path foto')[1], 'RewriteBase /foto/') && $conf('/foto', '--path /altro')[0] === 2 && $conf(null, "--path '/a b'")[0] === 2);
});

/* ======================================================================= */
group('Citazioni nei testi (find_refs.php)', function () use ($C, $WWW, $TMP) {
  $host = parse_url($C['base'] ?? '', PHP_URL_HOST) ? parse_url($C['base'], PHP_URL_HOST) . ':' . parse_url($C['base'], PHP_URL_PORT) : (string) ((include "$WWW/secret.php")['ALLOWED_HOSTS'][0]);
  $up = function (string $n, int $w, array $o = []) { [, $j] = upload_json(make_img($n, $w, 300, 'png'), 'image/png', ['folder' => 'Citate', 'title' => $n] + $o); return (string) $j['id']; };
  $run = function (string ...$a) use ($WWW): array { exec('php ' . escapeshellarg("$WWW/find_refs.php") . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1', $o, $rc); clearstatcache(); return [$rc, implode("\n", $o)]; };
  $js = "$WWW/stats/refs.json"; $res = fn() => json_decode((string) @file_get_contents($js), true);
  $panel = fn(string $q = '') => browser_get('/gallery/admin/index.php' . ($q ? "?$q" : ''))['body'];
  $live = fn(string $s) => q1("SELECT deleted_at IS NULL FROM images WHERE short=?", [$s]);
  @unlink($js);
  check('mai girato: il cruscotto spiega, nessun filtro «citate»', str_contains($panel('v=cruscotto'), 'find_refs.php') && !str_contains($panel(), 'uso=cit'));
  $A = $up('cit1', 601); $B = $up('cit2', 602); $K = $up('cit3', 603); $P = $up('cit4', 604); $N = $up('cit5', 605); $X = $up('cit6', 606); $D = $up('cit7', 607);

  $d = "$TMP/testi"; foreach (["$d/posts/2026", "$d/.backups", "$d/pagine"] as $x) mkdir($x, 0700, true);
  $w = fn(string $f, string $t) => file_put_contents("$d/$f", $t);
  $H = '/gallery/' === '/' ? "http://$host" : '';   // dominio tutto suo: senza host una citazione non conta
  $w('posts/2026/Uno due.md', "+++\ntitle = \"Titolo \\\"uno\\\" <b>\"\ndate = 2026-01-01\n+++\nTesto ![x](http://$host/gallery/i/$A?w=640) e ancora [link](http://$host/gallery/i/$A).\n");
  $w('posts/2026/Uno due.en.md', "+++\ntitle = 'Title one'\n+++\n<img src=\"$H/gallery/t/$A\"> <a href=\"http://$host/gallery/p/$B\">B</a>\n");
  $w('posts/bozza.md', "---\ntitle: Ancora da finire\ndraft: true\n---\n![](http://$host/gallery/i.php?w=640&amp;c=$D)\n");
  $w('posts/altri.md', "# Altri siti\nhttps://esempio.it/gallery/i/$N http://$host/altro/gallery/i/$N http://$host/gallery/a/$N\n");
  $w('.backups/vecchio.md', "http://$host/gallery/i/$N"); $w('posts/copia.md.bak', "http://$host/gallery/i/$N");
  $w('pagine/index.html', "<title>Pagina &amp; dati</title><script>var u=\"http:\\/\\/$host\\/gallery\\/i\\/$K\";</script><img src='$H/gallery/i/$P'><img src=$H/gallery/i/NonCePiu99>");
  $args = ['--name', 'Blog', '--url', 'https://esempio.it/blog/', $d];

  [$rc, $out] = $run('--dry-run', ...$args);
  check('--dry-run elenca e non scrive', $rc === 0 && !is_file($js) && str_contains($out, 'Ancora da finire (bozza)'), $out);
  [$rc, $out] = $run('--quiet', ...$args); $j = $res(); $r = $j['refs'] ?? [];
  check('citazioni trovate: Markdown, HTML, JSON, /i /t /p e i.php', $rc === 0 && count($r[$A] ?? []) === 2 && isset($r[$B], $r[$D], $r[$K], $r[$P], $r['NonCePiu99']), $out);
  check('  altri siti, altri percorsi, copie nascoste e .bak non contano', !isset($r[$N]) && count($r) === 6 && $j['sources'][0]['files'] === 5);
  check('  risultato leggibile dal server web, non da altri; niente percorsi del server', (fileperms($js) & 0777) === 0640 && !str_contains((string) file_get_contents($js), $d));
  $by = array_column($j['docs'], null, 'file');
  check('  titoli e indirizzi come li pubblica Hugo', $by['posts/2026/Uno due.md']['title'] === 'Titolo "uno" <b>' && $by['posts/2026/Uno due.md']['url'] === 'https://esempio.it/blog/posts/2026/uno-due/'
        && $by['posts/2026/Uno due.en.md']['url'] === 'https://esempio.it/blog/en/posts/2026/uno-due/' && $by['pagine/index.html'] === ['file' => 'pagine/index.html', 'source' => 'Blog', 'title' => 'Pagina & dati', 'draft' => false, 'url' => 'https://esempio.it/blog/pagine/'], json_encode($by));
  check('  la bozza è segnata e non ha indirizzo', $by['posts/bozza.md']['draft'] === true && $by['posts/bozza.md']['url'] === null);

  // --- pannello
  $v = $panel("scheda=$A");
  check('scheda: le pagine che la citano, con il collegamento e senza HTML dal titolo', str_contains($v, 'Citata in') && str_contains($v, 'href="https://esempio.it/blog/en/posts/2026/uno-due/"') && str_contains($v, 'Titolo &quot;uno&quot; &lt;b&gt;') && !str_contains($v, '"uno" <b>'));
  $v = $panel('uso=cit');
  check('filtro «citate»: solo quelle', str_contains($v, "id=\"img-$A\"") && str_contains($v, "id=\"img-$D\"") && !str_contains($v, "id=\"img-$N\""));
  admin_post(['act' => 'delete', 'short' => $A]);
  $v = $panel();
  check('cestinare un\'immagine citata, mai vista: si ferma e dice dove', (int) $live($A) === 1 && str_contains($v, 'ancora in uso') && str_contains($v, 'citata in 2 pagine'));
  admin_post(['act' => 'delete', 'short' => $N]); check('  una non citata va nel cestino senza domande', (int) $live($N) === 0);
  admin_post(['act' => 'delete', 'short' => $A, 'in_use_ok' => '1']); check('  con la conferma si può', (int) $live($A) === 0);
  db_bench()->prepare("UPDATE images SET deleted_at=? WHERE short IN (?,?)")->execute([time() - 60 * 86400, $A, $N]); $panel();
  check('cestino oltre 30 giorni: la citata non si elimina da sola, l\'altra sì', row($A) && !row($N));
  admin_post(['act' => 'private', 'short' => $P, 'on' => '1', 'in_use_ok' => '1']);
  $v = $panel('v=cruscotto');
  check('cruscotto: citate ma mancanti, nel cestino o private', preg_match('~id="citate".*?</section>~s', $v, $m) && str_contains($m[0], 'NonCePiu99') && str_contains($m[0], 'mancante') && str_contains($m[0], 'nel cestino') && str_contains($m[0], 'privata') && !str_contains($m[0], "<code>$B</code>"));
  $g = req('GET', "/gallery/api/image.php?c=$B", ['headers' => ['X-Api-Token: ' . $C['token']]]);
  check('API: cited_in con titolo e indirizzo', (json_decode($g['body'], true)['image']['cited_in'][0]['title'] ?? '') === 'Title one', substr($g['body'], 0, 300));
  $g = req('DELETE', "/gallery/api/image.php?c=$B", ['headers' => ['X-Api-Token: ' . $C['token']]]);
  check('  DELETE di una citata: 409 senza force=1', $g['code'] === 409 && (int) $live($B) === 1, "{$g['code']}");
  check('chi non ha la password non ne sa nulla', req('GET', '/gallery/find_refs.php')['code'] !== 200 && req('GET', '/gallery/stats/refs.json')['code'] !== 200);

  // --- guasti: il risultato buono resta
  $h = sha1_file($js); mkdir("$d-vuota");
  check('cartella assente, vuota, nessuna: esito 1 e il risultato resta', $run("$d-non-c-e")[0] === 1 && $run("$d-vuota")[0] === 1 && $run()[0] === 1 && $run($d, "$d-vuota")[0] === 1 && sha1_file($js) === $h);
  $j['checked_at'] = time() - 40 * 3600; file_put_contents($js, json_encode($j));
  check('ricerca ferma da 40 ore: il cruscotto avvisa', str_contains($panel('v=cruscotto'), 'è ferma da 40 ore'));
  file_put_contents($js, '{rotto'); check('risultato illeggibile: il pannello funziona', browser_get('/gallery/admin/index.php?v=cruscotto')['code'] === 200 && str_contains($panel(), 'id="img-'));
  @unlink($js);
});

/* ======================================================================= */
group('Accesso con passkey', function () use ($C, $WWW) {
  $origin = $C['base']; $rp = parse_url($origin, PHP_URL_HOST); $dir = dirname($C['db']) . '/.sessions'; $jars = [];
  $u = fn(string $b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
  $d = fn(string $s) => base64_decode(strtr($s, '-_', '+/'));
  // un browser con i suoi cookie; $basic: credenziali, o null
  $go = function (string $jar, string $path, ?array $post = null, ?string $basic = null, array $cookies = [], array $h = []) use (&$jars, $C): array {
    $jars[$jar] = $cookies + ($jars[$jar] ?? []);
    if ($jars[$jar]) $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($jars[$jar]), $jars[$jar]));
    $ch = curl_init($C['base'] . $path); $set = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $h, CURLOPT_USERAGENT => UA_FF,
      CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$set) { $set[] = trim($l); return strlen($l); }]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    if ($basic !== null) curl_setopt($ch, CURLOPT_USERPWD, $basic);
    $body = (string) curl_exec($ch); $all = implode("\n", $set);
    preg_match_all('~^Set-Cookie: ([^=]+)=([^;]*)(.*)$~mi', $all, $m, PREG_SET_ORDER);
    foreach ($m as [, $k, $v, $rest]) if ($v === '' || $v === 'deleted') unset($jars[$jar][$k]); else $jars[$jar][$k] = $v;
    return ['code' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $body, 'h' => $all, 'json' => json_decode($body, true)];
  };
  $good = $C['user'] . ':' . $C['pass']; $acc = '/gallery/admin/index.php?v=accessi';
  $csrf = fn(array $r) => preg_match('~name="csrf" value="([0-9a-f]{64})"~', $r['body'], $m) ? $m[1] : '';
  $basic = fn(array $r) => (bool) preg_match('~^www-authenticate: basic~mi', $r['h']);
  // dispositivo finto: chiave EC P-256 (o RSA), firma come un autenticatore vero
  $device = fn(array $o = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) => ['key' => openssl_pkey_new($o), 'id' => random_bytes(32), 'n' => 0];
  $client = fn(string $type, string $c, array $x = []) => json_encode($x + ['type' => $type, 'challenge' => $c, 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
  $adata = fn(array $k, int $flags, string $host, string $tail = '') => hash('sha256', $host, true) . chr($flags) . pack('N', $k['n']) . $tail;
  $new = function (array $k, string $c, array $x = [], int $flags = 0x45, ?string $host = null) use ($u, $client, $adata, $rp): array {
    $spki = base64_decode(preg_replace('~-----.*?-----|\s~', '', openssl_pkey_get_details($k['key'])['key']));
    return ['action' => 'register', 'id' => $u($k['id']), 'client' => $u($client('webauthn.create', $c, $x)), 'key' => $u($spki),
            'auth' => $u($adata($k, $flags, $host ?? $rp, str_repeat("\0", 16) . pack('n', strlen($k['id'])) . $k['id'] . "\xa0"))];
  };
  $sign = function (array &$k, string $c, array $x = [], int $flags = 0x05, ?string $host = null, int $step = 1) use ($u, $client, $adata, $rp): array {
    $k['n'] += $step; $cl = $client('webauthn.get', $c, $x); $a = $adata($k, $flags, $host ?? $rp);
    openssl_sign($a . hash('sha256', $cl, true), $sig, $k['key'], OPENSSL_ALGO_SHA256);
    return ['action' => 'login', 'id' => $u($k['id']), 'client' => $u($cl), 'auth' => $u($a), 'sig' => $u($sig)];
  };
  $ask = fn(string $jar) => $go($jar, '/gallery/entra.php', ['action' => 'options'])['json']['options'] ?? [];
  $unblock = fn() => db_bench()->exec("DELETE FROM access_log WHERE ok = 0");

  // --- prima della prima passkey: tutto come prima
  $r = $go('n', '/gallery/admin/');
  check('senza passkey: 401 con la finestra della password, come sempre', $r['code'] === 401 && $basic($r) && !is_file("$dir/attive"));
  $r = $go('n', '/gallery/entra.php');
  check('  pagina d\'ingresso aperta, solo con «Usa la password»', $r['code'] === 200 && str_contains($r['body'], 'Usa la password') && !str_contains($r['body'], 'data-passkey="login"'));
  $r = $go('p', $acc, null, $good);
  check('pannello, Accessi: prima si conferma la password', $r['code'] === 200 && str_contains($r['body'], '/password.php?next=') && !str_contains($r['body'], 'data-passkey="register"'));
  $t = $csrf($go('p', '/gallery/', null, $good));
  $r = $go('p', '/gallery/admin/passkey.php', ['action' => 'options', 'csrf' => $t], $good);
  check('  senza conferma non si aggiunge nulla: 403', $r['code'] === 403 && ($r['json']['ok'] ?? null) === false);
  check('password.php: senza credenziali 401 con la finestra', ($r = $go('n', '/gallery/password.php'))['code'] === 401 && $basic($r));
  $r = $go('p', '/gallery/password.php?next=' . rawurlencode($acc), null, $good);
  check('  con la password torna dove si era', $r['code'] === 303 && str_contains($r['h'], "Location: $acc"));
  $bad = ['//evil.example/', 'https://evil.example/', '/gallery/../../x', "/gallery/\r\nX: y", '/gallery/\\evil', '/gallery/password.php', '/altro/'];
  $to = array_map(fn($n) => preg_match('~^Location: (.*)$~mi', $go('p', '/gallery/password.php?next=' . rawurlencode($n), null, $good)['h'], $m) ? $m[1] : '?', $bad);
  check('  mai verso un altro sito', array_filter($to, fn($x) => !str_starts_with($x, '/gallery/')) === [] && $to[0] === '/gallery/' && $to[1] === '/gallery/' && $to[3] === '/gallery/' && $to[4] === '/gallery/' && $to[5] === '/gallery/', implode(' ', $to));
  $r = $go('p', $acc, null, $good); $t = $csrf($r);
  check('  ora il pannello offre di aggiungerla', str_contains($r['body'], 'data-passkey="register"'));

  // --- registrazione
  $opt = fn() => $go('p', '/gallery/admin/passkey.php', ['action' => 'options', 'csrf' => $t], $good)['json']['options'] ?? [];
  $reg = fn(array $f, array $x = []) => $go('p', '/gallery/admin/passkey.php', $f + ['csrf' => $t] + $x, $good);
  $o = $opt(); $k = $device();
  check('parametri: indirizzo giusto, verifica obbligatoria, nessuna attestazione', ($o['rp']['id'] ?? '') === $rp && $o['authenticatorSelection']['userVerification'] === 'required' && $o['attestation'] === 'none' && strlen($d($o['challenge'])) === 32);
  check('senza token CSRF: 419', $go('p', '/gallery/admin/passkey.php', ['action' => 'options'], $good)['code'] === 419);
  $no = [];
  foreach (['sfida di un altro' => fn($c) => $new($k, $u(random_bytes(32))), 'altro indirizzo' => fn($c) => $new($k, $c, ['origin' => 'https://evil.example']),
            'altro dominio' => fn($c) => $new($k, $c, [], 0x45, 'evil.example'), 'senza verifica dell\'utente' => fn($c) => $new($k, $c, [], 0x41),
            'da un riquadro altrui' => fn($c) => $new($k, $c, ['crossOrigin' => true]), 'operazione sbagliata' => fn($c) => $new($k, $c, ['type' => 'webauthn.get']),
            'chiave illeggibile' => fn($c) => ['key' => $u('no')] + $new($k, $c), 'RSA corta' => fn($c) => $new(['key' => openssl_pkey_new(['private_key_bits' => 1024])] + $k, $c),
            'altra curva' => fn($c) => $new(['key' => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'])] + $k, $c),
            'id diverso' => fn($c) => ['id' => $u('altro')] + $new($k, $c), 'campi mancanti' => fn($c) => ['action' => 'register']] as $what => $f) {
    $r = $reg($f($opt()['challenge']));
    if ($r['code'] !== 400 || ($r['json']['ok'] ?? null) !== false) $no[] = "$what: {$r['code']}";
  }
  check('registrazioni false rifiutate', !$no && (int) q1("SELECT COUNT(*) FROM passkeys") === 0, implode(', ', $no));
  $f = $new($k, $opt()['challenge']); $r = $reg($f, ['name' => "  Telefono <b>\n di prova "]);
  check('passkey aggiunta', ($r['json']['ok'] ?? false) === true && q1("SELECT name FROM passkeys") === 'Telefono <b> di prova' && is_file("$dir/attive"), $r['body']);
  check('  la stessa risposta non vale due volte', $reg($f)['code'] === 400);
  check('  né la stessa passkey', $reg($new($k, $opt()['challenge']))['code'] === 400 && (int) q1("SELECT COUNT(*) FROM passkeys") === 1);
  $r = $go('p', $acc, null, $good);
  check('  nel pannello, con il nome reso innocuo', str_contains($r['body'], 'Telefono &lt;b&gt; di prova') && !str_contains($r['body'], 'Telefono <b>'));

  // --- ingresso
  $r = $go('n', '/gallery/admin/index.php?v=album');
  check('con una passkey: 401 con la pagina d\'ingresso, senza finestra', $r['code'] === 401 && !$basic($r) && str_contains($r['body'], 'data-passkey="login"') && str_contains($r['body'], 'data-next="/gallery/admin/index.php?v=album"'));
  check('  un nome sbagliato mandato ad Apache non apre nulla', !str_contains($r['body'], 'tentativo') && !str_contains($r['body'], 'img-'));
  check('  password.php ha ancora la finestra', $basic($go('n', '/gallery/password.php')));
  check('  la password funziona come prima', $go('b', '/gallery/admin/', null, $good)['code'] === 200);
  $o = $ask('d');
  check('parametri: solo le passkey di Gallery', count($o['allowCredentials']) === 1 && $o['allowCredentials'][0]['id'] === $u($k['id']) && $o['rpId'] === $rp);
  $no = [];
  foreach (['sfida di un altro' => fn($c) => $sign($k, $u(random_bytes(32))), 'altro indirizzo' => fn($c) => $sign($k, $c, ['origin' => 'https://evil.example']),
            'altro dominio' => fn($c) => $sign($k, $c, [], 0x05, 'evil.example'), 'senza impronta o PIN' => fn($c) => $sign($k, $c, [], 0x01),
            'operazione sbagliata' => fn($c) => $sign($k, $c, ['type' => 'webauthn.create']), 'firma di un\'altra chiave' => function ($c) use ($device, $k, $sign) { $x = $device(); $x['id'] = $k['id']; $x['n'] = 50; return $sign($x, $c); },
            'passkey sconosciuta' => function ($c) use ($device, $sign) { $x = $device(); return $sign($x, $c); }, 'firma alterata' => fn($c) => ['sig' => $u(random_bytes(70))] + $sign($k, $c),
            'campi mancanti' => fn($c) => ['action' => 'login'], 'campi a elenco' => fn($c) => ['client' => ['x'], 'id' => ['y']] + $sign($k, $c)] as $what => $f) {
    $r = $go('d', '/gallery/entra.php', $f($ask('d')['challenge']));
    if ($r['code'] !== 403 || isset($jars['d']['gallery_s'])) $no[] = "$what: {$r['code']}";
  }
  check('accessi falsi rifiutati', !$no && (int) q1("SELECT COUNT(*) FROM access_sessions") === 0, implode(', ', $no));
  check('  e scritti nel registro', (int) q1("SELECT COUNT(*) FROM access_log WHERE event='passkey' AND ok=0") === 10);
  $c = $ask('d')['challenge']; $f = $sign($k, $c); $r = $go('d', '/gallery/entra.php', $f); $s = $jars['d']['gallery_s'] ?? '';
  check('accesso con passkey', ($r['json']['ok'] ?? false) === true && strlen($s) === 64, $r['body']);
  check('  cookie: HttpOnly, SameSite, 30 giorni, solo per Gallery', preg_match('~^Set-Cookie: gallery_s=.*$~mi', $r['h'], $m) && preg_match('~httponly~i', $m[0]) && preg_match('~samesite=lax~i', $m[0]) && preg_match('~path=/gallery/(;|$)~i', $m[0]) && preg_match('~max-age=(\d+)~i', $m[0], $a) && abs($a[1] - 30 * 86400) < 5, $m[0] ?? '');
  check('  nel database e nel file solo l\'impronta', q1("SELECT hash FROM access_sessions") === sha1($s) && is_file("$dir/" . sha1($s)) && !is_file("$dir/$s"));
  check('  la stessa firma non vale due volte', $go('e', '/gallery/entra.php', $f)['code'] === 403 && $go('d', '/gallery/entra.php', $f)['code'] === 403);
  $codes = array_map(fn($p) => $go('d', $p)['code'], ['/gallery/', '/gallery/admin/', $acc, '/gallery/admin/index.php?v=strumenti', "/gallery/view.php?c=" . q1("SELECT short FROM images WHERE deleted_at IS NULL LIMIT 1")]);
  check('  apre galleria, pannello e immagini', array_unique($codes) === [200], implode(' ', $codes));
  $r = $go('d', '/gallery/admin/index.php?v=album', ['act' => 'album_meta', 'csrf' => $csrf($go('d', '/gallery/admin/')), 'name' => 'x']);
  check('  e permette di lavorare', $r['code'] === 303, "{$r['code']}");
  check('  entra.php, già dentro, porta alla galleria', $go('d', '/gallery/entra.php')['code'] === 303);

  // --- che cosa una sessione non può fare
  $t2 = $csrf($go('d', $acc)); $liar = 'altro:qualsiasi';
  check('la sessione da sola non aggiunge passkey', $go('d', '/gallery/admin/passkey.php', ['action' => 'options', 'csrf' => $t2])['code'] === 403);
  check('  nemmeno con un nome inventato in Authorization', $go('d', '/gallery/admin/passkey.php', ['action' => 'options', 'csrf' => $t2], $liar)['code'] === 403
    && $go('d', '/gallery/password.php', null, $liar)['code'] === 401 && $go('d', '/gallery/password.php')['code'] === 401 && $go('d', '/gallery/admin/passkey.php', ['action' => 'options', 'csrf' => $t2], $liar)['code'] === 403);
  check('  e quel nome non compare come utente', str_contains($go('d', '/gallery/admin/', null, $liar)['body'], 'utente ' . $C['user']));
  $no = [];
  foreach (['inventata' => str_repeat('0', 64), 'impronta al posto del cookie' => sha1($s), 'attive' => 'attive', 'percorso' => '../gallery.db', 'vuota' => '', 'maiuscole' => strtoupper($s), 'con coda' => $s . '0'] as $what => $v) {
    if (($r = $go("x$what", '/gallery/admin/', null, null, ['gallery_s' => $v]))['code'] !== 401) $no[] = "$what: {$r['code']}";
  }
  check('cookie falsi rifiutati', !$no, implode(', ', $no));
  touch("$dir/" . sha1(str_repeat('a', 64)));
  $r = $go('f', '/gallery/admin/', null, null, ['gallery_s' => str_repeat('a', 64)]);
  check('file senza riga nel database: Apache passa, l\'app no', $r['code'] === 401 && str_contains($r['body'], 'data-passkey="login"'));

  // --- contatore, scadenza, chiusura
  $k['n'] = 0; $r = $go('g', '/gallery/entra.php', $sign($k, $ask('g')['challenge']));
  check('contatore tornato indietro: rifiutata', $r['code'] === 403 && str_contains($r['json']['error'], 'contatore'));
  $k['n'] = 100; $r = $go('g', '/gallery/entra.php', $sign($k, $ask('g')['challenge']));
  check('secondo dispositivo', $r['code'] === 200 && (int) q1("SELECT COUNT(*) FROM access_sessions") === 2);
  db_bench()->exec("UPDATE access_sessions SET expires_at=" . (time() - 1) . " WHERE hash='" . sha1($jars['g']['gallery_s']) . "'");
  $f = "$dir/" . sha1($jars['g']['gallery_s']);
  check('scaduta: 401 anche se il file c\'è ancora', is_file($f) && $go('g', '/gallery/admin/')['code'] === 401);
  $go('d', $acc); check('  il file si toglie da solo, con quelli estranei', !is_file($f) && !is_file("$dir/" . sha1(str_repeat('a', 64))) && is_file("$dir/" . sha1($s)));
  $go('g', '/gallery/entra.php', $sign($k, $ask('g')['challenge'])); $id = q1("SELECT id FROM access_sessions WHERE hash=?", [sha1($jars['g']['gallery_s'])]);
  $r = $go('d', $acc); check('Accessi elenca le due sessioni e segna questa', substr_count($r['body'], 'Firefox su Linux') >= 2 && substr_count($r['body'], '>questa<') === 1 && str_contains($r['body'], 'Chiudi tutte le altre'));
  $go('d', $acc, ['act' => 'session_close', 'id' => $id, 'csrf' => $t2]);
  check('  chiusa dal pannello: l\'altro dispositivo è fuori, questo no', $go('g', '/gallery/admin/')['code'] === 401 && $go('d', '/gallery/admin/')['code'] === 200);
  $go('g', '/gallery/entra.php', $sign($k, $ask('g')['challenge'])); $go('d', $acc, ['act' => 'sessions_close', 'csrf' => $t2]);
  check('  «Chiudi tutte le altre»', $go('g', '/gallery/admin/')['code'] === 401 && $go('d', '/gallery/admin/')['code'] === 200);
  $old = $s; $r = $go('d', $acc, ['act' => 'logout', 'csrf' => $t2]);
  check('uscita: il cookie di prima non vale più', $r['code'] === 303 && !isset($jars['d']['gallery_s']) && $go('h', '/gallery/admin/', null, null, ['gallery_s' => $old])['code'] === 401);

  $go('q', '/gallery/password.php', null, $good); $t3 = $csrf($go('q', $acc, null, $good)); $go('q', $acc, ['act' => 'logout', 'csrf' => $t3], $good);
  check('  e la conferma della password decade subito', !str_contains($go('q', $acc, null, $good)['body'], 'data-passkey="register"'));

  // --- RSA, passkey sincronizzata, tentativi, rimozione
  $k2 = $device(['private_key_bits' => 2048]); $reg($new($k2, $opt()['challenge'], [], 0x5d));
  $f = $sign($k2, $ask('i')['challenge'], [], 0x1d, null, 0); $r = $go('i', '/gallery/entra.php', $f);
  $r2 = $go('i2', '/gallery/entra.php', $sign($k2, $ask('i2')['challenge'], [], 0x1d, null, 0));
  check('RSA (Windows Hello) e contatore sempre a zero (sincronizzate)', $r['code'] === 200 && $r2['code'] === 200 && (int) q1("SELECT synced FROM passkeys ORDER BY id DESC LIMIT 1") === 1, $r['body']);
  $unblock(); for ($i = 0; $i < 20; $i++) $go('j', '/gallery/entra.php', ['action' => 'login']);
  check('dopo 20 errori: 429; chi è dentro continua', $go('j', '/gallery/entra.php', ['action' => 'options'])['code'] === 429 && $go('i', '/gallery/admin/')['code'] === 200);
  $unblock();
  rename($dir, "$dir-via"); touch($dir); $r = $go('m', '/gallery/entra.php', $sign($k2, $ask('m')['challenge'], [], 0x1d, null, 0));
  check('cartella delle sessioni inutilizzabile: lo dice, e nessuna sessione a metà', $r['code'] === 403 && str_contains($r['json']['error'], 'password') && !isset($jars['m']['gallery_s']) && (int) q1("SELECT COUNT(*) FROM access_sessions") === 2, $r['body']);
  unlink($dir); rename("$dir-via", $dir); $unblock();
  $ids = db_bench()->query("SELECT id FROM passkeys ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN);
  $go('p', $acc, ['act' => 'passkey_del', 'id' => $ids[0], 'csrf' => $t], $good);
  check('passkey rimossa: le sue sessioni si chiudono', $go('i', '/gallery/admin/')['code'] === 401 && (int) q1("SELECT COUNT(*) FROM access_sessions") === 0 && is_file("$dir/attive"));
  $go('p', $acc, ['act' => 'passkey_del', 'id' => $ids[1], 'csrf' => $t], $good);
  check('tolta l\'ultima: torna la finestra della password', !is_file("$dir/attive") && $basic($go('n', '/gallery/admin/')));
  $log = $go('p', $acc, null, $good)['body'];
  check('registro: accessi, aggiunte, rimozioni, uscita', str_contains($log, 'Accesso con passkey') && str_contains($log, 'Passkey aggiunta') && str_contains($log, 'Passkey rimossa') && str_contains($log, 'Uscita'));
  check('i file dell\'accesso non si servono', !in_array(200, array_map(fn($p) => req('GET', "/gallery/$p", ['auth' => true])['code'], ['_access.php', '.sessions/attive', '.sessions/']), true));
  // config.php di una versione precedente: la password continua, le passkey no
  $cfg = file_get_contents("$WWW/config.php"); file_put_contents("$WWW/config.php", str_replace("return apache_user() ?? access_session()['user'] ?? null;", "return \$_SERVER['PHP_AUTH_USER'] ?? null;", $cfg));
  $r = $go('p', $acc, null, $good); file_put_contents("$WWW/config.php", $cfg);
  check('config.php vecchio: il pannello lo dice', $r['code'] === 200 && str_contains($r['body'], 'config.sample.php'));
});

/* ======================================================================= */
group('Log degli errori PHP', function () use (&$live_shorts, &$first, &$uploaded, &$n_img, &$copy_migrated, $C, $WWW, $TMP, $EXPECT) {
  $log = log_since(0);
  // il file oltre post_max_size lo mandano apposta le prove del pannello
  $log = preg_replace('~^.*POST Content-Length of \d+ bytes exceeds the limit.*$~m', '', $log);
  preg_match_all('~^.*PHP (Warning|Notice|Deprecated|Fatal error|Parse error).*$~m', $log, $m);
  check('nessun warning, notice o errore fatale', !$m[0], implode(' | ', array_slice($m[0], 0, 3)));
  $migr = substr_count($log, 'schema portato alla versione');
  $want = 8 + ($copy_migrated ? 1 : 0);   // DB nuovo, vecchio, con copie + 5 concorrenti (+ la copia, se era indietro)
  info("migrazioni registrate nel log: $migr (attese $want)");
  check('una sola migrazione per database', $migr === $want, "trovate $migr");
});

/* ======================================================================= */
printf("\n%d prove superate, %d fallite\n", $RESULTS['ok'], $RESULTS['fail']);
if ($RESULTS['fail']) { echo "fallite:\n  - " . implode("\n  - ", $RESULTS['failed']) . "\n"; exit(1); }
exit(0);
