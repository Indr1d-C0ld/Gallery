<?php
/* =========================================================================
 * Gallery – foglio di lavoro del pannello: tessere e scheda laterale
 * ---------------------------------------------------------------------------
 * La griglia mostra le immagini, la scheda (?scheda=CODICE) tutto cio' che si
 * puo' fare con una. L'HTML nasce solo qui, sul server:
 *  - senza JavaScript la scheda e' una parte della pagina e i suoi moduli
 *    sono POST normali con ritorno;
 *  - con JavaScript (panel_script) la scheda si chiede da sola
 *    (?scheda=CODICE&parte=1) e i moduli "data-live" ricevono in JSON
 *    l'esito, le tessere aggiornate e la scheda aggiornata (panel_reply).
 * Usa h(), view_url() e mb() di admin/index.php.
 * ========================================================================= */

/* Dati d'uso comuni a tessere e scheda; $keep: ricerca, filtri e pagina. */
function panel_ctx(array $keep): array {
  $stats = stats_state();
  unset($keep['scheda']);
  return [
    'stats'  => $stats,
    'use30'  => $stats['ok'] ? usage_by_image(USAGE_DAYS) : [],    // in uso: pagine, app, servizi negli ultimi 30 giorni
    'useAll' => $stats['ok'] ? usage_by_image(null) : [],          // da quando ci sono le statistiche
    'cited'  => refs_by_image(),                                   // citate nei testi del sito
    'since'  => $stats['since'] ? date('d/m/Y', strtotime($stats['since'])) : '',
    'keep'   => $keep,
  ];
}

function wants_json(): bool {
  return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
}

function panel_json(int $code, array $data): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  header('X-Content-Type-Options: nosniff');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

/* Quante immagini mancano di testo alternativo, quante nel cestino. */
function panel_counts(): array {
  return [
    'noalt'    => (int) db()->query("SELECT COUNT(*) FROM images WHERE deleted_at IS NULL AND TRIM(COALESCE(alt,''))=''")->fetchColumn(),
    'cestino'  => trash_count(),
  ];
}

/* Risposta a un'azione chiesta dalla scheda o dalla barra delle azioni. */
function panel_reply(array $keep, bool $ok): void {
  $flash = $_SESSION['flash'] ?? ''; $hold = $_SESSION['hold'] ?? null;
  unset($_SESSION['flash'], $_SESSION['hold'], $_SESSION['shared']);
  if ($hold) {
    panel_json(409, ['ok' => false, 'hold' => array_map(fn($s, $t) => "$s: $t", array_map('strval', array_keys($hold['notes'])), array_values($hold['notes'])),
                     'button' => $hold['button']]);
  }
  $short = post_str('short');
  $ids   = $short !== '' ? [$short] : array_values(array_unique(post_list('ids')));
  $ctx   = panel_ctx($keep);
  $rows  = $ids ? gallery_search(['only' => $ids, 'per' => 500])['rows'] : [];
  $cards = [];
  foreach ($rows as $r) $cards[$r['short']] = panel_card($r, $ctx);
  $out = ['ok' => $ok, 'message' => $flash, 'cards' => (object) $cards,
          'gone' => array_values(array_diff($ids, array_map('strval', array_keys($cards)))), 'counts' => panel_counts()];
  if ($short !== '' && $rows) $out['sheet'] = panel_sheet($rows[0], $ctx);
  panel_json($ok ? 200 : 422, $out);
}

function cited_badge(string $short, array $ctx): string {
  $d = $ctx['cited'][$short] ?? null;
  return $d ? '<span class="use on" title="' . h(refs_text($d, 6)) . '">citata' . (count($d) > 1 ? ' · ' . count($d) : '') . '</span>' : '';
}

