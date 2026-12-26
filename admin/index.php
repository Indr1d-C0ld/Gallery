<?php
require_once __DIR__ . "/../config.php";
require_once __DIR__ . "/../_theme.php";
require_once __DIR__ . "/../_images.php";
require_once __DIR__ . "/../_archive.php";
require_once __DIR__ . "/../_stats.php";
require_once __DIR__ . "/../_api.php";
require_once __DIR__ . "/../_telegram.php";
require_once __DIR__ . "/../_ingest.php";
require_once __DIR__ . "/../_panel.php";
require_once __DIR__ . "/../_editor.php";
require_once __DIR__ . "/../_public.php";
require_once __DIR__ . "/../_access.php";

require_login();
csrf_token();

/* Viste: foglio di lavoro (default), album, etichette, link a scadenza,
 * cruscotto, strumenti (API, screenshot, Telegram), accessi (passkey), cestino */
$VIEWS = ['' => 'Foglio di lavoro', 'album' => 'Album', 'etichette' => 'Etichette', 'link' => 'Link',
          'cruscotto' => 'Cruscotto', 'strumenti' => 'Strumenti', 'accessi' => 'Accessi', 'cestino' => 'Cestino'];
$view  = get_str('v');
if (!isset($VIEWS[$view])) $view = '';

/* Esito di un'azione; $ok = false se non e' andata a buon fine. */
function flash(string $msg, bool $ok = true): void { $_SESSION['flash'] = $msg; $GLOBALS['ACTION_OK'] = $ok; }
/* "1 immagine spostata" / "3 immagini spostate" */
function imgs(int $n, string $one, string $many): string { return $n === 1 ? "1 immagine $one" : "$n immagini $many"; }
/* Fine di un'azione: ritorno alla pagina, o risposta JSON per la scheda. */
function back(array $keep, string $anchor = ''): void {
  if (wants_json()) panel_reply($keep, $GLOBALS['ACTION_OK'] ?? true);
  header("Location: index.php?" . http_build_query(array_filter($keep, fn($v) => $v !== '' && $v !== null)) . $anchor, true, 303);
  exit;
}
function h(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }

/* Avviso prima di eliminare (Tranche 4): un'azione su immagini ancora in uso
 * (viste da pagine, app o servizi negli ultimi USAGE_DAYS giorni, secondo i
 * log, oppure citate in un testo, vedi find_refs.php) parte solo con in_use_ok=1, che il pannello mette dopo la conferma.
 * Senza, non cambia nulla e il pannello mostra l'elenco con un pulsante per
 * confermare: vale anche senza JavaScript. Senza statistiche non blocca nulla. */
function hold_if_in_use(array $shorts, array $fields, string $button, array $word = ['vista', 'viste']): bool {
  if (post_str('in_use_ok') === '1') return false;
  $notes = in_use_notes($shorts, $word);
  if (!$notes) return false;
  $_SESSION['hold'] = ['notes' => $notes, 'fields' => $fields, 'button' => $button];
  return true;
}

$keep = ['v' => $view, 'q' => get_str('q'), 'tag' => get_str('tag'), 'uso' => get_str('uso'),
         'p' => get_int('p', 1, 1, 100000) > 1 ? get_int('p', 1, 1, 100000) : '',
         'scheda' => $view === '' ? preg_replace('~[^A-Za-z0-9_-]~', '', get_str('scheda')) : ''];

/* =====================  POST: azioni  ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // oltre post_max_size PHP scarta tutto, token compreso: meglio dire perche'
  if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    flash("File troppo grande per il server (al massimo " . ini_get('post_max_size') . "): niente è cambiato", false);
    back($keep);
  }
  csrf_check();
  $act   = post_str('act');
  $short = post_str('short');
  $n = 0;

  if ($act === 'meta') {
    $q = db()->prepare("SELECT id FROM images WHERE short=?");
    $q->execute([$short]);
    if ($id = $q->fetchColumn()) {
      db()->prepare("UPDATE images SET title=?, alt=?, folder=? WHERE id=?")
          ->execute([post_str('title'), trim(preg_replace('~\s*\R\s*~u', ' ', mb_scrub(post_str('alt'), 'UTF-8'))), norm_folder(post_str('folder')), $id]);
      if (array_key_exists('tags', $_POST)) image_set_tags((int) $id, parse_tags(post_str('tags')));
      flash("Salvata: $short");
      back($keep, '#img-' . rawurlencode($short));
    }
    flash("Immagine non trovata: niente da salvare", false);

  } elseif ($act === 'delete') {                  // nel cestino, non definitivo
    if (hold_if_in_use([$short], ['act' => 'delete', 'short' => $short], 'Sposta comunque nel cestino')) back($keep);
    $n = trash_images([$short]);
    flash($n ? "Spostata nel cestino: $short (ripristinabile per " . TRASH_DAYS . " giorni)" : "Nessuna immagine spostata", $n > 0);

  } elseif ($act === 'retthumb') {
    $q = db()->prepare("SELECT filename,mime FROM images WHERE short=?");
    $q->execute([$short]);
    if ($r = $q->fetch()) {
      $done = make_thumb(upload_path($r['filename']), thumb_path($r['filename']), $r['mime']);
      clearstatcache();
      flash($done ? "Miniatura rigenerata: $short" : "Miniatura non rigenerata: $short (dettagli nel log degli errori)", $done);
      back($keep, '#img-' . rawurlencode($short));
    }
    flash("Immagine non trovata", false);

  } elseif ($act === 'replace') {                 // nuovo file, stesso link
    $f = $_FILES['img'] ?? null;
    $err = is_array($f) && is_int($f['error'] ?? null) ? $f['error'] : UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK) {
      flash("Non sostituita: " . match ($err) {
        UPLOAD_ERR_NO_FILE => "scegli prima un file",
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => "file troppo grande (al massimo " . ini_get('upload_max_filesize') . ")",
        default => "il file non è arrivato per intero, riprova (errore $err)",
      }, false);
    } else {
      $res = replace_image($short, (string) $f['tmp_name']);
      if ($res['ok']) flash("Sostituita: $short, il link è lo stesso" . ($res['location_removed'] ? " · posizione tolta" : '')
        . ($res['resized'] ? " · misure diverse da prima: dove è incollata con larghezza e altezza fisse può apparire deformata" : ''));
      else flash("Non sostituita: " . $res['error'], false);
    }
    back($keep, '#img-' . rawurlencode($short));

  } elseif ($act === 'edit') {                    // ritaglio e zone coperte, stesso link
    $res = edit_image($short, post_str('v'), post_str('crop'), post_str('cover'), post_str('keep') === '1');
    if ($res['ok']) {
      $what = array_filter([$res['cropped'] ? 'ritagliata' : '', $res['covered'] ? ($res['covered'] === 1 ? '1 zona coperta' : "{$res['covered']} zone coperte") : '']);
      flash("Modificata: $short, il link è lo stesso · " . implode(', ', $what) . match ($res['original']) {
        'kept'    => ' · originale conservato ' . TRASH_DAYS . ' giorni',
        'dropped' => ' · originale eliminato',
        default   => " · ATTENZIONE: l'originale è ancora conservato, usa «Elimina la precedente»",
      } . ($res['resized'] ? ' · misure diverse da prima: dove è incollata con larghezza e altezza fisse può apparire deformata' : ''));
    } else flash("Non modificata: " . $res['error'], false);
    back($keep, '#img-' . rawurlencode($short));

  } elseif ($act === 'version_restore') {
    $done = restore_previous($short);
    flash($done ? "Rimessa la versione precedente di $short" : "Versione precedente non trovata: niente è cambiato", $done);
    back($keep, '#img-' . rawurlencode($short));

  } elseif ($act === 'version_drop') {
    $done = drop_previous($short);
    flash($done ? "Versione precedente di $short eliminata per sempre" : "Nessuna versione precedente da eliminare", $done);
    back($keep, '#img-' . rawurlencode($short));

  } elseif ($act === 'bulk') {
    $ids = post_list('ids');
    $val = post_str('value');
    switch (post_str('op')) {
      case 'move':
        if ($ids) {
          $st = db()->prepare("UPDATE images SET folder=? WHERE short IN (" . in_list($ids) . ")");
          $st->execute(array_merge([norm_folder($val)], $ids));
          $n = $st->rowCount();
        }
        $dest = norm_folder($val);
        flash(imgs($n, 'spostata', 'spostate') . " in «" . ($dest === '' ? 'senza album' : $dest) . "»");
        break;
      case 'tag':   $n = images_tag($ids, $val, true);  flash("Etichetta «" . norm_tag($val) . "» aggiunta a " . trim(imgs($n, '', ''))); break;
      case 'untag': $n = images_tag($ids, $val, false); flash("Etichetta «" . norm_tag($val) . "» tolta da " . trim(imgs($n, '', ''))); break;
      case 'trash':
        if (hold_if_in_use($ids, ['act' => 'bulk', 'op' => 'trash', 'ids' => $ids], 'Sposta comunque nel cestino')) back($keep);
        $n = trash_images($ids); flash(imgs($n, 'spostata', 'spostate') . " nel cestino"); break;
      case 'private':     // come il cestino per chi ha incollato il link: stesso avviso
        if (hold_if_in_use($ids, ['act' => 'bulk', 'op' => 'private', 'ids' => $ids], 'Rendi comunque private')) back($keep);
        $n = set_private($ids, true); flash(imgs($n, 'resa privata', 'rese private')); break;
      case 'public':
        $n = set_private($ids, false); flash(imgs($n, 'resa pubblica', 'rese pubbliche')); break;
      default:      flash("Azione sconosciuta", false);
    }

  } elseif ($act === 'restore') {
    $n = restore_images(post_list('ids') ?: [$short]);
    flash(imgs($n, 'ripristinata', 'ripristinate'));

  } elseif ($act === 'purge') {
    $ids = post_list('ids') ?: [$short];
    if (hold_if_in_use($ids, ['act' => 'purge', 'ids' => $ids], 'Elimina comunque per sempre', ['richiesta', 'richieste'])) back($keep);
    $n = purge_images($ids);
    flash(imgs($n, 'eliminata', 'eliminate') . " definitivamente");

  } elseif ($act === 'purge_all') {
    $all = db()->query("SELECT short FROM images WHERE deleted_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    if (hold_if_in_use($all, ['act' => 'purge_all'], 'Svuota comunque il cestino', ['richiesta', 'richieste'])) back($keep);
    $n = purge_trash();
    flash("Cestino svuotato: " . imgs($n, 'eliminata', 'eliminate') . " definitivamente");

  } elseif ($act === 'album_meta') {
    album_save_meta(post_str('name'), post_str('description'), post_str('cover'), post_str('position'));
    flash("Album «" . post_str('name') . "» salvato");

  } elseif ($act === 'album_rename') {
    $from = post_str('from'); $to = norm_folder(post_str('to'));
    $shared = count(album_links($from, true));
    $res = album_rename($from, $to);
    $off = $shared && ($res === 'merged' || $to === '') ? ($shared === 1 ? ' · il suo link di condivisione è revocato' : " · i suoi $shared link di condivisione sono revocati") : '';
    flash(($res === 'merged' ? "Album «{$from}» unito a «{$to}»"
        : ($res === 'renamed' ? ($to === '' ? "Le immagini di «{$from}» ora sono senza album" : "Album «{$from}» rinominato in «{$to}»")
        : "Nessun cambiamento")) . $off);

  } elseif ($act === 'album_share') {
    $pw = post_str('password');
    $l = strlen($pw) > 72 ? null : album_link_create(post_str('name'), (int) post_str('dur', '-1'), $pw, post_str('zip') === '1', post_str('private') === '1');
    if ($l) $_SESSION['album_shared'] = $l['token'];
    else flash(strlen($pw) > 72 ? "Link non creato: password troppo lunga (al massimo 72 caratteri)" : "Link non creato: album senza immagini o durata non valida", false);

  } elseif ($act === 'album_unshare') {
    $done = album_link_revoke(post_str('token'));
    flash($done ? "Link dell'album revocato: da adesso risponde 404" : "Link non trovato o già revocato", $done);

  } elseif ($act === 'page') {
    $on = post_str('on') === '1';
    $done = set_public_page($short, $on);
    flash(!$done ? "Pagina non cambiata: immagine privata o non trovata"
        : ($on ? "Pagina pubblica accesa: " . page_url($short) . (public_paths_open() ? '' : " · ATTENZIONE: Apache chiede ancora la password, manca la nuova gallery.conf")
               : "Pagina pubblica spenta: da adesso risponde 404"), $done);
    back($keep, '#img-' . rawurlencode($short));

  } elseif ($act === 'private') {
    $on = post_str('on') === '1';
    if ($on && hold_if_in_use([$short], ['act' => 'private', 'short' => $short, 'on' => '1'], 'Rendi comunque privata')) back($keep);
    $n = set_private([$short], $on);
    flash($n ? ($on ? "$short ora è privata: /i/ e /t/ rispondono 404, si condivide con un link a scadenza" : "$short di nuovo pubblica") : "Nessun cambiamento");

  } elseif ($act === 'share') {
    $sec = (int) post_str('dur');
    $s = isset(SHARE_DURATIONS[$sec]) ? share_create($short, $sec) : null;
    if ($s) { $_SESSION['shared'] = $s; if (wants_json()) flash("Link creato: è qui nella scheda, da copiare"); }
    else flash("Link non creato (immagine nel cestino o durata non valida)", false);

  } elseif ($act === 'share_revoke') {
    $done = share_revoke(post_str('token'));
    flash($done ? "Link revocato: da adesso risponde 404" : "Link non trovato o già revocato", $done);

  } elseif ($act === 'token_new') {
    $t = token_create(post_str('name'), post_list('scope'), (int) post_str('dur', '-1'));
    if ($t) $_SESSION['new_token'] = $t;
    else flash("Token non creato: servono un nome, almeno un permesso e una durata valida", false);

  } elseif ($act === 'token_revoke') {
    $done = token_revoke((int) post_str('id'));
    flash($done ? "Token revocato: da adesso l'API lo rifiuta" : "Token non trovato o già revocato", $done);

  } elseif ($act === 'passkey_del') {
    $done = passkey_delete((int) post_str('id'));
    flash($done ? "Passkey rimossa, con le sue sessioni" : "Passkey non trovata", $done);

  } elseif ($act === 'session_close') {
    $done = access_session_close((int) post_str('id'));
    flash($done ? "Sessione chiusa: quel dispositivo dovrà entrare di nuovo" : "Sessione non trovata o già chiusa", $done);

  } elseif ($act === 'sessions_close') {
    $n = access_sessions_close_others();
    flash($n === 0 ? "Nessun'altra sessione da chiudere" : ($n === 1 ? "Chiusa un'altra sessione" : "Chiuse altre $n sessioni"));

  } elseif ($act === 'logout') {
    access_logout();
    header('Location: ' . $BASE_URL . '/entra.php', true, 303);
    exit;

  } elseif ($act === 'tg_webhook') {
    $on = post_str('on') === '1';
    $r = $on ? tg_call('setWebhook', ['url' => tg_webhook_url(), 'secret_token' => tg_secret(),
                                       'allowed_updates' => ['message'], 'drop_pending_updates' => true])
             : tg_call('deleteWebhook', ['drop_pending_updates' => true]);
    flash(!empty($r['ok']) ? ($on ? "Webhook collegato: " . tg_webhook_url() : "Webhook scollegato: il bot non riceve più nulla")
                           : "Telegram ha risposto con un errore: " . tg_mask((string) ($r['description'] ?? '?')));

  } elseif ($act === 'tg_pair') {
    $_SESSION['tg_code'] = tg_pair_new();

  } elseif ($act === 'tg_user_remove') {
    flash(tg_user_remove((int) post_str('tg_id')) ? "Utente scollegato dal bot" : "Utente non trovato");

  } elseif ($act === 'tag_rename') {
    $from = post_str('from'); $res = tag_rename($from, post_str('to'));
    flash(['renamed' => "Etichetta rinominata", 'merged' => "Etichette unite", 'deleted' => "Etichetta «{$from}» eliminata", 'none' => "Etichetta non trovata"][$res]);
  }

  // le azioni sul bot tornano alla sua scheda (il codice compare li')
  back($keep, str_starts_with($act, 'tg_') ? '#telegram' : (str_starts_with($act, 'token_') ? '#token' : ''));
}

/* =====================  GET  ===================== */
$ctx = panel_ctx($keep);
['stats' => $stats, 'use30' => $use30, 'useAll' => $useAll, 'since' => $since, 'cited' => $cited] = $ctx;

