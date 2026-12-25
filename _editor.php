<?php
/* =========================================================================
 * Gallery – editor della scheda: ritaglio e zone coperte
 * ---------------------------------------------------------------------------
 * Una finestra (<dialog>) unica per il foglio di lavoro, aperta dal pulsante
 * data-edit della scheda. Qui si disegnano solo dei rettangoli, in pixel
 * dell'immagine: i pixel li cambia il server (edit_image in _ingest.php).
 * Il modulo e' "data-live": lo spedisce panel_script(), che poi manda al
 * modulo l'evento "live-result" con la risposta. Serve JavaScript.
 * ========================================================================= */

function editor_dialog(): void { ?>
<dialog id="editor" class="ed" aria-labelledby="ed-title">
<form method="post" data-live><?= csrf_field() ?>
  <input type="hidden" name="act" value="edit"><input type="hidden" name="short"><input type="hidden" name="v">
  <input type="hidden" name="crop"><input type="hidden" name="cover">
  <header class="ed-bar">
    <h2 id="ed-title">Ritaglia e copri</h2>
    <fieldset class="ed-tools"><legend class="vh">Strumento</legend>
      <label><input type="radio" name="tool" value="cover" checked><span>Copri</span></label>
      <label><input type="radio" name="tool" value="crop"><span>Ritaglia</span></label>
      <label><input type="radio" name="tool" value="pan"><span>Scorri</span></label>
    </fieldset>
    <span class="ed-group">
      <button type="button" class="ghost" data-ed="out" aria-label="Rimpicciolisci">−</button>
      <button type="button" class="ghost" data-ed="fit" title="Adatta alla finestra"><span data-ed-zoom>100%</span></button>
      <button type="button" class="ghost" data-ed="in" aria-label="Ingrandisci">+</button>
    </span>
    <span class="ed-group">
      <button type="button" class="ghost" data-ed="add" title="Aggiunge un riquadro al centro, da spostare con le frecce">Riquadro</button>
      <button type="button" class="ghost" data-ed="undo" title="Ctrl+Z" disabled>Annulla</button>
    </span>
  </header>
  <div class="ed-stage" tabindex="-1"><div class="ed-canvas"><img alt="" draggable="false"><div data-ed-boxes></div></div></div>
  <footer class="ed-bar ed-foot">
    <p class="note" role="status" data-ed-say></p>
    <label class="ed-keep"><input type="checkbox" name="keep" value="1" checked> Conserva l'originale per <?= TRASH_DAYS ?> giorni</label>
    <button type="button" class="ghost" data-ed="close">Chiudi</button>
    <button type="submit" data-ed-save disabled>Salva</button>
  </footer>
</form>
</dialog>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var dlg = document.getElementById('editor');
  if (!dlg || !dlg.showModal) return;
  var form = dlg.querySelector('form'), stage = dlg.querySelector('.ed-stage'), canvas = dlg.querySelector('.ed-canvas'),
      img = canvas.querySelector('img'), boxes = dlg.querySelector('[data-ed-boxes]'), status = dlg.querySelector('[data-ed-say]'),
      keep = form.elements.keep, save = dlg.querySelector('[data-ed-save]');
  var W = 0, H = 0, zoom = 1, covers = [], crop = null, past = [], drag = null, keepTouched = false, ready = false, sending = false;
  var ZOOMS = [1, 1.5, 2, 3, 4, 6, 8];
  var HINT = 'Trascina sull\'immagine per disegnare un riquadro. Le zone coperte diventano nero pieno.';

  function btn(n) { return dlg.querySelector('[data-ed="' + n + '"]'); }
  function tool() { return form.elements.tool.value; }
  function say(t, bad) { status.textContent = t; status.classList.toggle('bad', !!bad); }
  function snap() { return JSON.stringify([covers, crop]); }
  function changed() { return covers.length > 0 || !!crop; }
  function remember(s) { past.push(s); if (past.length > 200) past.shift(); }
  function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }

  /* ---- disegno ---- */
  function size() {
    if (!W) return;
    var fit = Math.min((stage.clientWidth - 24) / W, (stage.clientHeight - 24) / H, 1);
    canvas.style.width = Math.max(1, W * fit * zoom) + 'px';
    canvas.style.aspectRatio = W + ' / ' + H;
    dlg.querySelector('[data-ed-zoom]').textContent = Math.round(fit * zoom * 100) + '%';
    btn('out').disabled = zoom === ZOOMS[0]; btn('in').disabled = zoom === ZOOMS[ZOOMS.length - 1];
  }
  function setZoom(z) {                        // resta fermo il punto al centro
    var x = (stage.scrollLeft + stage.clientWidth / 2) / stage.scrollWidth, y = (stage.scrollTop + stage.clientHeight / 2) / stage.scrollHeight;
    zoom = z; size();
    stage.scrollLeft = x * stage.scrollWidth - stage.clientWidth / 2; stage.scrollTop = y * stage.scrollHeight - stage.clientHeight / 2;
  }
  function place(el, r) {
    el.style.left = r.x / W * 100 + '%'; el.style.top = r.y / H * 100 + '%';
    el.style.width = r.w / W * 100 + '%'; el.style.height = r.h / H * 100 + '%';
    el.setAttribute('aria-label', (el.dataset.kind === 'crop' ? 'Ritaglio' : 'Zona coperta ' + (+el.dataset.i + 1)) + ': ' + r.w + ' per ' + r.h
      + ' pixel, a ' + r.x + ' da sinistra e ' + r.y + ' dall\'alto. Frecce per spostare, Maiuscole e frecce per ridimensionare, Canc per togliere.');
  }
  function render(focus) {
    boxes.textContent = '';
    covers.forEach(function (r, i) { add('cover', i, r); });
    if (crop) add('crop', 0, crop);
    function add(kind, i, r) {
      var el = document.createElement('div');
      el.className = 'ed-box ed-' + kind; el.tabIndex = 0; el.dataset.kind = kind; el.dataset.i = i;
      el.setAttribute('role', 'group'); el.setAttribute('aria-roledescription', 'riquadro');
      ['nw', 'ne', 'sw', 'se'].forEach(function (c) { var k = document.createElement('i'); k.dataset.corner = c; el.appendChild(k); });
      place(el, r); boxes.appendChild(el);
      if (focus && focus[0] === kind && focus[1] === i) el.focus({ preventScroll: true });
    }
    refresh();
  }
  function refresh() {
    canvas.dataset.tool = tool();
    btn('undo').disabled = !past.length; btn('add').disabled = !ready || tool() === 'pan';
    save.disabled = !ready || !changed();
    if (!keepTouched) keep.checked = !covers.length;
    if (!ready) return;
    var t = [];
    if (covers.length) t.push(covers.length === 1 ? '1 zona coperta' : covers.length + ' zone coperte');
    if (crop) t.push('ritaglio ' + crop.w + '×' + crop.h);
    say(t.length ? t.join(', ') + (keep.checked ? '.' : '. L\'originale verrà eliminato al salvataggio.') : HINT);
  }
  function get(el) { return el.dataset.kind === 'crop' ? crop : covers[+el.dataset.i]; }
  function remove(el) { remember(snap()); if (el.dataset.kind === 'crop') crop = null; else covers.splice(+el.dataset.i, 1); render(); stage.focus(); }

  /* ---- puntatore ---- */
  function at(e) {
    var b = canvas.getBoundingClientRect();
    return { x: clamp((e.clientX - b.left) / b.width * W, 0, W), y: clamp((e.clientY - b.top) / b.height * H, 0, H) };
  }
  function span(a, b, kind) {                  // fra due punti: le zone coperte si arrotondano per eccesso
    var lo = kind === 'crop' ? Math.round : Math.floor, hi = kind === 'crop' ? Math.round : Math.ceil;
    var x = lo(Math.min(a.x, b.x)), y = lo(Math.min(a.y, b.y));
    return { x: Math.min(x, W - 1), y: Math.min(y, H - 1), w: Math.max(1, hi(Math.max(a.x, b.x)) - x), h: Math.max(1, hi(Math.max(a.y, b.y)) - y) };
  }
  canvas.addEventListener('pointerdown', function (e) {
    if (!ready || sending || drag || e.button || !e.isPrimary || tool() === 'pan') return;
    e.preventDefault();
    var p = at(e), el = e.target.closest('.ed-box'), c = e.target.dataset.corner;
    drag = { id: e.pointerId, before: snap(), from: p, sx: e.clientX, sy: e.clientY, moved: false };
    if (el) {
      var r = get(el);
      drag.kind = el.dataset.kind; drag.i = +el.dataset.i; drag.start = { x: r.x, y: r.y, w: r.w, h: r.h };
      if (c) { drag.how = 'size'; drag.from = { x: c[1] === 'w' ? r.x + r.w : r.x, y: c[0] === 'n' ? r.y + r.h : r.y }; }
      else drag.how = 'move';
      el.focus({ preventScroll: true });
    } else { drag.kind = tool(); drag.how = 'new'; }
    canvas.setPointerCapture(e.pointerId);
  });
  canvas.addEventListener('pointermove', function (e) {
    if (!drag || e.pointerId !== drag.id) return;
    if (!drag.moved && Math.abs(e.clientX - drag.sx) < 4 && Math.abs(e.clientY - drag.sy) < 4) return;
    var p = at(e), r;
    if (drag.how === 'move') {
      r = { x: Math.round(clamp(drag.start.x + p.x - drag.from.x, 0, W - drag.start.w)), y: Math.round(clamp(drag.start.y + p.y - drag.from.y, 0, H - drag.start.h)), w: drag.start.w, h: drag.start.h };
    } else r = span(drag.from, p, drag.kind);
    if (!drag.moved) { drag.moved = true; if (drag.how === 'new' && drag.kind === 'cover') drag.i = covers.length; else if (drag.how === 'new') drag.i = 0; }
    var fresh = drag.how === 'new' && !drag.shown;
    if (drag.kind === 'crop') crop = r; else covers[drag.i] = r;
    if (fresh) { drag.shown = true; render(['' + drag.kind, drag.i]); }
    else { place(boxes.querySelector('.ed-' + drag.kind + '[data-i="' + drag.i + '"]'), r); refresh(); }
  });
  function drop(e, cancel) {
    if (!drag || e.pointerId !== drag.id) return;
    var d = drag; drag = null;
    if (!d.moved) return;
    if (cancel) { var s = JSON.parse(d.before); covers = s[0]; crop = s[1]; } else remember(d.before);
    render([d.kind, d.i]);
  }
  canvas.addEventListener('pointerup', function (e) { drop(e, false); });
  canvas.addEventListener('pointercancel', function (e) { drop(e, true); });

  /* ---- pulsanti e tastiera ---- */
  function undo() {
    if (drag || !past.length) return;
    var s = JSON.parse(past.pop()); covers = s[0]; crop = s[1]; render();
  }
  function addBox() {                          // al centro di cio' che si vede
    var b = canvas.getBoundingClientRect(), s = stage.getBoundingClientRect(), k = W / b.width;
    var x1 = Math.max(0, (s.left - b.left) * k), y1 = Math.max(0, (s.top - b.top) * k), x2 = Math.min(W, (s.right - b.left) * k), y2 = Math.min(H, (s.bottom - b.top) * k);
    var w = Math.max(1, Math.round((x2 - x1) / 3)), h = Math.max(1, Math.round((y2 - y1) / 5));
    remember(snap());
    var r = { x: Math.round((x1 + x2 - w) / 2), y: Math.round((y1 + y2 - h) / 2), w: w, h: h };
    if (tool() === 'crop') { crop = r; render(['crop', 0]); } else { covers.push(r); render(['cover', covers.length - 1]); }
  }
  function close() {
    if (sending) return;
    if (changed() && !confirm('Chiudere l\'editor senza salvare?')) return;
    shut();
  }
  function shut() { covers = []; crop = null; past = []; drag = null; ready = false; W = H = 0; boxes.textContent = ''; img.removeAttribute('src'); dlg.close(); }

  dlg.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ed]'); if (!b) return;
    var i = ZOOMS.indexOf(zoom);
    ({ in: function () { setZoom(ZOOMS[Math.min(i + 1, ZOOMS.length - 1)]); }, out: function () { setZoom(ZOOMS[Math.max(i - 1, 0)]); },
       fit: function () { setZoom(1); }, add: addBox, undo: undo, close: close })[b.dataset.ed]();
  });
  dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
  dlg.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { e.preventDefault(); close(); return; }
    if (sending) return;
    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'z') { e.preventDefault(); undo(); return; }
    var el = e.target.closest && e.target.closest('.ed-box'); if (!el || drag) return;
    if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); remove(el); return; }
    var d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key]; if (!d) return;
    e.preventDefault();
    var r = get(el), n = e.ctrlKey || e.metaKey ? 1 : Math.max(1, Math.round(Math.max(W, H) / 100));    // Ctrl: un pixel alla volta
    if (!e.repeat) remember(snap());
    if (e.shiftKey) { r.w = clamp(r.w + d[0] * n, 1, W - r.x); r.h = clamp(r.h + d[1] * n, 1, H - r.y); }
    else { r.x = clamp(r.x + d[0] * n, 0, W - r.w); r.y = clamp(r.y + d[1] * n, 0, H - r.h); }
    place(el, r); refresh();
  });
  form.addEventListener('change', function (e) {
    if (e.target === keep) keepTouched = true;
    refresh();
  });
  window.addEventListener('resize', size);
  window.addEventListener('beforeunload', function (e) { if (dlg.open && changed()) { e.preventDefault(); e.returnValue = ''; } });

  /* ---- apertura e salvataggio ---- */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-edit]'); if (!b) return;
    form.reset(); covers = []; crop = null; past = []; zoom = 1; keepTouched = false; ready = false; sending = false; W = H = 0;
    form.elements.short.value = b.dataset.edit; form.elements.v.value = b.dataset.v;
    render(); say('Carico l\'immagine…'); dlg.showModal();
    img.onload = function () { W = img.naturalWidth; H = img.naturalHeight; ready = true; size(); refresh(); };
    img.onerror = function () { if (img.hasAttribute('src')) say('Immagine non caricata: chiudi e riprova.', true); };
    img.src = b.dataset.src;
  });
  form.addEventListener('submit', function (e) {
    if (!ready || sending || !changed()) { e.preventDefault(); return; }
    if (!keep.checked && !confirm('L\'originale verrà eliminato per sempre: non si torna indietro. Salvare?')) { e.preventDefault(); return; }
    var s = function (r) { return [r.x, r.y, r.w, r.h].join(','); };
    form.elements.cover.value = covers.map(s).join(';'); form.elements.crop.value = crop ? s(crop) : '';
    sending = true; say('Salvo…');
  });
  form.addEventListener('live-result', function (e) {
    sending = false;
    if (!e.detail.ok) { say(e.detail.message || 'Non salvata: riprova.', true); return; }
    shut();
    setTimeout(function () { var t = document.getElementById('sc-title'); if (t) { t.focus({ preventScroll: true }); document.getElementById('scheda').scrollTop = 0; } });
  });
});
</script>
<?php }
