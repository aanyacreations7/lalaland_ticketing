<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * Box office: staff sell a ticket for cash or UPI paid to the organiser's own
 * QR (outside Razorpay). Creates a paid booking straight away.
 */

$user = require_role('staff');
$s = settings();
$price = price_paise('boxoffice');
$childPrice = child_price_paise();
$packs = group_packs();
$childOn = child_tickets_on();
$max = max_per_booking();
$errors = [];
$old = ['name' => '', 'phone' => '', 'email' => '', 'adults' => 1, 'children' => 0, 'group2' => 0, 'group4' => 0, 'payment_method' => 'cash'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf(false);
    $action = (string) ($_POST['action'] ?? 'sell');

    if ($action === 'checkin') {
        $res = check_in(['booking_id' => (int) ($_POST['booking_id'] ?? 0)], (int) $user['id']);
        flash($res['result'] === 'allowed'
            ? 'Checked in: ' . $res['name'] . ' (' . $res['people'] . ')'
            : 'Not checked in: ' . str_replace('_', ' ', $res['result']), $res['result'] === 'allowed' ? 'ok' : 'error');
        redirect('/boxoffice.php');
    }

    $old = [
        'name'           => trim(preg_replace('/\s+/u', ' ', (string) ($_POST['name'] ?? '')) ?? ''),
        'phone'          => (string) ($_POST['phone'] ?? ''),
        'email'          => mb_strtolower(trim((string) ($_POST['email'] ?? ''))),
        'adults'         => max(0, (int) ($_POST['adults'] ?? 1)),
        'children'       => $childOn ? max(0, (int) ($_POST['children'] ?? 0)) : 0,
        'group2'         => isset($packs[2]) ? max(0, (int) ($_POST['group2'] ?? 0)) : 0,
        'group4'         => isset($packs[4]) ? max(0, (int) ($_POST['group4'] ?? 0)) : 0,
        'payment_method' => ($_POST['payment_method'] ?? '') === 'upi_direct' ? 'upi_direct' : 'cash',
    ];
    $phone = normalize_phone($old['phone']);
    if (mb_strlen($old['name']) < 2) {
        $errors[] = 'Enter the buyer’s name.';
    }
    if ($phone === null) {
        $errors[] = 'Enter a valid mobile number.';
    }
    if ($old['email'] !== '' && !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Email looks wrong (or leave it empty).';
    }
    $qty = $old['adults'] + $old['children'] + 2 * $old['group2'] + 4 * $old['group4'];
    if ($qty < 1 || $qty > $max) {
        $errors[] = "Tickets must be 1 to $max in total.";
    }
    if (empty($_POST['received'])) {
        $errors[] = 'Confirm that you have received the money.';
    }
    if (($old['adults'] > 0 && $price < 100) || ($old['children'] > 0 && $childPrice < 100)) {
        $errors[] = 'Ticket price is not set up yet (admin → Event).';
    }

    if (!$errors) {
        $amount = $price * $old['adults'] + $childPrice * $old['children']
            + ($packs[2] ?? 0) * $old['group2'] + ($packs[4] ?? 0) * $old['group4'];
        try {
            $booking = with_capacity_lock(static function () use ($old, $phone, $qty, $amount, $user) {
                if ($qty > tickets_left()) {
                    return null;
                }
                return create_booking([
                    'name' => $old['name'], 'email' => $old['email'], 'phone' => $phone,
                    'quantity' => $qty, 'child_qty' => $old['children'], 'group2_qty' => $old['group2'], 'group4_qty' => $old['group4'],
                    'amount_paise' => $amount, 'source' => 'boxoffice',
                    'payment_method' => $old['payment_method'], 'status' => 'paid', 'created_by' => (int) $user['id'],
                ]);
            });
        } catch (CapacityBusy) {
            $booking = false;
        }
        if ($booking === false) {
            $errors[] = 'Very busy right now. Please press Create paid ticket again.';
        } elseif ($booking === null) {
            $errors[] = 'Not enough tickets left (only ' . tickets_left() . ').';
        } else {
            app_log('info', 'Box office sale', ['ref' => $booking['ref'], 'by' => $user['id'], 'method' => $booking['payment_method']]);
            start_session();
            $_SESSION['bo_last'] = (int) $booking['id'];
            header('Location: /boxoffice.php?done=1');
            header('Content-Length: 0');
            header('Connection: close');
            finish_response_then(static fn() => deliver_ticket($booking));
            exit;
        }
    }
}

$last = null;
if (!empty($_GET['done'])) {
    start_session();
    $last = isset($_SESSION['bo_last']) ? booking_by_id((int) $_SESSION['bo_last']) : null;
}

// This staff member's box office totals (for cash reconciliation).
$mine = q_row(
    "SELECT COUNT(*) AS bookings, COALESCE(SUM(quantity),0) AS tickets, COALESCE(SUM(child_qty),0) AS children,
            COALESCE(SUM(group2_qty),0) AS g2, COALESCE(SUM(group4_qty),0) AS g4,
            COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN amount_paise ELSE 0 END),0) AS cash,
            COALESCE(SUM(CASE WHEN payment_method = 'upi_direct' THEN amount_paise ELSE 0 END),0) AS upi
       FROM tk_bookings WHERE source = 'boxoffice' AND status = 'paid' AND created_by = ?",
    [$user['id']]
);