/* La scheda aperta: da sola (la chiede il JavaScript) o dentro la pagina */
$sheet = null;
if ($keep['scheda'] !== '') {
  $sheet = gallery_search(['only' => [$keep['scheda']], 'per' => 1])['rows'][0] ?? null;
  if (get_str('parte') === '1') {
    header('Cache-Control: no-store');
    if (!$sheet) http_response_code(404); else echo panel_sheet($sheet, $ctx);
    exit;
  }
}

// cestino: oltre TRASH_DAYS giorni l'eliminazione diventa definitiva, tranne
// per le immagini ancora richieste o citate (un post che le mostra rotte): restano
// finche' non le elimini tu, segnalate nel cestino
$auto = purge_trash(time() - TRASH_DAYS * 86400, in_use_codes());
purge_previous(time() - TRASH_DAYS * 86400);   // versioni di prima delle immagini sostituite
shares_purge(30);                 // link scaduti o revocati da oltre 30 giorni
album_links_purge(30);
tokens_purge(30);
$flash  = $_SESSION['flash'] ?? '';
$hold   = $_SESSION['hold'] ?? null;
$shared = $_SESSION['shared'] ?? null;
$tgCode = $_SESSION['tg_code'] ?? null;
$newToken = $_SESSION['new_token'] ?? null;      // in chiaro una volta sola: nel database c'è solo l'impronta
$newAlbumLink = isset($_SESSION['album_shared']) ? album_link((string) $_SESSION['album_shared']) : null;
unset($_SESSION['flash'], $_SESSION['hold'], $_SESSION['shared'], $_SESSION['tg_code'], $_SESSION['album_shared'], $_SESSION['new_token']);
if ($auto) $flash = trim($flash . " · Eliminate definitivamente: " . imgs($auto, 'rimasta', 'rimaste') . " nel cestino oltre " . TRASH_DAYS . " giorni", ' ·');

$q    = mb_substr(preg_replace('~\s+~', ' ', trim(mb_scrub(get_str('q'), 'UTF-8'))), 0, 80);
$tag  = norm_tag(get_str('tag'));
$uso  = get_str('uso') === 'alt' || ($stats['ok'] && in_array(get_str('uso'), ['in', 'mai'], true)) || (get_str('uso') === 'cit' && refs_data()) ? get_str('uso') : '';
$page = get_int('p', 1, 1, 100000);
$B    = $BASE_URL;
$ntrash = trash_count();
$albums = album_list();
$albumNames = array_values(array_filter(array_column($albums, 'name'), fn($n) => $n !== ''));

if ($view === '' || $view === 'cestino') {
  $opt = ['q' => $q, 'tag' => $tag, 'page' => $page, 'per' => 40, 'trash' => $view === 'cestino'];
  if ($view === '' && $uso === 'in')  $opt['only']   = array_map('strval', array_keys($use30));
  if ($view === '' && $uso === 'mai') $opt['except'] = array_map('strval', array_keys($useAll));
  if ($view === '' && $uso === 'cit') $opt['only']   = array_map('strval', array_keys($cited));
  if ($view === '' && $uso === 'alt') $opt['noalt']  = true;
  $res = gallery_search($opt);
  $rows = $res['rows']; $total = $res['total']; $page = $res['page']; $pages = $res['pages'];
  $sub = $view === 'cestino' ? "$total nel cestino" : n_images($total);
  $inUse = $view === 'cestino' ? in_use_notes(array_column($rows, 'short'), ['richiesta', 'richieste']) : [];
} elseif ($view === 'album') {
  $sub = count($albumNames) . ' album';
} elseif ($view === 'cruscotto') {
  $sub = 'cruscotto';
} elseif ($view === 'link') {
  $links = shares_list();
  $albumLinks = album_links();
  $sub = count(array_filter(array_merge($links, $albumLinks), fn($l) => $l['state'] === 'attivo')) . ' link attivi';
} elseif ($view === 'strumenti') {
  $sub = 'strumenti';
} elseif ($view === 'accessi') {
  access_sync();
  $sub = 'accessi';
} else {
  $tags = tag_list();
  $sub = count($tags) . ' etichette';
}

/* Miniatura come data: URI (per il cestino: /t/ non serve le immagini cestinate) */
function inline_thumb(array $r): string {
  $f = thumb_path($r['filename']);
  if (!is_file($f) || filesize($f) > 200000) return '';
  return 'data:' . $r['mime'] . ';base64,' . base64_encode((string) file_get_contents($f));
}
function view_url(array $p): string { return 'index.php?' . http_build_query(array_filter($p, fn($v) => $v !== '' && $v !== null)); }
function mb(int|float $bytes): string {
  if ($bytes >= 1048576 * 10) return round($bytes / 1048576) . ' MB';
  if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '') . ' MB';
  return ($bytes > 0 ? max(1, round($bytes / 1024)) : 0) . ' KB';
}
/* "fra 6 giorni · con password · ZIP · anche le private" */
function album_link_terms(array $l): string {
  $t = [$l['expires_at'] === null ? 'senza scadenza' : ((int) $l['expires_at'] > time() ? 'scade ' : 'scaduto ') . time_left((int) $l['expires_at'])];
  if ($l['password'] !== null) $t[] = 'con password';
  $t[] = $l['zip'] ? 'ZIP' : 'senza ZIP';
  if ($l['private']) $t[] = 'anche le private';
  return implode(' · ', $t);
}
function album_revoke_form(array $l): string {
  return '<form method="post" data-confirm="Revocare il link dell\'album «' . h($l['album']) . '»? Chi lo ha ricevuto non potrà più aprirlo.">' . csrf_field()
       . '<input type="hidden" name="act" value="album_unshare"><input type="hidden" name="token" value="' . h($l['token']) . '">'
       . '<button type="submit" class="danger">Revoca</button></form>';
}
function pct(int|float $n, int|float $max): string { return $max > 0 ? round(100 * $n / $max, 1) . '%' : '0%'; }

theme_head('Gallery · Admin', $sub . ' · utente ' . (current_user() ?? '?'));
?>

