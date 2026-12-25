<?php
/* =========================================================================
 * check_files.php — gli originali sono ancora quelli caricati?
 * ---------------------------------------------------------------------------
 * Di ogni originale il database conserva l'impronta SHA-256. Questo script
 * la ricalcola dai file, anche del cestino e delle versioni precedenti, e
 * segnala quelli mancanti, alterati o illeggibili. Controlla anche il
 * database e i file che non appartengono a nessuna immagine.
 *
 * Gira ogni notte dal crontab di chi possiede il codice, dopo le statistiche:
 *
 *   55 1 * * * umask 027; /usr/bin/php /percorso/gallery/check_files.php --quiet >> /percorso/gallery/stats/files.log 2>&1
 *
 * Il controllo legge soltanto: scrive il risultato in stats/files.json, che
 * il pannello mostra. Il database lo apre in sola lettura.
 *
 * Recupero da una copia di sicurezza: cerca li' i file rovinati per nome e
 * accetta solo quelli con l'impronta giusta. Senza --restore li elenca.
 *
 *   sudo php check_files.php --from /percorso/delle/copie
 *   sudo php check_files.php --from /percorso/delle/copie --restore
 *
 * Il file rovinato non si butta: resta accanto, con «.rovinato-DATA» nel nome.
 *
 * Uso:  php check_files.php [--quiet] [--dry-run] [--from CARTELLA]... [--restore]
 *   --quiet    una riga di riepilogo, piu' una per problema
 *   --dry-run  non scrive il risultato
 * Esito: 0 tutto a posto; 3 trovati problemi; 1 controllo non riuscito.
 * ========================================================================= */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("solo CLI\n"); }
umask(027);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_archive.php';
require_once __DIR__ . '/_stats.php';

$opt = ['quiet' => false, 'dry' => false, 'from' => [], 'restore' => false];
for ($i = 1; $i < count($argv); $i++) {
  switch ($argv[$i]) {
    case '--quiet':   $opt['quiet'] = true; break;
    case '--dry-run': $opt['dry'] = true; break;
    case '--from':    $opt['from'][] = (string) ($argv[++$i] ?? ''); break;
    case '--restore': $opt['restore'] = true; break;
    case '-h': case '--help':
      echo preg_replace('~^ \* ?~m', '', implode("\n", array_slice(explode("\n", file_get_contents(__FILE__)), 2, 29))), "\n";
      exit(0);
    default: fwrite(STDERR, "opzione sconosciuta: {$argv[$i]}\n"); exit(2);
  }
}
$stamp = date('Y-m-d H:i');
function say(string $m): void { global $opt; if (!$opt['quiet']) echo $m, "\n"; }
function fail(string $m): never { global $stamp; fwrite(STDERR, "$stamp ERRORE: $m\n"); exit(1); }
if ($opt['restore'] && !$opt['from']) fail("--restore vuole --from CARTELLA");
foreach ($opt['from'] as $d) if (!is_dir($d) || !is_readable($d)) fail("cartella non leggibile: $d (serve sudo?)");

/* Chi lancia lo script di solito non puo' scrivere nella cartella del
 * database, e in modalita' WAL SQLite vorrebbe crearvi dei file. Se il WAL
 * non c'e', nessuno sta scrivendo e il file si legge cosi' com'e'. */
function open_ro(): PDO {
  global $DB_PATH;
  if (!is_file($DB_PATH)) throw new RuntimeException("database assente: $DB_PATH");
  $uri = 'sqlite:file:' . str_replace('%2F', '/', rawurlencode($DB_PATH));
  $o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5];
  for ($n = 0; ; $n++) {
    try {
      clearstatcache();
      $pdo = new PDO($uri . (is_file("$DB_PATH-wal") ? '?mode=ro' : '?immutable=1'), null, null, $o);
      $pdo->query("SELECT 1 FROM images LIMIT 1")->fetchAll();
      return $pdo;
    } catch (PDOException $e) {
      if ($n >= 4) throw $e;                 // il WAL e' comparso o sparito proprio adesso
      usleep(300000);
    }
  }
}

/* [nome del file => riga] di tutto cio' che deve esserci in uploads/ */
function expected_files(): array {
  $pdo = open_ro(); $out = [];
  foreach ($pdo->query("SELECT short, filename, sha256, 'immagine' AS what FROM images") as $r) $out[$r['filename']] = $r;
  foreach ($pdo->query("SELECT i.short, p.filename, p.sha256, 'versione precedente' AS what FROM image_previous p JOIN images i ON i.id = p.image_id") as $r) $out[$r['filename']] = $r;
  return $out;
}

/* ---- 1. controllo ------------------------------------------------------- */
$t0 = microtime(true);
try {
  $db = open_ro()->query("PRAGMA integrity_check(3)")->fetchAll(PDO::FETCH_COLUMN);
  $want = expected_files();
} catch (Throwable $e) {
  fail("database non leggibile: " . $e->getMessage());
}
$dbState = $db === ['ok'] ? 'ok' : mb_substr(implode('; ', $db), 0, 300);
if (!is_dir($UPLOADS) || !is_readable($UPLOADS)) fail("cartella non leggibile: $UPLOADS");

