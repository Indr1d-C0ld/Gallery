<?php
/* =========================================================================
 * Gallery – archivio: album, etichette, cestino, ricerca
 * ---------------------------------------------------------------------------
 * Un solo posto per le operazioni sull'archivio, usate da galleria, pannello
 * admin, upload.php e delete.php. Prima la ricerca esisteva in due copie
 * (index.php e admin/index.php); con il cestino e le etichette ogni filtro
 * andava scritto due volte.
 *
 * Modello (migrazione v4):
 *  - l'album di un'immagine e' images.folder ('' = senza album); la tabella
 *    albums aggiunge descrizione, copertina e ordine, e nasce alla prima
 *    modifica;
 *  - le etichette (tags/image_tags) sono molte per immagine e prendono il
 *    posto di "Copia", che duplicava la riga;
 *  - images.deleted_at e' il cestino: dopo TRASH_DAYS giorni l'eliminazione
 *    diventa definitiva (alla prima apertura del pannello admin).
 * ========================================================================= */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_images.php';     // file di un'immagine e delle sue versioni

const TRASH_DAYS = 30;
const TAG_MAX_LEN = 40;

function fts5_available(): bool {
  static $ok = null;
  if ($ok === null) {
    try { $ok = (bool) db()->query("SELECT 1 FROM sqlite_master WHERE name='images_fts'")->fetchColumn(); }
    catch (Throwable $e) { $ok = false; }
  }
  return $ok;
}

/* Nome di album (qui e non in config.php: fino alla Tranche 3 upload.php e il
 * pannello ne avevano una copia ciascuno, e durante il rilascio una vecchia
 * copia ancora in cache non deve scontrarsi con questa).
 * Lettere (anche accentate) e cifre di qualunque lingua, spazio e _ - ' ’ . &;
 * 64 caratteri al massimo. */
function norm_folder($s): string {
  $s = (string) ($s ?? '');
  if (class_exists('Normalizer')) $s = (string) (Normalizer::normalize($s) ?: $s);   // "e" + accento -> "è"
  $s = preg_replace("~[^\p{L}\p{M}\p{N} _'’.&-]~u", '', $s) ?? '';
  return trim(mb_substr(trim($s), 0, 64));
}

function in_list(array $values): string {
  return implode(',', array_fill(0, count($values), '?'));
}

/* ---------------------------------------------------------------------------
 * Etichette
 * ------------------------------------------------------------------------- */

/* Lettere (anche accentate), cifre, spazio, trattino, trattino basso. */
function norm_tag(string $s): string {
  $s = preg_replace('~[^\p{L}\p{N} _-]~u', '', $s) ?? '';
  $s = trim(preg_replace('~\s+~u', ' ', $s) ?? '');
  return mb_substr($s, 0, TAG_MAX_LEN);
}

/* "uno, Due ,uno" -> ["uno", "Due"]: normalizzate, senza doppioni
 * (maiuscole e minuscole contano come uguali), al massimo 20. */
function parse_tags(string $csv): array {
  $out = [];
  foreach (explode(',', $csv) as $t) {
    $t = norm_tag($t);
    if ($t !== '' && !isset($out[mb_strtolower($t)])) $out[mb_strtolower($t)] = $t;
  }
  return array_slice(array_values($out), 0, 20);
}

function tag_id(string $name, bool $create = true): ?int {
  $q = db()->prepare("SELECT id FROM tags WHERE name = ? COLLATE NOCASE");
  $q->execute([$name]);
  $id = $q->fetchColumn();
  if ($id !== false) return (int) $id;
  if (!$create) return null;
  db()->prepare("INSERT INTO tags(name) VALUES(?)")->execute([$name]);
  return (int) db()->lastInsertId();
}

