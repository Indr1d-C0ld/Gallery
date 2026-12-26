<?php
/* =========================================================================
 * Gallery – migrazioni dello schema, applicate dall'app
 * ---------------------------------------------------------------------------
 * Dal 2026-09 (audit #6) il database in /var/lib/gallery e' scrivibile solo
 * da www-data: `php migrate.php` lanciato dal proprio utente non puo' piu'
 * farlo.
 * Le migrazioni quindi le applica l'app stessa, alla prima richiesta dopo un
 * aggiornamento del codice, come www-data, dentro db() in config.php.
 *
 * Funzionamento:
 *  - tabella schema_version: una riga per ogni migrazione applicata;
 *  - controllo rapido a ogni connessione (una SELECT su una tabella di poche
 *    righe); se manca qualcosa si prende il lock di scrittura di SQLite
 *    (BEGIN IMMEDIATE), si rilegge la versione SOTTO il lock — una richiesta
 *    concorrente potrebbe averla appena applicata — e si applicano le
 *    migrazioni mancanti in un'unica transazione: o tutte o nessuna.
 *    In SQLite anche CREATE/ALTER sono transazionali.
 *  - una migrazione fallita annulla tutto, finisce nel log di Apache e fa
 *    fallire la richiesta; la successiva riprova.
 *
 * Per cambiare lo schema: aggiungere in fondo a gallery_migrations() una
 * nuova voce con il numero successivo. Non modificare MAI una migrazione gia'
 * andata in produzione, e provarla sul banco (bench/run.sh) prima del live.
 * Le migrazioni devono essere additive: cosi' tornare alla versione
 * precedente del codice resta sempre possibile.
 * ========================================================================= */

/* Versione di Gallery, la stessa della prima voce di CHANGELOG.md (lo controlla
 * il banco) e del tag su GitHub. La vede solo chi entra nel pannello. */
const GALLERY_VERSION = '1.4.0';

/* L'app per Android uscita con questa versione (app-android/app/build.gradle.kts,
 * lo controlla il banco): l'app la legge da ?what=info e avvisa se la sua e' piu'
 * vecchia, senza chiedere niente a nessun altro. */
const ANDROID_APP_VERSION = '1.2.0';
const ANDROID_APP_URL = 'https://github.com/Indr1d-C0ld/Gallery/releases/latest';

