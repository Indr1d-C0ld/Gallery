<?php
/* =========================================================================
 * Gallery – pipeline unica delle immagini
 * ---------------------------------------------------------------------------
 * Fino al 2026-10 il codice delle miniature esisteva in quattro copie
 * (upload.php, i.php, admin/index.php, regen_thumbs.php) che avevano gia'
 * cominciato a divergere. Ogni lavoro sulle immagini sta QUI:
 *  - miniature (thumbs/FILE) e versioni ridotte in WebP (thumbs/FILE.wNNN.webp);
 *  - orientamento EXIF applicato a tutto cio' che produce GD;
 *  - pulizia degli originali: via posizione, autore, numeri di serie, code;
 *  - un solo lavoro GD alla volta (lock), per non esaurire la memoria;
 *  - indirizzi pubblici e dati per gli snippet.
 * ========================================================================= */
require_once __DIR__ . '/config.php';

/* Percorso di Gallery nell'indirizzo, senza barra finale: '/gallery', oppure ''
 * se ha un dominio tutto suo (BASE_PATH in secret.php). Si ricava da $BASE_URL,
 * che c'e' anche nei config.php di prima che il percorso fosse configurabile.
 * Contiene solo / lettere cifre _ e -: si puo' usare cosi' com'e' in una regex. */
function base_path(): string {
  global $BASE_URL;
  return rtrim((string) parse_url($BASE_URL, PHP_URL_PATH), '/');
}

/* Versione del modo in cui si producono le immagini ridotte (?w=). Entra
 * negli indirizzi degli snippet: va aumentata quando la produzione cambia,
 * cosi' chi le ha in cache per un anno riceve quelle nuove. */
const IMAGE_PIPELINE = 1;

/* Misure della miniatura: lato lungo <= $max, mai sotto 1 pixel per lato. */
function thumb_size(int $ow, int $oh, int $max): array {
  $scale = min(1.0, $max / max($ow, $oh, 1));
  return [max(1, (int)round($ow * $scale)), max(1, (int)round($oh * $scale))];
}

/* ---------------------------------------------------------------------------
 * Un solo lavoro GD alla volta.
 * Decodificare una foto da 40 megapixel costa ~160 MB fuori dalla
 * contabilita' di PHP (vedi config.php): con le versioni ridotte generate su
 * richiesta da un endpoint pubblico, decine di richieste insieme potrebbero
 * esaurire la memoria del server. Chi trova il lock occupato aspetta fino a
 * $wait secondi, poi rinuncia (restituisce null) e il chiamante ripiega.
 * ------------------------------------------------------------------------- */
function with_gd_lock(callable $fn, float $wait = 8.0) {
  global $THUMBS;
  $fh = @fopen(rtrim($THUMBS, '/') . '/.gd.lock', 'c');
  if (!$fh) return $fn();                    // senza lock piuttosto che niente
  $deadline = microtime(true) + $wait;
  while (!flock($fh, LOCK_EX | LOCK_NB)) {
    if (microtime(true) > $deadline) { fclose($fh); return null; }
    usleep(50000);
  }
  try {
    return $fn();
  } finally {
    flock($fh, LOCK_UN);
    fclose($fh);
  }
}

/* ---------------------------------------------------------------------------
 * Metadati: dove stanno dentro il file.
 * Restituisce blocchi [tipo, inizio, lunghezza]:
 *   'tiff'  dati EXIF (struttura TIFF): JPEG APP1, PNG eXIf, WebP EXIF
 *   'xmp'   pacchetti XMP: JPEG APP1, WebP "XMP "
 *   'iptc'  dati IPTC/Photoshop: JPEG APP13
 *   'png'   chunk testuali dei PNG (tEXt/zTXt/iTXt), interi
 * Solo lettura; i JPEG si fermano all'inizio dei dati compressi.
 * ------------------------------------------------------------------------- */
function meta_blocks(string $b, string $mime): array {
  $out = []; $n = strlen($b);
  if ($mime === 'image/jpeg') {
    if (substr($b, 0, 2) !== "\xFF\xD8") return $out;
    $p = 2;
    while ($p + 4 <= $n && $b[$p] === "\xFF") {
      $m = ord($b[$p + 1]);
      if ($m === 0xFF) { $p++; continue; }                        // byte di riempimento
      if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD8)) { $p += 2; continue; }
      if ($m === 0xDA || $m === 0xD9) break;                      // dati compressi / fine
      $len = unpack('n', substr($b, $p + 2, 2))[1];
      if ($len < 2 || $p + 2 + $len > $n) break;
      $seg = $p + 4; $slen = $len - 2;
      if ($m === 0xE1) {
        if (substr($b, $seg, 6) === "Exif\0\0") $out[] = ['tiff', $seg + 6, $slen - 6];
        elseif (str_starts_with(substr($b, $seg, 34), 'http://ns.adobe.com/')) $out[] = ['xmp', $seg, $slen];
      }
      if ($m === 0xED) $out[] = ['iptc', $seg, $slen];
      $p += 2 + $len;
    }
  } elseif ($mime === 'image/png') {
    if (substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") return $out;
    $p = 8;
    while ($p + 12 <= $n) {
      $len = unpack('N', substr($b, $p, 4))[1]; $type = substr($b, $p + 4, 4);
      if ($p + 12 + $len > $n) break;
      if ($type === 'eXIf') $out[] = ['tiff', $p + 8, $len];
      elseif (in_array($type, ['tEXt', 'zTXt', 'iTXt'], true)) $out[] = ['png', $p, 12 + $len];
      if ($type === 'IEND') break;
      $p += 12 + $len;
    }
  } elseif ($mime === 'image/webp') {
    if (substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WEBP') return $out;
    $p = 12;
    while ($p + 8 <= $n) {
      $type = substr($b, $p, 4); $len = unpack('V', substr($b, $p + 4, 4))[1];
      if ($p + 8 + $len > $n) break;
      if ($type === 'EXIF') {
        $d = $p + 8; $l = $len;
        if (substr($b, $d, 6) === "Exif\0\0") { $d += 6; $l -= 6; }
        $out[] = ['tiff', $d, $l];
      } elseif ($type === 'XMP ') {
        $out[] = ['xmp', $p + 8, $len];
      }
      $p += 8 + $len + ($len & 1);
    }
  }
  return $out;
}

/* ---- struttura TIFF (EXIF) ---- */
const TIFF_TYPE_SIZE = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8];

