<?php
/* =========================================================================
 * Gallery – ingresso di un'immagine nell'archivio
 * ---------------------------------------------------------------------------
 * Il percorso di upload.php, diventato una funzione (Tranche 5) perche' ora
 * le immagini arrivano anche dal bot Telegram, che le scarica: non sono
 * "uploaded files" e move_uploaded_file() le rifiuterebbe.
 *
 * ingest_image($path, $opt) controlla, ripulisce e salva il file:
 *   tipo (finfo) -> pixel prima di decodificare (bombe) -> posizione e
 *   dati personali tolti -> misure con orientamento -> doppioni (sha256) -> file, miniatura,
 *   riga nel DB (e se la riga fallisce, via il file).
 * Opzioni: folder, title, alt, private (bool), uploaded (true = file di un
 * form, si sposta con move_uploaded_file).
 * Risultato: ['ok' => true, 'row' => riga, 'duplicate', 'restored',
 * 'location_removed', 'metadata_removed'] oppure ['ok' => false, 'code' => HTTP, 'error' => testo].
 * ========================================================================= */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_images.php';
require_once __DIR__ . '/_archive.php';     // norm_folder()

function ingest_fail(int $code, string $msg): array { return ['ok' => false, 'code' => $code, 'error' => $msg]; }

/* Controlli e pulizia, comuni a un caricamento e a una sostituzione: tipo,
 * pixel, dati nascosti, misure. Il file viene ripulito sul posto. */
function prepare_image(string $path): array {
  global $ALLOWED, $MAX_BYTES, $MAX_PIXELS;

  /* 2) Dimensione del file */
  $size = is_file($path) ? (int) filesize($path) : 0;
  if ($size <= 0) return ingest_fail(400, "empty upload");
  if ($size > $MAX_BYTES) return ingest_fail(400, "too large (max " . (int) $MAX_BYTES . " bytes)");

  /* 3) MIME */
  $fi = finfo_open(FILEINFO_MIME_TYPE);
  $mime = finfo_file($fi, $path);
  finfo_close($fi);
  if (!isset($ALLOWED[$mime])) return ingest_fail(415, "unsupported mime: " . $mime);
  $ext = $ALLOWED[$mime];

  /* 3b) Dimensioni in pixel — PRIMA di qualunque decodifica.
   * getimagesize() legge solo l'intestazione: una "decompression bomb" (file
   * piccolo che dichiara decine di migliaia di pixel per lato) verrebbe
   * altrimenti espansa in RAM da GD fino a saturare la memoria della macchina.
   * Il controllo avviene sul file temporaneo: una bomba non tocca mai uploads/. */
  $gi = @getimagesize($path);
  if (!is_array($gi) || ($gi[0] ?? 0) < 1 || ($gi[1] ?? 0) < 1) return ingest_fail(415, "immagine non leggibile o corrotta");
  if ($gi[0] * $gi[1] > $MAX_PIXELS) {
    return ingest_fail(413, sprintf("immagine troppo grande: %d×%d = %.1f megapixel (max %.0f)",
      $gi[0], $gi[1], ($gi[0] * $gi[1]) / 1e6, $MAX_PIXELS / 1e6));
  }

  /* 3c) Pulizia: via posizione, autore, numeri di serie, commenti e tutto
   * cio' che segue l'immagine, prima che il file diventi pubblico. I pixel
   * restano identici; solo una posizione in una struttura sconosciuta fa
   * risalvare l'immagine, e se nemmeno questo basta si rifiuta. */
  $shaSent = hash_file('sha256', $path);
  $clean = clean_image($path, $mime);
  if (!$clean['ok']) return ingest_fail(422, "l'immagine contiene dati di posizione che non si riescono a togliere: caricamento rifiutato");
  $gi = @getimagesize($path) ?: $gi;
  $done = ['location_removed' => $clean['location'], 'metadata_removed' => $clean['metadata']];

  /* 3d) Misure come le mostra il browser: con orientamento EXIF da 5 a 8 la
   * foto e' salvata coricata, quindi larghezza e altezza vanno scambiate. */
  $w = (int) $gi[0];
  $h = (int) $gi[1];
  if (image_orientation($path, $mime) >= 5) [$w, $h] = [$h, $w];

  return ['ok' => true, 'mime' => $mime, 'ext' => $ext, 'width' => $w, 'height' => $h,
          'sha' => hash_file('sha256', $path), 'sha_sent' => $shaSent, 'done' => $done];
}