/* Etichette di piu' immagini: [id_immagine => [nome, ...]]. */
function tags_for(array $ids): array {
  $ids = array_values(array_unique(array_map('intval', $ids)));
  if (!$ids) return [];
  $q = db()->prepare("SELECT it.image_id, t.name FROM image_tags it JOIN tags t ON t.id = it.tag_id
                      WHERE it.image_id IN (" . in_list($ids) . ") ORDER BY t.name COLLATE NOCASE");
  $q->execute($ids);
  $out = [];
  foreach ($q->fetchAll() as $r) $out[(int) $r['image_id']][] = $r['name'];
  return $out;
}

/* Etichette in uso su immagini visibili, con il conteggio. */
function tag_list(): array {
  return db()->query("SELECT t.name, COUNT(*) AS n FROM tags t
    JOIN image_tags it ON it.tag_id = t.id
    JOIN images i ON i.id = it.image_id AND i.deleted_at IS NULL
    GROUP BY t.id ORDER BY t.name COLLATE NOCASE")->fetchAll();
}

function tags_purge_orphans(): void {
  db()->exec("DELETE FROM tags WHERE id NOT IN (SELECT tag_id FROM image_tags)");
}

function image_set_tags(int $imageId, array $names): void {
  db()->prepare("DELETE FROM image_tags WHERE image_id=?")->execute([$imageId]);
  $link = db()->prepare("INSERT OR IGNORE INTO image_tags(image_id, tag_id) VALUES(?,?)");
  foreach ($names as $n) $link->execute([$imageId, tag_id($n)]);
  tags_purge_orphans();
}

/* Aggiunge o toglie un'etichetta a piu' immagini (per codice). */
function images_tag(array $shorts, string $name, bool $add): int {
  $name = norm_tag($name);
  $shorts = array_values(array_unique($shorts));
  if ($name === '' || !$shorts) return 0;
  $tid = tag_id($name, $add);
  if ($tid === null) return 0;
  $ids = db()->prepare("SELECT id FROM images WHERE short IN (" . in_list($shorts) . ")");
  $ids->execute($shorts);
  $ids = $ids->fetchAll(PDO::FETCH_COLUMN);
  if (!$ids) return 0;
  if ($add) {
    $link = db()->prepare("INSERT OR IGNORE INTO image_tags(image_id, tag_id) VALUES(?,?)");
    $n = 0;
    foreach ($ids as $id) { $link->execute([$id, $tid]); $n += $link->rowCount(); }
  } else {
    $del = db()->prepare("DELETE FROM image_tags WHERE tag_id=? AND image_id IN (" . in_list($ids) . ")");
    $del->execute(array_merge([$tid], $ids));
    $n = $del->rowCount();
    tags_purge_orphans();
  }
  return $n;
}

/* Rinomina un'etichetta; se il nuovo nome esiste gia' le unisce; un nome
 * vuoto la elimina (le immagini restano). */
function tag_rename(string $from, string $to): string {
  $to = norm_tag($to);
  $src = tag_id($from, false);
  if ($src === null) return 'none';
  if ($to === '') { db()->prepare("DELETE FROM tags WHERE id=?")->execute([$src]); return 'deleted'; }
  $dst = tag_id($to, false);
  if ($dst === null || $dst === $src) {
    db()->prepare("UPDATE tags SET name=? WHERE id=?")->execute([$to, $src]);
    return 'renamed';
  }
  db()->prepare("INSERT OR IGNORE INTO image_tags(image_id, tag_id) SELECT image_id, ? FROM image_tags WHERE tag_id=?")->execute([$dst, $src]);
  db()->prepare("DELETE FROM tags WHERE id=?")->execute([$src]);
  return 'merged';
}

/* ---------------------------------------------------------------------------
 * Album
 * ------------------------------------------------------------------------- */

/* Album con immagini visibili, nell'ordine scelto: prima "senza album",
 * poi quelli con una posizione, poi gli altri in ordine alfabetico. */
function album_list(): array {
  return db()->query("
    SELECT f.name, f.n, COALESCE(a.description,'') AS description, a.cover, a.position
    FROM (SELECT COALESCE(folder,'') AS name, COUNT(*) AS n FROM images
          WHERE deleted_at IS NULL GROUP BY COALESCE(folder,'')) f
    LEFT JOIN albums a ON a.name = f.name
    ORDER BY (f.name = '') DESC, (a.position IS NULL), a.position, f.name COLLATE NOCASE
  ")->fetchAll();
}

function album_meta(string $name): ?array {
  $q = db()->prepare("SELECT * FROM albums WHERE name=?");
  $q->execute([$name]);
  return $q->fetch() ?: null;
}

/* Immagine di copertina: quella scelta, se e' ancora nell'album e visibile,
 * altrimenti la piu' recente. */
function album_cover(string $name, ?string $cover): ?array {
  if ($cover) {
    $q = db()->prepare("SELECT * FROM images WHERE short=? AND COALESCE(folder,'')=? AND deleted_at IS NULL");
    $q->execute([$cover, $name]);
    if ($r = $q->fetch()) return $r;
  }
  $q = db()->prepare("SELECT * FROM images WHERE COALESCE(folder,'')=? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 1");
  $q->execute([$name]);
  return $q->fetch() ?: null;
}

function album_save_meta(string $name, string $description, string $cover, string $position): void {
  if ($name === '') return;                       // "senza album" non e' un album
  $description = mb_substr(trim($description), 0, 500);
  $q = db()->prepare("SELECT 1 FROM images WHERE short=? AND COALESCE(folder,'')=? AND deleted_at IS NULL");
  $q->execute([$cover, $name]);
  $cover = $q->fetchColumn() ? $cover : null;
  $pos = preg_match('~^-?\d{1,6}$~', trim($position)) ? (int) $position : null;
  db()->prepare("INSERT INTO albums(name, description, cover, position, created_at) VALUES(?,?,?,?,?)
                 ON CONFLICT(name) DO UPDATE SET description=excluded.description, cover=excluded.cover, position=excluded.position")
      ->execute([$name, $description, $cover, $pos, time()]);
}

/* Rinomina un album in un'unica operazione; se il nuovo nome esiste gia'
 * gli album si uniscono (descrizione, copertina e ordine del primo restano
 * se l'altro non li ha). Nome vuoto: le immagini restano "senza album".
 * Anche le immagini nel cestino seguono l'album. */
function album_rename(string $from, string $to): string {
  $to = norm_folder($to);
  if ($to === $from) return 'noop';
  $pdo = db();
  $pdo->beginTransaction();
  try {
    $q = $pdo->prepare("SELECT 1 FROM images WHERE COALESCE(folder,'')=? LIMIT 1");
    $q->execute([$to]);
    $merge = $to !== '' && (bool) $q->fetchColumn();
    $pdo->prepare("UPDATE images SET folder=? WHERE COALESCE(folder,'')=?")->execute([$to, $from]);
    $src = album_meta($from);
    $dst = $to === '' ? null : album_meta($to);
    if ($src && $to === '') {
      $pdo->prepare("DELETE FROM albums WHERE name=?")->execute([$from]);
    } elseif ($src && !$dst) {
      $pdo->prepare("UPDATE albums SET name=? WHERE name=?")->execute([$to, $from]);
    } elseif ($src && $dst) {
      $pdo->prepare("UPDATE albums SET description = CASE WHEN description='' THEN ? ELSE description END,
                       cover = COALESCE(cover, ?), position = COALESCE(position, ?) WHERE name=?")
          ->execute([$src['description'], $src['cover'], $src['position'], $to]);
      $pdo->prepare("DELETE FROM albums WHERE name=?")->execute([$from]);
    }
    // i link condivisi seguono il nuovo nome; se l'album si scioglie o si
    // unisce a un altro si revocano: mostrerebbero immagini mai condivise
    if ($merge || $to === '') $pdo->prepare("UPDATE album_links SET revoked_at=? WHERE album=? AND revoked_at IS NULL")->execute([time(), $from]);
    else $pdo->prepare("UPDATE album_links SET album=? WHERE album=?")->execute([$to, $from]);
    $pdo->commit();
  } catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
  }
  return $merge ? 'merged' : 'renamed';
}

/* ---------------------------------------------------------------------------
 * Cestino
 * ------------------------------------------------------------------------- */

function trash_images(array $shorts): int {
  $shorts = array_values(array_unique($shorts));
  if (!$shorts) return 0;
  $q = db()->prepare("UPDATE images SET deleted_at=? WHERE deleted_at IS NULL AND short IN (" . in_list($shorts) . ")");
  $q->execute(array_merge([time()], $shorts));
  return $q->rowCount();
}

function restore_images(array $shorts): int {
  $shorts = array_values(array_unique($shorts));
  if (!$shorts) return 0;
  $q = db()->prepare("UPDATE images SET deleted_at=NULL WHERE deleted_at IS NOT NULL AND short IN (" . in_list($shorts) . ")");
  $q->execute($shorts);
  return $q->rowCount();
}

/* Via l'immagine e, se era stata sostituita, anche la versione di prima. */
function purge_one(string $short): bool {
  $prev = image_previous($short);
  if (!delete_image($short)) return false;             // la riga di image_previous se ne va da sola
  if ($prev) remove_files($prev['filename']);
  return true;
}

/* Eliminazione definitiva di immagini GIA' nel cestino (mai di quelle
 * visibili: si passa sempre dal cestino). */
function purge_images(array $shorts): int {
  $shorts = array_values(array_unique($shorts));
  if (!$shorts) return 0;
  $q = db()->prepare("SELECT short FROM images WHERE deleted_at IS NOT NULL AND short IN (" . in_list($shorts) . ")");
  $q->execute($shorts);
  $n = 0;
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) $n += (int) purge_one($s);
  if ($n) tags_purge_orphans();
  return $n;
}

/* Svuota il cestino; con $olderThan solo cio' che vi e' entrato prima;
 * $keep: codici da non toccare (l'eliminazione automatica salta le immagini
 * ancora richieste, vedi _stats.php). */
function purge_trash(?int $olderThan = null, array $keep = []): int {
  $sql = "SELECT short FROM images WHERE deleted_at IS NOT NULL" . ($olderThan !== null ? " AND deleted_at < ?" : "");
  $q = db()->prepare($sql);
  $q->execute($olderThan !== null ? [$olderThan] : []);
  $keep = array_flip(array_map('strval', $keep));
  $n = 0;
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) if (!isset($keep[$s])) $n += (int) purge_one($s);
  if ($n) tags_purge_orphans();
  return $n;
}

function trash_count(): int {
  return (int) db()->query("SELECT COUNT(*) FROM images WHERE deleted_at IS NOT NULL")->fetchColumn();
}

/* ---------------------------------------------------------------------------
 * Integrita' degli originali: il controllo e' check_files.php (di notte), qui
 * sta cio' che serve anche al pannello
 * ------------------------------------------------------------------------- */
const FILES_STALE_HOURS = 36;

/* 'ok', 'mancante', 'illeggibile', 'alterato' o 'senza impronta' */
function file_state(string $filename, ?string $sha): string {
  $p = upload_path($filename);
  if (!is_file($p)) return 'mancante';
  if ((string) $sha === '') return 'senza impronta';
  $h = @hash_file('sha256', $p);
  if ($h === false) return 'illeggibile';
  return hash_equals($sha, $h) ? 'ok' : 'alterato';
}

/* Accanto alle statistiche: lo scrive il job notturno, il server web legge. */
function files_check_path(): string { return dirname(stats_path()) . '/files.json'; }

function files_check(): ?array {
  $j = json_decode((string) @file_get_contents(files_check_path()), true);
  return is_array($j) && isset($j['checked_at'], $j['problems']) && is_array($j['problems']) ? $j : null;
}

/* I problemi dell'ultimo controllo che ci sono ancora: quelli elencati si
 * riverificano adesso (i primi $max), perche' nel frattempo il file puo' essere stato
 * recuperato, sostituito o eliminato. */
function files_problems(?array $check, int $max = 50): array {
  $q = db()->prepare("SELECT sha256 FROM images WHERE short=? AND filename=?
                      UNION ALL SELECT p.sha256 FROM image_previous p JOIN images i ON i.id = p.image_id WHERE i.short=? AND p.filename=?");
  $out = [];
  foreach (array_slice($check['problems'] ?? [], 0, $max) as $p) {
    $q->execute([$p['short'], $p['filename'], $p['short'], $p['filename']]);
    $sha = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$sha) continue;
    $p['state'] = file_state((string) $p['filename'], $sha[0]);
    if (!in_array($p['state'], ['ok', 'senza impronta'], true)) $out[] = $p;
  }
  return $out;
}

/* ---------------------------------------------------------------------------
 * Versione precedente di un'immagine sostituita (replace_image, _ingest.php)
 * ------------------------------------------------------------------------- */

const VERSION_FIELDS = ['filename', 'mime', 'size', 'width', 'height', 'sha256'];

function image_previous(string $short): ?array {
  $q = db()->prepare("SELECT p.* FROM image_previous p JOIN images i ON i.id = p.image_id WHERE i.short=?");
  $q->execute([$short]);
  return $q->fetch() ?: null;
}

/* Originale, miniatura e versioni ridotte di un file. */
function remove_files(string $filename): void {
  @unlink(upload_path($filename));
  @unlink(thumb_path($filename));
  remove_derived($filename);
}

/* Mette $new come file dell'immagine e conserva quello attuale come versione
 * precedente. $expect: il file che ci si aspetta di trovare; se nel frattempo
 * e' cambiato (due sostituzioni insieme) non si tocca nulla. Restituisce il
 * nome del file che era la versione precedente e che ora non serve a nessuno. */
function swap_version(int $id, string $expect, array $new): ?string {
  $pdo = db();
  $pdo->exec('BEGIN IMMEDIATE');
  try {
    $q = $pdo->prepare("SELECT " . implode(',', VERSION_FIELDS) . " FROM images WHERE id=?");
    $q->execute([$id]);
    $cur = $q->fetch();
    if (!$cur || $cur['filename'] !== $expect) throw new RuntimeException("l'immagine e' cambiata nel frattempo");
    $q = $pdo->prepare("SELECT filename FROM image_previous WHERE image_id=?");
    $q->execute([$id]);
    $old = $q->fetchColumn();
    $pdo->prepare("INSERT OR REPLACE INTO image_previous(image_id, " . implode(',', VERSION_FIELDS) . ", replaced_at) VALUES(?,?,?,?,?,?,?,?)")
        ->execute(array_merge([$id], array_values($cur), [time()]));
    $pdo->prepare("UPDATE images SET " . implode(',', array_map(fn($f) => "$f=?", VERSION_FIELDS)) . " WHERE id=?")
        ->execute(array_merge(array_map(fn($f) => $new[$f], VERSION_FIELDS), [$id]));
    $pdo->exec('COMMIT');
  } catch (Throwable $e) {
    $pdo->exec('ROLLBACK');
    throw $e;
  }
  return $old === false || $old === $new['filename'] ? null : (string) $old;
}

/* Rimette la versione precedente; quella attuale prende il suo posto, quindi
 * si puo' tornare avanti allo stesso modo. */
function restore_previous(string $short): bool {
  $q = db()->prepare("SELECT id, filename FROM images WHERE short=? AND deleted_at IS NULL");
  $q->execute([$short]);
  $cur = $q->fetch(); $prev = image_previous($short);
  if (!$cur || !$prev || !is_file(upload_path($prev['filename']))) return false;
  try {
    swap_version((int) $cur['id'], $cur['filename'], $prev);
    return true;
  } catch (Throwable $e) {
    error_log("gallery: ritorno alla versione precedente di $short non riuscito — " . $e->getMessage());
    return false;
  }
}

/* Elimina subito la versione precedente (per esempio perche' mostrava
 * qualcosa che non doveva). */
function drop_previous(string $short): bool {
  if (!$prev = image_previous($short)) return false;
  $q = db()->prepare("DELETE FROM image_previous WHERE image_id=? AND filename=?");
  $q->execute([$prev['image_id'], $prev['filename']]);
  if (!$q->rowCount()) return false;
  remove_files($prev['filename']);
  return true;
}

/* Via le versioni precedenti piu' vecchie di TRASH_DAYS giorni (all'apertura
 * del pannello, come il cestino). */
function purge_previous(int $olderThan): int {
  $q = db()->prepare("SELECT i.short FROM image_previous p JOIN images i ON i.id = p.image_id WHERE p.replaced_at < ?");
  $q->execute([$olderThan]);
  $n = 0;
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) $n += (int) drop_previous((string) $s);
  return $n;
}

/* ---------------------------------------------------------------------------
 * Ricerca (galleria e pannello)
 * ------------------------------------------------------------------------- */

/* 'tram folder:Viaggi title:"sul mare" tag:mare' -> [termini, etichette];
 * ogni termine e' [colonna o '', testo]. id: cerca nel nome del file (short
 * e' UNINDEXED nell'indice FTS). */
function search_parse(string $q): array {
  $terms = []; $tags = [];
  preg_match_all('~(?:(folder|title|alt|file|id|tag):)?(?:"([^"]*)"|(\S+))~i', $q, $m, PREG_SET_ORDER);
  foreach ($m as $t) {
    $k = strtolower($t[1]);
    $v = trim(($t[3] ?? '') !== '' ? trim($t[3], "\"'") : $t[2]);
    if ($k === 'tag') {
      if (($v = norm_tag($v)) !== '') $tags[] = $v;
    } else {
      $terms[] = [$k === 'id' || $k === 'file' ? 'filename' : $k, $v];
    }
  }
  return [$terms, $tags];
}

function like_escape(string $s): string { return addcslashes($s, '\\%_'); }

/* Condizione SQL per un termine. Le parole valgono anche a meta' ("tram"
 * trova "tramonto"); un termine senza colonna cerca pure nelle etichette. */
function search_term(string $col, string $v, bool $fts): array {
  if (!preg_match('~[\p{L}\p{N}]~u', $v)) return ['0', []];            // solo punteggiatura: niente da trovare
  $like = like_escape($v) . '%';
  if ($fts) {
    $sql = 'i.id IN (SELECT rowid FROM images_fts WHERE images_fts MATCH ?)';
    $args = [($col !== '' ? "$col:" : '') . '"' . str_replace('"', '""', $v) . '"*'];
  } else {
    $cols = $col !== '' ? [$col] : ['short', 'title', 'alt', 'filename', 'folder'];
    $sql = implode(' OR ', array_map(fn($c) => "COALESCE(i.$c,'') LIKE ? ESCAPE '\\'", $cols));
    $args = array_fill(0, count($cols), '%' . $like);
  }
  if ($col === '') {
    $sql .= " OR i.id IN (SELECT it.image_id FROM image_tags it JOIN tags t ON t.id = it.tag_id
                          WHERE t.name LIKE ? ESCAPE '\\' OR t.name LIKE ? ESCAPE '\\')";
    array_push($args, $like, '% ' . $like);
  }
  return ["($sql)", $args];
}