function tiff_le(string $b, int $t, int $len): ?bool {
  if ($len < 8) return null;
  $bo = substr($b, $t, 2);
  return $bo === 'II' ? true : ($bo === 'MM' ? false : null);
}
function tiff_u16(string $b, int $at, bool $le): int { return unpack($le ? 'v' : 'n', substr($b, $at, 2))[1]; }
function tiff_u32(string $b, int $at, bool $le): int { return unpack($le ? 'V' : 'N', substr($b, $at, 4))[1]; }

/* Voci di un IFD: [tag, tipo, conteggio, posizione assoluta della voce]. */
function tiff_entries(string $b, int $t, int $len, bool $le, int $ifd): array {
  if ($ifd < 8 || $ifd + 2 > $len) return [];
  $count = tiff_u16($b, $t + $ifd, $le);
  if ($ifd + 2 + 12 * $count > $len) return [];
  $e = [];
  for ($i = 0; $i < $count; $i++) {
    $at = $t + $ifd + 2 + 12 * $i;
    $e[] = [tiff_u16($b, $at, $le), tiff_u16($b, $at + 2, $le), tiff_u32($b, $at + 4, $le), $at];
  }
  return $e;
}

/* Posizione dell'IFD GPS (tag 0x8825 nell'IFD0), o null. */
function tiff_gps_ifd(string $b, int $t, int $len, bool $le): ?int {
  foreach (tiff_entries($b, $t, $len, $le, tiff_u32($b, $t + 4, $le)) as [$tag, , , $at]) {
    if ($tag === 0x8825) return tiff_u32($b, $at + 8, $le);
  }
  return null;
}

function tiff_gps_count(string $b, int $t, int $len): int {
  $le = tiff_le($b, $t, $len);
  if ($le === null || ($gps = tiff_gps_ifd($b, $t, $len, $le)) === null) return 0;
  return count(tiff_entries($b, $t, $len, $le, $gps));
}

function tiff_orientation(string $b, int $t, int $len): int {
  $le = tiff_le($b, $t, $len);
  if ($le === null) return 1;
  foreach (tiff_entries($b, $t, $len, $le, tiff_u32($b, $t + 4, $le)) as [$tag, $type, , $at]) {
    if ($tag === 0x0112 && $type === 3) {
      $o = tiff_u16($b, $at + 8, $le);
      return ($o >= 1 && $o <= 8) ? $o : 1;
    }
  }
  return 1;
}

/* ---- testo che rivela un luogo: XMP e simili, in qualunque punto del file ---- */
const GPS_TEXT_HINT = '~[A-Za-z][\w.-]*:gps(latitude|longitude|position|coordinates)|photoshop:City\b|Iptc4xmpCore:Location\b|Iptc4xmpExt:Location(Created|Shown)~i';
/* Coordinate dentro un video QuickTime/MP4 (foto in movimento): atomo ©xyz. */
const GPS_VIDEO_HINT = '~\xA9xyz.{4}[+-]\d~s';
/* Campi IPTC (record 2): citta', via o quartiere, provincia. */
const GPS_IPTC_HINT = '~\x1C\x02[\x5A\x5C\x5F]..[^\x00]~s';


/* Testo di un chunk tEXt/zTXt/iTXt dei PNG, decompresso se serve. */
function png_text(string $type, string $data): string {
  $nul = strpos($data, "\0");
  if ($nul === false) return $data;
  $key = substr($data, 0, $nul); $rest = substr($data, $nul + 1);
  if ($type === 'zTXt') return $key . "\0" . (string) @gzuncompress(substr($rest, 1));
  if ($type === 'iTXt') {
    $compressed = ($rest[0] ?? "\0") === "\1";
    $parts = explode("\0", substr($rest, 2), 3);          // lingua, parola tradotta, testo
    $text = $parts[2] ?? '';
    return $key . "\0" . ($compressed ? (string) @gzuncompress($text) : $text);
  }
  return $data;
}

/* Un chunk testuale porta una posizione? XMP con GPS, oppure un intero
 * EXIF in esadecimale ("Raw profile type exif", lo scrive ImageMagick). */
function png_text_has_gps(string $type, string $data): bool {
  $t = png_text($type, $data);
  if (preg_match(GPS_TEXT_HINT, $t)) return true;
  if (stripos($t, 'Raw profile type') !== 0) return false;
  // "Raw profile type exif\0" + "\nexif\n   LUNGHEZZA\n" + righe esadecimali
  $lines = explode("\n", substr($t, (int) strpos($t, "\0") + 1));
  $hex = preg_replace('~[^0-9a-f]~i', '', implode('', array_slice($lines, 3)));
  $raw = @hex2bin(strlen($hex) % 2 ? substr($hex, 0, -1) : $hex);
  if (!is_string($raw) || $raw === '') return false;
  $i = strpos($raw, "Exif\0\0");
  $tiff = $i !== false ? substr($raw, $i + 6) : $raw;
  return tiff_gps_count($tiff, 0, strlen($tiff)) > 0;
}

/* C'e' una posizione nel file? EXIF GPS non vuoto, XMP, IPTC, chunk PNG; e
 * poi in tutto il file, code comprese: i telefoni aggiungono dopo la foto un
 * video ("foto in movimento") o altre immagini, ognuna con i suoi dati. */
