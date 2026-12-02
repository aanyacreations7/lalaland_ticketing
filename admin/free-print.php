<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

/* Printable A4 sheet of free passes from one bulk batch: 8 per page, each with its own QR. */

require_role('admin');
$s = settings();
$batch = preg_match('/^[A-Z0-9]{4,16}$/', (string) ($_GET['batch'] ?? '')) ? (string) $_GET['batch'] : '';
$passes = $batch === '' ? [] : q(
    "SELECT * FROM tk_bookings WHERE source = 'free' AND batch = ? AND status = 'paid' ORDER BY id",
    [$batch]
)->fetchAll();
if (!$passes) {
    flash('That batch has no active passes.', 'error');
    redirect('/admin/free.php');
}
$cat = FREE_CATEGORIES[$passes[0]['category']] ?? 'Free';
$date = fmt_event_date($s['event_datetime']);
$accent = accent_color();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Free passes <?= e($batch) ?> · <?= e($s['event_name']) ?></title>
<?= brand_fonts_css() ?>
<style>
  @page { size: A4; margin: 8mm; }
  * { box-sizing: border-box; }
  :root { --ink:#1e1e1e; --sun:#ffd600; --peri:#8e8ff0; --accent:<?= e($accent) ?>;
    --display:'Woodburger','Unbounded','Antique Olive Compact',sans-serif; --body:'Antique Olive','Poppins',Arial,sans-serif; }
  html, body { margin: 0; background: #ddd; font-family: var(--body); color: var(--ink); }
  .toolbar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; padding: 10px 14px; background: #fff; border-bottom: 2px solid var(--ink); }
  .toolbar a, .toolbar button { font: 700 14px var(--body); padding: 9px 14px; border: 2px solid var(--ink); border-radius: 999px; background: var(--sun); color: var(--ink); text-decoration: none; cursor: pointer; }
  .toolbar .info { font-size: 14px; }
  .sheet { display: grid; grid-template-columns: 1fr 1fr; gap: 6mm; width: 194mm; margin: 10mm auto; }
  .pass { break-inside: avoid; page-break-inside: avoid; height: 64mm; display: flex; gap: 4mm; align-items: center; background: #fff; border: .6mm dashed var(--ink); border-radius: 4mm; padding: 4mm; }
  .pass img { width: 44mm; height: 44mm; flex: none; image-rendering: pixelated; }
  .pass .t { min-width: 0; display: flex; flex-direction: column; gap: 1.2mm; }
  .pass .ev { font: 400 4.2mm/1.05 var(--display); text-transform: uppercase; }
  .pass .tag { align-self: flex-start; font: 800 3mm var(--body); letter-spacing: .06em; text-transform: uppercase; background: var(--peri); border: .4mm solid var(--ink); border-radius: 99px; padding: .6mm 2.4mm; }
  .pass .nm { font: 800 3.6mm/1.2 var(--body); overflow-wrap: anywhere; }
  .pass .ad { font: 700 3.2mm var(--body); }
  .pass .meta { font: 600 2.8mm/1.35 var(--body); color: #444; }
  .pass .ref { font: 700 3mm ui-monospace, Menlo, Consolas, monospace; }
  @media screen and (max-width: 820px) { .sheet { width: auto; margin: 10px; grid-template-columns: 1fr; } .pass { height: auto; } }
  @media print { html, body { background: #fff; } .toolbar { display: none; } .sheet { margin: 0 auto; } }
</style>
</head>
<body>
  <div class="toolbar">
    <a href="/admin/free.php">← Free tickets</a>
    <span class="info"><strong><?= count($passes) ?> <?= e(strtolower($cat)) ?> passes</strong> · batch <?= e($batch) ?></span>
    <button type="button" onclick="window.print()">Print</button>
  </div>
  <div class="sheet">
  <?php foreach ($passes as $b): [$mime, $png] = qr_image(ticket_url($b), 6); [$ad, $ch] = booking_people($b); ?>
    <div class="pass">
      <img src="data:<?= e($mime) ?>;base64,<?= base64_encode($png) ?>" alt="QR <?= e($b['ref']) ?>">
      <div class="t">
        <span class="ev"><?= e($s['event_name']) ?></span>
        <span class="tag">Free · <?= e(FREE_CATEGORIES[$b['category']] ?? 'Free') ?></span>
        <span class="nm"><?= e($b['name']) ?></span>
        <span class="ad">Admit <?= e(people_label($ad, $ch)) ?></span>
        <span class="meta"><?= e($date) ?><?= $s['event_venue'] ? '<br>' . e($s['event_venue']) : '' ?></span>
        <span class="ref"><?= e($b['ref']) ?></span>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
</body>
</html>
