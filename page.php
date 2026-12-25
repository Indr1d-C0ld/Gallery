<?php
/* Pagina di un'immagine: /p/CODICE, con titolo, testo e anteprima per chat e
 * social (/p/CODICE.jpg). Solo se accesa dalla scheda, mai per le private. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_public.php';

$q = db()->prepare("SELECT i.* FROM images i WHERE (i.short = :c OR i.id = (SELECT image_id FROM short_aliases WHERE short = :c))
                    AND i.public_page = 1 AND i.private = 0 AND i.deleted_at IS NULL");
$q->execute([':c' => get_str('c')]);
$r = $q->fetch();
if (!$r) {
  if (get_str('m') !== '') { http_response_code(404); exit; }
  public_message(404, 'Pagina non trovata', "Questa immagine non ha una pagina pubblica, o non l'ha più.");
}
if (get_str('m') === 'o') send_preview($r, 'public');

require_once __DIR__ . '/_theme.php';
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
$title = trim((string) $r['title']); $alt = trim((string) $r['alt']);
$url = page_url($r['short']); $img = public_urls($r['short'])['url']; $v = image_version($r['filename']);
$w = (int) $r['width']; $h = (int) $r['height'];
$set = array_map(fn($x) => "$img?w=$x&v=$v {$x}w", derived_widths_for($w, $r['mime']));
if ($set) $set[] = "$img?v=$v {$w}w";
public_headers();
theme_head($title !== '' ? $title : 'Immagine', $w && $h ? "{$w}×{$h}" : '', 'public',
  og_tags($title !== '' ? $title : 'Immagine', $alt, $url, "$url.jpg?v=$v", $w, $h, $alt));
?>
<figure class="frame solo">
  <a href="<?= $e("$img?v=$v") ?>" title="Apri l'originale"><img src="<?= $e("$img?v=$v") ?>"<?php if ($set): ?> srcset="<?= $e(implode(', ', $set)) ?>" sizes="(max-width: 1220px) 94vw, 1180px"<?php endif; ?>
    <?php if ($w && $h): ?>width="<?= $w ?>" height="<?= $h ?>" <?php endif; ?>alt="<?= $e($alt ?: $title ?: 'Immagine') ?>"></a>
  <?php if ($alt !== ''): ?><figcaption class="pub-text"><?= $e($alt) ?></figcaption><?php endif; ?>
</figure>
<div class="bar">
  <a class="btn ghost" href="<?= $e("$img?v=$v") ?>" download="<?= $e(download_name($r)) ?>">Scarica l'originale</a>
  <button type="button" class="ghost" data-copy="<?= $e($url) ?>">copia il link</button>
  <?= theme_toggle() ?>
</div>
<?php theme_foot(null, 'Gallery', false);