function has_location(string $path, string $mime): bool {
  $b = @file_get_contents($path);
  if ($b === false) return false;
  foreach (meta_blocks($b, $mime) as [$kind, $off, $len]) {
    if ($kind === 'tiff' && tiff_gps_count($b, $off, $len) > 0) return true;
    if ($kind === 'iptc' && preg_match(GPS_IPTC_HINT, substr($b, $off, $len))) return true;
    if ($kind === 'png' && png_text_has_gps(substr($b, $off + 4, 4), substr($b, $off + 8, $len - 12))) return true;
  }
  $n = strlen($b);
  for ($p = 0; ($p = strpos($b, "Exif\0\0", $p)) !== false; $p += 6) {
    if (tiff_gps_count($b, $p + 6, $n - $p - 6) > 0) return true;
  }
  return preg_match(GPS_TEXT_HINT, $b) || preg_match(GPS_VIDEO_HINT, $b);
}

/* ---------------------------------------------------------------------------
 * Pulizia prima della pubblicazione: resta solo cio' che serve a mostrare
 * l'immagine (pixel compressi, profilo colore, orientamento, animazione).
 * Se ne vanno EXIF (posizione, autore, numero di serie, data), XMP, IPTC,
 * commenti, anteprime e tutto cio' che segue la fine dell'immagine.
 * I dati compressi si copiano cosi' come sono: nessuna perdita di qualita'.
 * Ogni funzione restituisce null se il file non ha la struttura attesa.
 * ------------------------------------------------------------------------- */

/* EXIF minimo: il solo orientamento. */
function tiff_orientation_only(int $o): string {
  return "II*\0" . pack('Vv', 8, 1) . pack('vvVvv', 0x0112, 3, 1, $o, 0) . pack('V', 0);
}

function jpeg_clean(string $b): ?string {
  if (substr($b, 0, 2) !== "\xFF\xD8") return null;
  $n = strlen($b); $p = 2;
  $o = orientation_of($b, 'image/jpeg');
  $out = ["\xFF\xD8"];
  $exif = '';
  if ($o !== 1) {
    $exif = "Exif\0\0" . tiff_orientation_only($o);
    $exif = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
  }
  while ($p + 2 <= $n) {
    if ($b[$p] !== "\xFF") return null;
    $m = ord($b[$p + 1]);
    if ($m === 0xFF) { $p++; continue; }                              // byte di riempimento
    if ($m === 0xD9) { $out[] = "\xFF\xD9"; return implode('', $out); }  // fine: la coda non si copia
    if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) { $out[] = substr($b, $p, 2); $p += 2; continue; }
    if ($p + 4 > $n) return null;
    $len = unpack('n', substr($b, $p + 2, 2))[1];
    if ($len < 2 || $p + 2 + $len > $n) return null;
    $head = substr($b, $p + 4, 12);
    $keep = match (true) {
      $m === 0xE0 => str_starts_with($head, "JFIF\0"),
      $m === 0xE2 => str_starts_with($head, "ICC_PROFILE\0"),
      $m === 0xEE => str_starts_with($head, 'Adobe'),                 // serve a interpretare i colori
      $m >= 0xE0 && $m <= 0xEF, $m === 0xFE => false,
      default => true,
    };
    if ($exif !== '' && $m !== 0xE0) { $out[] = $exif; $exif = ''; }   // subito dopo JFIF
    if ($keep) $out[] = substr($b, $p, 2 + $len);
    $p += 2 + $len;
    if ($m === 0xDA) {                                                // dati compressi fino al prossimo marcatore vero
      if (!preg_match('~\xFF[^\x00\xD0-\xD7\xFF]~', $b, $mm, PREG_OFFSET_CAPTURE, $p)) {
        $out[] = substr($b, $p);                                      // file troncato: si tiene com'e'
        return implode('', $out);
      }
      $out[] = substr($b, $p, $mm[0][1] - $p);
      $p = $mm[0][1];
    }
  }
  return null;
}

