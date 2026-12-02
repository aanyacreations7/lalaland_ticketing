<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

/*
 * Free tickets (admin only): issue one pass, or a batch of passes each with
 * its own QR. Free tickets take a place (they count towards capacity) but are
 * never counted as revenue, and are listed here separately from paid ones.
 */

$admin = require_role('admin');
$s = settings();
$childOn = child_tickets_on();
$max = max_per_booking();
$errors = [];
$form = (string) ($_POST['form'] ?? '');
$old = [
    'name' => '', 'phone' => '', 'email' => '', 'adults' => 1, 'children' => 0, 'category' => 'guest', 'note' => '',
    'b_prefix' => '', 'b_count' => 10, 'b_adults' => 1, 'b_children' => 0, 'b_category' => 'sponsor', 'b_note' => '',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf(false);

    if ($form === 'one') {
        $old = array_merge($old, [
            'name'     => trim(preg_replace('/\s+/u', ' ', (string) ($_POST['name'] ?? '')) ?? ''),
            'phone'    => trim((string) ($_POST['phone'] ?? '')),
            'email'    => mb_strtolower(trim((string) ($_POST['email'] ?? ''))),
            'adults'   => max(0, (int) ($_POST['adults'] ?? 1)),
            'children' => $childOn ? max(0, (int) ($_POST['children'] ?? 0)) : 0,
            'category' => (string) ($_POST['category'] ?? ''),
            'note'     => mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 255),
        ]);
        $phone = $old['phone'] === '' ? '' : normalize_phone($old['phone']);
        $qty = $old['adults'] + $old['children'];
        if (mb_strlen($old['name']) < 2) {
            $errors[] = 'Enter the guest’s name.';
        }
        if ($phone === null) {
            $errors[] = 'Phone number looks wrong (or leave it empty).';
        }
        if ($old['email'] !== '' && !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email looks wrong (or leave it empty).';
        }
        if (!isset(FREE_CATEGORIES[$old['category']])) {
            $errors[] = 'Choose a category.';
        }
        if ($qty < 1 || $qty > 50) {
            $errors[] = 'People on this pass must be 1 to 50.';
        }
        if (!$errors) {
            try {
                $booking = with_capacity_lock(static function () use ($old, $phone, $qty, $admin) {
                    if ($qty > tickets_left()) {
                        return null;
                    }
                    return create_booking([
                        'name' => $old['name'], 'email' => $old['email'], 'phone' => (string) $phone,
                        'quantity' => $qty, 'child_qty' => $old['children'], 'amount_paise' => 0,
                        'source' => 'free', 'payment_method' => 'free', 'status' => 'paid',
                        'created_by' => (int) $admin['id'], 'category' => $old['category'], 'note' => $old['note'] ?: null,
                    ]);
                });
            } catch (CapacityBusy) {
                $booking = false;
            }
            if ($booking === false) {
                $errors[] = 'Very busy right now. Please press Issue again.';
            } elseif ($booking === null) {
                $errors[] = 'Not enough places left (only ' . tickets_left() . '). Raise the capacity in Admin → Event first.';
            } else {
                app_log('info', 'Free ticket issued', ['ref' => $booking['ref'], 'category' => $booking['category'], 'by' => $admin['id']]);
                flash('Free ticket ' . $booking['ref'] . ' issued to ' . $booking['name']
                    . ($booking['email'] !== '' && email_on() ? '. It’s being emailed now.' : '. Open it to share the QR.'));
                header('Location: /admin/free.php?issued=' . (int) $booking['id']);
                header('Content-Length: 0');
                header('Connection: close');
                if ($booking['email'] !== '' || ($booking['phone'] !== '' && whatsapp_on())) {
                    finish_response_then(static fn() => deliver_ticket($booking));
                }
                exit;
            }
        }
    } elseif ($form === 'bulk') {
        $old = array_merge($old, [
            'b_prefix'   => trim(preg_replace('/\s+/u', ' ', (string) ($_POST['b_prefix'] ?? '')) ?? ''),
            'b_count'    => (int) ($_POST['b_count'] ?? 0),
            'b_adults'   => max(0, (int) ($_POST['b_adults'] ?? 1)),
            'b_children' => $childOn ? max(0, (int) ($_POST['b_children'] ?? 0)) : 0,
            'b_category' => (string) ($_POST['b_category'] ?? ''),
            'b_note'     => mb_substr(trim((string) ($_POST['b_note'] ?? '')), 0, 255),
        ]);
        $per = $old['b_adults'] + $old['b_children'];
        if (mb_strlen($old['b_prefix']) < 2 || mb_strlen($old['b_prefix']) > 100) {
            $errors[] = 'Enter a name for the passes, e.g. “Sponsor Coca Cola”.';
        }
        if ($old['b_count'] < 1 || $old['b_count'] > 500) {
            $errors[] = 'Number of passes must be 1 to 500.';
        }
        if ($per < 1 || $per > 50) {
            $errors[] = 'People per pass must be 1 to 50.';
        }
        if (!isset(FREE_CATEGORIES[$old['b_category']])) {
            $errors[] = 'Choose a category.';
        }
        if (!$errors) {
            $batch = 'B' . substr(preg_replace('/[^A-Z0-9]/', '', new_ref()) ?? '', -6);
            try {
                $made = with_capacity_lock(static function () use ($old, $per, $batch, $admin) {
                    $need = $old['b_count'] * $per;
                    if ($need > tickets_left()) {
                        return null;
                    }
                    $n = 0;
                    for ($i = 1; $i <= $old['b_count']; $i++) {
                        create_booking([
                            'name' => $old['b_prefix'] . ' #' . $i, 'email' => '', 'phone' => '',
                            'quantity' => $per, 'child_qty' => $old['b_children'], 'amount_paise' => 0,
                            'source' => 'free', 'payment_method' => 'free', 'status' => 'paid',
                            'created_by' => (int) $admin['id'], 'category' => $old['b_category'],
                            'note' => $old['b_note'] ?: null, 'batch' => $batch,
                        ]);
                        $n++;
                    }
                    return $n;
                });
            } catch (CapacityBusy) {
                $made = false;
            }
            if ($made === false) {
                $errors[] = 'Very busy right now. Please press Create passes again.';
            } elseif ($made === null) {
                $errors[] = 'Not enough places left: these passes need ' . ($old['b_count'] * $per) . ', only ' . tickets_left() . ' left. Raise the capacity in Admin → Event first.';
            } else {
                app_log('info', 'Free passes issued in bulk', ['batch' => $batch, 'count' => $made, 'category' => $old['b_category'], 'by' => $admin['id']]);
                flash("$made free passes created (batch $batch).");
                redirect('/admin/free-print.php?batch=' . $batch);
            }
        }
    }
}

