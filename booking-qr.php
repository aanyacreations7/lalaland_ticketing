<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * Full-screen QR for the box office screen. People in the queue scan it with
 * their phone camera, it opens the ticket site, and they book and pay on their
 * own phone. Staff open it from the Box office page.
 */

require_role('staff');
$s = settings();
$bookingUrl = url('/');
[$qrMime, $qrBytes] = qr_image($bookingUrl, 14);
$qr = base64_encode($qrBytes);
$price = price_paise('online');
$childOn = child_tickets_on();
$host = (string) (parse_url($bookingUrl, PHP_URL_HOST) ?: $bookingUrl);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#ffd400">
<title>Scan to book · <?= e($s['event_name']) ?></title>
<?= brand_fonts_css() ?>
<link rel="stylesheet" href="/assets/style.css?v=<?= e(asset_version('style.css')) ?>">
<style>
  html, body { height: 100%; margin: 0; }
  body.booking-qr { background: var(--sun); display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 2.2vh; padding: max(16px, env(safe-area-inset-top)) 16px max(16px, env(safe-area-inset-bottom)); box-sizing: border-box; text-align: center; overflow: hidden; }
  .bq-title { font: 400 clamp(2rem, 9vmin, 4.6rem)/1 var(--display); margin: 0; letter-spacing: .01em; }
  .bq-sub { font: 700 clamp(1rem, 3.6vmin, 1.6rem)/1.3 var(--body); margin: 0; }
  .bq-box { background: #fff; border: 4px solid var(--ink); border-radius: 22px; padding: 2.4vmin; box-shadow: 8px 8px 0 var(--ink); }
  .bq-box img { display: block; width: min(68vmin, 560px); height: min(68vmin, 560px); image-rendering: pixelated; }
  .bq-url { font: 800 clamp(1rem, 3.6vmin, 1.7rem) var(--body); background: var(--ink); color: var(--sun); border-radius: 999px; padding: .35em .9em; }
  .bq-price { font: 700 clamp(.95rem, 3vmin, 1.35rem) var(--body); margin: 0; }
  .bq-bar { position: fixed; top: max(10px, env(safe-area-inset-top)); left: 10px; right: 10px; display: flex; justify-content: space-between; gap: 8px; }
  .bq-bar .btn { padding: 8px 14px; font-size: .85rem; }
  body.is-full .bq-bar { opacity: 0; pointer-events: none; }
  @media (orientation: landscape) and (max-height: 600px) {
    body.booking-qr { flex-direction: row; flex-wrap: wrap; align-content: center; column-gap: 5vw; }
    .bq-text { display: flex; flex-direction: column; gap: 2vh; align-items: center; max-width: 40vw; }
    .bq-box img { width: 78vh; height: 78vh; }
  }
</style>
</head>
<body class="booking-qr">
  <div class="bq-bar">
    <a class="btn" href="/boxoffice.php">← Box office</a>
    <button class="btn" type="button" id="bq-full">Full screen</button>
  </div>
  <div class="bq-text">
    <h1 class="bq-title">Scan to book</h1>
    <p class="bq-sub">Point your phone camera here, book and pay on your phone, then show your ticket at the gate.</p>
  </div>
  <div class="bq-box"><img src="data:<?= e($qrMime) ?>;base64,<?= $qr ?>" alt="QR code that opens <?= e($host) ?>"></div>
  <div class="bq-text">
    <span class="bq-url"><?= e($host) ?></span>
    <p class="bq-price"><?= e(money($price)) ?> adult<?= $childOn ? ' · ' . e(money(child_price_paise())) . ' child (' . e($s['child_age_label']) . ')' : '' ?><?php foreach (group_packs() as $size => $gp): ?> · <?= e(money($gp)) ?> group of <?= $size ?><?php endforeach; ?><?= $childOn && trim($s['free_under_label']) !== '' ? '<br>' . e($s['free_under_label']) : '' ?></p>
  </div>
<script>
// Full screen + keep the screen awake while the QR is on display.
(function () {
  var btn = document.getElementById('bq-full'), lock = null;
  function wake() {
    if ('wakeLock' in navigator) navigator.wakeLock.request('screen').then(function (l) { lock = l; }).catch(function () {});
  }
  btn.addEventListener('click', function () {
    var el = document.documentElement;
    var req = el.requestFullscreen || el.webkitRequestFullscreen;
    if (req) { try { req.call(el); } catch (e) {} }
    wake();
  });
  document.addEventListener('fullscreenchange', function () { document.body.classList.toggle('is-full', !!document.fullscreenElement); });
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') wake(); });
  // Tap anywhere to bring the buttons back after going full screen.
  document.body.addEventListener('click', function (e) { if (!e.target.closest('.bq-bar') && document.fullscreenElement) document.exitFullscreen(); });
  wake();
})();
</script>
</body>
</html>
