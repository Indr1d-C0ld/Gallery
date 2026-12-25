<?php
/* =========================================================================
 * find_refs.php — in quali testi sono citate le immagini?
 * ---------------------------------------------------------------------------
 * Le statistiche (stats_update.php) sanno solo chi le ha guardate: un articolo
 * che nessuno apre da mesi non compare. Questo script legge invece i testi di
 * un sito (sorgenti Markdown di Hugo e simili, oppure pagine HTML), cerca i
 * collegamenti alla galleria e scrive in stats/refs.json quali pagine citano
 * quali immagini. Il pannello le mostra e avvisa prima di eliminarle.
 *
 * Gira dal crontab di chi puo' leggere quei testi; e' veloce, va bene ogni ora:
 *
 *   10 * * * * umask 027; /usr/bin/php /percorso/gallery/find_refs.php --quiet --name Blog --url https://esempio.it/blog/ /percorso/blog/content >> /percorso/gallery/stats/refs.log 2>&1
 *
 * Legge soltanto. Se una cartella manca o non contiene testi si ferma e il
 * risultato di prima resta: meglio dati vecchi che «nessuna citazione».
 *
 * Uso:  php find_refs.php [--quiet] [--dry-run] [--name NOME] [--url INDIRIZZO] CARTELLA ...
 *   --name NOME      come chiamare il sito nel pannello (default: la cartella)
 *   --url INDIRIZZO  dove e' pubblicato, per i collegamenti alle pagine
 *   (--name e --url valgono per la cartella che segue; le cartelle possono
 *   essere piu' d'una)
 *   --quiet          una riga di riepilogo
 *   --dry-run        elenca le citazioni trovate, non scrive nulla
 * Esito: 0 fatto; 1 errore.
 * ========================================================================= */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("solo CLI\n"); }
umask(027);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_stats.php';

$quiet = $dry = false; $sources = []; $name = $url = '';
for ($i = 1; $i < count($argv); $i++) {
  switch ($argv[$i]) {
    case '--quiet':   $quiet = true; break;
    case '--dry-run': $dry = true; break;
    case '--name':    $name = (string) ($argv[++$i] ?? ''); break;
    case '--url':     $url = (string) ($argv[++$i] ?? ''); break;
    case '-h': case '--help':
      echo preg_replace('~^ \* ?~m', '', implode("\n", array_slice(explode("\n", file_get_contents(__FILE__)), 2, 25))), "\n";
      exit(0);
    default:
      if ($argv[$i][0] === '-') { fwrite(STDERR, "opzione sconosciuta: {$argv[$i]}\n"); exit(2); }
      $sources[] = ['dir' => rtrim($argv[$i], '/'), 'name' => $name !== '' ? $name : basename($argv[$i]), 'url' => $url];
      $name = $url = '';
  }
}
$stamp = date('Y-m-d H:i');
function fail(string $m): never { global $stamp; fwrite(STDERR, "$stamp ERRORE: $m\n"); exit(1); }
if (!$sources) fail("quale cartella? (php find_refs.php --help)");
foreach ($sources as $s) if ($s['url'] !== '' && !preg_match('~^https?://~i', $s['url'])) fail("--url vuole un indirizzo http(s): {$s['url']}");

$t0 = microtime(true); $docs = []; $refs = []; $files = 0;
foreach ($sources as &$src) {
  if (!is_dir($src['dir']) || !is_readable($src['dir'])) fail("cartella non leggibile: {$src['dir']}");
  $n = 0;
  try {
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
      new RecursiveDirectoryIterator($src['dir'], FilesystemIterator::SKIP_DOTS),
      fn($f) => $f->getFilename()[0] !== '.' && ($f->isDir() || preg_match('~\.(md|markdown|html?)$~i', $f->getFilename()))));
    $list = [];
    foreach ($it as $f) if ($f->isFile()) $list[] = $f->getPathname();
  } catch (UnexpectedValueException $e) { fail("cartella non leggibile: " . $e->getMessage()); }
  sort($list);
  foreach ($list as $path) {
    $text = @file_get_contents($path);
    if ($text === false) fail("testo non leggibile: $path");
    $n++;
    $codes = refs_in_text($text, stats_own_hosts());
    if (!$codes) continue;
    $rel = substr($path, strlen($src['dir']) + 1);
    $docs[] = ['file' => $rel, 'source' => $src['name']] + refs_page($rel, $text, $src['url']);
    foreach ($codes as $c) $refs[$c][] = count($docs) - 1;
  }
  if (!$n) fail("nessun testo in {$src['dir']}");
  $src['files'] = $n; $files += $n; unset($src['dir']);
}
unset($src);
$secs = round(microtime(true) - $t0, 1);

if ($dry) foreach ($docs as $i => $d) {
  echo "  {$d['title']}" . ($d['draft'] ? ' (bozza)' : '') . " — " . ($d['url'] ?? $d['file']) . "\n    "
    . implode(' ', array_map('strval', array_keys(array_filter($refs, fn($r) => in_array($i, $r, true))))) . "\n";
} else {
  $path = refs_path(); $dir = dirname($path);
  if (!is_dir($dir)) fail("cartella assente: $dir (la crea stats_update.php)");
  $tmp = "$dir/.refs.json.tmp-" . getmypid();
  $json = json_encode(['version' => 1, 'checked_at' => time(), 'sources' => $sources, 'docs' => $docs, 'refs' => (object) $refs],
                      JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  $ok = $json !== false && @file_put_contents($tmp, $json) === strlen($json);
  if ($ok) { @chmod($tmp, 0640); @chgrp($tmp, filegroup($dir)); }
  if (!$ok || !@rename($tmp, $path)) { @unlink($tmp); fail("impossibile scrivere $path"); }
}
echo $quiet ? "$stamp " : '', "ok: $files testi, " . count($refs) . " immagini citate in " . count($docs) . " pagine, {$secs}s\n";