// ---- Summary, batches, list ------------------------------------------------------
$byCat = [];
foreach (q("SELECT category, COUNT(*) AS passes, COALESCE(SUM(quantity),0) AS people, COALESCE(SUM(child_qty),0) AS children,
                   COALESCE(SUM(CASE WHEN checked_in_at IS NOT NULL THEN quantity ELSE 0 END),0) AS entered
              FROM tk_bookings WHERE source = 'free' AND status = 'paid' GROUP BY category")->fetchAll() as $r) {
    $byCat[(string) $r['category']] = $r;
}
$tot = ['passes' => 0, 'people' => 0, 'children' => 0, 'entered' => 0];
foreach ($byCat as $r) {
    foreach ($tot as $k => $_) {
        $tot[$k] += (int) $r[$k];
    }
}
$cancelled = (int) q_val("SELECT COUNT(*) FROM tk_bookings WHERE source = 'free' AND status = 'cancelled'");
$batches = q("SELECT batch, MIN(category) AS category, MIN(created_at) AS created_at, COUNT(*) AS passes,
                     COALESCE(SUM(quantity),0) AS people, SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) AS active,
                     COALESCE(SUM(CASE WHEN checked_in_at IS NOT NULL THEN 1 ELSE 0 END),0) AS entered, MIN(name) AS first_name
                FROM tk_bookings WHERE source = 'free' AND batch IS NOT NULL
               GROUP BY batch ORDER BY MIN(id) DESC LIMIT 50")->fetchAll();

$cat = isset(FREE_CATEGORIES[$_GET['cat'] ?? '']) ? (string) $_GET['cat'] : '';
$qTerm = trim((string) ($_GET['q'] ?? ''));
$where = ["source = 'free'"];
$params = [];
if ($cat !== '') {
    $where[] = 'category = ?';
    $params[] = $cat;
}
if ($qTerm !== '') {
    $where[] = '(ref LIKE ? OR LOWER(name) LIKE ? OR LOWER(email) LIKE ? OR batch = ?)';
    array_push($params, '%' . strtoupper($qTerm) . '%', '%' . mb_strtolower($qTerm) . '%', '%' . mb_strtolower($qTerm) . '%', strtoupper($qTerm));
}
$whereSql = 'WHERE ' . implode(' AND ', $where);
$per = 20;
$total = (int) q_val("SELECT COUNT(*) FROM tk_bookings $whereSql", $params);
$pages = max(1, (int) ceil($total / $per));
$page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$rows = q("SELECT * FROM tk_bookings $whereSql ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params)->fetchAll();
$qs = static fn(array $over = []) => '?' . http_build_query(array_filter(array_merge(
    ['cat' => $cat, 'q' => $qTerm, 'page' => $page], $over
), static fn($v) => $v !== null && $v !== '' && $v !== 1)) . '#list';
$issued = isset($_GET['issued']) ? booking_by_id((int) $_GET['issued']) : null;
if ($issued && $issued['source'] !== 'free') {
    $issued = null;
}

$catOptions = static function (string $selected): string {
    $h = '';
    foreach (FREE_CATEGORIES as $k => $label) {
        $h .= '<option value="' . e($k) . '"' . ($k === $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $h;
};
$countOptions = static function (string $name, int $from, int $to, int $selected): string {
    $h = '<select name="' . e($name) . '">';
    for ($i = $from; $i <= $to; $i++) {
        $h .= '<option value="' . $i . '"' . ($i === $selected ? ' selected' : '') . '>' . $i . '</option>';
    }
    return $h . '</select>';
};

render_header('Free tickets', ['nav' => 'admin', 'body_class' => 'page-admin']);
?>
<main class="wrap admin">
  <div class="admin-head">
    <div>
      <h1>Free tickets</h1>
      <p class="muted">Free passes take a place at the event but are never counted as revenue. Only admins can issue them.</p>
    </div>
    <a class="btn" href="/admin/export.php?kind=free">Export free tickets CSV</a>
  </div>

  <?php if ($issued): ?>
  <section class="card issued-card">
    <p class="eyebrow">Issued · <?= e(FREE_CATEGORIES[$issued['category']] ?? 'Free') ?></p>
    <h2><?= e($issued['name']) ?> · <?= e(people_label(...booking_people($issued))) ?></h2>
    <div class="issued-row">
      <img class="issued-qr" src="/qr.php?t=<?= e($issued['token']) ?>&amp;s=6" alt="QR code for <?= e($issued['ref']) ?>" width="150" height="150">
      <div>
        <p class="mono"><?= e($issued['ref']) ?></p>
        <p class="small muted">Share the ticket link, or let them photograph this QR. It works at the gate like any ticket.</p>
        <div class="row-actions">
          <a class="btn btn-primary" href="/ticket.php?t=<?= e($issued['token']) ?>" target="_blank">Open ticket</a>
          <button class="btn" type="button" data-copy="<?= e(ticket_url($issued)) ?>">Copy ticket link</button>
          <a class="btn" href="/admin/bookings.php?id=<?= (int) $issued['id'] ?>">Details</a>
        </div>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <section class="stats">
    <div class="stat stat-free"><span>Free people</span><strong><?= indian_number($tot['people']) ?></strong><em class="split"><?= e(people_label($tot['people'] - $tot['children'], $tot['children'])) ?></em><em class="muted small"><?= indian_number($tot['passes']) ?> passes<?= $cancelled ? ' · ' . $cancelled . ' cancelled' : '' ?></em></div>
    <div class="stat"><span>Entered</span><strong><?= indian_number($tot['entered']) ?><small> / <?= indian_number($tot['people']) ?></small></strong><div class="bar"><i style="width:<?= $tot['people'] ? round($tot['entered'] / $tot['people'] * 100) : 0 ?>%"></i></div></div>
    <div class="stat"><span>Places left</span><strong><?= indian_number(tickets_left()) ?></strong><em class="muted small">of <?= indian_number(capacity()) ?> capacity, paid and free together</em></div>
  </section>

  <section class="card">
    <h2>By category</h2>
    <table class="table">
      <thead><tr><th>Category</th><th class="num">Passes</th><th class="num">Adults</th><th class="num">Children</th><th class="num">Entered</th></tr></thead>
      <tbody>
      <?php foreach (FREE_CATEGORIES as $k => $label): $r = $byCat[$k] ?? ['passes' => 0, 'people' => 0, 'children' => 0, 'entered' => 0]; ?>
        <tr><td><a href="?cat=<?= e($k) ?>#list"><?= e($label) ?></a></td><td class="num"><?= (int) $r['passes'] ?></td><td class="num"><?= (int) $r['people'] - (int) $r['children'] ?></td><td class="num"><?= (int) $r['children'] ?></td><td class="num"><?= (int) $r['entered'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <?php foreach ($errors as $err): ?><p class="form-error"><?= e($err) ?></p><?php endforeach; ?>

  <section class="grid-2">
    <form method="post" class="card" autocomplete="off">
      <h2>Issue one free ticket</h2>
      <?= csrf_field() ?><input type="hidden" name="form" value="one">
      <label class="field"><span>Name</span><input name="name" value="<?= e($form === 'one' ? $old['name'] : '') ?>" required maxlength="120"></label>
      <div class="grid-2">
        <label class="field"><span>Phone <em>(optional)</em></span><input name="phone" value="<?= e($form === 'one' ? $old['phone'] : '') ?>" inputmode="tel"></label>
        <label class="field"><span>Email <em>(optional, ticket is emailed)</em></span><input name="email" type="email" value="<?= e($form === 'one' ? $old['email'] : '') ?>"></label>
      </div>
      <div class="grid-3">
        <label class="field"><span>Category</span><select name="category"><?= $catOptions($old['category']) ?></select></label>
        <label class="field"><span>Adults</span><?= $countOptions('adults', 0, min(50, $max * 4), $old['adults']) ?></label>
        <?php if ($childOn): ?><label class="field"><span>Children <em>(<?= e($s['child_age_label']) ?>)</em></span><?= $countOptions('children', 0, min(50, $max * 4), $old['children']) ?></label><?php endif; ?>
      </div>
      <label class="field"><span>Note <em>(optional, only admins see it)</em></span><input name="note" value="<?= e($form === 'one' ? $old['note'] : '') ?>" maxlength="255" placeholder="e.g. Coca Cola marketing team"></label>
      <button class="btn btn-primary btn-block">Issue free ticket</button>
    </form>

    <form method="post" class="card" autocomplete="off">
      <h2>Issue passes in bulk</h2>
      <p class="muted small">Creates separate passes, each with its own QR, on one printable sheet. Cut them out and hand them over.</p>
      <?= csrf_field() ?><input type="hidden" name="form" value="bulk">
      <label class="field"><span>Name on the passes</span><input name="b_prefix" value="<?= e($old['b_prefix']) ?>" required maxlength="100" placeholder="e.g. Sponsor Coca Cola"></label>
      <div class="grid-3">
        <label class="field"><span>Category</span><select name="b_category"><?= $catOptions($old['b_category']) ?></select></label>
        <label class="field"><span>Number of passes</span><input name="b_count" type="number" min="1" max="500" value="<?= (int) $old['b_count'] ?>" required></label>
        <label class="field"><span>Adults per pass</span><?= $countOptions('b_adults', 0, 10, $old['b_adults']) ?></label>
        <?php if ($childOn): ?><label class="field"><span>Children per pass</span><?= $countOptions('b_children', 0, 10, $old['b_children']) ?></label><?php endif; ?>
      </div>
      <label class="field"><span>Note <em>(optional)</em></span><input name="b_note" value="<?= e($old['b_note']) ?>" maxlength="255"></label>
      <button class="btn btn-primary btn-block">Create passes</button>
    </form>
  </section>

  <?php if ($batches): ?>
  <section class="card">
    <h2>Bulk batches</h2>
    <table class="table">
      <thead><tr><th>Batch</th><th>Passes for</th><th>Category</th><th class="num">Passes</th><th class="num">Entered</th><th>Created</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($batches as $bt): ?>
        <tr>
          <td class="mono"><?= e($bt['batch']) ?></td>
          <td><?= e(preg_replace('/\s#\d+$/', '', (string) $bt['first_name'])) ?></td>
          <td><?= e(FREE_CATEGORIES[$bt['category']] ?? 'Other') ?></td>
          <td class="num"><?= (int) $bt['active'] ?><?= (int) $bt['active'] < (int) $bt['passes'] ? ' <span class="muted small">(' . ((int) $bt['passes'] - (int) $bt['active']) . ' cancelled)</span>' : '' ?></td>
          <td class="num"><?= (int) $bt['entered'] ?></td>
          <td class="small muted"><?= e(fmt_datetime($bt['created_at'], 'j M, g:i A')) ?></td>
          <td class="small"><a href="/admin/free-print.php?batch=<?= e($bt['batch']) ?>">Print</a> · <a href="/admin/export.php?kind=free&amp;batch=<?= e($bt['batch']) ?>">CSV</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <?php endif; ?>

  <section class="card" id="list">
    <div class="card-head"><h2>All free tickets <span class="muted small"><?= indian_number($total) ?></span></h2></div>
    <form class="filters" method="get" action="#list">
      <input type="search" name="q" value="<?= e($qTerm) ?>" placeholder="Name, email, booking ID or batch">
      <select name="cat"><option value="">All categories</option><?= $catOptions($cat) ?></select>
      <button class="btn btn-primary">Filter</button>
    </form>
    <?php if (!$rows): ?><p class="muted">No free tickets yet.</p><?php else: ?>
    <table class="table">
      <thead><tr><th>Booking</th><th>Name</th><th>Category</th><th>Tickets</th><th>Status</th><th>Entered</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $b): ?>
        <tr>
          <td><a class="mono" href="/admin/bookings.php?id=<?= (int) $b['id'] ?>"><?= e($b['ref']) ?></a></td>
          <td><?= e($b['name']) ?></td>
          <td><?= e(FREE_CATEGORIES[$b['category']] ?? 'Other') ?></td>
          <td class="small"><?= e(people_label(...booking_people($b))) ?></td>
          <td><span class="pill status-<?= e($b['status']) ?>"><?= $b['status'] === 'paid' ? 'active' : e($b['status']) ?></span></td>
          <td class="small"><?= $b['checked_in_at'] ? e(fmt_datetime($b['checked_in_at'], 'j M, g:i A')) : '<span class="muted">Not yet</span>' ?></td>
          <td class="small muted"><?= e($b['note'] ?? '') ?><?= $b['batch'] ? ' <span class="mono">' . e($b['batch']) . '</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?= pager($page, $pages, $total, $per, $qs, []) ?>
    <?php endif; ?>
    <p class="muted small">To cancel a free ticket, open it and press Cancel booking. Its QR then stops working at the gate.</p>
  </section>
</main>
<script>
document.querySelectorAll('[data-copy]').forEach(function (b) {
  b.addEventListener('click', function () {
    navigator.clipboard && navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = 'Copied ✓'; });
  });
});
</script>
<?php render_footer(['nav' => 'admin']);
