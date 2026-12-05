<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

// Not installed yet? Send the owner to the installer instead of an error.
try {
    q_val('SELECT 1 FROM tk_settings LIMIT 1');
} catch (PDOException) {
    redirect('/install.php');
}

$s = settings();
$isGate = ($_GET['from'] ?? '') === 'gate';
$source = $isGate ? 'gate' : 'online';
$salesOpen = $isGate ? $s['gate_sales_open'] === '1' : $s['sales_open'] === '1';
$left = tickets_left();
$soldOut = $left <= 0;
$price = price_paise($source);
$childPrice = child_price_paise();
$childOn = child_tickets_on();
$packs = group_packs(); // [size => price paise], same online, gate and box office
$maxQty = max(0, min(max_per_booking(), $left));
$banner = safe_url($s['banner_url']);
$mapSrc = extract_map_src($s['event_map_embed']);
$mapLink = safe_url($s['event_map_link']);
$extraLabel = trim($s['extra_field_label']);
$extraRequired = $s['extra_field_required'] === '1';
$lowStock = !$soldOut && $left <= max(10, (int) (capacity() * 0.1));

render_header($s['event_name'], [
    'description' => $s['event_tagline'] ?: fmt_event_date($s['event_datetime']) . ($s['event_venue'] ? ' · ' . $s['event_venue'] : ''),
    'og_image'    => $banner ?: (brand_asset('og-image.jpg') ? url(brand_asset('og-image.jpg')) : ''),
    'body_class'  => $isGate ? 'page-event is-gate' : 'page-event',
]);
?>
<main class="event">
  <?php if (!$isGate): ?>
  <section class="hero dots">
    <div class="wrap hero-grid">
      <div class="hero-copy">
        <p class="pill-tag"><?= e($s['event_name']) ?> ✦</p>
        <h1 class="hero-title"><?= hero_title($s['event_tagline'] ?: $s['event_name']) ?></h1>
        <?php if ($lede = first_paragraph($s['event_description'])): ?><p class="lede"><?= e($lede) ?></p><?php endif; ?>
        <div class="chips">
          <span class="chip"><?= icon('calendar') ?><?= e(fmt_datetime($s['event_datetime'], 'j F Y')) ?></span>
          <?php if ($s['event_venue']): ?><span class="chip"><?= icon('pin') ?><?= e($s['event_venue']) ?></span><?php endif; ?>
        </div>
        <div class="ctas">
          <?php if ($salesOpen && !$soldOut): ?><a class="btn btn-tomato" href="#book">Buy tickets →</a><?php endif; ?>
          <?php if ($mapLink): ?><a class="btn btn-white" href="<?= e($mapLink) ?>" target="_blank" rel="noopener">Directions</a><?php endif; ?>
        </div>
      </div>
    </div>
  </section>
  <div class="tapes" aria-hidden="true">
    <div class="tape-row t1"><div><?= str_repeat('SHOP ✺ EAT ✺ DANCE ✺ MAKE MEMORIES ✺ ', 6) ?></div></div>
    <div class="tape-row t2"><div><?= str_repeat('SHOP ✺ EAT ✺ DANCE ✺ MAKE MEMORIES ✺ ', 6) ?></div></div>
  </div>
  <?php else: ?>
  <section class="gate-head dots">
    <div class="wrap">
      <p class="pill-tag">Buy at the gate ✦</p>
      <h1 class="hero-title small"><?= hero_title($s['event_name']) ?></h1>
      <div class="chips"><span class="chip"><?= icon('calendar') ?><?= e(fmt_datetime($s['event_datetime'], 'j F Y')) ?></span></div>
    </div>
  </section>
  <?php endif; ?>

  <div class="event-body dots"><div class="wrap event-grid">
    <?php if (!$isGate): ?>
    <section class="event-info">
      <p class="eyebrow">What is LaLa Land?</p>
      <h2 class="sec-title">Hyderabad’s <span class="hl">happiest</span> flea.</h2>
      <?php $rest = trim((string) (preg_split('/\R/u', trim($s['event_description']), 2)[1] ?? '')); if ($rest !== ''): ?><div class="prose"><?= nl2br(e($rest)) ?></div><?php endif; ?>
      <div class="stats">
        <div class="stat-card s-sun"><strong><?= e(fmt_datetime($s['event_datetime'], 'j M')) ?></strong><span><?= e(fmt_datetime($s['event_datetime'], 'l')) ?></span></div>
        <?php if ($s['event_venue']): $vw = preg_split('/[\s,]+/u', trim($s['event_venue']), 2); ?><div class="stat-card s-peri"><strong><?= e($vw[0]) ?></strong><span><?= e(trim($vw[1] ?? '', ' ,')) ?><?php if ($mapLink): ?><br><a href="<?= e($mapLink) ?>" target="_blank" rel="noopener">Get directions →</a><?php endif; ?></span></div><?php endif; ?>
        <div class="stat-card s-cream"><strong><?= e(money($price)) ?></strong><span><?= $childOn ? 'per adult · ' . e(money($childPrice)) . ' per child' : 'per person' ?><?= $packs ? ' · groups from ' . e(money(min($packs))) : '' ?></span></div>
      </div>
      <?php if ($mapSrc): ?>
      <div class="map"><iframe src="<?= e($mapSrc) ?>" loading="lazy" referrerpolicy="no-referrer-when-downgrade" title="Venue map" allowfullscreen></iframe></div>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <aside class="book" id="book">
      <div class="card book-card">
        <?php if (!$salesOpen): ?>
          <h2>Sales closed</h2>
          <p class="muted"><?= $isGate ? 'Gate sales are not open right now. Please ask at the box office.' : 'Ticket sales are not open right now. Please check back soon.' ?></p>
        <?php elseif ($soldOut): ?>
          <h2>Sold out</h2>
          <p class="muted">All tickets have been sold. Seats held by unfinished payments are released after <?= (int) config('hold_minutes', 15) ?> minutes, so check back shortly.</p>
        <?php else: ?>
          <div class="stub">
            <span class="stub-meta">Admit one · <?= e(fmt_datetime($s['event_datetime'], 'd.m.Y')) ?></span>
            <span class="stub-title">Grab your ticket</span>
            <?php if ($childOn): ?>
            <span class="stub-price"><?= e(money($price)) ?> <small>adult</small> · <?= e(money($childPrice)) ?> <small>child</small></span>
            <?php else: ?>
            <span class="stub-price"><?= e(money($price)) ?> <small>per person</small></span>
            <?php endif; ?>
          </div>
          <?php if ($lowStock): ?><p class="stock">Only <?= $left ?> left</p><?php endif; ?>

          <form id="order-form" novalidate data-price="<?= $price ?>" data-child-price="<?= $childOn ? $childPrice : 0 ?>" data-source="<?= e($source) ?>">
            <?= csrf_field() ?>
            <div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

            <label class="field">
              <span>Full name</span>
              <input name="name" required maxlength="120" autocomplete="name">
            </label>
            <label class="field">
              <span>Phone<?= whatsapp_on() ? ' (WhatsApp)' : '' ?></span>
              <input name="phone" required inputmode="tel" autocomplete="tel" placeholder="98765 43210">
            </label>
            <label class="field">
              <span>Email</span>
              <input name="email" type="email" required maxlength="190" autocomplete="email" inputmode="email" aria-describedby="email-note">
              <small class="field-note" id="email-note">Your ticket will be sent to this email.</small>
            </label>
            <?php if ($extraLabel !== '' && !$isGate): ?>
            <label class="field">
              <span><?= e($extraLabel) ?><?= $extraRequired ? '' : ' <em>(optional)</em>' ?></span>
              <input name="extra_value" maxlength="255" <?= $extraRequired ? 'required' : '' ?>>
            </label>
            <?php endif; ?>
            <div class="field">
              <span>Tickets</span>
              <div class="ticket-types" data-max="<?= $maxQty ?>">
                <div class="ttype">
                  <div class="ttype-info"><strong><?= $childOn ? 'Adult' : 'Tickets' ?></strong><?php if ($childOn): ?> <small>Age <?= e($s['adult_age_label']) ?></small><?php endif; ?><span class="ttype-price"><?= e(money($price)) ?></span></div>
                  <div class="stepper" data-kind="adults" data-people="1" data-price="<?= $price ?>">
                    <button type="button" data-step="-1" aria-label="One less <?= $childOn ? 'adult' : 'ticket' ?>">−</button>
                    <input name="adults" type="number" value="1" min="0" max="<?= $maxQty ?>" inputmode="numeric" aria-label="Number of <?= $childOn ? 'adult tickets' : 'tickets' ?>">
                    <button type="button" data-step="1" aria-label="One more <?= $childOn ? 'adult' : 'ticket' ?>">+</button>
                  </div>
                </div>
                <?php if ($childOn): ?>
                <div class="ttype">
                  <div class="ttype-info"><strong>Child</strong> <small>Age <?= e($s['child_age_label']) ?></small><span class="ttype-price"><?= e(money($childPrice)) ?></span></div>
                  <div class="stepper" data-kind="children" data-people="1" data-price="<?= $childPrice ?>">
                    <button type="button" data-step="-1" aria-label="One less child">−</button>
                    <input name="children" type="number" value="0" min="0" max="<?= $maxQty ?>" inputmode="numeric" aria-label="Number of child tickets">
                    <button type="button" data-step="1" aria-label="One more child">+</button>
                  </div>
                </div>
                <?php endif; ?>
                <?php foreach ($packs as $size => $gp): $save = $price * $size - $gp; ?>
                <div class="ttype ttype-group">
                  <div class="ttype-info"><strong>Group of <?= $size ?></strong> <small>any ages</small><span class="ttype-price"><?= e(money($gp)) ?><?php if ($save > 0): ?> <em class="save">save <?= e(money($save)) ?></em><?php endif; ?></span></div>
                  <div class="stepper" data-kind="group<?= $size ?>" data-people="<?= $size ?>" data-price="<?= $gp ?>">
                    <button type="button" data-step="-1" aria-label="One less group of <?= $size ?>">−</button>
                    <input name="group<?= $size ?>" type="number" value="0" min="0" max="<?= intdiv($maxQty, $size) ?>" inputmode="numeric" aria-label="Number of groups of <?= $size ?>">
                    <button type="button" data-step="1" aria-label="One more group of <?= $size ?>">+</button>
                  </div>
                </div>
                <?php endforeach; ?>
              </div>
              <?php if ($childOn && trim($s['free_under_label']) !== ''): ?><p class="under5"><?= e($s['free_under_label']) ?></p><?php endif; ?>
            </div>
            <?php if (!$isGate && $s['terms']): ?>
            <label class="check">
              <input type="checkbox" name="terms" value="1" required>
              <span>I agree to the <a href="#terms">terms</a></span>
            </label>
            <?php else: ?>
            <input type="hidden" name="terms" value="1">
            <?php endif; ?>

            <p class="form-error" role="alert" hidden></p>
            <button class="btn btn-primary btn-block" type="submit">
              <span class="btn-label">Pay <span data-total><?= e(money($price)) ?></span></span>
            </button>
            <p class="fineprint">Secure payment by Razorpay · UPI, cards, netbanking. Your ticket opens right after payment and is sent to your email.</p>
          </form>
        <?php endif; ?>
      </div>
    </aside>
  </div></div>

  <?php if (!$isGate && $s['terms']): ?>
  <section class="wrap terms" id="terms">
    <h3>The fine print</h3>
    <div class="prose small"><?= nl2br(e($s['terms'])) ?></div>
  </section>
  <?php endif; ?>
</main>
<?php if ($salesOpen && !$soldOut): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js" defer></script>
<script src="/assets/checkout.js?v=<?= e(asset_version('checkout.js')) ?>" defer></script>
<?php endif; ?>
<?php render_footer();