/* Uso di un'immagine, in breve */
function use_badge(string $short, array $ctx): string {
  if (!$ctx['stats']['ok']) return '';
  if ($u = $ctx['use30'][$short] ?? null) {
    return '<span class="use on" title="' . h(usage_text($u, USAGE_DAYS, ['vista', 'viste'], 6)) . '">' . $u['n'] . ($u['n'] === 1 ? ' vista' : ' viste') . ' · ' . USAGE_DAYS . ' g</span>';
  }
  if ($u = $ctx['useAll'][$short] ?? null) {
    return '<span class="use" title="' . h(usage_text($u, null, ['vista', 'viste'], 6)) . '">ultima vista ' . h(date('d/m/Y', strtotime($u['last']))) . '</span>';
  }
  return '<span class="use off" title="Nessuna vista da pagine, app o servizi dal ' . h($ctx['since']) . ', da quando ci sono le statistiche">mai vista</span>';
}

function panel_dims(array $r): string {
  return $r['width'] && $r['height'] ? "{$r['width']}×{$r['height']}" : '?';
}

/* ---------------------------------------------------------------------------
 * Una tessera della griglia
 * ------------------------------------------------------------------------- */
function panel_card(array $r, array $ctx): string {
  $s = (string) $r['short'];
  $note = in_use_notes([$s], ['vista', 'viste'])[$s] ?? null;
  $name = trim((string) $r['title']) !== '' ? $r['title'] : $s;
  $noalt = trim((string) $r['alt']) === '';
  ob_start(); ?>
<article class="pc" id="img-<?= h($s) ?>" data-short="<?= h($s) ?>">
  <input type="checkbox" name="ids[]" value="<?= h($s) ?>" form="bulk" data-bulk-item aria-label="Seleziona <?= h($name) ?>"<?= $note ? ' data-in-use="' . h($note) . '"' : '' ?>>
  <a class="pc-open" href="<?= h(view_url($ctx['keep'] + ['scheda' => $s])) ?>" data-open="<?= h($s) ?>" aria-label="Apri la scheda di <?= h($name) ?>">
    <img src="<?= h(ui_thumb_url($r)) ?>" alt="" loading="lazy" decoding="async"></a>
  <div class="pc-cap">
    <div class="pc-name" title="<?= h($name) ?>"><?= h($name) ?></div>
    <div class="pc-sub"><?= h($r['folder'] === '' ? 'senza album' : $r['folder']) ?> · <?= panel_dims($r) ?></div>
    <div class="pc-marks">
      <?php if (!empty($r['private'])): ?><span class="use priv" title="/i/ e /t/ rispondono 404: si condivide con un link a scadenza">privata</span><?php endif; ?>
      <?= cited_badge($s, $ctx) ?>
      <?= use_badge($s, $ctx) ?>
      <?php if ($noalt): ?><span class="noalt">senza alt</span><?php endif; ?>
    </div>
    <?php if (empty($r['private'])): ?><div class="snip" <?= snippet_attr($r) ?>><button type="button" class="snip-copy ghost" data-snip-copy>copia</button></div><?php endif; ?>
  </div>
</article>
<?php return trim((string) ob_get_clean());
}

/* ---------------------------------------------------------------------------
 * La scheda di un'immagine
 * ------------------------------------------------------------------------- */