/* Opzioni: q (testo), folder (null = tutti gli album, '' = senza album),
 * tag, page, per, trash (true = solo il cestino), only / except (liste di
 * codici: solo questi / tutti tranne questi; per il filtro sull'uso),
 * private (true = solo le private, false = solo le pubbliche),
 * noalt (true = solo quelle senza testo alternativo).
 * Risultato: rows (con 'tags'), total, page (corretta), pages, fts. */
function gallery_search(array $o): array {
  $q     = mb_substr(preg_replace('~\s+~', ' ', trim(mb_scrub((string) ($o['q'] ?? ''), 'UTF-8'))), 0, 120);
  $per   = max(1, (int) ($o['per'] ?? 48));
  $page  = max(1, (int) ($o['page'] ?? 1));
  $trash = !empty($o['trash']);
  [$terms, $tags] = search_parse($q);
  if (($o['tag'] ?? '') !== '') $tags[] = norm_tag((string) $o['tag']);

  $from = 'images i'; $where = []; $args = []; $order = $trash ? 'i.deleted_at DESC, i.id DESC' : 'i.created_at DESC, i.id DESC';   // a parità d'istante un ordine certo: le pagine non saltano righe
  $useFts = $terms && fts5_available();
  foreach ($terms as [$col, $v]) {
    [$sql, $a] = search_term($col, $v, $useFts);
    $where[] = $sql; array_push($args, ...$a);
  }
  $where[] = $trash ? 'i.deleted_at IS NOT NULL' : 'i.deleted_at IS NULL';
  if (array_key_exists('folder', $o) && $o['folder'] !== null) {
    $where[] = "COALESCE(i.folder,'') = ?"; $args[] = (string) $o['folder'];
  }
  foreach (array_unique(array_filter($tags)) as $t) {
    $where[] = "i.id IN (SELECT it.image_id FROM image_tags it JOIN tags t ON t.id = it.tag_id WHERE t.name = ? COLLATE NOCASE)";
    $args[] = $t;
  }
  // una lista JSON in un solo parametro: nessun limite al numero di codici
  if (isset($o['only']))   { $where[] = "i.short IN (SELECT value FROM json_each(?))";     $args[] = json_encode(array_values((array) $o['only'])); }
  if (isset($o['except'])) { $where[] = "i.short NOT IN (SELECT value FROM json_each(?))"; $args[] = json_encode(array_values((array) $o['except'])); }
  if (isset($o['private'])) $where[] = $o['private'] ? 'i.private = 1' : 'i.private = 0';
  if (!empty($o['noalt'])) $where[] = "TRIM(COALESCE(i.alt,'')) = ''";
  $w = implode(' AND ', $where);

  $cnt = db()->prepare("SELECT COUNT(*) FROM $from WHERE $w");
  $cnt->execute($args);
  $total  = (int) $cnt->fetchColumn();
  $offset = page_offset($page, $total, $per);

  $st = db()->prepare("SELECT i.id, i.short, i.filename, i.mime, i.title, i.alt, i.width, i.height, i.size,
      i.created_at, i.deleted_at, i.private, i.public_page, i.delkey, COALESCE(i.folder,'') AS folder
    FROM $from WHERE $w ORDER BY $order LIMIT $per OFFSET $offset");
  $st->execute($args);
  $rows = $st->fetchAll();
  $tagmap = tags_for(array_column($rows, 'id'));
  foreach ($rows as &$r) $r['tags'] = $tagmap[(int) $r['id']] ?? [];
  unset($r);

  return ['rows' => $rows, 'total' => $total, 'page' => $page,
          'pages' => max(1, (int) ceil($total / $per)), 'fts' => $useFts];
}

/* ---------------------------------------------------------------------------
 * Immagini private e link a scadenza (Tranche 5)
 * ------------------------------------------------------------------------- */

/* Rende private (o di nuovo pubbliche) le immagini indicate. Privata: /i/ e
 * /t/ rispondono 404, come per il cestino; si vede dal pannello o con un link
 * a scadenza. */
function set_private(array $shorts, bool $on): int {
  $shorts = array_values(array_unique($shorts));
  if (!$shorts) return 0;
  // privata: si spegne anche la pagina pubblica, che non deve tornare da sola
  $q = db()->prepare("UPDATE images SET private=?" . ($on ? ', public_page=0' : '') . " WHERE private<>? AND short IN (" . in_list($shorts) . ")");
  $q->execute(array_merge([(int) $on, (int) $on], $shorts));
  return $q->rowCount();
}

const SHARE_DURATIONS = [3600 => '1 ora', 86400 => '1 giorno', 604800 => '7 giorni', 2592000 => '30 giorni'];
const SHARE_MAX_SECONDS = 90 * 86400;

function share_url(string $token, bool $thumb = false): string {
  global $BASE_URL;
  return $BASE_URL . ($thumb ? '/t/' : '/i/') . $token;
}

/* Nuovo link a scadenza per un'immagine (anche privata; non per una nel
 * cestino). 16 byte casuali = 22 caratteri: i codici delle immagini sono 10,
 * quindi i.php non li confonde. Restituisce il link o null. */
function share_create(string $short, int $seconds, string $note = ''): ?array {
  $seconds = max(60, min($seconds, SHARE_MAX_SECONDS));
  $q = db()->prepare("SELECT id FROM images WHERE short=? AND deleted_at IS NULL");
  $q->execute([$short]);
  $id = $q->fetchColumn();
  if ($id === false) return null;
  $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
  $now = time();
  db()->prepare("INSERT INTO shares(token, image_id, created_at, expires_at, note) VALUES(?,?,?,?,?)")
      ->execute([$token, $id, $now, $now + $seconds, mb_substr(trim($note), 0, 200)]);
  return ['token' => $token, 'url' => share_url($token), 'thumb' => share_url($token, true),
          'expires_at' => $now + $seconds, 'short' => $short];
}

/* Link, piu' recenti prima; $short per una sola immagine, $active per i soli
 * validi. Ogni riga: token, url, scadenza, stato (attivo, scaduto, revocato)
 * e i dati dell'immagine. */
function shares_list(?string $short = null, bool $active = false, int $limit = 200): array {
  $where = []; $args = [];
  if ($short !== null) { $where[] = 'i.short = ?'; $args[] = $short; }
  if ($active) { $where[] = 's.revoked_at IS NULL AND s.expires_at > ?'; $args[] = time(); }
  $q = db()->prepare("SELECT s.token, s.created_at, s.expires_at, s.revoked_at, s.note,
      i.short, i.filename, i.mime, i.title, i.private, i.deleted_at, COALESCE(i.folder,'') AS folder
    FROM shares s JOIN images i ON i.id = s.image_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY s.created_at DESC LIMIT " . (int) $limit);
  $q->execute($args);
  $now = time();
  return array_map(fn($r) => $r + [
    'url'   => share_url($r['token']),
    'state' => $r['revoked_at'] !== null ? 'revocato' : ((int) $r['expires_at'] <= $now ? 'scaduto' : ($r['deleted_at'] !== null ? 'nel cestino' : 'attivo')),
  ], $q->fetchAll());
}

function share_revoke(string $token): bool {
  $q = db()->prepare("UPDATE shares SET revoked_at=? WHERE token=? AND revoked_at IS NULL");
  $q->execute([time(), $token]);
  return $q->rowCount() > 0;
}

/* Via i link scaduti o revocati da piu' di $days giorni (all'apertura del pannello). */
function shares_purge(int $days = 30): int {
  $cut = time() - $days * 86400;
  $q = db()->prepare("DELETE FROM shares WHERE (revoked_at IS NOT NULL AND revoked_at < ?) OR expires_at < ?");
  $q->execute([$cut, $cut]);
  return $q->rowCount();
}

function n_images(int $n): string { return $n === 1 ? '1 immagine' : "$n immagini"; }

/* "fra 3 ore", "fra 2 giorni", "scaduto da 5 minuti" */
function time_left(int $ts): string {
  $d = $ts - time();
  // arrotondato, non troncato: un link da 30 giorni appena creato dice 30
  $m = max(1, (int) round(abs($d) / 60)); $h = (int) round($m / 60);
  if ($m < 60)     $t = "$m min";
  elseif ($h < 48) $t = $h === 1 ? '1 ora' : "$h ore";
  else             $t = (int) round($m / 1440) . ' giorni';
  return $d > 0 ? "fra $t" : "da $t";
}
