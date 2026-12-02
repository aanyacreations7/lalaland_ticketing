<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

/*
 * Clear test data (admin only): deletes every booking (paid, free, pending,
 * failed, cancelled), the scan history and the rate-limit counters, after
 * saving a backup copy on the server. Event settings, prices, staff logins
 * and .env settings are kept. The admin must type DELETE to confirm.
 */

$admin = require_role('admin');
$errors = [];

$counts = static fn(): array => [
    'bookings' => (int) q_val('SELECT COUNT(*) FROM tk_bookings'),
    'paid'     => (int) q_val("SELECT COUNT(*) FROM tk_bookings WHERE status = 'paid' AND source <> 'free'"),
    'free'     => (int) q_val("SELECT COUNT(*) FROM tk_bookings WHERE status = 'paid' AND source = 'free'"),
    'scans'    => (int) q_val('SELECT COUNT(*) FROM tk_scan_log'),
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf(false);
    if (trim((string) ($_POST['confirm'] ?? '')) !== 'DELETE') {
        $errors[] = 'Type DELETE (in capital letters) to confirm.';
    } else {
        $before = $counts();
        // 1. Backup: every booking and scan, saved on the server (app/ is blocked from the web).
        $dir = APP_DIR . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $file = $dir . '/cleared-' . date('Y-m-d-His') . '.json';
        $backup = json_encode([
            'cleared_at' => now(),
            'cleared_by' => $admin['username'],
            'bookings'   => q('SELECT * FROM tk_bookings ORDER BY id')->fetchAll(),
            'scan_log'   => q('SELECT * FROM tk_scan_log ORDER BY id')->fetchAll(),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($backup === false || @file_put_contents($file, $backup, LOCK_EX) === false) {
            $errors[] = 'Could not save a backup copy on the server, so nothing was deleted. Please try again or contact support.';
        } else {
            // 2. Clear, inside the capacity lock so no sale lands halfway through.
            //    (SQLite: the lock is a transaction already; MySQL: add one.)
            try {
                with_capacity_lock(static function (): void {
                    $mysql = db_driver() !== 'sqlite';
                    if ($mysql) {
                        db()->beginTransaction();
                    }
                    try {
                        db()->exec('DELETE FROM tk_scan_log');
                        db()->exec('DELETE FROM tk_bookings');
                        db()->exec('DELETE FROM tk_attempts');
                        if ($mysql) {
                            db()->commit();
                        }
                    } catch (Throwable $e) {
                        if ($mysql && db()->inTransaction()) {
                            db()->rollBack();
                        }
                        throw $e;
                    }
                });
            } catch (CapacityBusy) {
                $errors[] = 'Very busy right now. Please try again in a moment.';
            }
            if (!$errors) {
                app_log('warning', 'Test data cleared', ['by' => $admin['username'], 'bookings' => $before['bookings'], 'scans' => $before['scans'], 'backup' => basename($file)]);
                flash(sprintf('Cleared %s bookings (%s paid, %s free) and %s scans. A backup was saved on the server as app/data/%s.',
                    indian_number($before['bookings']), indian_number($before['paid']), indian_number($before['free']),
                    indian_number($before['scans']), basename($file)));
                redirect('/admin/');
            }
        }
    }
}

$c = $counts();
render_header('Clear test data', ['nav' => 'admin', 'body_class' => 'page-admin']);
?>
<main class="wrap admin narrow">
  <h1>Clear test data</h1>
  <p class="muted">Use this once you've finished testing, before real sales start.</p>

  <section class="card">
    <div class="grid-2">
      <div>
        <h2>Deleted</h2>
        <ul class="plain-list">
          <li><strong><?= indian_number($c['bookings']) ?></strong> bookings: <?= indian_number($c['paid']) ?> paid, <?= indian_number($c['free']) ?> free, and any pending, failed or cancelled ones</li>
          <li><strong><?= indian_number($c['scans']) ?></strong> gate scans</li>
          <li>"Too many attempts" counters</li>
        </ul>
      </div>
      <div>
        <h2>Kept</h2>
        <ul class="plain-list">
          <li>Event details, date, prices and capacity</li>
          <li>Admin and staff logins</li>
          <li>Razorpay and email settings</li>
        </ul>
      </div>
    </div>
    <p class="hint-box">Tickets and free passes already sent will stop working at the gate. Payments stay in your Razorpay dashboard, so refund test payments there. A backup copy is saved on the server before anything is deleted.</p>
  </section>

  <?php foreach ($errors as $err): ?><p class="form-error"><?= e($err) ?></p><?php endforeach; ?>

  <form method="post" class="card danger-card" autocomplete="off">
    <?= csrf_field() ?>
    <label class="field"><span>Type <strong>DELETE</strong> to confirm</span><input name="confirm" required autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="DELETE"></label>
    <button class="btn btn-danger btn-block"<?= $c['bookings'] === 0 && $c['scans'] === 0 ? ' disabled' : '' ?>>Clear all test data</button>
    <?php if ($c['bookings'] === 0 && $c['scans'] === 0): ?><p class="muted small">There's nothing to clear.</p><?php endif; ?>
    <p class="small"><a href="/admin/export.php">Download a CSV of all bookings first</a> · <a href="/admin/settings.php">Cancel</a></p>
  </form>
</main>
<?php render_footer(['nav' => 'admin']);
