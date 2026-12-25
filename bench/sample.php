<?php
/* =========================================================================
 * bench/sample.php — archivio di esempio per il banco (bench/run.sh --sample)
 * ---------------------------------------------------------------------------
 * Prepara da zero un'installazione completa in una cartella vuota: codice,
 * configurazione, database e una dozzina di immagini disegnate sul momento,
 * passate dallo stesso percorso di un caricamento. Serve a provare Gallery
 * senza un archivio vero, per esempio su GitHub.
 *
 * Uso:  php sample.php CARTELLA   (la cartella contiene gia' il codice)
 * ========================================================================= */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dir = realpath($argv[1] ?? '') ?: '';
if ($dir === '' || !is_file("$dir/config.sample.php")) { fwrite(STDERR, "uso: php sample.php CARTELLA (con il codice di Gallery)\n"); exit(2); }
foreach (['config.php', 'secret.php', 'gallery.db'] as $f) if (file_exists("$dir/$f")) { fwrite(STDERR, "c'e' gia' $dir/$f: non tocco un'installazione\n"); exit(2); }

copy("$dir/config.sample.php", "$dir/config.php");
file_put_contents("$dir/secret.php", "<?php\nreturn ['DB_PATH' => " . var_export("$dir/gallery.db", true) . "];\n");
foreach (['uploads', 'thumbs', 'stats'] as $d) if (!is_dir("$dir/$d")) mkdir("$dir/$d", 0775);
require "$dir/_ingest.php";

/* Un paesaggio diverso per ogni numero: sfumatura, sole, colline. */
function landscape(int $n, int $w, int $h): GdImage {
  $im = imagecreatetruecolor($w, $h);
  mt_srand(1000 + $n);
  [$r, $g, $b] = [mt_rand(20, 200), mt_rand(20, 200), mt_rand(60, 220)];
  for ($y = 0; $y < $h; $y++) { $k = $y / $h; imageline($im, 0, $y, $w, $y, imagecolorallocate($im, (int) ($r + (250 - $r) * $k), (int) ($g + (190 - $g) * $k), (int) ($b + (120 - $b) * $k))); }
  $d = intdiv(min($w, $h), 5);
  imagefilledellipse($im, mt_rand($d, $w - $d), mt_rand($d, intdiv($h, 2)), $d, $d, imagecolorallocate($im, 255, 240, 190));
  for ($i = 0; $i < 3; $i++) {
    $c = imagecolorallocate($im, 70 - 20 * $i, 60 - 15 * $i, 90 - 20 * $i); $a = mt_rand(3, 9) / 100; $f = mt_rand(2, 6); $p = mt_rand(0, 60) / 10;
    for ($x = 0; $x < $w; $x++) imageline($im, $x, (int) ($h * (.6 + .12 * $i + $a * sin($p + $f * $x / $w))), $x, $h, $c);
  }
  return $im;
}

$set = [   // album, titolo, formato, misure, giorni fa
  ['Blog', 'Prima immagine', 'jpg', 1600, 1000, 400], ['Blog', 'Colline al tramonto', 'jpg', 1200, 800, 380],
  ['Blog', 'Schermata di prova', 'png', 1280, 720, 200], ['Blog', 'Mappa', 'png', 640, 480, 180],
  ['Viaggi', 'Golfo', 'webp', 1400, 900, 120], ['Viaggi', 'Sentiero', 'jpg', 900, 1200, 119],
  ['Viaggi', 'Valle', 'jpg', 2000, 1100, 118], ['Viaggi', 'Icona', 'gif', 320, 240, 60],
  ['Telegram', 'Dal telefono', 'jpg', 960, 1280, 30], ['Telegram', '', 'jpg', 800, 600, 20],
  ['', 'Senza album', 'png', 400, 300, 10], ['', 'Piccola', 'webp', 200, 150, 5],
];
foreach ($set as $n => [$folder, $title, $fmt, $w, $h, $ago]) {
  $im = landscape($n, $w, $h); $tmp = tempnam($dir, 'es-');
  match ($fmt) { 'jpg' => imagejpeg($im, $tmp, 88), 'png' => imagepng($im, $tmp), 'gif' => imagegif($im, $tmp), 'webp' => imagewebp($im, $tmp, 85) };
  $r = ingest_image($tmp, ['folder' => $folder, 'title' => $title]);
  @unlink($tmp);
  if (!$r['ok']) { fwrite(STDERR, "immagine $n: {$r['error']}\n"); exit(1); }
  db()->prepare("UPDATE images SET created_at=? WHERE id=(SELECT id FROM images WHERE short=?)")->execute([time() - $ago * 86400, $r['row']['short']]);
}
echo "archivio di esempio: " . count($set) . " immagini in $dir\n";