$bytes = 0; $nosha = 0; $bad = [];
foreach ($want as $f => $r) {
  $state = file_state((string) $f, $r['sha256']);
  if ($state === 'senza impronta') $nosha++;
  elseif ($state !== 'ok') $bad[$f] = $state;
  $bytes += (int) @filesize(upload_path((string) $f));
}
$extra = [];
foreach (scandir($UPLOADS) ?: [] as $f) {
  // recenti: un caricamento scrive il file un attimo prima della riga
  if ($f[0] !== '.' && !isset($want[$f]) && is_file("$UPLOADS/$f") && filemtime("$UPLOADS/$f") < time() - 3600) $extra[] = $f;
}
// intanto qualcuno puo' aver sostituito o eliminato un'immagine: si riguarda
if ($bad || $extra) {
  clearstatcache();
  try { $now = expected_files(); } catch (Throwable $e) { fail("database non leggibile: " . $e->getMessage()); }
  foreach ($bad as $f => $s) {
    $s = isset($now[$f]) ? file_state((string) $f, $now[$f]['sha256']) : 'ok';
    if ($s === 'ok') unset($bad[$f]); else $bad[$f] = $s;
  }
  $extra = array_values(array_filter($extra, fn($f) => !isset($now[$f]) && is_file("$UPLOADS/$f")));
}

/* ---- 2. recupero dalle copie -------------------------------------------- */
if ($opt['from'] && $bad) {
  $found = [];
  foreach ($opt['from'] as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
    foreach ($it as $p) {
      $f = $p->getFilename();
      if (!isset($bad[$f]) || isset($found[$f]) || !$p->isFile() || $p->isLink()) continue;
      if (hash_file('sha256', $p->getPathname()) === $want[$f]['sha256']) $found[$f] = $p->getPathname();
    }
  }
  foreach ($bad as $f => $s) {
    if (!isset($found[$f])) { echo "  $f ($s): nessuna copia integra\n"; continue; }
    if (!$opt['restore'])   { echo "  $f ($s): si recupera da {$found[$f]}\n"; continue; }
    $dest = upload_path((string) $f); $tmp = "$UPLOADS/.recupero-" . getmypid();
    // Da root si legge soltanto la copia: in uploads/ scrive anche il server
    // web, quindi li' si lavora con il suo utente, mai come root. Cosi' il file
    // nasce anche con il proprietario giusto.
    $src  = @fopen($found[$f], 'rb');
    $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
    if ($root) { posix_setegid(filegroup($UPLOADS)); posix_seteuid(fileowner($UPLOADS)); }
    $to = $src ? @fopen($tmp, 'xb') : false;
    $ok = $to && stream_copy_to_stream($src, $to) !== false && fflush($to) && fclose($to)
       && hash_file('sha256', $tmp) === $want[$f]['sha256'] && @chmod($tmp, 0644);
    if ($ok && is_file($dest)) $ok = @rename($dest, "$dest.rovinato-" . date('Ymd-His'));
    $ok = $ok && @rename($tmp, $dest);
    if (!$ok && $to) @unlink($tmp);
    if ($root) { posix_seteuid(0); posix_setegid(0); }
    if (!$ok) { echo "  $f ($s): recupero NON riuscito (serve sudo?)\n"; continue; }
    echo "  $f ($s): recuperato da {$found[$f]}\n";
    unset($bad[$f]);
  }
}

/* ---- 3. risultato ------------------------------------------------------- */
$old = files_check();
$since = array_column($old['problems'] ?? [], 'since', 'filename');
$problems = [];
foreach ($bad as $f => $s) $problems[] = ['short' => $want[$f]['short'], 'filename' => (string) $f, 'what' => $want[$f]['what'], 'state' => $s, 'since' => $since[$f] ?? time()];
$secs = round(microtime(true) - $t0, 1);
$out = ['version' => 1, 'checked_at' => time(), 'seconds' => $secs, 'files' => count($want), 'bytes' => $bytes, 'db' => $dbState,
        'nosha' => $nosha, 'problems' => $problems, 'extra_n' => count($extra), 'extra' => array_slice($extra, 0, 50)];

if (!$opt['dry']) {
  $path = files_check_path(); $dir = dirname($path);
  if (!is_dir($dir)) fail("cartella assente: $dir (la crea stats_update.php)");
  $tmp = "$dir/.files.json.tmp-" . getmypid();
  $ok = @file_put_contents($tmp, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false;
  if ($ok) { @chmod($tmp, 0640); @chgrp($tmp, filegroup($dir)); if (function_exists('posix_geteuid') && posix_geteuid() === 0) @chown($tmp, fileowner($dir)); }
  if (!$ok || !@rename($tmp, $path)) { @unlink($tmp); fail("impossibile scrivere $path"); }
}
foreach ($problems as $p) echo ($opt['quiet'] ? "$stamp " : '  '), "PROBLEMA: {$p['filename']} ({$p['what']} di {$p['short']}): {$p['state']}\n";
if ($dbState !== 'ok') echo ($opt['quiet'] ? "$stamp " : '  '), "PROBLEMA: database: $dbState\n";
if ($extra) say("  file che non appartengono a nessuna immagine: " . implode(', ', array_slice($extra, 0, 10)) . (count($extra) > 10 ? '…' : ''));
$bad = count($problems) + ($dbState !== 'ok' ? 1 : 0);
echo $opt['quiet'] ? "$stamp " : '', $bad ? "problemi: $bad" : 'ok', ": " . count($want) . " file, " . round($bytes / 1048576, 1) . " MB, {$secs}s"
  . ($nosha ? ", $nosha senza impronta" : '') . ($extra ? ", " . count($extra) . " file in più" : ''), "\n";
exit($bad ? 3 : 0);