<nav class="tabs adminnav">
  <?php foreach ($VIEWS as $k => $label): ?>
    <a class="tab <?= $view === $k ? 'on' : '' ?>" href="<?= view_url(['v' => $k]) ?>"><?= htmlspecialchars($label) ?><?php
      if ($k === 'cestino'): ?><span class="n" data-count="cestino"<?= $ntrash ? '' : ' hidden' ?>><?= $ntrash ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</nav>

<div class="bar">
  <?php if ($view === '' || $view === 'cestino'): ?>
  <form class="search" method="get" style="margin-left:0">
    <?php if ($view): ?><input type="hidden" name="v" value="<?= htmlspecialchars($view) ?>"><?php endif; ?>
    <?php if ($uso): ?><input type="hidden" name="uso" value="<?= h($uso) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= htmlspecialchars($q) ?>"
           aria-label="Cerca nelle immagini"
           placeholder="folder:Viaggi title:mare tag:forum id:abc123">
    <button type="submit">Cerca</button>
    <?php if ($q !== '' || $tag !== ''): ?><a class="btn ghost" href="<?= view_url(['v' => $view, 'uso' => $uso]) ?>">Reset</a><?php endif; ?>
  </form>
  <?php endif; ?>
  <a class="btn ghost" href="<?= htmlspecialchars($B) ?>/">↗ galleria</a>
  <?php if ($view === ''): ?><label class="fmt">formato <select data-snip-format aria-label="Formato degli snippet"></select></label><?php endif; ?>
  <?= theme_toggle() ?>
</div>

<?php if ($flash !== ''): ?><div class="flash toast" role="status"><?= htmlspecialchars($flash) ?></div><?php endif; ?>

<?php if ($hold): /* azione fermata: immagini ancora in uso */ ?>
<div class="warnbox" role="alert">
  <p><b><?= count($hold['notes']) === 1 ? "Un'immagine è ancora in uso" : count($hold['notes']) . " immagini sono ancora in uso" ?></b>
    secondo i log di Apache: non è stato cambiato nulla.</p>
  <ul>
    <?php foreach ($hold['notes'] as $s => $t): ?><li><code><?= h((string) $s) ?></code> — <?= h($t) ?></li><?php endforeach; ?>
  </ul>
  <form method="post">
    <?= csrf_field() ?>
    <?php foreach ($hold['fields'] as $k => $v): ?>
      <?php if (is_array($v)): foreach ($v as $x): ?><input type="hidden" name="<?= h($k) ?>[]" value="<?= h($x) ?>"><?php endforeach;
            else: ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endif; ?>
    <?php endforeach; ?>
    <input type="hidden" name="in_use_ok" value="1">
    <button type="submit" class="danger"><?= h($hold['button']) ?></button>
    <a class="btn ghost" href="<?= view_url($keep) ?>">Annulla</a>
  </form>
</div>
<?php endif; ?>

<?php if ($shared): /* link a scadenza appena creato */ ?>
<div class="flash sharebox">Link a scadenza per <code><?= h($shared['short']) ?></code>, valido fino al
  <?= h(date('d/m/Y H:i', $shared['expires_at'])) ?> (<?= h(time_left($shared['expires_at'])) ?>):<br>
  <code class="sharelink"><?= h($shared['url']) ?></code>
  <button type="button" class="ghost" data-copy="<?= h($shared['url']) ?>">copia</button>
  <span class="note">Funziona anche se l'immagine è privata; dopo la scadenza risponde 410. Si revoca dalla vista Link.</span>
</div>
<?php endif; ?>

<?php if ($newAlbumLink): /* link di un album appena creato */ ?>
<div class="flash sharebox">Link dell'album <b><?= h($newAlbumLink['album']) ?></b>, <?= h(album_link_terms($newAlbumLink)) ?>:<br>
  <code class="sharelink"><?= h(album_link_url($newAlbumLink['token'])) ?></code>
  <button type="button" class="ghost" data-copy="<?= h(album_link_url($newAlbumLink['token'])) ?>">copia</button>
  <?php if ($newAlbumLink['password'] !== null): ?><span class="note">La password non si può rileggere: mandala per un'altra strada, non insieme al link.</span><?php endif; ?>
</div>
<?php endif; ?>

<?php $fcheck = files_check(); $fbad = files_problems($fcheck); $fdb = ($fcheck['db'] ?? 'ok') !== 'ok';
if (($fbad || $fdb) && $view !== 'cruscotto'): /* originali rovinati: si vede ovunque */ ?>
<div class="warnbox" role="alert"><b><?= $fbad ? (count($fbad) === 1 ? 'Un file originale è mancante o rovinato' : count($fbad) . ' file originali sono mancanti o rovinati') : 'Il database ha un problema' ?></b>,
  secondo il controllo del <?= h(date('d/m/Y H:i', (int) $fcheck['checked_at'])) ?>. <a href="<?= view_url(['v' => 'cruscotto']) ?>#file">Vedi che cosa fare</a></div>
<?php endif; ?>

<?php if (($view === 'album' || $view === 'link') && !public_paths_open()): ?>
<div class="warnbox">Apache chiede ancora la password sugli album condivisi (<code><?= h(base_path()) ?>/a/</code>) e sulle pagine delle immagini
  (<code><?= h(base_path()) ?>/p/</code>): chi riceve il link non riesce ad aprirlo. Una volta, da root: <code><?= h(root_command()) ?></code></div>
<?php endif; ?>

<?php if ($view === '' || $view === 'cruscotto'): /* stato delle statistiche d'uso */ ?>
  <?php if (!$stats['exists']): ?>
    <p class="note">Statistiche d'uso non ancora disponibili: le prepara ogni notte <code>stats_update.php</code>
      leggendo i log di Apache. Per averle subito lancialo dalla cartella della galleria con un utente che legge i log.</p>
  <?php elseif (!$stats['ok']): ?>
    <div class="warnbox">Il file delle statistiche d'uso c'è ma non si legge (dettagli nel log degli errori di Apache):
      il pannello funziona, senza dati d'uso. Al prossimo giro <code>stats_update.php</code> lo mette da parte e lo ricostruisce dai log.</div>
  <?php elseif ($stats['stale']): ?>
    <div class="warnbox">Statistiche d'uso ferme al <?= h(date('d/m/Y H:i', (int) $stats['updated'])) ?>:
      l'aggiornamento notturno (<code>stats_update.php</code> nel crontab) non sta girando. I numeri qui sotto non comprendono i giorni successivi.</div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($tag !== ''): ?><p class="note">Etichetta: <span class="chip on"><?= htmlspecialchars($tag) ?></span>
  <a href="<?= view_url(['v' => $view, 'q' => $q, 'uso' => $uso]) ?>">togli il filtro</a></p><?php endif; ?>

<datalist id="albums"><?php foreach ($albumNames as $a): ?><option value="<?= htmlspecialchars($a) ?>"><?php endforeach; ?></datalist>

<?php if ($view === ''): /* ===================== FOGLIO DI LAVORO ===================== */ ?>