function png_clean(string $b): ?string {
  if (substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
  $o = orientation_of($b, 'image/png');
  $out = [substr($b, 0, 8)]; $p = 8; $n = strlen($b);
  while ($p + 12 <= $n) {
    $len = unpack('N', substr($b, $p, 4))[1]; $type = substr($b, $p + 4, 4);
    if ($p + 12 + $len > $n) return null;
    if ($type === 'eXIf') {
      if ($o !== 1) { $d = 'eXIf' . tiff_orientation_only($o); $out[] = pack('N', strlen($d) - 4) . $d . pack('N', crc32($d)); $o = 1; }
    } elseif (!in_array($type, ['tEXt', 'zTXt', 'iTXt', 'tIME'], true)) {
      $out[] = substr($b, $p, 12 + $len);
    }
    if ($type === 'IEND') return implode('', $out);
    $p += 12 + $len;
  }
  return null;
}

function webp_clean(string $b): ?string {
  if (substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WEBP') return null;
  $o = orientation_of($b, 'image/webp');
  $end = min(strlen($b), 8 + unpack('V', substr($b, 4, 4))[1]);       // oltre: coda estranea
  $out = ''; $p = 12;
  while ($p + 8 <= $end) {
    $type = substr($b, $p, 4); $len = unpack('V', substr($b, $p + 4, 4))[1];
    if ($p + 8 + $len > $end) return null;
    if (in_array($type, ['VP8 ', 'VP8L', 'VP8X', 'ANIM', 'ANMF', 'ALPH', 'ICCP'], true)) {
      $c = substr($b, $p, 8 + $len) . ($len & 1 ? "\0" : '');
      if ($type === 'VP8X') $c[8] = chr((ord($c[8]) & ~0x0C) | ($o !== 1 ? 0x08 : 0));   // bit EXIF e XMP
      $out .= $c;
    }
    $p += 8 + $len + ($len & 1);
  }
  if ($out === '') return null;
  if ($o !== 1) { $t = tiff_orientation_only($o); $out .= 'EXIF' . pack('V', strlen($t)) . $t; }
  return 'RIFF' . pack('V', strlen($out) + 4) . 'WEBP' . $out;
}

function gif_clean(string $b): ?string {
  if (!preg_match('~^GIF8[79]a~', $b) || strlen($b) < 14) return null;
  $n = strlen($b); $f = ord($b[10]);
  $p = 13 + ($f & 0x80 ? 3 << (($f & 7) + 1) : 0);
  $out = [substr($b, 0, $p)];
  $skip = function (int $q) use ($b, $n): ?int {                      // fine di una catena di sotto-blocchi
    while ($q < $n) { $l = ord($b[$q]); $q += 1 + $l; if ($l === 0) return $q; }
    return null;
  };
  while ($p < $n) {
    $c = ord($b[$p]);
    if ($c === 0x3B) { $out[] = "\x3B"; return implode('', $out); }
    if ($c === 0x21 && $p + 2 < $n) {
      $q = $skip($p + 2);
      if ($q === null) return null;
      $label = ord($b[$p + 1]);
      $app = substr($b, $p + 3, 11);
      if ($label !== 0xFE && ($label !== 0xFF || in_array($app, ['NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'], true))) $out[] = substr($b, $p, $q - $p);
      $p = $q;
    } elseif ($c === 0x2C && $p + 10 < $n) {
      $f = ord($b[$p + 9]);
      $q = $skip($p + 10 + ($f & 0x80 ? 3 << (($f & 7) + 1) : 0) + 1);
      if ($q === null) return null;
      $out[] = substr($b, $p, $q - $p);
      $p = $q;
    } else return null;
  }
  return null;
}

/* Pulisce il file sul posto. Risultato:
 *   ok         false: contiene una posizione che non si riesce a togliere;
 *   location   c'era una posizione, ed e' stata tolta;
 *   metadata   e' stato tolto qualcosa (posizione compresa);
 *   reencoded  struttura insolita con una posizione dentro: immagine risalvata. */
function clean_image(string $path, string $mime): array {
  $loc = has_location($path, $mime);
  $b = (string) file_get_contents($path);
  $c = match ($mime) {
    'image/jpeg' => jpeg_clean($b),
    'image/png'  => png_clean($b),
    'image/webp' => webp_clean($b),
    'image/gif'  => gif_clean($b),
    default      => null,
  };
  $changed = $c !== null && $c !== $b;
  if ($changed && file_put_contents($path, $c) !== strlen($c)) return ['ok' => false, 'location' => $loc, 'metadata' => false, 'reencoded' => false];
  $re = false;
  if ($c === null || ($loc && has_location($path, $mime))) {          // struttura non riconosciuta
    $re = reencode_plain($path, $mime);
    if ($loc && (!$re || has_location($path, $mime))) return ['ok' => false, 'location' => true, 'metadata' => false, 'reencoded' => $re];
  }
  return ['ok' => true, 'location' => $loc, 'metadata' => $changed || $re, 'reencoded' => $re];
}

/* ---------------------------------------------------------------------------
 * Orientamento EXIF.
 * I telefoni salvano molte foto verticali come orizzontali piu' un'etichetta
 * che dice di ruotarle: i browser la rispettano, GD no. Tutto cio' che GD
 * produce (miniature, versioni ridotte) va quindi ruotato qui.
 * ------------------------------------------------------------------------- */
function orientation_of(string $bin, string $mime): int {
  foreach (meta_blocks($bin, $mime) as [$kind, $off, $len]) {
    if ($kind === 'tiff') return tiff_orientation($bin, $off, $len);
  }
  return 1;
}

function image_orientation(string $path, string $mime): int {
  $b = @file_get_contents($path);
  return $b === false ? 1 : orientation_of($b, $mime);
}

/* Applica l'orientamento (1-8) a un'immagine GD; restituisce quella giusta. */
function orient_gd($img, int $o) {
  switch ($o) {
    case 2: imageflip($img, IMG_FLIP_HORIZONTAL); return $img;
    case 3: return imagerotate($img, 180, 0);
    case 4: imageflip($img, IMG_FLIP_VERTICAL); return $img;
    case 5: imageflip($img, IMG_FLIP_HORIZONTAL); return imagerotate($img, 90, 0);
    case 6: return imagerotate($img, -90, 0);
    case 7: imageflip($img, IMG_FLIP_HORIZONTAL); return imagerotate($img, -90, 0);
    case 8: return imagerotate($img, 90, 0);
  }
  return $img;
}

/* ---------------------------------------------------------------------------
 * Il lavoro vero: decodifica, orienta, ridimensiona, salva.
 * - controlla i pixel PRIMA di decodificare (difesa in profondita' oltre a
 *   upload.php punto 3b);
 * - scrive su un file temporaneo e poi lo rinomina: una richiesta
 *   concorrente non trova mai un file a meta'.
 * ------------------------------------------------------------------------- */
function render_scaled(string $src, string $dst, string $mime, string $out, int $maxW, int $maxH, int $quality): bool {
  global $MAX_PIXELS;
  if (!function_exists('imagecreatefromstring') || !is_file($src)) return false;

  $gi = @getimagesize($src);
  if (!is_array($gi) || ($gi[0] ?? 0) < 1 || ($gi[1] ?? 0) < 1) return false;
  if ($gi[0] * $gi[1] > $MAX_PIXELS) return false;

  $bin = (string) @file_get_contents($src);
  $img = @imagecreatefromstring($bin);
  if (!$img) return false;
  $img = orient_gd($img, orientation_of($bin, $mime));
  unset($bin);

  $ow = imagesx($img); $oh = imagesy($img);
  $scale = min(1.0, $maxW / $ow, $maxH / $oh);
  $tw = max(1, (int)round($ow * $scale));
  $th = max(1, (int)round($oh * $scale));

  $res = imagecreatetruecolor($tw, $th);
  if ($out === 'image/jpeg') {                 // niente trasparenza: fondo bianco, non nero
    imagefill($res, 0, 0, imagecolorallocate($res, 255, 255, 255));
  } else {
    imagealphablending($res, false);
    imagesavealpha($res, true);
  }
  imagecopyresampled($res, $img, 0, 0, 0, 0, $tw, $th, $ow, $oh);
  imagedestroy($img);

  @mkdir(dirname($dst), 0775, true);
  $tmp = $dst . '.tmp-' . bin2hex(random_bytes(4));
  switch ($out) {
    case 'image/jpeg': $ok = imagejpeg($res, $tmp, $quality); break;
    case 'image/png':  $ok = imagepng($res,  $tmp, 6);        break;
    case 'image/gif':  $ok = imagegif($res,  $tmp);           break;
    case 'image/webp': $ok = imagewebp($res, $tmp, $quality); break;
    default:           $ok = false;
  }
  imagedestroy($res);

  if ($ok && @rename($tmp, $dst)) return true;
  @unlink($tmp);
  return false;
}

/* Esegue un lavoro GD sotto lock e senza mai lanciare: un errore di GD (in
 * PHP 8 molti sono ValueError) viene registrato e diventa "non fatto". In
 * upload.php un errore fatale lascerebbe l'originale senza la sua riga. */
function gd_job(string $what, callable $fn): bool {
  try {
    return (bool) with_gd_lock($fn);
  } catch (Throwable $e) {
    error_log("gallery: $what non riuscita — " . $e->getMessage());
    return false;
  }
}

/* Miniatura: lato lungo $THUMB_MAX_W, in WebP (~60% in meno). Il file si
 * chiama come l'originale anche se dentro c'e' un WebP: il tipo da dichiarare
 * lo dice file_mime(), cosi' valgono anche le miniature di prima. */
function make_thumb(string $src, string $dst, string $mime): bool {
  global $THUMB_MAX_W;
  return gd_job('miniatura di ' . basename($src),
    fn() => render_scaled($src, $dst, $mime, 'image/webp', $THUMB_MAX_W, $THUMB_MAX_W, 82));
}

/* Tipo vero di un'immagine prodotta da qui, dai primi byte. */
function file_mime(string $path, string $default): string {
  $h = (string) @file_get_contents($path, false, null, 0, 12);
  if (str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WEBP') return 'image/webp';
  if (str_starts_with($h, "\x89PNG")) return 'image/png';
  if (str_starts_with($h, "\xFF\xD8")) return 'image/jpeg';
  if (str_starts_with($h, 'GIF8')) return 'image/gif';
  return $default;
}

/* Versione ridotta in WebP, larga $w (vedi derived_width()). Se pesa quanto
 * l'originale o di piu' (capita con le schermate a pochi colori) non serve:
 * al suo posto resta un file vuoto, che vuol dire "manda l'originale". */
function make_derived(string $src, string $dst, string $mime, int $w): bool {
  return gd_job("versione da $w px di " . basename($src),
    function () use ($src, $dst, $mime, $w) {
      if (is_file($dst)) return true;
      $new = $dst . '.tmp-new';
      if (!render_scaled($src, $new, $mime, 'image/webp', $w, PHP_INT_MAX, 82)) return false;
      clearstatcache();
      if (filesize($new) >= filesize($src)) file_put_contents($new, '');
      return rename($new, $dst);
    });
}

/* Ultima risorsa di clean_image(): immagine risalvata senza metadati,
 * con l'orientamento applicato ai pixel. Per JPEG e WebP comporta una
 * nuova compressione. */
function reencode_plain(string $path, string $mime): bool {
  return gd_job('pulizia dei metadati di ' . basename($path), function () use ($path, $mime) {
    $gi = @getimagesize($path);
    if (!is_array($gi)) return false;
    $tmp = $path . '.clean';
    $ok = render_scaled($path, $tmp, $mime, $mime, PHP_INT_MAX, PHP_INT_MAX, 92);
    return $ok && @rename($tmp, $path);
  });
}

/* ---------------------------------------------------------------------------
 * Ritaglio e zone coperte.
 * ------------------------------------------------------------------------- */

/* Piu' fotogrammi: GD ne terrebbe uno solo. */
function is_animated(string $bin, string $mime): bool {
  return match ($mime) {
    'image/gif'  => preg_match_all('~\x21\xF9\x04.{4}\x00[\x2C\x21]~s', $bin) > 1,
    'image/png'  => ($p = strpos($bin, 'acTL')) !== false && $p < (int) strpos($bin, 'IDAT'),
    'image/webp' => substr($bin, 12, 4) === 'VP8X' && (ord($bin[20]) & 0x02) !== 0,
    default      => false,
  };
}

/* Chunk di un WebP: [tipo, dati]. */
function webp_chunks(string $b): array {
  $out = []; $p = 12; $n = strlen($b);
  while ($p + 8 <= $n) {
    $len = unpack('V', substr($b, $p + 4, 4))[1];
    $out[] = [substr($b, $p, 4), substr($b, $p + 8, $len)];
    $p += 8 + $len + ($len & 1);
  }
  return $out;
}

/* Riporta nel file risalvato da GD ($new) il profilo colore dell'originale
 * ($old, stesso formato): GD lo perde, e le schermate di uno schermo ad ampia
 * gamma cambierebbero tinta. Solo profili RGB, come i pixel che scrive GD. */
function carry_profile(string $old, string $new, string $mime): string {
  $rgb = fn(string $icc): bool => substr($icc, 16, 4) === 'RGB ';
  if ($mime === 'image/jpeg') {
    $segs = ''; $p = 2; $n = strlen($old); $first = true;
    while ($p + 4 <= $n && $old[$p] === "\xFF") {
      $m = ord($old[$p + 1]);
      if ($m === 0xFF) { $p++; continue; }
      if ($m === 0xDA || $m === 0xD9) break;
      $len = unpack('n', substr($old, $p + 2, 2))[1];
      if ($m === 0xE2 && substr($old, $p + 4, 12) === "ICC_PROFILE\0") {
        if ($first && !$rgb(substr($old, $p + 18, 20))) return $new;
        $first = false; $segs .= substr($old, $p, 2 + $len);
      }
      $p += 2 + $len;
    }
    if ($segs === '') return $new;
    $at = substr($new, 2, 2) === "\xFF\xE0" ? 4 + unpack('n', substr($new, 4, 2))[1] : 2;    // dopo JFIF
    return substr($new, 0, $at) . $segs . substr($new, $at);
  }
  if ($mime === 'image/png') {
    $keep = ''; $p = 8; $n = strlen($old);
    while ($p + 12 <= $n) {
      $len = unpack('N', substr($old, $p, 4))[1]; $type = substr($old, $p + 4, 4);
      if ($type === 'IDAT' || $type === 'PLTE') break;
      if ($type === 'iCCP') {
        $d = substr($old, $p + 8, $len); $z = strpos($d, "\0");
        if ($z === false || !$rgb((string) @gzuncompress(substr($d, $z + 2)))) return $new;
      }
      if (in_array($type, ['iCCP', 'sRGB', 'gAMA', 'cHRM', 'cICP'], true)) $keep .= substr($old, $p, 12 + $len);
      $p += 12 + $len;
    }
    return substr($new, 0, 33) . $keep . substr($new, 33);                                     // dopo IHDR
  }
  if ($mime === 'image/webp') {
    $icc = null;
    foreach (webp_chunks($old) as [$t, $d]) if ($t === 'ICCP') $icc = $d;
    if ($icc === null || !$rgb($icc)) return $new;
    $gi = getimagesizefromstring($new); $flags = 0x20; $rest = '';
    foreach (webp_chunks($new) as [$t, $d]) {
      if ($t === 'VP8X') { $flags |= ord($d[0]); continue; }
      if ($t === 'ALPH' || ($t === 'VP8L' && ord($d[4]) & 0x10)) $flags |= 0x10;
      $rest .= $t . pack('V', strlen($d)) . $d . (strlen($d) & 1 ? "\0" : '');
    }
    $x = pack('V', $flags) . substr(pack('V', $gi[0] - 1), 0, 3) . substr(pack('V', $gi[1] - 1), 0, 3);
    $body = 'WEBPVP8X' . pack('V', 10) . $x . 'ICCP' . pack('V', strlen($icc)) . $icc . (strlen($icc) & 1 ? "\0" : '') . $rest;
    return 'RIFF' . pack('V', strlen($body)) . $body;
  }
  return $new;
}

/* Copre di nero pieno le zone $covers e poi ritaglia $crop ([x, y, larghezza,
 * altezza], in pixel dell'immagine come si vede). I pixel coperti si perdono
 * davvero: il file nuovo nasce da quelli neri, quindi niente sfocature o
 * quadrettature, da cui un testo si puo' ricostruire. Orientamento applicato
 * ai pixel. PNG e WebP senza perdita restano tali; le GIF diventano PNG. */
function render_edit(string $src, string $dst, string $mime, ?array $crop, array $covers): bool {
  return gd_job('modifica di ' . basename($src), function () use ($src, $dst, $mime, $crop, $covers) {
    global $MAX_PIXELS;
    $gi = @getimagesize($src);
    if (!is_array($gi) || $gi[0] * $gi[1] > $MAX_PIXELS) return false;
    $bin = (string) @file_get_contents($src);
    $img = @imagecreatefromstring($bin);
    if (!$img) return false;
    imagepalettetotruecolor($img);
    $img = orient_gd($img, orientation_of($bin, $mime));
    imagealphablending($img, false);
    $black = imagecolorallocatealpha($img, 0, 0, 0, 0);
    foreach ($covers as [$x, $y, $w, $h]) {
      if (!imagefilledrectangle($img, $x, $y, $x + $w - 1, $y + $h - 1, $black)) return false;
    }
    if ($crop) {
      [$x, $y, $w, $h] = $crop;
      $cut = imagecreatetruecolor($w, $h);
      imagealphablending($cut, false);
      if (!imagecopy($cut, $img, 0, 0, $x, $y, $w, $h)) return false;
      $img = $cut;
    }
    imagesavealpha($img, true);
    $lossless = $mime === 'image/webp' && in_array('VP8L', array_column(webp_chunks($bin), 0), true);
    $ok = match ($mime) {
      'image/jpeg' => imagejpeg($img, $dst, 92),
      'image/webp' => imagewebp($img, $dst, $lossless ? IMG_WEBP_LOSSLESS : 92),
      default      => imagepng($img, $dst, 6),
    };
    unset($img, $cut);
    if (!$ok) return false;
    $new = (string) file_get_contents($dst);
    $out = carry_profile($bin, $new, $mime);
    if ($out !== $new && @getimagesizefromstring($out)) $ok = file_put_contents($dst, $out) === strlen($out);
    return $ok;
  });
}

/* ---------------------------------------------------------------------------
 * Versioni ridotte (?w=) e percorsi.
 * ------------------------------------------------------------------------- */

/* Larghezza da servire per una richiesta ?w=: la prima fra $DERIVED_WIDTHS
 * che basta, purche' piu' stretta dell'originale; 0 = servi l'originale.
 * Solo larghezze fisse: niente disco riempito chiedendo ?w=1, ?w=2, ...
 * Le GIF restano originali (GD perderebbe l'animazione). */
function derived_width(int $want, int $origW, string $mime): int {
  global $DERIVED_WIDTHS;
  if ($want <= 0 || $mime === 'image/gif') return 0;
  foreach ($DERIVED_WIDTHS as $w) {
    if ($w >= $want) return $w < $origW ? $w : 0;
  }
  return 0;
}

/* Le larghezze ridotte che hanno senso per un'immagine (per srcset). */
function derived_widths_for(int $origW, string $mime): array {
  global $DERIVED_WIDTHS;
  if ($mime === 'image/gif') return [];
  return array_values(array_filter($DERIVED_WIDTHS, fn($w) => $w < $origW));
}

function upload_path(string $filename): string {
  global $UPLOADS;
  return rtrim($UPLOADS, '/') . '/' . $filename;
}

function thumb_path(string $filename): string {
  global $THUMBS;
  return rtrim($THUMBS, '/') . '/' . $filename;
}

function derived_path(string $filename, int $w): string {
  return thumb_path($filename) . '.w' . $w . '.webp';
}

/* Anteprima per chat e social: JPEG, perche' non tutti leggono il WebP. */
const PREVIEW_SIDE = 1200;
function preview_path(string $filename): string { return thumb_path($filename) . '.og.jpg'; }

/* Toglie le versioni ridotte di un file (si rigenerano alla richiesta). */
function remove_derived(string $filename): int {
  $n = 0;
  foreach (glob(thumb_path($filename) . '.w*.webp') ?: [] as $f) $n += (int) @unlink($f);
  $n += (int) @unlink(preview_path($filename));
  return $n;
}

/* ---------------------------------------------------------------------------
 * Indirizzi pubblici e snippet.
 * ------------------------------------------------------------------------- */

/* Indirizzi pubblici (hotlink) di originale e miniatura. */
function public_urls(string $short): array {
  global $BASE_URL;
  return ['url' => $BASE_URL . '/i/' . $short, 'thumb' => $BASE_URL . '/t/' . $short];
}

/* Un'immagine sostituita mantiene codice e link ma cambia file:
 * CODICE.png -> CODICE.r1766650000.png (vedi replace_image in _ingest.php).
 * Il numero sta nel nome, cosi' miniature, versioni ridotte ed ETag della
 * vecchia e della nuova non si confondono mai. 0 = mai sostituita. */
function image_rev(string $filename): int {
  return preg_match('~\.r(\d+)\.[a-z]+$~', $filename, $m) ? (int) $m[1] : 0;
}

/* Versione da mettere negli indirizzi (?v=) di originale e versioni ridotte:
 * quella della pipeline, piu' quella del file se l'immagine e' stata sostituita. */
function image_version(string $filename): string {
  $rev = image_rev($filename);
  return IMAGE_PIPELINE . ($rev ? ".$rev" : '');
}

/* Versione della miniatura: cambia quando la si rigenera, cosi' l'indirizzo
 * negli snippet cambia e non resta in cache per un anno. */
function thumb_version(string $filename): string {
  $t = thumb_path($filename); $rev = image_rev($filename);
  return (is_file($t) ? (int) filemtime($t) : 0) . ($rev ? ".$rev" : '');
}

/* Dati da cui nascono gli snippet (URL, Markdown, BBCode, HTML, Hugo...).
 * I formati veri e propri sono definiti in un solo posto, il JavaScript di
 * _theme.php: qui si preparano solo i dati, per la pagina e per le risposte
 * JSON di upload.php. */
function snippet_data(array $r): array {
  $u = public_urls((string) $r['short']);
  $u['thumb'] .= '?v=' . thumb_version((string) ($r['filename'] ?? ''));
  return ['id' => (string) $r['short']] + $u + [
    'width'  => (int) ($r['width'] ?? 0),
    'height' => (int) ($r['height'] ?? 0),
    'title'  => (string) ($r['title'] ?? ''),
    'alt'    => (string) ($r['alt'] ?? ''),
    'folder' => (string) ($r['folder'] ?? ''),
    'sizes'  => derived_widths_for((int) ($r['width'] ?? 0), (string) ($r['mime'] ?? '')),
    'pv'     => image_rev((string) ($r['filename'] ?? '')) ? image_version((string) $r['filename']) : IMAGE_PIPELINE,
  ];
}

/* Attributo data-snip pronto per l'HTML (JSON con escape per attributo). */
function snippet_attr(array $r): string {
  $json = json_encode(snippet_data($r), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  return 'data-snip="' . htmlspecialchars((string) $json, ENT_QUOTES) . '"';
}

/* Il componente "copia": pulsante nel formato in uso + tutti gli altri.
 * I pulsanti li riempie il JavaScript del tema. Un'immagine privata non ha
 * indirizzi pubblici: al loro posto, il rimando ai link a scadenza. */
function snippet_box(array $r, string $label = 'link &amp; embed'): string {
  if (!empty($r['private'])) {
    return '<div class="snip snip-private" data-private="' . htmlspecialchars((string) $r['short'], ENT_QUOTES) . '">'
         . '<span class="use priv">privata</span> nessun indirizzo pubblico: si condivide con un link a scadenza</div>';
  }
  return '<div class="snip" ' . snippet_attr($r) . '>'
       . '<button type="button" class="snip-copy" data-snip-copy>copia</button>'
       . '<details><summary>' . $label . '</summary><div class="copies" data-snip-all></div></details>'
       . '</div>';
}

/* Indirizzi per le pagine dietro login (galleria, pannello): le immagini
 * private o nel cestino, che /i/ non serve, passano da view.php. */
function ui_hidden(array $r): bool {
  return !empty($r['private']) || ($r['deleted_at'] ?? null) !== null;
}
function ui_thumb_url(array $r): string {
  global $BASE_URL;
  return $BASE_URL . '/' . (ui_hidden($r) ? 'view.php' : 'i.php') . '?c=' . $r['short'] . '&thumb=1&v=' . thumb_version((string) $r['filename']);
}
/* srcset e sizes per la griglia, che ritaglia le miniature in un quadrato di
 * circa 290 px: un'immagine larga va chiesta piu' larga del riquadro, in
 * proporzione, altrimenti viene ingrandita e si vede sfocata. */
function ui_srcset(array $r, int $box = 290): string {
  global $BASE_URL;
  $w = (int) $r['width'];
  $ws = derived_widths_for($w, (string) $r['mime']);
  if (!$ws) return '';
  $u = $BASE_URL . '/' . (ui_hidden($r) ? 'view.php' : 'i.php') . '?c=' . $r['short'] . '&v=' . image_version((string) $r['filename']) . '&w=';
  $set = implode(', ', array_map(fn($x) => $u . $x . ' ' . $x . 'w', $ws));
  return ' srcset="' . htmlspecialchars($set, ENT_QUOTES) . '" sizes="' . shot_box($r, $box) . 'px"';
}
function shot_box(array $r, int $box = 290): int {
  return (int) ceil($box * max(1, (int) $r['width'] / max(1, (int) $r['height'])));
}
function ui_full_url(array $r): string {
  global $BASE_URL;
  $v = image_rev((string) $r['filename']) ? 'v=' . image_version((string) $r['filename']) : '';
  return ui_hidden($r) ? $BASE_URL . '/view.php?c=' . $r['short'] . ($v ? "&$v" : '') : $BASE_URL . '/i/' . $r['short'] . ($v ? "?$v" : '');
}

/* ---------------------------------------------------------------------------
 * Consegna: originale, miniatura o versione ridotta, con le intestazioni
 * ------------------------------------------------------------------------- */

/* Manda l'immagine $r (filename, mime, width) e termina la richiesta.
 * $cache: 'public' (i.php: immutabile solo con la ?v= giusta, altrimenti un
 * giorno), 'private' (view.php, dietro login), oppure un
 * intero: i secondi che restano a un link a scadenza (nessuna cache oltre). */
function send_image(array $r, bool $wantThumb, int $wantW, $cache = 'public', string $name = ''): void {
  global $USE_THUMBS;
  $fname = $r['filename'];
  $mime  = $r['mime'];
  $full_path  = upload_path($fname);
  $thumb_path = thumb_path($fname);
  if (!is_file($full_path)) { http_response_code(404); exit; }

  $serve_path = $full_path;
  $serve_mime = $mime;
  $name = $name !== '' ? $name : $fname;
  $serve_name = $name;
  $fallback   = false;     // chiesta una versione ridotta, servito l'originale per ripiego

  // Miniatura: se manca prova a generarla, altrimenti l'originale
  if ($wantThumb && $USE_THUMBS) {
    if (!is_file($thumb_path)) make_thumb($full_path, $thumb_path, $mime);
    if (is_file($thumb_path)) {
      $serve_path = $thumb_path;
      $serve_mime = file_mime($thumb_path, $mime);
      if ($serve_mime === 'image/webp') $serve_name = pathinfo($name, PATHINFO_FILENAME) . '.webp';
    }
  }

  // Versione ridotta: ?w=640 -> WebP, prodotta una volta e poi servita dal
  // disco. Larghezze ammesse e regole in derived_width().
  $dw = $wantThumb ? 0 : derived_width($wantW, (int) $r['width'], $mime);
  if ($dw > 0) {
    $dpath = derived_path($fname, $dw);
    if (!is_file($dpath)) make_derived($full_path, $dpath, $mime, $dw);
    if (is_file($dpath) && filesize($dpath) === 0) {
      // la versione ridotta peserebbe di piu': va bene l'originale
    } elseif (is_file($dpath)) {
      $serve_path = $dpath;
      $serve_mime = 'image/webp';
      $serve_name = pathinfo($name, PATHINFO_FILENAME) . '.w' . $dw . '.webp';
    } else {
      $fallback = true;    // GD occupato o in errore: per ora l'originale
    }
  }

  header("Content-Type: " . $serve_mime);
  header('Content-Disposition: inline; filename="' . preg_replace('~[^A-Za-z0-9._-]~', '', $serve_name) . '"');
  header("X-Content-Type-Options: nosniff");

  if ($cache === 'public') {
    // endpoint pubblico per hotlink: consente l'embed cross-origin
    header("Cross-Origin-Resource-Policy: cross-origin");
    header("Access-Control-Allow-Origin: *");
    // Un'immagine si puo' sostituire senza cambiare link, e miniature e
    // versioni ridotte si rigenerano: un anno solo se l'indirizzo porta la
    // versione attuale (?v=), altrimenti un giorno, poi il browser chiede
    // conferma (304 se non e' cambiata). Il ripiego sull'originale al posto
    // di una versione ridotta: un minuto.
    $current = $wantThumb ? thumb_version($fname) : image_version($fname);
    if ($fallback) header("Cache-Control: public, max-age=60");
    elseif (get_str('v') === $current) header("Cache-Control: public, max-age=31536000, immutable");
    else header("Cache-Control: public, max-age=86400");
  } elseif ($cache === 'private') {
    header("Cross-Origin-Resource-Policy: same-origin");
    header("Cache-Control: private, max-age=3600");
  } elseif (str_starts_with((string) $cache, 'album:')) {
    album_cache((string) $cache);
  } else {
    // link a scadenza: chi lo apre puo' incollarlo altrove (anteprime di
    // Telegram, forum), ma nessuna cache deve tenerlo oltre la scadenza
    header("Cross-Origin-Resource-Policy: cross-origin");
    header("Cache-Control: private, max-age=" . max(0, min((int) $cache, 3600)));
    header("X-Robots-Tag: noindex, nofollow");
  }

  send_body($serve_path);
}

/* Album condiviso ("album:SECONDI" che restano): solo per la pagina
 * dell'album, e mai in memoria oltre la scadenza. */
function album_cache(string $cache): void {
  header("Cross-Origin-Resource-Policy: same-origin");
  header("Cache-Control: private, max-age=" . max(0, min((int) substr($cache, 6), 3600)));
  header("X-Robots-Tag: noindex, nofollow");
}

/* Anteprima JPEG (lato lungo PREVIEW_SIDE), prodotta una volta sola. */
function send_preview(array $r, string $cache): void {
  $src = upload_path($r['filename']); $dst = preview_path($r['filename']);
  if (is_file($src) && !is_file($dst)) {
    gd_job('anteprima di ' . basename($src), fn() => render_scaled($src, $dst, $r['mime'], 'image/jpeg', PREVIEW_SIDE, PREVIEW_SIDE, 82));
  }
  clearstatcache(true, $dst);
  if (!is_file($dst)) { http_response_code(is_file($src) ? 503 : 404); exit; }
  header('Content-Type: image/jpeg');
  header('Content-Disposition: inline; filename="anteprima.jpg"');
  header('X-Content-Type-Options: nosniff');
  if ($cache === 'public') header('Cache-Control: public, max-age=86400'); else album_cache($cache);
  send_body($dst);
}

/* Corpo della risposta, con ETag e 304; termina la richiesta. */
function send_body(string $serve_path): void {
  $mtime = @filemtime($serve_path) ?: time();
  $etag  = '"' . sha1($serve_path . '|' . $mtime . '|' . filesize($serve_path)) . '"';
  header("ETag: " . $etag);
  header("Last-Modified: " . gmdate("D, d M Y H:i:s", $mtime) . " GMT");
  if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit;
  }

  header("Content-Length: " . filesize($serve_path));
  readfile($serve_path);
  exit;
}