function gallery_migrations(): array {
  return [

    /* v1 — lo schema com'era prima delle migrazioni automatiche.
     * Su un DB esistente non cambia nulla (tutto IF NOT EXISTS) e registra
     * solo la versione; su un DB vuoto crea tutto da zero. */
    1 => ['baseline: images, indici, colonna folder, ricerca FTS5', function (PDO $pdo): void {
      // DB precedenti al 2026-09-10 non avevano la colonna folder: va aggiunta
      // PRIMA di schema.sql, che crea un indice su quella colonna.
      $cols = array_column($pdo->query("PRAGMA table_info(images)")->fetchAll(PDO::FETCH_ASSOC), 'name');
      if ($cols && !in_array('folder', $cols, true)) {
        $pdo->exec("ALTER TABLE images ADD COLUMN folder TEXT DEFAULT ''");
      }
      $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

      // FTS5 e' facoltativa: senza, index.php e admin ricadono su LIKE.
      $had_fts = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE name='images_fts'")->fetchColumn();
      try {
        $pdo->exec(file_get_contents(__DIR__ . '/fts5_setup.sql'));
        // Indice appena creato su righe gia' esistenti: va popolato.
        // (Il vecchio "backfill" di fts5_setup.sql non poteva funzionare:
        // con content='images' anche SELECT rowid FROM images_fts legge
        // dalla tabella images, quindi non mancava mai nessuna riga.)
        if (!$had_fts) $pdo->exec("INSERT INTO images_fts(images_fts) VALUES('rebuild')");
      } catch (PDOException $e) {
        if (stripos($e->getMessage(), 'fts5') === false) throw $e;
        error_log('gallery: FTS5 non disponibile, la ricerca usera\' LIKE');
      }
    }],

    /* v2 — al 2026-10-08 l'indice di ricerca del live copriva 83 immagini su
     * 125: le 42 piu' vecchie (id 1-42, fino al 28/12/2025), caricate prima
     * che l'indice esistesse, non vi erano mai entrate per via del backfill
     * che non inseriva nulla (vedi v1), e la ricerca non le trovava.
     * Ricostruzione completa dalla tabella images: idempotente, pochi ms. */
    2 => ['ricostruzione dell\'indice di ricerca FTS', function (PDO $pdo): void {
      if ($pdo->query("SELECT 1 FROM sqlite_master WHERE name='images_fts'")->fetchColumn()) {
        $pdo->exec("INSERT INTO images_fts(images_fts) VALUES('rebuild')");
      }
    }],

    /* v3 — impronta SHA-256 di ogni originale, per riconoscere i doppioni al
     * caricamento. Le righe esistenti si completano qui, leggendo i file:
     * al 2026-10 sono ~40 MB, una frazione di secondo. Le righe nate da
     * "Copia" condividono il file e quindi anche l'impronta. */
    3 => ['impronta sha256 degli originali (riconoscimento dei doppioni)', function (PDO $pdo): void {
      global $UPLOADS;
      $cols = array_column($pdo->query("PRAGMA table_info(images)")->fetchAll(PDO::FETCH_ASSOC), 'name');
      if (!in_array('sha256', $cols, true)) $pdo->exec("ALTER TABLE images ADD COLUMN sha256 TEXT");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_images_sha256 ON images(sha256)");
      $set = $pdo->prepare("UPDATE images SET sha256=? WHERE id=?");
      foreach ($pdo->query("SELECT id, filename FROM images WHERE sha256 IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = rtrim((string) $UPLOADS, '/') . '/' . $r['filename'];
        if (is_file($f)) $set->execute([hash_file('sha256', $f), $r['id']]);
      }
    }],

    /* v4 — album veri, etichette, cestino (Tranche 3).
     * - albums: descrizione, copertina, ordine; la chiave e' il nome, cioe'
     *   lo stesso valore di images.folder (che resta com'e': nessuna query
     *   esistente cambia). Le righe nascono alla prima modifica.
     * - tags + image_tags: etichette, molte per immagine.
     * - images.deleted_at: cestino (NULL = visibile).
     * - short_aliases: codici che portano a un'altra immagine.
     * "Copia" duplicava la riga per mettere la stessa immagine in un altro
     * album. Qui ogni gruppo di copie diventa UNA riga (la piu' vecchia):
     * gli album delle altre diventano etichette, e i loro codici, magari gia'
     * incollati in qualche post, restano validi come alias. */
    4 => ['album, etichette, cestino; copie fuse in una riga con alias', function (PDO $pdo): void {
      $pdo->exec("CREATE TABLE IF NOT EXISTS albums (
        name        TEXT PRIMARY KEY,
        description TEXT NOT NULL DEFAULT '',
        cover       TEXT,
        position    INTEGER,
        created_at  INTEGER NOT NULL
      )");
      $pdo->exec("CREATE TABLE IF NOT EXISTS tags (
        id   INTEGER PRIMARY KEY,
        name TEXT NOT NULL UNIQUE COLLATE NOCASE
      )");
      $pdo->exec("CREATE TABLE IF NOT EXISTS image_tags (
        image_id INTEGER NOT NULL REFERENCES images(id) ON DELETE CASCADE,
        tag_id   INTEGER NOT NULL REFERENCES tags(id)   ON DELETE CASCADE,
        PRIMARY KEY (image_id, tag_id)
      )");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_image_tags_tag ON image_tags(tag_id)");
      $pdo->exec("CREATE TABLE IF NOT EXISTS short_aliases (
        short      TEXT PRIMARY KEY,
        image_id   INTEGER NOT NULL REFERENCES images(id) ON DELETE CASCADE,
        created_at INTEGER NOT NULL
      )");
      $cols = array_column($pdo->query("PRAGMA table_info(images)")->fetchAll(PDO::FETCH_ASSOC), 'name');
      if (!in_array('deleted_at', $cols, true)) $pdo->exec("ALTER TABLE images ADD COLUMN deleted_at INTEGER");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_images_deleted ON images(deleted_at)");

      // copie -> una riga + etichette + alias
      $alias = $pdo->prepare("INSERT OR IGNORE INTO short_aliases(short, image_id, created_at) VALUES(?,?,?)");
      $tagId = $pdo->prepare("SELECT id FROM tags WHERE name = ? COLLATE NOCASE");
      $tagNew = $pdo->prepare("INSERT INTO tags(name) VALUES(?)");
      $link = $pdo->prepare("INSERT OR IGNORE INTO image_tags(image_id, tag_id) VALUES(?,?)");
      $drop = $pdo->prepare("DELETE FROM images WHERE id=?");
      $group = $pdo->prepare("SELECT id, short, COALESCE(folder,'') AS folder FROM images WHERE filename=? ORDER BY id");
      foreach ($pdo->query("SELECT filename FROM images GROUP BY filename HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN) as $fn) {
        $group->execute([$fn]);
        $rows = $group->fetchAll(PDO::FETCH_ASSOC);
        $keep = array_shift($rows);
        foreach ($rows as $r) {
          $alias->execute([$r['short'], $keep['id'], time()]);
          if ($r['folder'] !== '' && strcasecmp($r['folder'], $keep['folder']) !== 0) {
            $tagId->execute([$r['folder']]);
            $tid = $tagId->fetchColumn();
            if ($tid === false) { $tagNew->execute([$r['folder']]); $tid = $pdo->lastInsertId(); }
            $link->execute([$keep['id'], $tid]);
          }
          $drop->execute([$r['id']]);
        }
      }
    }],

    /* v5 — immagini private, link a scadenza, bot Telegram (Tranche 5).
     * - images.private: 1 = /i/ e /t/ rispondono 404 come per il cestino;
     *   la si vede dal pannello (view.php) o con un link a scadenza.
     * - shares: link a scadenza, /i/TOKEN e /t/TOKEN. Il token e' lungo 22
     *   caratteri, i codici delle immagini 10: non si confondono. Nessun
     *   contatore: il percorso pubblico non scrive (le viste le contano le
     *   statistiche dai log).
     * - telegram_users: chi puo' mandare foto al bot (collegato con un codice
     *   generato nel pannello).
     * - settings: piccoli valori dell'app (codice di collegamento del bot). */
    5 => ['immagini private, link a scadenza, utenti del bot Telegram', function (PDO $pdo): void {
      $cols = array_column($pdo->query("PRAGMA table_info(images)")->fetchAll(PDO::FETCH_ASSOC), 'name');
      if (!in_array('private', $cols, true)) $pdo->exec("ALTER TABLE images ADD COLUMN private INTEGER NOT NULL DEFAULT 0");
      $pdo->exec("CREATE TABLE IF NOT EXISTS shares (
        token      TEXT PRIMARY KEY,
        image_id   INTEGER NOT NULL REFERENCES images(id) ON DELETE CASCADE,
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        revoked_at INTEGER,
        note       TEXT NOT NULL DEFAULT ''
      )");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_shares_image ON shares(image_id)");
      $pdo->exec("CREATE TABLE IF NOT EXISTS telegram_users (
        tg_id    INTEGER PRIMARY KEY,
        name     TEXT NOT NULL DEFAULT '',
        added_at INTEGER NOT NULL
      )");
      $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        k TEXT PRIMARY KEY,
        v TEXT NOT NULL
      )");
    }],

    /* v6 — sostituire un'immagine senza cambiare link: la versione di prima
     * resta qui, una sola per immagine, per TRASH_DAYS giorni. */
    6 => ['versione precedente delle immagini sostituite', function (PDO $pdo): void {
      $pdo->exec("CREATE TABLE IF NOT EXISTS image_previous (
        image_id    INTEGER PRIMARY KEY REFERENCES images(id) ON DELETE CASCADE,
        filename    TEXT NOT NULL,
        mime        TEXT NOT NULL,
        size        INTEGER NOT NULL,
        width       INTEGER,
        height      INTEGER,
        sha256      TEXT,
        replaced_at INTEGER NOT NULL
      )");
    }],

    /* v7 — album condivisi con un link e pagina pubblica delle immagini.
     * secret: chiave degli indirizzi e dei cookie di quel link (_public.php).
     * public_page parte da 0: la pagina mostra titolo e testo, si accende
     * a mano per ogni immagine. */
    7 => ['album condivisi e pagine pubbliche', function (PDO $pdo): void {
      $cols = array_column($pdo->query("PRAGMA table_info(images)")->fetchAll(PDO::FETCH_ASSOC), 'name');
      if (!in_array('public_page', $cols, true)) $pdo->exec("ALTER TABLE images ADD COLUMN public_page INTEGER NOT NULL DEFAULT 0");
      $pdo->exec("CREATE TABLE IF NOT EXISTS album_links (
        token       TEXT PRIMARY KEY,
        album       TEXT NOT NULL,
        secret      TEXT NOT NULL,
        password    TEXT,
        zip         INTEGER NOT NULL DEFAULT 1,
        private     INTEGER NOT NULL DEFAULT 0,
        created_at  INTEGER NOT NULL,
        expires_at  INTEGER,
        revoked_at  INTEGER,
        tries       INTEGER NOT NULL DEFAULT 0,
        tries_since INTEGER NOT NULL DEFAULT 0
      )");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_album_links_album ON album_links(album)");
    }],

    /* v8 — token dell'API con nome, permessi e scadenza (_api.php). Si
     * conserva solo l'impronta SHA-256: il token si vede una volta, alla
     * creazione. La riga con id 0 non e' un token: segna l'ultimo uso di
     * quello principale di secret.php, per sapere quando si puo' togliere. */
    8 => ["token dell'API con permessi", function (PDO $pdo): void {
      $pdo->exec("CREATE TABLE IF NOT EXISTS api_tokens (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        name         TEXT NOT NULL,
        hash         TEXT NOT NULL UNIQUE,
        hint         TEXT NOT NULL,
        scopes       TEXT NOT NULL,
        created_at   INTEGER NOT NULL,
        expires_at   INTEGER,
        last_used_at INTEGER,
        revoked_at   INTEGER
      )");
    }],

    /* v9 — accesso con passkey (_access.php). Delle sessioni si conserva solo
     * l'impronta del cookie; con la passkey se ne vanno le sue sessioni. */
    9 => ['passkey, sessioni, registro degli accessi', function (PDO $pdo): void {
      $pdo->exec("CREATE TABLE IF NOT EXISTS passkeys (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        user          TEXT NOT NULL,
        credential_id TEXT NOT NULL UNIQUE,
        public_key    TEXT NOT NULL,
        sign_count    INTEGER NOT NULL DEFAULT 0,
        rp_id         TEXT NOT NULL,
        synced        INTEGER NOT NULL DEFAULT 0,
        name          TEXT NOT NULL,
        created_at    INTEGER NOT NULL,
        last_used_at  INTEGER
      )");
      $pdo->exec("CREATE TABLE IF NOT EXISTS access_sessions (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        hash         TEXT NOT NULL UNIQUE,
        passkey_id   INTEGER NOT NULL REFERENCES passkeys(id) ON DELETE CASCADE,
        device       TEXT NOT NULL,
        ip           TEXT NOT NULL,
        created_at   INTEGER NOT NULL,
        last_used_at INTEGER NOT NULL,
        expires_at   INTEGER NOT NULL
      )");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_access_sessions_passkey ON access_sessions(passkey_id)");
      $pdo->exec("CREATE TABLE IF NOT EXISTS access_log (
        id     INTEGER PRIMARY KEY AUTOINCREMENT,
        at     INTEGER NOT NULL,
        event  TEXT NOT NULL,
        ok     INTEGER NOT NULL,
        ip     TEXT NOT NULL,
        device TEXT NOT NULL,
        detail TEXT NOT NULL DEFAULT ''
      )");
    }],

  ];
}