render_header('Box office', ['nav' => 'staff', 'body_class' => 'page-boxoffice']);
?>
<main class="wrap narrow">
  <?php if ($last): ?>
  <div class="card sold-card">
    <p class="eyebrow">Sold · <?= e($last['ref']) ?></p>
    <h2><?= e($last['name']) ?> · <?= e(people_label(...booking_people($last))) ?></h2>
    <p class="muted"><?= e(money((int) $last['amount_paise'])) ?> by <?= $last['payment_method'] === 'cash' ? 'cash' : 'UPI (direct)' ?>. <?php $via = ticket_channels((string) $last['email'] !== ''); ?><?= $via !== '' ? 'Ticket is being sent by ' . e($via) . '.' : 'Show the buyer their ticket or check them in now.' ?></p>
    <div class="row-actions">
      <?php if (!$last['checked_in_at']): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="checkin">
        <input type="hidden" name="booking_id" value="<?= (int) $last['id'] ?>">
        <button class="btn btn-primary">Check in now</button>
      </form>
      <?php else: ?>
      <span class="pill ok">Checked in <?= e(fmt_time($last['checked_in_at'])) ?></span>
      <?php endif; ?>
      <a class="btn" href="/ticket.php?t=<?= e($last['token']) ?>" target="_blank">Show ticket</a>
    </div>
  </div>
  <?php endif; ?>

  <form method="post" class="card" autocomplete="off">
    <div class="book-head">
      <h1>Box office sale</h1>
      <div class="price price-list"><b><?= e(money($price)) ?><span>/adult</span></b><?php if ($childOn): ?> · <b><?= e(money($childPrice)) ?><span>/child</span></b><?php endif; ?><?php foreach ($packs as $size => $gp): ?> · <b><?= e(money($gp)) ?><span>/group of <?= $size ?></span></b><?php endforeach; ?></div>
    </div>
    <a class="btn btn-block bo-qr-link" href="/booking-qr.php">Show booking QR for the queue</a>
    <p class="muted small">Tickets left: <?= tickets_left() ?></p>
    <?php foreach ($errors as $err): ?><p class="form-error"><?= e($err) ?></p><?php endforeach; ?>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="sell">
    <label class="field"><span>Name</span><input name="name" value="<?= e($old['name']) ?>" required maxlength="120"></label>
    <label class="field"><span>Phone<?= whatsapp_on() ? ' (WhatsApp)' : '' ?></span><input name="phone" value="<?= e($old['phone']) ?>" required inputmode="tel"></label>
    <label class="field"><span>Email <em>(optional)</em></span><input name="email" type="email" value="<?= e($old['email']) ?>"></label>
    <div class="grid-2 bo-counts">
      <label class="field"><span>Adults<?= $childOn ? ' <em>(' . e($s['adult_age_label']) . ')</em>' : '' ?></span>
        <select name="adults" data-price="<?= $price ?>">
          <?php for ($i = 0; $i <= $max; $i++): ?><option value="<?= $i ?>" <?= $old['adults'] === $i ? 'selected' : '' ?>><?= $i ?></option><?php endfor; ?>
        </select>
      </label>
      <?php if ($childOn): ?>
      <label class="field"><span>Children <em>(<?= e($s['child_age_label']) ?>)</em></span>
        <select name="children" data-price="<?= $childPrice ?>">
          <?php for ($i = 0; $i <= $max; $i++): ?><option value="<?= $i ?>" <?= $old['children'] === $i ? 'selected' : '' ?>><?= $i ?></option><?php endfor; ?>
        </select>
      </label>
      <?php endif; ?>
      <?php foreach ($packs as $size => $gp): ?>
      <label class="field"><span>Group of <?= $size ?> <em>(<?= e(money($gp)) ?>, any ages)</em></span>
        <select name="group<?= $size ?>" data-price="<?= $gp ?>" data-people="<?= $size ?>">
          <?php for ($i = 0; $i <= intdiv($max, $size); $i++): ?><option value="<?= $i ?>" <?= $old['group' . $size] === $i ? 'selected' : '' ?>><?= $i ?></option><?php endfor; ?>
        </select>
      </label>
      <?php endforeach; ?>
    </div>
    <p class="bo-total">Total to collect: <strong id="bo-total"><?= e(money($price * $old['adults'] + $childPrice * $old['children'] + ($packs[2] ?? 0) * $old['group2'] + ($packs[4] ?? 0) * $old['group4'])) ?></strong></p>
    <fieldset class="seg">
      <legend>Paid by</legend>
      <label><input type="radio" name="payment_method" value="cash" <?= $old['payment_method'] === 'cash' ? 'checked' : '' ?>> Cash</label>
      <label><input type="radio" name="payment_method" value="upi_direct" <?= $old['payment_method'] === 'upi_direct' ? 'checked' : '' ?>> UPI to our QR</label>
    </fieldset>
    <label class="check"><input type="checkbox" name="received" value="1"> <span>I have received the money</span></label>
    <button class="btn btn-primary btn-block" type="submit">Create paid ticket</button>
  </form>
  <script>
  // Live "Total to collect" as staff change the counts.
  (function () {
    var sels = document.querySelectorAll('.bo-counts select'), out = document.getElementById('bo-total');
    function upd() {
      var t = 0;
      sels.forEach(function (s) { t += (parseInt(s.value, 10) || 0) * (parseInt(s.dataset.price, 10) || 0); });
      out.textContent = '₹' + (t / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    }
    sels.forEach(function (s) { s.addEventListener('change', upd); });
  })();
  </script>

  <p class="muted small center">Your box office sales: <?= (int) $mine['tickets'] ?> tickets<?= ($childOn || $packs) && (int) $mine['tickets'] > 0 ? ' (' . e(people_label((int) $mine['tickets'] - (int) $mine['children'] - 2 * (int) $mine['g2'] - 4 * (int) $mine['g4'], (int) $mine['children'], (int) $mine['g2'], (int) $mine['g4'])) . ')' : '' ?> · cash <?= e(money((int) $mine['cash'])) ?> · UPI <?= e(money((int) $mine['upi'])) ?></p>
</main>
<?php render_footer(['nav' => 'staff']);