function panel_sheet(array $r, array $ctx): string {
  $s = (string) $r['short']; $sh = h($s);
  $note  = in_use_notes([$s], ['vista', 'viste'])[$s] ?? null;
  $priv  = !empty($r['private']);
  $prev  = image_previous($s);
  $links = shares_list($s, true);
  $name  = trim((string) $r['title']) !== '' ? $r['title'] : $s;
  $big   = derived_width(640, (int) $r['width'], (string) $r['mime']);
  $full  = ui_full_url($r);
  $view  = $big ? $GLOBALS['BASE_URL'] . '/' . (ui_hidden($r) ? 'view.php' : 'i.php') . "?c=$s&w=$big&v=" . image_version((string) $r['filename']) : $full;
  $ask   = fn(string $what) => $note ? ' data-confirm="' . h("«{$s}» è ancora in uso: $note.\n\n$what") . '"' : '';
  $act   = function (string $a, string $fields = '') use ($sh): string {
    return csrf_field() . '<input type="hidden" name="act" value="' . $a . '"><input type="hidden" name="short" value="' . $sh . '">' . $fields;
  };
  ob_start(); ?>
<div class="sc" data-sheet="<?= $sh ?>">
  <header class="sc-top">
    <button type="button" class="ghost" data-step="-1" aria-label="Immagine precedente" hidden>‹</button>
    <button type="button" class="ghost" data-step="1" aria-label="Immagine successiva" hidden>›</button>
    <span class="sc-pos" data-pos></span>
    <a class="btn ghost" href="<?= h(view_url($ctx['keep'])) ?>#img-<?= $sh ?>" data-close>Chiudi</a>
  </header>
  <h2 id="sc-title" tabindex="-1"><?= h($name) ?></h2>
  <a class="sc-shot" href="<?= h($full) ?>" target="_blank" rel="noopener" title="Apri l'originale"><img src="<?= h($view) ?>" alt="<?= h((string) $r['alt']) ?>"></a>
  <p class="note"><code><?= $sh ?></code> · <?= panel_dims($r) ?> · <?= mb((int) $r['size']) ?> · <?= h(strtoupper(substr((string) $r['mime'], 6))) ?> · <?= date('d/m/Y H:i', (int) $r['created_at']) ?></p>
  <?php if ($ctx['stats']['ok']): ?><p class="note"><?= !empty($ctx['use30'][$s]['n']) ? h(usage_text($ctx['use30'][$s])) : use_badge($s, $ctx) ?></p><?php endif; ?>
  <?php if ($docs = $ctx['cited'][$s] ?? []): ?><div class="note sc-cited"><b>Citata in</b><ul>
    <?php foreach ($docs as $d): ?><li><?= $d['url'] ? '<a href="' . h($d['url']) . '" target="_blank" rel="noopener">' . h($d['title']) . '</a>' : h($d['title']) ?> <span>· <?= h($d['source']) ?><?= $d['draft'] ? ', bozza' : '' ?></span></li><?php endforeach; ?>
  </ul></div><?php endif; ?>

  <form method="post" class="sc-form" data-live data-meta><?= $act('meta') ?>
    <label>Titolo <input type="text" name="title" value="<?= h($r['title']) ?>" aria-label="Titolo di <?= $sh ?>"></label>
    <label>Testo alternativo <textarea name="alt" rows="3" aria-label="Testo alternativo di <?= $sh ?>" placeholder="che cosa si vede, per chi non la vede"><?= h($r['alt']) ?></textarea></label>
    <label>Album <input type="text" name="folder" value="<?= h($r['folder']) ?>" list="albums" placeholder="senza album" aria-label="Album di <?= $sh ?>"></label>
    <label>Etichette <input type="text" name="tags" value="<?= h(implode(', ', $r['tags'])) ?>" placeholder="separate da virgole" aria-label="Etichette di <?= $sh ?>"></label>
    <div class="sc-row"><button type="submit">Salva</button>
      <button type="submit" class="ghost" data-then="next" title="Ctrl+Invio" hidden>Salva e successiva</button></div>
  </form>

  <section><h3>Copia</h3><?= snippet_box($r, 'altri formati') ?></section>

  <section data-edit-box hidden><h3>Ritaglia e copri</h3>
    <div class="sc-row"><button type="button" class="ghost" data-edit="<?= $sh ?>" data-src="<?= h($full) ?>" data-v="<?= h((string) image_version((string) $r['filename'])) ?>">Apri l'editor</button>
      <span class="note">Per nascondere una parte o tenerne solo una.</span></div>
  </section>

  <section><h3>Sostituisci</h3>
    <form method="post" enctype="multipart/form-data" data-live><?= $act('replace') ?>
      <input type="file" name="img" accept="image/*" required aria-label="Nuova immagine al posto di <?= $sh ?>">
      <button type="submit" class="ghost">Sostituisci</button>
    </form>
    <p class="note">Il link resta lo stesso. Chi l'ha già vista può trovare ancora la vecchia, dalla memoria del suo browser.</p>
    <?php if ($prev): $days = max(0, TRASH_DAYS - intdiv(time() - (int) $prev['replaced_at'], 86400)); ?>
    <div class="sc-prev">
      <p class="note">Versione precedente conservata (<?= panel_dims($prev) ?>, <?= mb((int) $prev['size']) ?>), ancora <?= $days === 1 ? '1 giorno' : "$days giorni" ?>.</p>
      <form method="post" data-live><?= $act('version_restore') ?><button type="submit" class="ghost">Rimetti la precedente</button></form>
      <form method="post" data-live data-confirm="Eliminare per sempre la versione precedente di «<?= $sh ?>»? Non si torna indietro."><?= $act('version_drop') ?><button type="submit" class="danger">Elimina la precedente</button></form>
    </div>
    <?php endif; ?>
  </section>

  <section><h3>Condivisione</h3>
    <form method="post" data-live<?= $priv ? '' : $ask('Renderla privata rompe i link già incollati. Procedere?') ?>><?= $act('private', '<input type="hidden" name="on" value="' . ($priv ? '0' : '1') . '"><input type="hidden" name="in_use_ok" value="0">') ?>
      <span class="note"><?= $priv ? 'Privata: gli indirizzi pubblici rispondono 404.' : 'Pubblica: la vede chi ha il link.' ?></span>
      <button type="submit" class="ghost"><?= $priv ? 'Rendi pubblica' : 'Rendi privata' ?></button>
    </form>
    <form method="post" data-live><?= $act('share') ?>
      <select name="dur" aria-label="Durata del link per <?= $sh ?>">
        <?php foreach (SHARE_DURATIONS as $sec => $lbl): ?><option value="<?= $sec ?>" <?= $sec === 86400 ? 'selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?>
      </select>
      <button type="submit" class="ghost" title="Link che smette di funzionare alla scadenza, anche per un'immagine privata">Link a scadenza</button>
    </form>
    <?php foreach ($links as $l): ?>
    <div class="sc-link"><code class="sharelink"><?= h($l['url']) ?></code>
      <span class="note">scade <?= h(time_left((int) $l['expires_at'])) ?></span>
      <button type="button" class="ghost" data-copy="<?= h($l['url']) ?>">copia</button>
      <form method="post" data-live data-confirm="Revocare il link? Chi lo ha ricevuto vedrà un'immagine mancante."><?= $act('share_revoke', '<input type="hidden" name="token" value="' . h($l['token']) . '">') ?><button type="submit" class="ghost">Revoca</button></form>
    </div>
    <?php endforeach; ?>
  </section>

  <?php if (!$priv): $on = !empty($r['public_page']); ?>
  <section><h3>Pagina pubblica</h3>
    <form method="post" data-live><?= $act('page', '<input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">') ?>
      <span class="note"><?= $on ? 'Accesa: mostra titolo e testo alternativo, con l\'anteprima nelle chat e nei social.' : 'Spenta. Una pagina con l\'immagine, il titolo e il testo alternativo, che nelle chat e nei social mostra l\'anteprima.' ?></span>
      <button type="submit" class="ghost"><?= $on ? 'Spegni' : 'Accendi' ?></button>
    </form>
    <?php if ($on): ?><div class="sc-link"><code class="sharelink"><?= h(page_url($s)) ?></code>
      <button type="button" class="ghost" data-copy="<?= h(page_url($s)) ?>">copia</button>
      <a class="btn ghost" href="<?= h(page_url($s)) ?>" target="_blank" rel="noopener">apri</a></div><?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="sc-row sc-end">
    <form method="post" data-live><?= $act('retthumb') ?><button type="submit" class="ghost">Rigenera miniatura</button></form>
    <form method="post" data-live<?= $ask('Spostarla comunque nel cestino?') ?>><?= $act('delete', '<input type="hidden" name="in_use_ok" value="0">') ?><button type="submit" class="danger">Cestina</button></form>
  </section>
</div>
<?php return trim((string) ob_get_clean());
}

