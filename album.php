<?php
/* Album condiviso: /a/TOKEN la pagina, /a/TOKEN/i/ID e /t/ID le immagini,
 * /a/TOKEN/o l'anteprima per chat e social, /a/TOKEN/zip gli originali.
 * Pubblico in gallery.conf: ogni controllo e' qui. Vedi _public.php. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_public.php';

$link = album_link(get_str('k'));
$what = get_str('m');
$state = $link ? album_link_state($link) : 'nessuno';
if ($state !== 'attivo') {
  $code = $state === 'scaduto' ? 410 : 404;
  if ($what !== '') { http_response_code($code); exit; }
  if ($code === 410) public_message(410, 'Link scaduto', "Questo album non è più condiviso. Se ti serve ancora, chiedi un nuovo link a chi te lo ha mandato.");
  public_message(404, 'Album non trovato', "Il link non è completo, oppure l'album non è più condiviso.");
}
$url  = album_link_url($link['token']);
$left = $link['expires_at'] === null ? 3600 : (int) $link['expires_at'] - time();
$e    = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);

/* ---- password ---- */
$msg = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $link['password'] !== null) {
  $res = album_try_password($link, post_str('password'));
  if ($res === 'ok') {
    $until = time() + ALBUM_LOGIN_SEC;
    setcookie(album_cookie_name($link), album_cookie_value($link, $until), [
      'expires' => $until, 'path' => '/gallery/a/' . $link['token'], 'httponly' => true, 'samesite' => 'Lax',
      'secure' => str_starts_with($BASE_URL, 'https:')]);
    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 303);
    exit;
  }
  if ($res === 'wait') { http_response_code(429); header('Retry-After: ' . ALBUM_TRIES_SEC); }
  else http_response_code(403);
  $msg = $res === 'wait' ? 'Troppi tentativi: riprova fra un quarto d\'ora.' : 'Password sbagliata.';
}
if ($msg !== '' || !album_unlocked($link)) {
  if ($what !== '') { http_response_code(403); exit; }
  require_once __DIR__ . '/_theme.php';
  public_headers();
  // l'anteprima non dice di quale album si tratta
  theme_head('Album protetto', '', 'public', og_tags('Album protetto', 'Per aprirlo serve la password.', $url)); ?>
<form method="post" action="<?= $e($url) ?>" class="pub-login">
  <label for="pw">Per aprire questo album serve la password che ti ha dato chi lo condivide.</label>
  <div class="sc-row"><input type="password" id="pw" name="password" required autofocus autocomplete="current-password"<?= $msg !== '' ? ' aria-describedby="pw-msg" aria-invalid="true"' : '' ?>>
    <button type="submit">Apri</button></div>
  <?php if ($msg !== ''): ?><p class="pub-bad" id="pw-msg" role="alert"><?= $e($msg) ?></p><?php endif; ?>
</form>
<?php theme_foot(null, 'Album condiviso', false);
  exit;
}

$images = album_link_images($link);

/* ---- file ---- */
if ($what === 'i' || $what === 't') {
  $id = get_str('f');
  foreach ($images as $r) {
    if (hash_equals($r['pub'], $id)) send_image($r, $what === 't', get_int('w', 0, 0, 100000), "album:$left", download_name($r));
  }
  http_response_code(404); exit;
}
$meta  = album_meta($link['album']);
$cover = null;
foreach ($images as $r) if ($r['short'] === ($meta['cover'] ?? null)) $cover = $r;
$cover ??= $images[0] ?? null;
if ($what === 'o') {
  if (!$cover) { http_response_code(404); exit; }
  send_preview($cover, "album:$left");
}
$bytes  = array_sum(array_map(fn($r) => (int) $r['size'], $images));
$zip_ok = $link['zip'] && $images && $bytes < ZIP_MAX_BYTES * 0.95;
if ($what === 'zip') {
  if (!$zip_ok) { http_response_code(404); exit; }
  header('Cache-Control: private, no-store');
  header('X-Robots-Tag: noindex, nofollow');
  $files = [];
  foreach ($images as $i => $r) $files[] = [upload_path($r['filename']), download_name($r, sprintf('%03d - ', $i + 1)), (int) $r['created_at']];
  zip_send($files, plain_name($link['album'], 'album') . '.zip');
}
if ($what !== '') { http_response_code(404); exit; }