function schema_latest(): int {
  return max(array_keys(gallery_migrations()));
}

/* Versione attuale del DB; 0 se non e' mai stato migrato. */
function schema_version(PDO $pdo): int {
  try {
    return (int) $pdo->query("SELECT COALESCE(MAX(version),0) FROM schema_version")->fetchColumn();
  } catch (PDOException $e) {
    return 0;   // tabella assente
  }
}

/* Applica le migrazioni mancanti; restituisce le versioni applicate. */
function migrate_db(PDO $pdo): array {
  if (schema_version($pdo) >= schema_latest()) return [];

  $pdo->exec('BEGIN IMMEDIATE');
  try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_version (
      version    INTEGER PRIMARY KEY,
      name       TEXT    NOT NULL,
      applied_at INTEGER NOT NULL
    )");
    $cur  = schema_version($pdo);
    $done = [];
    $all  = gallery_migrations();
    ksort($all);
    foreach ($all as $v => [$name, $fn]) {
      if ($v <= $cur) continue;
      $fn($pdo);
      $pdo->prepare("INSERT INTO schema_version(version, name, applied_at) VALUES(?,?,?)")
          ->execute([$v, $name, time()]);
      $done[] = $v;
    }
    $pdo->exec('COMMIT');
  } catch (Throwable $e) {
    try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
    error_log('gallery: migrazione dello schema FALLITA, nulla applicato — ' . $e->getMessage());
    throw $e;
  }

  if ($done) error_log('gallery: schema portato alla versione ' . max($done) . ' (applicate: ' . implode(', ', $done) . ')');
  return $done;
}