<?php if ($stats['ok']) {
  $visible = db()->query("SELECT short FROM images WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_COLUMN);
  $nIn  = count(array_intersect($visible, array_map('strval', array_keys($use30))));
  $nMai = count(array_diff($visible, array_map('strval', array_keys($useAll))));
}
$pageUrl = fn(int $p) => view_url(['q' => $q, 'tag' => $tag, 'uso' => $uso, 'p' => $p > 1 ? $p : '']); ?>
<nav class="chips" aria-label="Filtri">
  <span class="note" style="margin:0">mostra:</span>
  <a class="chip <?= $uso === '' ? 'on' : '' ?>" href="<?= view_url(['q' => $q, 'tag' => $tag]) ?>">tutte</a>
  <a class="chip <?= $uso === 'alt' ? 'on' : '' ?>" href="<?= view_url(['q' => $q, 'tag' => $tag, 'uso' => 'alt']) ?>"
     title="Senza testo alternativo: chi usa uno screen reader non sa che cosa mostrano">senza alt<span class="n" data-count="noalt"><?= panel_counts()['noalt'] ?></span></a>
  <?php if (refs_data()): $nCit = count(array_intersect(db()->query("SELECT short FROM images WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_COLUMN), array_map('strval', array_keys($cited)))); ?>
  <a class="chip <?= $uso === 'cit' ? 'on' : '' ?>" href="<?= view_url(['q' => $q, 'tag' => $tag, 'uso' => 'cit']) ?>"
     title="Compaiono nei testi di: <?= h(implode(', ', array_column(refs_data()['sources'] ?? [], 'name'))) ?>">citate<span class="n"><?= $nCit ?></span></a>
  <?php endif; ?>
  <?php if ($stats['ok']): ?>
  <a class="chip <?= $uso === 'in' ? 'on' : '' ?>" href="<?= view_url(['q' => $q, 'tag' => $tag, 'uso' => 'in']) ?>"
     title="Viste da pagine web, app o servizi negli ultimi <?= USAGE_DAYS ?> giorni">in uso<span class="n"><?= $nIn ?></span></a>
  <a class="chip <?= $uso === 'mai' ? 'on' : '' ?>" href="<?= view_url(['q' => $q, 'tag' => $tag, 'uso' => 'mai']) ?>"
     title="Nessuna vista da pagine web, app o servizi dal <?= h($since) ?>, da quando ci sono le statistiche">mai viste<span class="n"><?= $nMai ?></span></a>
  <span class="note" style="margin:0">dati dal <?= h($since) ?> · <a href="<?= view_url(['v' => 'cruscotto']) ?>">cruscotto</a></span>
  <?php endif; ?>
</nav>

<div id="live" class="live" role="status" aria-live="polite"></div>
<?php if ($keep['scheda'] !== '' && !$sheet): ?><p class="note">L'immagine <code><?= h($keep['scheda']) ?></code> non c'è, o è nel cestino.</p><?php endif; ?>

<div class="ws2<?= $sheet ? ' open' : '' ?>" id="ws">
<div class="ws2-main">
<form method="post" id="bulk" class="bulkbar" data-bulk data-live>
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="bulk">
  <input type="hidden" name="in_use_ok" value="0">
  <label class="bulk-n"><input type="checkbox" data-bulk-all aria-label="Seleziona tutte"> <span data-bulk-count>nessuna selezionata</span></label>
  <select name="op" data-bulk-op aria-label="Azione sulle immagini selezionate">
    <option value="move">sposta nell'album</option>
    <option value="tag">aggiungi l'etichetta</option>
    <option value="untag">togli l'etichetta</option>
    <option value="private">rendi private</option>
    <option value="public">rendi pubbliche</option>
    <option value="trash">sposta nel cestino</option>
  </select>
  <input type="text" name="value" data-bulk-value list="albums" placeholder="album (vuoto: senza album)" aria-label="Album o etichetta">
  <button type="submit" data-bulk-go disabled>Applica</button>
</form>

<?php if (!$rows): ?><p class="note"><?= $uso === 'alt' && $q === '' && $tag === '' ? 'Tutte le immagini hanno un testo alternativo.' : 'Nessuna immagine con questi filtri.' ?></p><?php endif; ?>
<div class="pgrid" data-self="<?= h($pageUrl($page)) ?>"<?= $page > 1 ? ' data-prev="' . h($pageUrl($page - 1)) . '"' : '' ?><?= $page < $pages ? ' data-next="' . h($pageUrl($page + 1)) . '"' : '' ?><?= $uso === 'alt' ? ' data-noalt' : '' ?>>
<?php foreach ($rows as $r) echo panel_card($r, $ctx), "\n"; ?>
</div>
</div>
<aside class="sheet-side" id="scheda" aria-label="Scheda dell'immagine"<?= $sheet ? '' : ' hidden' ?>><?= $sheet ? panel_sheet($sheet, $ctx) : '' ?></aside>
</div>

<?php elseif ($view === 'cestino'): /* ===================== CESTINO ===================== */ ?>

<p class="note">Le immagini nel cestino non sono più pubbliche (i loro indirizzi rispondono 404) ma i file restano:
  si possono ripristinare per <?= TRASH_DAYS ?> giorni, poi l'eliminazione diventa definitiva.
  Ricaricare la stessa immagine la ripristina con i suoi indirizzi di prima.
  <?php if ($stats['ok']): ?>Quelle ancora richieste da pagine, app o servizi non vengono eliminate in automatico.<?php endif; ?></p>
<?php if ($ntrash):
  $busyAll = in_use_notes(db()->query("SELECT short FROM images WHERE deleted_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN), ['richiesta', 'richieste']);
  $msgAll = "Svuotare il cestino (" . n_images($ntrash) . ")? L'eliminazione è definitiva: non si torna indietro.";
  if ($busyAll) $msgAll .= "\n\nAttenzione, " . (count($busyAll) === 1 ? "una è ancora richiesta" : count($busyAll) . " sono ancora richieste") . ":\n"
    . implode("\n", array_map(fn($s, $t) => "• $s: $t", array_keys(array_slice($busyAll, 0, 8, true)), array_slice($busyAll, 0, 8, true))) . (count($busyAll) > 8 ? "\n…" : ''); ?>
<form method="post" data-confirm="<?= h($msgAll) ?>">
  <?= csrf_field() ?><input type="hidden" name="act" value="purge_all"><input type="hidden" name="in_use_ok" value="0">
  <button type="submit" class="danger">Svuota il cestino (<?= $ntrash ?>)</button>
</form>
<?php endif; ?>

<?php if (!$rows): ?><p class="note">Il cestino è vuoto.</p><?php else: ?>
<div class="tbl-scroll">
<table class="ws">
<tr><th>Provino</th><th>Codice · album · titolo</th><th>Nel cestino</th><th>Azioni</th></tr>
<?php foreach ($rows as $r):
  $days = TRASH_DAYS - (int) floor((time() - (int) $r['deleted_at']) / 86400);
  $sh = htmlspecialchars($r['short']); $img = inline_thumb($r);
  $note = $inUse[$r['short']] ?? null; ?>
<tr>
  <td><?php if ($img): ?><img src="<?= htmlspecialchars($img) ?>" alt=""><?php else: ?><span class="note">(nessuna miniatura)</span><?php endif; ?></td>
  <td><code><?= $sh ?></code><br><?= htmlspecialchars($r['folder'] === '' ? 'senza album' : $r['folder']) ?>
      <?= $r['title'] ? '<br>' . htmlspecialchars($r['title']) : '' ?></td>
  <td><?= date('Y-m-d H:i', (int) $r['deleted_at']) ?><br>
      <?php if ($note && $days <= 0): ?><span class="use warn">tenuta: ancora richiesta</span>
      <?php else: ?><span style="color:var(--muted)">ancora <?= max(0, $days) ?> giorni</span><?php endif; ?>
      <?php if ($note): ?><br><span class="use warn" title="<?= h($note) ?>">ancora richiesta: <?= h($note) ?></span><?php endif; ?></td>
  <td>
    <div class="act-grid">
      <form method="post"><?= csrf_field() ?>
        <input type="hidden" name="act" value="restore"><input type="hidden" name="short" value="<?= $sh ?>">
        <button type="submit">Ripristina</button>
      </form>
      <form method="post" data-confirm="<?= h("Eliminare definitivamente {$r['short']}? Non si torna indietro."
          . ($note ? "\n\nAttenzione: è ancora in uso — $note. Chi la cerca troverà un'immagine mancante." : '')) ?>"><?= csrf_field() ?>
        <input type="hidden" name="act" value="purge"><input type="hidden" name="short" value="<?= $sh ?>">
        <input type="hidden" name="in_use_ok" value="0">
        <button type="submit" class="danger">Elimina per sempre</button>
      </form>
    </div>
  </td>
</tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<?php elseif ($view === 'cruscotto'): /* ===================== CRUSCOTTO ===================== */
  // archivio: spazio e caricamenti
  $vis   = db()->query("SELECT COUNT(*) AS n, COALESCE(SUM(size),0) AS b FROM images WHERE deleted_at IS NULL")->fetch();
  $tr    = db()->query("SELECT COUNT(*) AS n, COALESCE(SUM(size),0) AS b FROM images WHERE deleted_at IS NOT NULL")->fetch();
  $byAlb = db()->query("SELECT COALESCE(folder,'') AS name, COUNT(*) AS n, COALESCE(SUM(size),0) AS b FROM images
                        WHERE deleted_at IS NULL GROUP BY COALESCE(folder,'') ORDER BY b DESC")->fetchAll();
  $thumbB = 0; $derivB = 0; $derivN = 0;
  foreach (glob($THUMBS . '/*') ?: [] as $f) {
    if (!is_file($f)) continue;
    if (preg_match('~\.w\d+\.webp$~', $f)) { if ($z = filesize($f)) { $derivB += $z; $derivN++; } } else $thumbB += filesize($f);
  }
  $months = [];
  foreach (db()->query("SELECT created_at, size FROM images") as $r) {
    $m = date('Y-m', (int) $r['created_at']);
    $months[$m]['n'] = ($months[$m]['n'] ?? 0) + 1;
    $months[$m]['b'] = ($months[$m]['b'] ?? 0) + (int) $r['size'];
  }
  if ($months) {                                  // mesi senza caricamenti a zero, fino a oggi
    ksort($months);
    for ($m = array_key_first($months); $m <= date('Y-m'); $m = date('Y-m', strtotime("$m-01 +1 month"))) $months[$m] ??= ['n' => 0, 'b' => 0];
    ksort($months);
    $months = array_slice($months, -24, null, true);
  }
  // uso
  $bySrc  = $stats['ok'] ? usage_by_src(USAGE_DAYS) : [];
  $daily  = $stats['ok'] ? usage_daily(USAGE_DAYS) : [];
  $srcs   = $stats['ok'] ? usage_sources(USAGE_DAYS, 15) : [];
  $top    = $stats['ok'] ? usage_by_image(USAGE_DAYS, USAGE_SRC, 1) : [];   // solo le servite
  $lost   = $stats['ok'] ? array_sum(array_intersect_key(usage_by_src(USAGE_DAYS, 0), array_flip(USAGE_SRC))) : 0;
  uasort($top, fn($a, $b) => $b['n'] <=> $a['n']);
  $top    = array_slice($top, 0, 10, true);
  $missing = $stats['ok'] ? usage_by_image(USAGE_DAYS, USAGE_SRC, 0) : [];
  uasort($missing, fn($a, $b) => $b['n'] <=> $a['n']);
  $missing = array_slice($missing, 0, 10, true);
  $info = [];                                     // righe delle immagini citate
  if ($top || $missing) {
    $want = array_values(array_unique(array_merge(array_map('strval', array_keys($top)), array_map('strval', array_keys($missing)))));
    $st = db()->prepare("SELECT short, filename, mime, title, COALESCE(folder,'') AS folder, deleted_at, private FROM images WHERE short IN (" . in_list($want) . ")");
    $st->execute($want);
    foreach ($st->fetchAll() as $r) $info[$r['short']] = $r;
  }
  $useTot = array_sum(array_intersect_key($bySrc, array_flip(USAGE_SRC)));
?>

<div class="dash">
  <section class="card wide">
    <h2>In breve</h2>
    <div class="kpis">
      <div class="kpi"><b><?= (int) $vis['n'] ?></b><span><?= (int) $vis['n'] === 1 ? 'immagine' : 'immagini' ?> · <?= mb((int) $vis['b']) ?> di originali</span></div>
      <div class="kpi"><b><?= mb($thumbB + $derivB) ?></b><span>miniature (<?= mb($thumbB) ?>) e <?= $derivN ?> versioni ridotte (<?= mb($derivB) ?>)</span></div>
      <div class="kpi"><b><?= (int) $tr['n'] ?></b><span>nel cestino<?= $tr['n'] ? ' · ' . mb((int) $tr['b']) : '' ?></span></div>
      <?php if ($stats['ok']): ?>
      <div class="kpi"><b><?= $useTot ?></b><span>viste da pagine, app e servizi negli ultimi <?= USAGE_DAYS ?> giorni<?php if ($lost): ?> · <a href="#mancanti"><?= $lost ?> richieste a immagini mancanti</a>, a parte<?php endif; ?></span></div>
      <?php $visible = db()->query("SELECT short FROM images WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_COLUMN); ?>
      <div class="kpi"><b><?= count(array_intersect($visible, array_map('strval', array_keys($use30)))) ?></b>
        <span><a href="<?= view_url(['uso' => 'in']) ?>">immagini in uso</a> ·
          <a href="<?= view_url(['uso' => 'mai']) ?>"><?= count(array_diff($visible, array_map('strval', array_keys($useAll)))) ?> mai viste</a></span></div>
      <?php endif; ?>
    </div>
    <p class="note">Gallery <?= h(GALLERY_VERSION) ?> · <a href="https://github.com/Indr1d-C0ld/Gallery/releases" target="_blank" rel="noopener noreferrer">versioni e novità</a></p>
    <?php if ($stats['ok']): ?>
    <p class="note">Statistiche dai log di Apache, aggiornate il <?= h(date('d/m/Y \a\l\l\e H:i', (int) $stats['updated'])) ?>, dati dal <?= h($since) ?>.
      Ogni immagine servita (originale, ridotta o miniatura) conta una vista; non si conservano indirizzi IP.
      «In uso» esclude le richieste della galleria stessa, le tue da autenticato e i bot.</p>
    <?php endif; ?>
  </section>

  <?php if ($stats['ok']): ?>
  <section class="card wide">
    <h2>Più viste negli ultimi <?= USAGE_DAYS ?> giorni</h2>
    <?php if (!$top): ?><p class="note">Nessuna vista da pagine, app o servizi in questo periodo.</p><?php else: $max = reset($top)['n']; ?>
    <div class="tbl-scroll"><table class="dt">
      <tr><th></th><th>Immagine</th><th>Da dove</th><th class="num">Viste</th><th></th></tr>
      <?php foreach ($top as $s => $u): $s = (string) $s; $im = $info[$s] ?? null; ?>
      <tr>
        <td><?php if ($im): ?><a href="<?= h(ui_full_url($im)) ?>" target="_blank" rel="noopener"><img src="<?= h(ui_thumb_url($im)) ?>" alt=""></a><?php endif; ?></td>
        <td><a href="<?= view_url(['q' => "id:$s"]) ?>"><code><?= h($s) ?></code></a><br>
          <span style="color:var(--muted)"><?= $im ? h(($im['folder'] === '' ? 'senza album' : $im['folder']) . ($im['title'] ? ' · ' . $im['title'] : '')) : 'non più nell\'archivio' ?></span></td>
        <td class="lbl"><?= h(implode(', ', array_map(fn($l, $n) => "$l ($n)", array_keys(array_slice($u['by'], 0, 3, true)), array_slice($u['by'], 0, 3, true)))) . (count($u['by']) > 3 ? ', …' : '') ?></td>
        <td class="num"><?= $u['n'] ?></td>
        <td style="width:28%"><span class="hbar"><i style="width:<?= pct($u['n'], $max) ?>"></i></span></td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Viste al giorno</h2>
    <?php $dmax = max(1, max(array_map(fn($d) => array_sum(array_intersect_key($d, array_flip(USAGE_SRC))), $daily))); ?>
    <div class="cols" role="img" aria-label="Viste da pagine, app e servizi negli ultimi <?= USAGE_DAYS ?> giorni">
      <?php foreach ($daily as $d => $c): $v = array_sum(array_intersect_key($c, array_flip(USAGE_SRC))); ?>
        <span class="<?= $v ? '' : 'zero' ?>" style="height:<?= pct($v, $dmax) ?>" title="<?= h(date('d/m', strtotime($d)) . ": $v viste") ?>"></span>
      <?php endforeach; ?>
    </div>
    <div class="cols-x"><span><?= h(date('d/m', strtotime(array_key_first($daily)))) ?></span><span>oggi</span></div>
    <table class="dt" style="margin-top:12px">
      <?php $smax = max(1, max($bySrc)); foreach ($bySrc as $k => $n): ?>
      <tr><td><?= h(STATS_SRC_LABEL[$k]) ?><?= in_array($k, USAGE_SRC, true) ? '' : ' <span class="note">(non conta)</span>' ?></td>
        <td class="num"><?= $n ?></td>
        <td style="width:40%"><span class="hbar <?= in_array($k, USAGE_SRC, true) ? '' : 'mut' ?>"><i style="width:<?= pct($n, $smax) ?>"></i></span></td></tr>
      <?php endforeach; ?>
    </table>
  </section>

  <section class="card">
    <h2>Da dove arrivano</h2>
    <?php if (!$srcs): ?><p class="note">Nessuna provenienza in questo periodo.</p><?php else: $rmax = (int) $srcs[0]['n']; ?>
    <table class="dt">
      <tr><th>Pagina o servizio</th><th class="num">Viste</th><th class="num">Immagini</th><th></th></tr>
      <?php foreach ($srcs as $s): ?>
      <tr><td class="lbl"><?php if ($s['url']): ?><a href="<?= h($s['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($s['label']) ?></a><?php else: ?><?= h($s['label']) ?><?php endif; ?></td>
        <td class="num"><?= (int) $s['n'] ?></td><td class="num"><?= (int) $s['images'] ?></td>
        <td style="width:25%"><span class="hbar"><i style="width:<?= pct((int) $s['n'], $rmax) ?>"></i></span></td></tr>
      <?php endforeach; ?>
    </table>
    <p class="note">«Senza provenienza»: browser che non dichiarano la pagina di origine — link aperti da app o email,
      pagine con una politica sul referrer restrittiva.</p>
    <?php endif; ?>
  </section>

  <?php if ($missing): ?>
  <section class="card wide" id="mancanti">
    <h2>Richieste a immagini che non ci sono più</h2>
    <p class="note">Negli ultimi <?= USAGE_DAYS ?> giorni qualcuno ha chiesto queste immagini e ha ricevuto un 404: sono ancora incollate da qualche parte.</p>
    <table class="dt">
      <tr><th>Codice</th><th>Stato</th><th>Da dove</th><th class="num">Richieste</th></tr>
      <?php foreach ($missing as $s => $u): $s = (string) $s; $im = $info[$s] ?? null; ?>
      <tr><td><code><?= h($s) ?></code></td>
        <td><?= !$im ? 'eliminata' : ($im['deleted_at'] !== null ? '<a href="' . view_url(['v' => 'cestino', 'q' => "id:$s"]) . '">nel cestino</a>' : 'ripristinata') ?></td>
        <td class="lbl"><?= h(implode(', ', array_map(fn($l, $n) => "$l ($n)", array_keys(array_slice($u['by'], 0, 3, true)), array_slice($u['by'], 0, 3, true)))) ?></td>
        <td class="num"><?= $u['n'] ?></td></tr>
      <?php endforeach; ?>
    </table>
  </section>
  <?php endif; ?>
  <?php endif; /* stats ok */ ?>

  <section class="card wide" id="citate">
    <h2>Immagini citate nei testi</h2>
    <?php if (!$rd = refs_data()): ?>
    <p class="note">Nessuna ricerca, per ora: la fa <code>find_refs.php</code>, che legge i testi di un sito (per esempio il blog) e segna quali immagini contengono. La riga per il crontab è all'inizio del file.</p>
    <?php else:
      if (time() - (int) $rd['checked_at'] > STATS_STALE_HOURS * 3600): ?>
    <div class="warnbox">La ricerca è ferma da <?= h(preg_replace('~^da ~', '', time_left((int) $rd['checked_at']))) ?>: guarda il crontab e <code>stats/refs.log</code>.</div>
    <?php endif;
      $state = [];
      foreach (db()->query("SELECT short, deleted_at, private FROM images") as $r) $state[$r['short']] = $r['deleted_at'] !== null ? 'nel cestino' : ($r['private'] ? 'privata' : '');
      $broken = array_filter($cited, fn($s) => ($state[$s] ?? 'mancante') !== '', ARRAY_FILTER_USE_KEY); ?>
    <p class="note"><a href="<?= view_url(['uso' => 'cit']) ?>"><?= n_images(count($cited) - count($broken)) ?></a> in <?= count($rd['docs']) ?> pagine di <?= h(implode(', ', array_map(fn($s) => $s['name'] . ' (' . (int) $s['files'] . ' testi)', $rd['sources'] ?? []))) ?>,
      ultima ricerca il <?= h(date('d/m/Y H:i', (int) $rd['checked_at'])) ?>. Contano anche se nessuno le ha viste di recente.</p>
    <?php if ($broken): ?>
    <p><b>Citate, ma chi legge non le vede:</b></p>
    <div class="tbl-scroll"><table class="dt">
      <tr><th>Codice</th><th>Stato</th><th>Pagine</th></tr>
      <?php foreach ($broken as $s => $docs): $s = (string) $s; $st = $state[$s] ?? 'mancante'; ?>
      <tr><td><code><?= h($s) ?></code></td>
        <td><?= $st === 'mancante' ? '<b>mancante</b>' : '<a href="' . view_url(['v' => $st === 'privata' ? '' : 'cestino', 'q' => "id:$s"]) . '">' . $st . '</a>' ?></td>
        <td><?= implode('<br>', array_map(fn($d) => ($d['url'] ? '<a href="' . h($d['url']) . '" target="_blank" rel="noopener">' . h($d['title']) . '</a>' : h($d['title'])) . ($d['draft'] ? ' (bozza)' : ''), $docs)) ?></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="card wide" id="file">
    <h2>Integrità dei file</h2>
    <?php if (!$fcheck): ?>
    <p class="note">Nessun controllo, per ora: lo fa ogni notte <code>check_files.php</code>, se è nel crontab (la riga è all'inizio del file).</p>
    <?php else: ?>
    <?php if (time() - (int) $fcheck['checked_at'] > FILES_STALE_HOURS * 3600): ?>
    <div class="warnbox">Il controllo non gira da <?= h(preg_replace('~^da ~', '', time_left((int) $fcheck['checked_at']))) ?>: guarda il crontab e <code>stats/files.log</code>.</div>
    <?php endif; ?>
    <p class="note"><?= !$fbad && !$fdb ? '✓ Tutti gli originali sono quelli caricati. ' : '' ?>Ultimo controllo il <?= h(date('d/m/Y H:i', (int) $fcheck['checked_at'])) ?>:
      <?= (int) $fcheck['files'] ?> file, <?= mb((int) $fcheck['bytes']) ?>, cestino e versioni precedenti compresi<?= !empty($fcheck['nosha']) ? '; ' . (int) $fcheck['nosha'] . ' senza impronta, non verificabili' : '' ?>.</p>
    <?php if ($fdb): ?><div class="warnbox">Il database non supera il controllo di SQLite: <?= h((string) $fcheck['db']) ?></div><?php endif; ?>
    <?php if ($fbad): ?>
    <div class="tbl-scroll"><table class="dt">
      <tr><th>Immagine</th><th>File</th><th>Stato</th><th>Dal</th></tr>
      <?php foreach ($fbad as $p): ?>
      <tr><td><a href="<?= view_url(['q' => 'id:' . $p['short']]) ?>"><code><?= h($p['short']) ?></code></a><?= $p['what'] !== 'immagine' ? ' · ' . h($p['what']) : '' ?></td>
        <td><code><?= h($p['filename']) ?></code></td><td><b><?= h($p['state']) ?></b></td><td><?= h(date('d/m/Y', (int) $p['since'])) ?></td></tr>
      <?php endforeach; ?>
    </table></div>
    <p class="note">Per cercarli in una copia di sicurezza e rimetterli al loro posto, solo se identici all'originale (senza <code>--restore</code> li elenca soltanto):</p>
    <pre class="code">sudo php <?= h(dirname(__DIR__)) ?>/check_files.php --from CARTELLA-DELLE-COPIE --restore</pre>
    <p class="note">Meglio presto: le copie più vecchie, quelle ancora buone, prima o poi si cancellano.</p>
    <?php endif; ?>
    <?php if (!empty($fcheck['extra_n'])): ?>
    <details><summary class="note"><?= (int) $fcheck['extra_n'] ?> file in <code>uploads/</code> che non appartengono a nessuna immagine</summary>
      <p class="note" style="word-break:break-all"><?= h(implode(' · ', $fcheck['extra'])) ?><?= $fcheck['extra_n'] > count($fcheck['extra']) ? ' …' : '' ?></p></details>
    <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Spazio per album</h2>
    <?php $amax = max(1, max(array_column($byAlb, 'b') ?: [1])); ?>
    <table class="dt">
      <tr><th>Album</th><th class="num">Immagini</th><th class="num">Originali</th><th></th></tr>
      <?php foreach ($byAlb as $a): ?>
      <tr><td><?= $a['name'] === '' ? '<i>senza album</i>' : '<a href="' . h($B . '/?f=' . rawurlencode($a['name'])) . '">' . h($a['name']) . '</a>' ?></td>
        <td class="num"><?= (int) $a['n'] ?></td><td class="num"><?= mb((int) $a['b']) ?></td>
        <td style="width:30%"><span class="hbar"><i style="width:<?= pct((int) $a['b'], $amax) ?>"></i></span></td></tr>
      <?php endforeach; ?>
      <?php if ($tr['n']): ?>
      <tr><td><a href="<?= view_url(['v' => 'cestino']) ?>"><i>cestino</i></a></td><td class="num"><?= (int) $tr['n'] ?></td><td class="num"><?= mb((int) $tr['b']) ?></td>
        <td><span class="hbar mut"><i style="width:<?= pct((int) $tr['b'], $amax) ?>"></i></span></td></tr>
      <?php endif; ?>
    </table>
  </section>

  <section class="card">
    <h2>Caricamenti nel tempo</h2>
    <?php if (!$months): ?><p class="note">Nessuna immagine.</p><?php else: $mmax = max(1, max(array_column($months, 'n'))); ?>
    <div class="cols" role="img" aria-label="Immagini caricate per mese">
      <?php foreach ($months as $m => $c): ?>
        <span class="<?= $c['n'] ? '' : 'zero' ?>" style="height:<?= pct($c['n'], $mmax) ?>" title="<?= h(date('m/Y', strtotime("$m-01")) . ': ' . n_images((int) $c['n']) . ', ' . mb($c['b'])) ?>"></span>
      <?php endforeach; ?>
    </div>
    <div class="cols-x"><span><?= h(date('m/Y', strtotime(array_key_first($months) . '-01'))) ?></span><span><?= h(date('m/Y')) ?></span></div>
    <table class="dt" style="margin-top:12px">
      <?php foreach (array_slice(array_filter(array_reverse($months, true), fn($c) => $c['n'] > 0), 0, 6, true) as $m => $c): ?>
      <tr><td><?= h(date('m/Y', strtotime("$m-01"))) ?></td><td class="num"><?= n_images((int) $c['n']) ?></td><td class="num"><?= mb($c['b']) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </section>
</div>

<?php elseif ($view === 'link'): /* ===================== LINK A SCADENZA ===================== */ ?>

<p class="note">Un link a scadenza (<code>/i/TOKEN</code>) mostra l'immagine anche se è privata, fino alla scadenza;
  poi risponde 410. Si crea dal foglio di lavoro; revocarlo lo spegne subito. Quelli scaduti o revocati da oltre 30 giorni spariscono.</p>
<?php if (!$links): ?><p class="note">Nessun link a scadenza, per ora.</p><?php else: ?>
<div class="tbl-scroll">
<table class="ws">
<tr><th>Provino</th><th>Immagine</th><th>Link</th><th>Scadenza</th><th>Azioni</th></tr>
<?php foreach ($links as $l): $act = $l['state'] === 'attivo'; ?>
<tr>
  <td><img src="<?= h(ui_thumb_url($l)) ?>" alt="" class="cover-thumb"></td>
  <td><code><?= h($l['short']) ?></code><?= !empty($l['private']) ? ' <span class="use priv">privata</span>' : '' ?><br>
      <span style="color:var(--muted)"><?= h(($l['folder'] === '' ? 'senza album' : $l['folder']) . ($l['title'] ? ' · ' . $l['title'] : '')) ?></span></td>
  <td><code class="sharelink"><?= h($l['url']) ?></code><?php if ($act): ?><br><button type="button" class="ghost" data-copy="<?= h($l['url']) ?>">copia</button><?php endif; ?></td>
  <td><?= h(date('d/m/Y H:i', (int) $l['expires_at'])) ?><br>
      <span class="use <?= $act ? 'on' : 'off' ?>"><?= h($l['state']) ?><?= $act ? ' · ' . h(time_left((int) $l['expires_at'])) : '' ?></span></td>
  <td><?php if ($act || $l['state'] === 'nel cestino'): ?>
    <form method="post" data-confirm="Revocare il link? Chi lo ha ricevuto vedrà un'immagine mancante."><?= csrf_field() ?>
      <input type="hidden" name="act" value="share_revoke"><input type="hidden" name="token" value="<?= h($l['token']) ?>">
      <button type="submit" class="danger">Revoca</button>
    </form><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<h2 class="sec">Album condivisi</h2>
<?php if (!$albumLinks): ?><p class="note">Nessun album condiviso, per ora. I link si creano dalla vista <a href="<?= view_url(['v' => 'album']) ?>">Album</a>.</p><?php else: ?>
<div class="tbl-scroll">
<table class="ws">
<tr><th>Album</th><th>Link</th><th>Condizioni</th><th>Azioni</th></tr>
<?php foreach ($albumLinks as $l): $act = $l['state'] === 'attivo'; ?>
<tr>
  <td><b><?= h($l['album']) ?></b><br><span style="color:var(--muted)">creato il <?= h(date('d/m/Y H:i', (int) $l['created_at'])) ?></span></td>
  <td><code class="sharelink"><?= h($l['url']) ?></code><?php if ($act): ?><br><button type="button" class="ghost" data-copy="<?= h($l['url']) ?>">copia</button><?php endif; ?></td>
  <td><span class="use <?= $act ? 'on' : 'off' ?>"><?= h($l['state']) ?></span><br><?= h(album_link_terms($l)) ?></td>
  <td><?php if ($act) echo album_revoke_form($l); ?></td>
</tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<?php elseif ($view === 'strumenti'): /* ===================== STRUMENTI ===================== */
  $apiOk  = api_enabled();
  $tokens = token_list();
  $master = master_token_used();
  $apache = api_apache_state();
  $tgOn   = tg_enabled();
  $me = $tgOn ? tg_call('getMe', [], 5) : [];
  $wh = $tgOn ? tg_call('getWebhookInfo', [], 5) : [];
  $whUrl = (string) ($wh['result']['url'] ?? '');
  $tgUsers = tg_users();
?>
<div class="dash">
  <section class="card wide">
    <h2>API</h2>
    <?php if (!$apiOk): ?>
      <p class="note">L'API è spenta: si accende creando un token qui sotto.</p>
    <?php elseif ($apache === 'basic'): ?>
      <div class="warnbox">Apache chiede ancora la password su <code><?= h(base_path()) ?>/api/</code>: ShareX, Flameshot e Telegram non
        possono usare il solo token. Una volta, da root: <code><?= h(root_command()) ?></code></div>
    <?php elseif ($apache === 'token'): ?>
      <p class="note">✓ L'API risponde con il solo token, senza password di Apache.</p>
    <?php else: ?>
      <p class="note">Non sono riuscito a verificare come Apache tratta <code><?= h(base_path()) ?>/api/</code> (controllo dal server verso se stesso).</p>
    <?php endif; ?>
    <p class="note">Il token va nell'intestazione <code>X-Api-Token</code>, mai nell'indirizzo (finirebbe nei log).
      Ogni token fa solo ciò che gli permetti: per il resto l'API risponde 403.</p>
    <div class="tbl-scroll"><table class="dt">
      <tr><th>Richiesta</th><th>Cosa fa</th><th>Permesso</th></tr>
      <tr><td><code>POST <?= h($B) ?>/api/upload.php</code></td><td>carica: campo <code>img</code>; facoltativi <code>folder</code>, <code>title</code>, <code>alt</code>, <code>private=1</code></td><td>caricare</td></tr>
      <tr><td><code>GET <?= h($B) ?>/api/images.php?q=&amp;folder=&amp;tag=&amp;page=&amp;per=</code></td><td>elenco e ricerca (stessa sintassi della galleria); <code>trash=1</code> il cestino, <code>private=1</code> le private</td><td>leggere; il cestino con modificare</td></tr>
      <tr><td><code>GET <?= h($B) ?>/api/images.php?what=info</code></td><td>nome e permessi del token, limiti dei file, versione dell'app per Android, album ed etichette</td><td>uno qualsiasi; album ed etichette con leggere</td></tr>
      <tr><td><code>GET <?= h($B) ?>/api/image.php?c=CODICE</code></td><td>dettaglio: etichette, uso negli ultimi <?= USAGE_DAYS ?> giorni, link a scadenza; <code>file=1</code> il file, <code>thumb=1</code> o <code>w=</code> ridotto</td><td>leggere; i link con condividere</td></tr>
      <tr><td><code>POST …/api/image.php?c=CODICE</code> <code>action=update</code></td><td><code>title</code>, <code>alt</code>, <code>folder</code>, <code>tags</code>, <code>private</code></td><td>modificare</td></tr>
      <tr><td><code>DELETE …/api/image.php?c=CODICE</code></td><td>nel cestino; se è in uso risponde 409, <code>force=1</code> per farlo comunque. <code>action=restore</code> la ripristina</td><td>modificare</td></tr>
      <tr><td><code>POST …/api/image.php?c=CODICE</code> <code>action=share</code></td><td>link a scadenza: <code>seconds</code> (da 60 secondi a 90 giorni); <code>action=unshare</code> + <code>token</code> lo revoca</td><td>condividere</td></tr>
    </table></div>
    <pre class="code">curl -H "X-Api-Token: $TOKEN" -F img=@foto.jpg -F folder=Blog <?= h($B) ?>/api/upload.php
curl -H "X-Api-Token: $TOKEN" "<?= h($B) ?>/api/images.php?q=tag:forum"</pre>
  </section>

  <section class="card wide" id="token">
    <h2>Token dell'API</h2>
    <?php if ($newToken): ?>
    <div class="flash sharebox">Token «<?= h($newToken['name']) ?>» creato. Copialo adesso: non si potrà più rileggere.<br>
      <code class="sharelink"><?= h($newToken['token']) ?></code>
      <button type="button" class="ghost" data-copy="<?= h($newToken['token']) ?>">copia</button>
      <p class="note">Dal telefono, con l'app di Gallery installata:</p>
      <a class="btn" style="display:inline-block" href="<?= h(android_link($newToken['token'])) ?>">Collega l'app</a></div>
    <?php endif; ?>
    <p class="note">Uno per ogni programma o computer: se uno si perde, si revoca quello e gli altri continuano a funzionare.</p>
    <?php if ($tokens || api_token_ok()): ?>
    <div class="tbl-scroll"><table class="ws">
      <tr><th>Token</th><th>Permessi</th><th>Validità</th><th>Ultimo uso</th><th>Azioni</th></tr>
      <?php if (api_token_ok()): ?>
      <tr><td><b>Principale</b><br><span style="color:var(--muted)">scritto in <code>secret.php</code></span></td><td>tutti</td><td>senza scadenza</td>
        <td><?= $master ? h(date('d/m/Y H:i', $master)) : 'mai, da quando si registra' ?></td>
        <td><span class="note">Quando nessun programma lo usa più, svuota <code>API_TOKEN</code> in <code>secret.php</code>.</span></td></tr>
      <?php endif; ?>
      <?php foreach ($tokens as $t): $on = $t['state'] === 'attivo'; ?>
      <tr><td><b><?= h($t['name']) ?></b><br><span style="color:var(--muted)"><code>…<?= h($t['hint']) ?></code> · creato il <?= h(date('d/m/Y', (int) $t['created_at'])) ?></span></td>
        <td><?= h(implode(', ', array_map(fn($s) => API_SCOPES[$s][0], $t['scopes']))) ?></td>
        <td><span class="use <?= $on ? 'on' : 'off' ?>"><?= h($t['state']) ?></span><br><?= $t['state'] === 'revocato' ? 'il ' . h(date('d/m/Y', (int) $t['revoked_at'])) : ($t['expires_at'] === null ? 'senza scadenza' : ((int) $t['expires_at'] > time() ? 'scade ' : 'scaduto ') . h(time_left((int) $t['expires_at']))) ?></td>
        <td><?= $t['last_used_at'] ? h(date('d/m/Y H:i', (int) $t['last_used_at'])) : 'mai' ?></td>
        <td><?php if ($on): ?><form method="post" data-confirm="Revocare il token «<?= h($t['name']) ?>»? Il programma che lo usa smetterà di funzionare."><?= csrf_field() ?>
          <input type="hidden" name="act" value="token_revoke"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
          <button type="submit" class="danger">Revoca</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <form method="post" class="tokform"><?= csrf_field() ?>
      <input type="hidden" name="act" value="token_new">
      <label>Nuovo token: nome <input type="text" name="name" maxlength="60" required placeholder="es. portatile, blog"></label>
      <fieldset><legend>Permessi</legend>
        <?php foreach (API_SCOPES as $k => [$label, $what]): ?>
        <label><input type="checkbox" name="scope[]" value="<?= h($k) ?>"<?= $k === 'upload' ? ' checked' : '' ?>> <b><?= h($label) ?></b> <span class="note"><?= h($what) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <label>durata <select name="dur"><?php foreach (TOKEN_DURATIONS as $s => $l): ?><option value="<?= $s ?>"<?= $s === 0 ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
      <button type="submit">Crea il token</button>
    </form>
    <form method="post" class="tokform" id="app"><?= csrf_field() ?>
      <input type="hidden" name="act" value="token_new"><input type="hidden" name="dur" value="0">
      <label>App Android: nome del telefono <input type="text" name="name" maxlength="60" required value="Telefono"></label>
      <?php foreach (API_SCOPES as $k => $_): ?><input type="hidden" name="scope[]" value="<?= h($k) ?>"><?php endforeach; ?>
      <p class="note">Apri questa pagina dal telefono. Crea un token con tutti i permessi e lo passa all'app; se il telefono si perde, si revoca da qui.</p>
      <button type="submit">Collega questo telefono</button>
    </form>
  </section>

  <section class="card">
    <h2>Screenshot dal desktop</h2>
    <form method="post" action="tools.php" class="mini" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><?= csrf_field() ?>
      <label class="note" style="margin:0">album <input type="text" name="album" value="Screenshot" list="albums" style="width:140px"></label>
      <button type="submit" name="f" value="sharex">ShareX (.sxcu)</button>
      <button type="submit" name="f" value="flameshot">Flameshot (script)</button>
    </form>
    <p class="note"><b>ShareX</b> (Windows): doppio clic sul file scaricato, poi Destinazioni → Caricamento immagini → Uploader
      personalizzato. Dopo la cattura il link è già negli appunti.</p>
    <p class="note"><b>Flameshot</b> (Linux): <code>chmod 700 gallery-screenshot.sh</code> e assegnalo a una scorciatoia (es. Stamp).
      Selezioni l'area, il link finisce negli appunti (<code>wl-copy</code>, <code>xclip</code> o <code>xsel</code>);
      <code>--full</code> cattura tutto lo schermo.</p>
    <p class="note">Ogni file scaricato contiene un token nuovo, che può solo caricare: trattalo come una password. Compare fra i
      token ricaricando la pagina, e da lì si revoca.</p>
  </section>

  <section class="card" id="telegram">
    <h2>Telegram</h2>
    <?php if (!$tgOn): ?>
      <p class="note">Il bot è spento. Per accenderlo:</p>
      <ol class="note">
        <li>su Telegram scrivi a <b>@BotFather</b>: <code>/newbot</code>, scegli nome e username, copia il token;</li>
        <li>aggiungilo a <code>secret.php</code>: <code>'TELEGRAM_BOT_TOKEN' => '123456:ABC…',</code>;</li>
        <li>torna qui: «Collega il webhook», poi genera il codice e mandalo al bot.</li>
      </ol>
    <?php else: ?>
      <p class="note">Bot: <b><?= !empty($me['ok']) ? '@' . h((string) ($me['result']['username'] ?? '?')) : 'non raggiungibile — ' . h(tg_mask((string) ($me['description'] ?? '?'))) ?></b>
        · album «<?= h($TELEGRAM_ALBUM) ?>»</p>
      <?php if ($whUrl === tg_webhook_url()): ?>
        <p class="note">✓ Webhook collegato<?= !empty($wh['result']['pending_update_count']) ? ' · in coda: ' . (int) $wh['result']['pending_update_count'] : '' ?></p>
        <?php if (!empty($wh['result']['last_error_message'])): ?>
          <div class="warnbox">Ultimo errore di consegna (<?= h(date('d/m H:i', (int) ($wh['result']['last_error_date'] ?? 0))) ?>):
            <?= h((string) $wh['result']['last_error_message']) ?></div>
        <?php endif; ?>
      <?php else: ?>
        <p class="note">Webhook <b>non collegato</b><?= $whUrl !== '' ? ' (punta altrove: ' . h($whUrl) . ')' : '' ?>.</p>
      <?php endif; ?>
      <?php if ($apache === 'basic'): ?><div class="warnbox">Finché Apache chiede la password su <code><?= h(base_path()) ?>/api/</code>, Telegram non può consegnare i messaggi (vedi API).</div><?php endif; ?>
      <form method="post" style="display:inline"><?= csrf_field() ?>
        <input type="hidden" name="act" value="tg_webhook"><input type="hidden" name="on" value="1">
        <button type="submit"><?= $whUrl === tg_webhook_url() ? 'Ricollega il webhook' : 'Collega il webhook' ?></button></form>
      <?php if ($whUrl !== ''): ?><form method="post" style="display:inline"><?= csrf_field() ?>
        <input type="hidden" name="act" value="tg_webhook"><input type="hidden" name="on" value="0">
        <button type="submit" class="ghost">Scollega</button></form><?php endif; ?>

      <h2 style="margin-top:16px">Chi può mandare foto</h2>
      <?php if ($tgCode): ?>
        <div class="flash">Manda al bot: <code class="sharelink">/collega <?= h($tgCode) ?></code>
          <button type="button" class="ghost" data-copy="/collega <?= h($tgCode) ?>">copia</button>
          <span class="note">valido <?= intdiv(TG_PAIR_TTL, 60) ?> minuti, una volta sola</span></div>
      <?php endif; ?>
      <?php if (!$tgUsers): ?><p class="note">Nessuno: genera un codice e mandalo al bot dal tuo account Telegram.</p><?php else: ?>
      <table class="dt">
        <?php foreach ($tgUsers as $tu): ?>
        <tr><td><?= h($tu['name'] !== '' ? $tu['name'] : 'senza nome') ?> <span class="note">id <?= (int) $tu['tg_id'] ?> · dal <?= h(date('d/m/Y', (int) $tu['added_at'])) ?></span></td>
          <td class="num"><form method="post" data-confirm="Scollegare <?= h($tu['name']) ?> dal bot?"><?= csrf_field() ?>
            <input type="hidden" name="act" value="tg_user_remove"><input type="hidden" name="tg_id" value="<?= (int) $tu['tg_id'] ?>">
            <button type="submit" class="ghost">Scollega</button></form></td></tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="tg_pair">
        <button type="submit" class="ghost">Genera un codice di collegamento</button></form>
    <?php endif; ?>
  </section>
</div>

<?php elseif ($view === 'accessi'): /* ===================== ACCESSI ===================== */
  $missing  = access_missing();
  $keys     = passkey_list();
  $sessions = access_sessions_list();
  $mine     = access_session();
  $rp       = passkey_rp();
  $when     = fn($t) => $t ? h(date('d/m/Y H:i', (int) $t)) : 'mai';
?>
<div class="dash">
  <section class="card wide" id="passkey">
    <h2>Passkey</h2>
    <p class="note">Per entrare con l'impronta, il volto o il PIN del dispositivo. La password continua a valere: chi la conosce entra comunque,
      e serve per aggiungere un'altra passkey.</p>
    <?php if ($missing === 'config'): ?>
      <div class="warnbox">Il tuo <code>config.php</code> è di una versione precedente e non conosce le passkey: rifallo da
        <code>config.sample.php</code>. I segreti stanno in <code>secret.php</code> e non cambiano.</div>
    <?php elseif ($missing === 'apache'): ?>
      <div class="warnbox">Apache accetta ancora solo la password. Una volta, da root: <code><?= h(root_command()) ?></code></div>
    <?php endif; ?>
    <?php if ($keys): ?>
    <div class="tbl-scroll"><table class="ws">
      <tr><th>Passkey</th><th>Creata</th><th>Ultimo uso</th><th>Sessioni</th><th>Azioni</th></tr>
      <?php foreach ($keys as $k): ?>
      <tr><td><b><?= h($k['name']) ?></b><br><span style="color:var(--muted)"><?= $k['synced'] ? 'sincronizzata fra i tuoi dispositivi' : 'solo su quel dispositivo' ?></span>
          <?php if ($k['rp_id'] !== $rp): ?><br><span class="use warn">vale solo su <?= h($k['rp_id']) ?></span><?php endif; ?></td>
        <td><?= $when($k['created_at']) ?></td><td><?= $when($k['last_used_at']) ?></td><td><?= (int) $k['sessions'] ?></td>
        <td><form method="post" data-confirm="Rimuovere la passkey «<?= h($k['name']) ?>»? Si chiudono anche le sue sessioni."><?= csrf_field() ?>
          <input type="hidden" name="act" value="passkey_del"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
          <button type="submit" class="danger">Rimuovi</button></form></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <?php if ($missing === ''): ?>
      <?php if (password_is_fresh()): ?>
      <div class="tokform" data-passkey-box hidden><?= csrf_field() ?>
        <label>Nome della passkey <input type="text" id="pk-name" maxlength="60" placeholder="<?= h(ua_label()) ?>"></label>
        <button type="button" data-passkey="register" data-url="passkey.php" data-next="<?= h(base_path() . '/admin/index.php?v=accessi') ?>">Aggiungi questa passkey</button>
      </div>
      <p class="note" data-passkey-say role="status">Il dispositivo ti chiederà di confermare.</p>
      <?php passkey_js(); else: ?>
      <p><a class="btn" href="<?= h($B) ?>/password.php?next=<?= h(rawurlencode(base_path() . '/admin/index.php?v=accessi')) ?>">Aggiungi una passkey</a></p>
      <p class="note">Prima si passa dalla password, anche se sei già dentro: se il browser la ricorda non la chiede.</p>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="card wide" id="sessioni">
    <h2>Sessioni aperte</h2>
    <p class="note"><?= $mine ? 'Stai usando la passkey «' . h($mine['passkey']) . '».' : 'Stai usando la password: il browser la ricorda finché non lo chiudi, e qui non compare.' ?>
      Una sessione dura <?= SESSION_DAYS ?> giorni.</p>
    <?php if ($sessions): ?>
    <div class="tbl-scroll"><table class="ws">
      <tr><th>Dispositivo</th><th>Aperta</th><th>Ultimo uso</th><th>Scade</th><th>Azioni</th></tr>
      <?php foreach ($sessions as $s): $here = $mine && $mine['id'] === $s['id']; ?>
      <tr><td><b><?= h($s['device']) ?></b><?= $here ? ' <span class="use on">questa</span>' : '' ?><br><span style="color:var(--muted)">passkey «<?= h($s['passkey']) ?>» · <?= h($s['ip']) ?></span></td>
        <td><?= $when($s['created_at']) ?></td><td><?= $when($s['last_used_at']) ?></td><td><?= h(date('d/m/Y', (int) $s['expires_at'])) ?></td>
        <td><form method="post"><?= csrf_field() ?>
          <?php if ($here): ?><input type="hidden" name="act" value="logout"><button type="submit" class="ghost">Esci</button>
          <?php else: ?><input type="hidden" name="act" value="session_close"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button type="submit" class="danger">Chiudi</button><?php endif; ?></form></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php if (count($sessions) > ($mine ? 1 : 0)): ?>
    <form method="post" data-confirm="Chiudere tutte le <?= $mine ? 'altre ' : '' ?>sessioni aperte con una passkey?"><?= csrf_field() ?><input type="hidden" name="act" value="sessions_close">
      <button type="submit" class="ghost">Chiudi tutte<?= $mine ? ' le altre' : '' ?></button></form>
    <?php endif; ?>
    <?php else: ?><p class="note">Nessuna sessione aperta con una passkey.</p><?php endif; ?>
  </section>

  <section class="card wide" id="registro">
    <h2>Registro</h2>
    <p class="note">Gli ultimi accessi con passkey e le modifiche, conservati <?= ACCESS_LOG_DAYS ?> giorni. Chi entra con la password lo registra Apache nei suoi log:
      qui compare solo se passa dalla pagina d'ingresso.</p>
    <?php if ($log = access_log_list()): ?>
    <div class="tbl-scroll"><table class="dt">
      <tr><th>Quando</th><th>Che cosa</th><th>Da dove</th></tr>
      <?php foreach ($log as $r): ?>
      <tr><td><?= $when($r['at']) ?></td>
        <td><?= $r['ok'] ? '' : '<span class="use warn">non riuscito</span> ' ?><?= h(ACCESS_EVENTS[$r['event']] ?? $r['event']) ?><?= $r['detail'] !== '' ? ' <span class="note">' . h($r['detail']) . '</span>' : '' ?></td>
        <td><?= h($r['device']) ?> <span class="note"><?= h($r['ip']) ?></span></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="note">Ancora niente.</p><?php endif; ?>
  </section>
</div>

<?php elseif ($view === 'album'): /* ===================== ALBUM ===================== */ ?>

<p class="note">Rinominare un album con il nome di uno che esiste già li unisce. Le linguette della galleria
  seguono la posizione (numeri più bassi prima); senza posizione l'ordine è alfabetico.</p>
<p class="note">Un album condiviso si apre senza la tua password: chi ha il link vede nome e descrizione dell'album, titoli e testi
  delle immagini, e anche quelle che vi aggiungerai. Se unisci o sciogli l'album, i suoi link si revocano.</p>
<div class="tbl-scroll">
<table class="ws">
<tr><th>Copertina</th><th>Album</th><th>Descrizione · copertina · posizione</th><th>Rinomina o unisci</th><th>Condividi</th></tr>
<?php foreach ($albums as $a):
  if ($a['name'] === '') continue;
  $cov = album_cover($a['name'], $a['cover']);
  $nm  = htmlspecialchars($a['name']);
  $imgs = db()->prepare("SELECT short, title FROM images WHERE COALESCE(folder,'')=? AND deleted_at IS NULL ORDER BY created_at DESC");
  $imgs->execute([$a['name']]); ?>
<tr>
  <td><?php if ($cov): ?><img class="cover-thumb" src="<?= htmlspecialchars(ui_thumb_url($cov)) ?>" alt=""><?php endif; ?></td>
  <td><b><?= $nm ?></b><br><span style="color:var(--muted)"><?= n_images((int) $a['n']) ?></span><br>
      <a href="<?= htmlspecialchars($B . '/?f=' . rawurlencode($a['name'])) ?>">↗ in galleria</a></td>
  <td>
    <form method="post" class="mini">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="album_meta"><input type="hidden" name="name" value="<?= $nm ?>">
      <textarea name="description" rows="2" maxlength="500" placeholder="descrizione"><?= htmlspecialchars($a['description']) ?></textarea>
      <select name="cover" aria-label="Copertina di <?= $nm ?>">
        <option value="">copertina: la più recente</option>
        <?php foreach ($imgs->fetchAll() as $im): ?>
          <option value="<?= htmlspecialchars($im['short']) ?>" <?= $a['cover'] === $im['short'] ? 'selected' : '' ?>><?= htmlspecialchars($im['short'] . ($im['title'] ? ' · ' . $im['title'] : '')) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="text" name="position" value="<?= $a['position'] === null ? '' : (int) $a['position'] ?>" placeholder="posizione" inputmode="numeric" style="width:96px">
      <button type="submit">Salva</button>
    </form>
  </td>
  <td>
    <form method="post" class="mini" data-confirm-merge>
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="album_rename"><input type="hidden" name="from" value="<?= $nm ?>">
      <input type="text" name="to" value="<?= $nm ?>" list="albums" aria-label="Nuovo nome di <?= $nm ?>">
      <button type="submit" class="ghost">Rinomina / unisci</button>
    </form>
  </td>
  <td class="sharing">
    <form method="post" class="mini"><?= csrf_field() ?>
      <input type="hidden" name="act" value="album_share"><input type="hidden" name="name" value="<?= $nm ?>">
      <select name="dur" aria-label="Durata del link di <?= $nm ?>">
        <?php foreach (ALBUM_DURATIONS as $sec => $lbl): ?><option value="<?= $sec ?>" <?= $sec === 2592000 ? 'selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?>
      </select>
      <input type="text" name="password" maxlength="72" placeholder="password (facoltativa)" autocomplete="off" spellcheck="false" autocapitalize="off" aria-label="Password del link di <?= $nm ?>, facoltativa">
      <label><input type="checkbox" name="zip" value="1" checked> scaricabile in ZIP</label>
      <label><input type="checkbox" name="private" value="1"> mostra anche le private</label>
      <button type="submit" class="ghost">Crea il link</button>
    </form>
    <?php foreach (album_links($a['name'], true) as $l): ?>
    <div class="sc-link"><code class="sharelink"><?= h($l['url']) ?></code>
      <span class="note"><?= h(album_link_terms($l)) ?></span>
      <button type="button" class="ghost" data-copy="<?= h($l['url']) ?>">copia</button> <?= album_revoke_form($l) ?>
    </div>
    <?php endforeach; ?>
  </td>
</tr>
<?php endforeach; ?>
</table>
</div>

<?php else: /* ===================== ETICHETTE ===================== */ ?>

<p class="note">Rinominare con un nome già esistente unisce le due etichette; un nome vuoto elimina l'etichetta
  (le immagini restano). Le etichette si assegnano dal foglio di lavoro, anche a più immagini insieme.</p>
<?php if (!$tags): ?><p class="note">Nessuna etichetta, per ora.</p><?php else: ?>
<div class="tbl-scroll">
<table class="ws">
<tr><th>Etichetta</th><th>Immagini</th><th>Rinomina, unisci o elimina</th></tr>
<?php foreach ($tags as $t): $tn = htmlspecialchars($t['name']); ?>
<tr>
  <td><a class="chip" href="<?= view_url(['tag' => $t['name']]) ?>"><?= $tn ?></a></td>
  <td><?= (int) $t['n'] ?></td>
  <td>
    <form method="post" class="mini">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="tag_rename"><input type="hidden" name="from" value="<?= $tn ?>">
      <input type="text" name="to" value="<?= $tn ?>" aria-label="Nuovo nome di <?= $tn ?>">
      <button type="submit" class="ghost">Salva</button>
    </form>
  </td>
</tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  // conferme per le azioni senza ritorno, e per quelle su immagini ancora in uso
  document.addEventListener('submit', function (e) {
    var f = e.target, msg = f.getAttribute('data-confirm');
    if (f.hasAttribute('data-confirm-merge')) {
      var to = f.elements.to.value.trim(), from = f.elements.from.value;
      var exists = [].some.call(document.querySelectorAll('#albums option'), function (o) { return o.value === to && to !== from; });
      if (exists) msg = 'L\'album «' + to + '» esiste già: unire «' + from + '» a «' + to + '»?';
      else if (to === '') msg = 'Togliere l\'album: le immagini di «' + from + '» resteranno senza album?';
    }
    if (f.hasAttribute('data-bulk') && (f.elements.op.value === 'trash' || f.elements.op.value === 'private')) {
      var sel = [].slice.call(document.querySelectorAll('[data-bulk-item]:checked'));
      var busy = sel.filter(function (c) { return c.hasAttribute('data-in-use'); });
      msg = (f.elements.op.value === 'trash' ? 'Spostare nel cestino ' : 'Rendere private ') + (sel.length === 1 ? '1 immagine?' : sel.length + ' immagini?');
      if (busy.length) {
        msg += '\n\nAttenzione, ' + (busy.length === 1 ? 'una è ancora in uso' : busy.length + ' sono ancora in uso') + ':\n'
          + busy.slice(0, 8).map(function (c) { return '• ' + c.value + ': ' + c.getAttribute('data-in-use'); }).join('\n')
          + (busy.length > 8 ? '\n…' : '');
      }
    }
    if (!msg) return;
    if (!confirm(msg)) { e.preventDefault(); return; }
    if (f.elements.in_use_ok) f.elements.in_use_ok.value = '1';   // l'avviso e' stato letto e confermato
  });

  // selezione multipla
  var bar = document.querySelector('[data-bulk]');
  if (!bar) return;
  var all = document.querySelector('[data-bulk-all]'), count = bar.querySelector('[data-bulk-count]');
  var go = bar.querySelector('[data-bulk-go]'), op = bar.querySelector('[data-bulk-op]'), val = bar.querySelector('[data-bulk-value]');
  // le tessere cambiano mentre si lavora: si rileggono ogni volta
  function items() { return [].slice.call(document.querySelectorAll('.pc:not([hidden]) [data-bulk-item]')); }
  var HINT = { move: 'album (vuoto: senza album)', tag: 'etichetta da aggiungere', untag: 'etichetta da togliere', trash: '', 'private': '', 'public': '' };
  function refresh() {
    var list = items(), n = list.filter(function (c) { return c.checked; }).length;
    count.textContent = n ? n + (n === 1 ? ' selezionata' : ' selezionate') : 'nessuna selezionata';
    go.disabled = !n || ((op.value === 'tag' || op.value === 'untag') && !val.value.trim());
    all.checked = n > 0 && n === list.length;
    all.indeterminate = n > 0 && n < list.length;
    bar.classList.toggle('on', n > 0);
  }
  function setOp() {
    val.hidden = !HINT[op.value];
    val.placeholder = HINT[op.value];
    if (op.value === 'move') val.setAttribute('list', 'albums'); else val.removeAttribute('list');
    refresh();
  }
  all.addEventListener('change', function () { items().forEach(function (c) { c.checked = all.checked; }); refresh(); });
  document.addEventListener('change', function (e) { if (e.target.matches('[data-bulk-item]')) refresh(); });
  document.addEventListener('bulk-refresh', refresh);
  op.addEventListener('change', setOp);
  val.addEventListener('input', refresh);
  setOp();
});
</script>
<?php if ($view === '') { panel_script(); editor_dialog(); } ?>

<?php
if ($view === '' || $view === 'cestino') {
  $mk = fn($p) => view_url(['v' => $view, 'q' => $q, 'tag' => $tag, 'uso' => $uso, 'p' => $p]);
  theme_foot([
    'page'  => $page,
    'pages' => $pages,
    'prev'  => $page > 1      ? $mk($page - 1) : null,
    'next'  => $page < $pages ? $mk($page + 1) : null,
    'label' => $sub,
  ], 'Pannello admin · ' . GALLERY_VERSION, false);
} else {
  theme_foot(null, 'Pannello admin · ' . GALLERY_VERSION, false);
}