/* ---- pagina ---- */
require_once __DIR__ . '/_theme.php';
$per = 60; $page = get_int('p', 1, 1, 100000); $total = count($images);
$from = page_offset($page, $total, $per); $pages = max(1, (int) ceil($total / $per));
$desc = trim((string) ($meta['description'] ?? ''));
$n    = $total === 1 ? '1 immagine' : "$total immagini";
$mb   = $bytes >= 1048576 ? number_format($bytes / 1048576, $bytes >= 10485760 ? 0 : 1, ',', '.') . ' MB' : max(1, round($bytes / 1024)) . ' KB';
public_headers();
theme_head($link['album'], $n . ($link['expires_at'] !== null ? ' · fino al ' . date('d/m/Y H:i', (int) $link['expires_at']) : ''), 'public',
  $link['password'] !== null ? og_tags('Album protetto', 'Per aprirlo serve la password.', $url)
  : og_tags($link['album'], $desc !== '' ? $desc : $n, $url, $cover ? "$url/o?v=" . image_version($cover['filename']) . '-' . $cover['pub'] : null,
            (int) ($cover['width'] ?? 0), (int) ($cover['height'] ?? 0), trim((string) ($cover['alt'] ?? ''))));
?>
<?php if ($desc !== ''): ?><p class="pub-text"><?= nl2br($e($desc)) ?></p><?php endif; ?>
<div class="bar">
  <?php if ($zip_ok): ?><a class="btn" href="<?= $e("$url/zip") ?>">Scarica tutto · ZIP, <?= $mb ?></a><?php endif; ?>
  <?= theme_toggle() ?>
</div>
<?php if (!$images): ?><p class="note">In questo album non ci sono immagini, per ora.</p><?php else: ?>
<div class="sheet">
<?php foreach (array_slice($images, $from, $per) as $i => $r):
  $title = trim((string) $r['title']); $alt = trim((string) $r['alt']);
  $base = "$url/i/{$r['pub']}"; $v = image_version($r['filename']);
  $dim = $r['width'] && $r['height'] ? "{$r['width']}×{$r['height']}" : '';
  $set = implode(', ', array_map(fn($w) => "$base?w=$w&v=$v {$w}w", derived_widths_for((int) $r['width'], $r['mime'])));
  $name = $alt ?: $title ?: 'Immagine ' . ($from + $i + 1); ?>
  <figure class="frame">
    <img class="shot" loading="lazy" decoding="async" tabindex="0" role="button" aria-haspopup="dialog"
         src="<?= $e("$url/t/{$r['pub']}?v=" . thumb_version($r['filename'])) ?>"<?php if ($set !== ''): ?> srcset="<?= $e($set) ?>" sizes="<?= shot_box($r) ?>px"<?php endif; ?>
         alt="<?= $e($name) ?>" data-full="<?= $e("$base?v=$v") ?>" data-title="<?= $e($title ?: $alt) ?>" data-meta="<?= $e($dim) ?>">
    <figcaption class="cap">
      <div class="ttl"><?= $title !== '' ? $e($title) : '&nbsp;' ?></div>
      <div class="row1"><span><?= $e($dim) ?></span><a href="<?= $e("$base?v=$v") ?>" download="<?= $e(download_name($r)) ?>" aria-label="Scarica <?= $e($name) ?>">scarica</a></div>
    </figcaption>
  </figure>
<?php endforeach; ?>
</div>
<?php endif;
theme_foot(['page' => $page, 'pages' => $pages, 'prev' => $page > 1 ? '?p=' . ($page - 1) : null, 'next' => $page < $pages ? '?p=' . ($page + 1) : null, 'label' => $n], 'Album condiviso');