/* ---------------------------------------------------------------------------
 * JavaScript del foglio di lavoro. Il gestore delle conferme (data-confirm)
 * di admin/index.php e' registrato prima: chi annulla ferma anche l'invio.
 * ------------------------------------------------------------------------- */
function panel_script(): void { ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var ws = document.getElementById('ws'), box = document.getElementById('scheda'), live = document.getElementById('live');
  if (!ws || !box) return;
  var grid = ws.querySelector('.pgrid'), narrow = matchMedia('(max-width:900px)');
  var ticket = 0, liveTimer = null, clean = '';

  function $(sel, root) { return (root || document).querySelector(sel); }
  function cards() { return [].slice.call(grid.querySelectorAll('.pc:not([hidden])')); }
  function card(s) { return document.getElementById('img-' + s); }
  function current() { var d = $('[data-sheet]', box); return d ? d.getAttribute('data-sheet') : null; }
  function metaForm() { return $('form[data-meta]', box); }
  function metaState() {
    var f = metaForm();
    return f ? JSON.stringify(['title', 'alt', 'folder', 'tags'].map(function (k) { return f.elements[k].value; })) : '';
  }
  function dirty() { return !!metaForm() && metaState() !== clean; }

  /* ---- messaggi: un solo riquadro, letto anche dagli screen reader ---- */
  function say(msg, bad, undo) {
    clearTimeout(liveTimer);
    live.textContent = msg; live.className = 'live on' + (bad ? ' bad' : '');
    if (undo) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'ghost'; b.textContent = 'Annulla'; b.onclick = undo;
      live.appendChild(b);
    }
    liveTimer = setTimeout(function () { live.className = 'live'; }, bad || undo ? 12000 : 5000);
  }

  /* ---- la scheda ---- */
  function url(s) {
    var u = new URL(location.href);
    if (s) u.searchParams.set('scheda', s); else u.searchParams.delete('scheda');
    u.hash = '';
    return u;
  }
  /* Sul telefono la scheda copre la pagina: cio' che sta sotto non si raggiunge */
  function cover() {
    var on = narrow.matches && !box.hidden;
    [].forEach.call(document.querySelectorAll('.wrap > *'), function (c) { if (c !== live && c.tagName !== 'DIALOG' && !c.contains(box)) c.inert = on; });
    [].forEach.call(ws.children, function (c) { if (c !== box) c.inert = on; });
    document.documentElement.classList.toggle('sheet-open', on);
  }
  function decorate() {                      // cio' che ha senso solo con JavaScript
    var s = current(), list = cards(), i = list.indexOf(card(s));
    [].forEach.call(grid.querySelectorAll('.pc.sel'), function (c) { c.classList.remove('sel'); $('.pc-open', c).removeAttribute('aria-current'); });
    if (card(s)) { card(s).classList.add('sel'); $('.pc-open', card(s)).setAttribute('aria-current', 'true'); }
    [].forEach.call(box.querySelectorAll('[data-step]'), function (b) {
      b.hidden = i < 0; b.disabled = !neighbour(+b.getAttribute('data-step'));
    });
    var then = $('[data-then]', box); if (then) then.hidden = i < 0;
    var pos = $('[data-pos]', box); if (pos) pos.textContent = i < 0 ? '' : (i + 1) + ' / ' + list.length;
    var ed = $('[data-edit-box]', box); if (ed) ed.hidden = !window.HTMLDialogElement;
    clean = metaState();
    if (window.gallerySnip) gallerySnip.render(box);
  }
  function put(html, keepTyped) {
    var typed = keepTyped && dirty() ? JSON.parse(metaState()) : null, before = clean;
    box.innerHTML = html; box.hidden = false; ws.classList.add('open');
    cover();
    decorate();
    if (typed) {
      ['title', 'alt', 'folder', 'tags'].forEach(function (k, i) { metaForm().elements[k].value = typed[i]; });
      clean = before;
    }
  }
  function open(s, focus) {
    var t = ++ticket, u = url(s);
    u.searchParams.set('parte', '1');
    box.setAttribute('aria-busy', 'true');
    return fetch(u, { headers: { Accept: 'text/html' }, credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error(r.status === 404 ? 'Immagine non trovata: forse è nel cestino.' : 'Scheda non caricata (errore ' + r.status + ').');
      return r.text();
    }).then(function (html) {
      if (t !== ticket) return;              // nel frattempo ne e' stata chiesta un'altra
      put(html); box.scrollTop = 0;
      history.replaceState(null, '', url(s));
      if (card(s) && !narrow.matches) card(s).scrollIntoView({ block: 'nearest' });
      var f = metaForm();
      if (focus === 'alt' && f) f.elements.alt.focus(); else if (focus !== false) $('#sc-title').focus({ preventScroll: true });
    }).catch(function (e) { if (t === ticket) say(e.message || 'Scheda non caricata: controlla la connessione.', true); })
      .then(function () { if (t === ticket) box.removeAttribute('aria-busy'); });
  }
  function close(force) {
    if (!force && dirty() && !confirm('Chiudere senza salvare le modifiche?')) return;
    var c = card(current());
    ticket++; box.hidden = true; box.innerHTML = ''; box.removeAttribute('aria-busy'); ws.classList.remove('open'); cover();
    history.replaceState(null, '', url(null));
    if (c) { c.classList.remove('sel'); $('.pc-open', c).removeAttribute('aria-current'); if (!c.hidden) $('.pc-open', c).focus(); }
  }
  /* Vicina: una tessera, oppure l'indirizzo della pagina accanto, oppure null */
  function neighbour(d) {
    var list = cards(), i = list.indexOf(card(current()));
    if (i < 0) return null;
    if (list[i + d]) return list[i + d];
    if (d < 0) return grid.getAttribute('data-prev');
    // nel filtro «senza alt» le immagini completate escono dall'elenco: si
    // riparte dalla stessa pagina, altrimenti se ne salterebbero altrettante
    var done = grid.hasAttribute('data-noalt') && list.some(function (c) { return !$('.noalt', c); });
    return done ? grid.getAttribute('data-self') : grid.getAttribute('data-next');
  }
  function step(d, focus) {
    var n = neighbour(d);
    if (!n) { say(d > 0 ? 'Era l\'ultima immagine.' : 'È la prima immagine.'); return; }
    if (typeof n === 'string') { clean = metaState(); location.href = n + (d > 0 ? '#prima' : '#ultima'); return; }
    open(n.getAttribute('data-short'), focus);
  }

  /* ---- azioni senza ricaricare ---- */
  function send(data) {
    return fetch(location.href, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) {
        return r.text().then(function (t) {
          var j = null; try { j = JSON.parse(t); } catch (e) {}
          if (j) return j;
          return { ok: false, message: r.status === 419 || r.status === 401 ? 'Sessione scaduta: copia ciò che hai scritto e ricarica la pagina.'
                                     : 'Azione non riuscita (errore ' + r.status + ').' };
        });
      }, function () { return { ok: false, message: 'Nessuna risposta dal server: niente è stato confermato, riprova.' }; });
  }
  function apply(j) {
    Object.keys(j.cards || {}).forEach(function (s) {
      var c = card(s); if (!c) return;
      var on = $('[data-bulk-item]', c).checked;
      c.outerHTML = j.cards[s];
      $('[data-bulk-item]', card(s)).checked = on;
      if (window.gallerySnip) gallerySnip.render(card(s));
    });
    (j.gone || []).forEach(function (s) {
      var c = card(s); if (!c) return;
      $('[data-bulk-item]', c).checked = false; c.hidden = true;
    });
    Object.keys(j.counts || {}).forEach(function (k) {
      [].forEach.call(document.querySelectorAll('[data-count="' + k + '"]'), function (e) { e.textContent = j.counts[k]; e.hidden = k === 'cestino' && !j.counts[k]; });
    });
    document.dispatchEvent(new Event('bulk-refresh'));
  }
  function undoTrash(ids) {
    return function () {
      var d = new FormData();
      d.append('csrf', $('#bulk').elements.csrf.value); d.append('act', 'restore');
      ids.forEach(function (s) { d.append('ids[]', s); });
      send(d).then(function (j) { apply(j); if (current()) decorateKeeping(); say(j.message || 'Ripristinata', !j.ok); });
    };
  }
  function decorateKeeping() { var c = clean; decorate(); clean = c; }

  function submit(f, then) {
    var shown = current(), isMeta = f.hasAttribute('data-meta'), bulk = f.hasAttribute('data-bulk'), sent = isMeta ? metaState() : '';
    var next = bulk ? null : neighbour(1), data = new FormData(f), b = [].slice.call(f.querySelectorAll('button'));
    if (f.hasAttribute('data-sending')) return Promise.resolve(false);
    f.setAttribute('data-sending', ''); b.forEach(function (x) { x.setAttribute('aria-disabled', 'true'); });
    return send(data).then(function (j) {
      f.removeAttribute('data-sending'); b.forEach(function (x) { x.removeAttribute('aria-disabled'); });
      if (f.elements.in_use_ok) f.elements.in_use_ok.value = '0';
      f.dispatchEvent(new CustomEvent('live-result', { detail: j }));
      if (j.hold) {                          // in uso, e la pagina non lo sapeva ancora
        if (!confirm('Ancora in uso:\n' + j.hold.map(function (x) { return '• ' + x; }).join('\n') + '\n\n' + j.button + '?')) return false;
        f.elements.in_use_ok.value = '1';
        return submit(f, then);
      }
      if (j.ok) apply(j);
      var trashed = j.ok && (j.gone || []).length;
      say(j.message || (j.ok ? 'Fatto' : 'Azione non riuscita'), !j.ok, trashed ? undoTrash(j.gone) : null);
      if (!j.ok || current() !== shown) return j.ok;
      if (isMeta) clean = sent;              // salvato cio' che c'era all'invio, non cio' che si e' scritto dopo
      if (trashed && j.gone.indexOf(shown) >= 0) {
        clean = metaState();
        if (!bulk && next && typeof next !== 'string') open(next.getAttribute('data-short')); else close(true);
      } else if (then === 'next') step(1, 'alt');
      else if (then !== 'stay' && j.sheet) {
        var focused = document.activeElement, name = focused && focused.form === f ? (focused.name || focused.type) : '';
        put(j.sheet, true);
        if (name && metaForm()) (isMeta ? metaForm().querySelector('[name="' + name + '"],[type="' + name + '"]') || $('#sc-title') : $('#sc-title')).focus({ preventScroll: true });
      } else if (bulk && shown && card(shown) && (j.cards || {})[shown] && !dirty()) open(shown, false);
      else if (shown) decorateKeeping();
      return true;
    });
  }
  /* Passa ad altro: le modifiche in sospeso si salvano prima; se il
   * salvataggio non riesce si resta qui. */
  function leave(go) {
    if (!dirty()) return go();
    submit(metaForm(), 'stay').then(function (ok) { if (ok) go(); });
  }

  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || !f.hasAttribute('data-live')) return;
    e.preventDefault();
    submit(f, e.submitter && e.submitter.getAttribute('data-then'));
  });
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey) return;
    var a = e.target.closest('[data-open],[data-step],[data-close]'); if (!a) return;
    if (a.hasAttribute('data-close')) { e.preventDefault(); close(); }
    else if (a.hasAttribute('data-step')) leave(function () { step(+a.getAttribute('data-step')); });
    else { e.preventDefault(); if (a.getAttribute('data-open') !== current()) leave(function () { open(a.getAttribute('data-open')); }); else if (!dirty()) close(); }
  });
  document.addEventListener('keydown', function (e) {
    if (box.hidden || e.isComposing || e.defaultPrevented || $('dialog[open]')) return;
    if (e.key === 'Escape') { e.preventDefault(); close(); }
    else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && e.target.closest && e.target.closest('form[data-meta]')) {
      e.preventDefault(); submit(metaForm(), neighbour(1) ? 'next' : null);
    }
  });
  window.addEventListener('beforeunload', function (e) { if (dirty()) { e.preventDefault(); e.returnValue = ''; } });
  narrow.addEventListener('change', cover);

  /* ---- all'apertura della pagina ---- */
  if (current()) { put(box.innerHTML); }
  else if (location.hash === '#prima' || location.hash === '#ultima') {
    var l = cards(), c = location.hash === '#prima' ? l[0] : l[l.length - 1];
    if (c) open(c.getAttribute('data-short'), grid.hasAttribute('data-noalt') ? 'alt' : undefined);
    else { history.replaceState(null, '', url(null)); say('Finito: non ci sono altre immagini.'); }
  }
});
</script>
<?php }