/* Porta il file in uploads/. $uploaded: viene da un form (move_uploaded_file). */
function store_original(string $path, string $dest, bool $uploaded): bool {
  global $UPLOADS;
  if (!is_dir($UPLOADS)) @mkdir($UPLOADS, 0775, true);
  $moved = $uploaded ? move_uploaded_file($path, $dest) : @rename($path, $dest);
  if (!$moved && !$uploaded && @copy($path, $dest)) { @unlink($path); $moved = true; }   // altro filesystem
  // come move_uploaded_file(): 0666 meno l'umask (un temporaneo nasce 0600, e
  // il backup, che legge uploads/ come utente normale, non lo leggerebbe)
  if ($moved && !$uploaded) @chmod($dest, 0666 & ~umask());
  return $moved;
}

function ingest_image(string $path, array $opt = []): array {
  global $USE_THUMBS;

  /* 2-3) Controlli e pulizia */
  $p = prepare_image($path);
  if (!$p['ok']) return $p;
  ['mime' => $mime, 'ext' => $ext, 'width' => $w, 'height' => $h, 'sha' => $sha, 'sha_sent' => $shaSent, 'done' => $done] = $p;

  /* 4) Album */
  $folder = norm_folder($opt['folder'] ?? '');

  /* 4b) Doppioni: la stessa immagine, byte per byte (dopo la pulizia, o cosi'
   * com'era arrivata), e' gia' in archivio? Allora si restituisce quella; se e' nel
   * cestino viene ripristinata con i suoi indirizzi di prima. Fra piu' righe
   * con lo stesso file (solo in un DB precedente alla v4) si preferisce una
   * visibile, poi quella nello stesso album, poi la piu' vecchia. Se il DB
   * non risponde si prosegue: l'inserimento fallira' comunque in modo pulito. */
  $existing = null;
  try {
    $q = db()->prepare("SELECT * FROM images WHERE sha256 IN (?,?) ORDER BY (deleted_at IS NULL) DESC, (COALESCE(folder,'')=?) DESC, id ASC");
    $q->execute([$sha, $shaSent, $folder]);
    foreach ($q->fetchAll() as $r) {
      if (is_file(upload_path($r['filename']))) { $existing = $r; break; }
    }
  } catch (Throwable $e) {
    error_log('gallery upload: ricerca doppioni non riuscita — ' . $e->getMessage());
  }
  if ($existing) {
    $restored = $existing['deleted_at'] !== null;
    if ($restored) {
      db()->prepare("UPDATE images SET deleted_at=NULL WHERE id=?")->execute([$existing['id']]);
      $existing['deleted_at'] = null;
    }
    return ['ok' => true, 'row' => $existing, 'duplicate' => true, 'restored' => $restored] + $done;
  }

  /* 5) Identificativi */
  $short  = shortcode(7);
  $delkey = bin2hex(random_bytes(8));
  $fname  = $short . "." . $ext;
  $dest   = upload_path($fname);

  /* 6) File */
  if (!store_original($path, $dest, !empty($opt['uploaded']))) return ingest_fail(500, "store failed");

  /* 8) Miniatura (se fallisce, i.php ritenta alla prima richiesta) */
  if ($USE_THUMBS) make_thumb($dest, thumb_path($fname), $mime);

  /* 9) Riga nel DB. Il file e' gia' su disco: se l'inserimento fallisce
   * (disco pieno, DB bloccato, collisione di codice) resterebbe un file
   * orfano, invisibile dall'interfaccia ma che occupa spazio per sempre. */
  $row = [
    'short'      => $short,
    'filename'   => $fname,
    'mime'       => $mime,
    'size'       => (int) filesize($dest),
    'width'      => $w,
    'height'     => $h,
    'title'      => ($opt['title'] ?? '') !== '' ? (string) $opt['title'] : null,
    'alt'        => ($opt['alt'] ?? '') !== '' ? (string) $opt['alt'] : null,
    'delkey'     => $delkey,
    'created_at' => time(),
    'folder'     => $folder,
    'sha256'     => $sha,
    'private'    => empty($opt['private']) ? 0 : 1,
  ];
  try {
    db()->prepare("INSERT INTO images(" . implode(',', array_keys($row)) . ")
                   VALUES(" . implode(',', array_fill(0, count($row), '?')) . ")")
        ->execute(array_values($row));
  } catch (Throwable $e) {
    @unlink($dest);                 // niente riga, niente file
    @unlink(thumb_path($fname));    // e nemmeno la miniatura
    error_log('gallery upload: insert fallito per ' . $fname . ' — ' . $e->getMessage());
    return ingest_fail(500, "salvataggio non riuscito");
  }
  $row['deleted_at'] = null;
  return ['ok' => true, 'row' => $row, 'duplicate' => false, 'restored' => false] + $done;
}

/* ---------------------------------------------------------------------------
 * Sostituzione: un nuovo file per un'immagine che c'e' gia'.
 * Codice, link, titolo, album ed etichette restano; cambia il nome del file
 * (vedi image_rev). La versione di prima si conserva per TRASH_DAYS giorni in
 * image_previous, una sola per immagine, e si puo' rimettere al suo posto.
 * $expect: nome del file su cui si basa il nuovo; se e' cambiato si rifiuta.
 * ------------------------------------------------------------------------- */
function replace_image(string $short, string $path, bool $uploaded = true, ?string $expect = null): array {
  global $USE_THUMBS;
  $q = db()->prepare("SELECT * FROM images WHERE short=? AND deleted_at IS NULL");
  $q->execute([$short]);
  $cur = $q->fetch();
  if (!$cur) return ingest_fail(404, "immagine non trovata, o nel cestino");
  if ($expect !== null && $cur['filename'] !== $expect) return ingest_fail(409, "l'immagine è cambiata nel frattempo: riapri la scheda");

  $p = prepare_image($path);
  if (!$p['ok']) return $p;
  if (in_array($cur['sha256'], [$p['sha'], $p['sha_sent']], true)) return ingest_fail(409, "è la stessa immagine: niente da sostituire");

  $prev = image_previous($short);
  $rev = max(time(), image_rev($cur['filename']) + 1, $prev ? image_rev($prev['filename']) + 1 : 0);
  $fname = $short . '.r' . $rev . '.' . $p['ext'];
  $dest = upload_path($fname);
  if (!store_original($path, $dest, $uploaded)) return ingest_fail(500, "store failed");
  if ($USE_THUMBS) make_thumb($dest, thumb_path($fname), $p['mime']);

  $new = ['filename' => $fname, 'mime' => $p['mime'], 'size' => (int) filesize($dest),
          'width' => $p['width'], 'height' => $p['height'], 'sha256' => $p['sha']];
  try {
    $old = swap_version((int) $cur['id'], $cur['filename'], $new);
  } catch (Throwable $e) {
    remove_files($fname);
    error_log("gallery: sostituzione di $short non riuscita — " . $e->getMessage());
    return ingest_fail(500, "sostituzione non riuscita");
  }
  if ($old !== null) remove_files($old);               // la versione ancora precedente
  return ['ok' => true, 'row' => $new + $cur,
          'resized' => (int) $cur['width'] !== $p['width'] || (int) $cur['height'] !== $p['height']] + $p['done'];
}

/* "x,y,larghezza,altezza" separati da ";" -> rettangoli dentro l'immagine
 * ($w × $h); null se la forma e' sbagliata. Quelli fuori si scartano. */
function parse_rects(string $s, int $w, int $h, int $max): ?array {
  if ($s === '') return [];
  $parts = explode(';', $s);
  if (count($parts) > $max) return null;
  $out = [];
  foreach ($parts as $p) {
    if (!preg_match('~^(-?\d{1,6}),(-?\d{1,6}),(\d{1,6}),(\d{1,6})$~', $p, $m)) return null;
    $x1 = max(0, (int) $m[1]); $y1 = max(0, (int) $m[2]);
    $x2 = min($w, (int) $m[1] + (int) $m[3]); $y2 = min($h, (int) $m[2] + (int) $m[4]);
    if ($x2 > $x1 && $y2 > $y1) $out[] = [$x1, $y1, $x2 - $x1, $y2 - $y1];
  }
  return $out;
}

/* ---------------------------------------------------------------------------
 * Ritaglia e copre zone di un'immagine; il risultato la sostituisce, allo
 * stesso link. $version: image_version() di quella vista nell'editor, le cui
 * coordinate non valgono per un'altra. Senza $keep l'originale si elimina
 * subito, invece di restare 30 giorni fra le versioni precedenti.
 * ------------------------------------------------------------------------- */
function edit_image(string $short, string $version, string $crop, string $covers, bool $keep): array {
  $q = db()->prepare("SELECT * FROM images WHERE short=? AND deleted_at IS NULL");
  $q->execute([$short]);
  $cur = $q->fetch();
  if (!$cur) return ingest_fail(404, "immagine non trovata, o nel cestino");
  if ($version !== image_version($cur['filename'])) return ingest_fail(409, "l'immagine è cambiata nel frattempo: riapri la scheda");
  $src = upload_path($cur['filename']);
  $bin = (string) @file_get_contents($src);
  $gi  = @getimagesizefromstring($bin);
  if (!$gi) return ingest_fail(500, "originale non leggibile");
  if (is_animated($bin, $cur['mime'])) return ingest_fail(415, "è un'animazione: si perderebbero tutti i fotogrammi tranne uno");
  [$w, $h] = orientation_of($bin, $cur['mime']) >= 5 ? [$gi[1], $gi[0]] : [$gi[0], $gi[1]];
  unset($bin);

  $c = parse_rects($crop, $w, $h, 1); $z = parse_rects($covers, $w, $h, 500);
  if ($c === null || $z === null) return ingest_fail(400, "riquadri non validi");
  if ($crop !== '' && !$c || $covers !== '' && !$z) return ingest_fail(400, "riquadri fuori dall'immagine");
  $c = $c[0] ?? null;
  if ($c === [0, 0, $w, $h]) $c = null;
  if (!$c && !$z) return ingest_fail(400, "nessuna modifica");

  $tmp = tempnam(sys_get_temp_dir(), 'gal');
  try {
    if (!$tmp || !render_edit($src, $tmp, $cur['mime'], $c, $z)) return ingest_fail(500, "modifica non riuscita (dettagli nel log degli errori)");
    clearstatcache();
    $res = replace_image($short, $tmp, false, $cur['filename']);
  } finally {
    if ($tmp) @unlink($tmp);
  }
  if (!$res['ok']) return $res;
  $original = 'kept';
  if (!$keep) {
    try {
      $original = drop_previous($short) ? 'dropped' : 'error';
    } catch (Throwable $e) {
      error_log("gallery: originale di $short non eliminato — " . $e->getMessage());
      $original = 'error';
    }
  }
  return $res + ['covered' => count($z), 'cropped' => $c !== null, 'original' => $original];
}
