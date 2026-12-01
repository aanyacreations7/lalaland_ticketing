<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

/*
 * Email & WhatsApp check: shows the settings the site actually loaded
 * (secrets masked), tests the connection to the mail server, and sends a
 * test email / WhatsApp with a readable transcript of what went wrong.
 */

$admin = require_role('admin');

/** Hide a secret but show whether it's set and roughly what it looks like. */
function mask(string $v): string
{
    $v = trim($v);
    if ($v === '') {
        return '— not set —';
    }
    // Long API keys: show a few characters so you can tell which key it is. Short passwords: length only.
    $shown = strlen($v) >= 24 ? substr($v, 0, 4) . '••••••' . substr($v, -2) : '••••••••';
    return $shown . ' (' . strlen($v) . ' characters)';
}

/** PHPMailer debug transcript with login details and message body removed. */
function clean_transcript(array $lines): string
{
    $out = [];
    $inAuth = false;
    $inData = false;
    foreach ($lines as $l) {
        $l = rtrim($l);
        $isClient = str_starts_with($l, 'CLIENT -> SERVER:');
        $body = trim(substr($l, strpos($l, ':') !== false ? strpos($l, ':') + 1 : 0));
        if ($isClient && preg_match('/^AUTH\s+(\S+)/i', $body, $m)) {
            $out[] = 'CLIENT -> SERVER: AUTH ' . strtoupper($m[1]) . ' [login details hidden]';
            $inAuth = true;
            continue;
        }
        if ($inAuth && $isClient) {
            continue; // base64 username / password
        }
        if ($inAuth && preg_match('/SERVER -> CLIENT: (235|535|5\d\d)/', $l)) {
            $inAuth = false;
        }
        if ($isClient && strtoupper($body) === 'DATA') {
            $out[] = $l;
            $inData = true;
            continue;
        }
        if ($inData) {
            if (preg_match('/SERVER -> CLIENT: 2\d\d|SERVER -> CLIENT: [45]\d\d/', $l) && !str_contains($l, '354')) {
                $out[] = '[message content hidden]';
                $inData = false;
                $out[] = $l;
            }
            continue;
        }
        $out[] = $l;
    }
    return implode("\n", $out);
}

/** Plain-English reason for the most common SMTP failures. */
function explain_mail_error(string $err, string $transcript): string
{
    $t = strtolower($err . ' ' . $transcript);
    return match (true) {
        str_contains($t, 'could not authenticate') || str_contains($t, '535')
            => 'The mail server rejected the username or password. For ZeptoMail the username is emailapikey and the password is the long SMTP password from Agents → SMTP/API → SMTP. Copy it again with no spaces.',
        str_contains($t, 'connection refused') || str_contains($t, 'connection timed out') || str_contains($t, 'could not connect')
            || str_contains($t, 'failed to connect') || str_contains($t, 'network is unreachable')
            => 'The site could not reach the mail server. Check SMTP_HOST matches the server name in ZeptoMail exactly, and that the port and encryption match (587 + tls, or 465 + ssl). If they are right, try the other pair: some hosts block one of the two ports.',
        str_contains($t, 'getaddrinfo') || str_contains($t, 'name or service not known') || str_contains($t, 'php_network_getaddresses')
            => 'The mail server name does not exist. Check SMTP_HOST for typos.',
        str_contains($t, 'ssl') && (str_contains($t, 'wrong version') || str_contains($t, 'handshake') || str_contains($t, 'starttls'))
            => 'Port and encryption are mismatched. Use 587 with tls, or 465 with ssl.',
        str_contains($t, 'sender') || str_contains($t, 'from address') || str_contains($t, 'domain') && str_contains($t, 'verif')
            => 'The mail server refused the From address. MAIL_FROM_EMAIL must be on the domain you verified in ZeptoMail.',
        str_contains($t, 'invalid address')
            => 'An email address in the settings is not valid. Check MAIL_FROM_EMAIL and MAIL_REPLY_TO.',
        default => '',
    };
}

$result = null;   // ['type' => 'email'|'whatsapp', 'ok' => bool, 'message' => string, 'hint' => string, 'transcript' => string]
$port = null;     // ['ok' => bool, 'message' => string]

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf(false);
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'test_email') {
        $to = trim((string) ($_POST['to'] ?? ''));
        $lines = [];
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $result = ['type' => 'email', 'ok' => false, 'message' => 'Enter a valid email address to send the test to.', 'hint' => '', 'transcript' => ''];
        } else {
            try {
                $mail = make_mailer();
                $mail->SMTPDebug = 2;
                $mail->Debugoutput = static function (string $str) use (&$lines): void {
                    foreach (preg_split('/\R/', rtrim($str)) as $l) {
                        $lines[] = $l;
                    }
                };
                $mail->addAddress($to);
                $mail->Subject = 'Test email from ' . settings()['event_name'] . ' tickets';
                $mail->isHTML(true);
                $mail->Body = '<p>This is a test email from your ticketing site.</p><p>If you can read this, ticket emails will be delivered too.</p>';
                $mail->AltBody = "This is a test email from your ticketing site.\nIf you can read this, ticket emails will be delivered too.";
                $mail->send();
                $result = ['type' => 'email', 'ok' => true, 'message' => "Sent to $to. Check the inbox (and spam) in a minute.", 'hint' => '', 'transcript' => clean_transcript($lines)];
                app_log('info', 'Test email sent', ['to' => $to, 'by' => $admin['username']]);
            } catch (Throwable $e) {
                $msg = isset($mail) && $mail->ErrorInfo ? $mail->ErrorInfo : $e->getMessage();
                $transcript = clean_transcript($lines);
                $result = ['type' => 'email', 'ok' => false, 'message' => $msg, 'hint' => explain_mail_error($msg, $transcript), 'transcript' => $transcript];
                app_log('error', 'Test email failed', ['to' => $to, 'error' => $msg]);
            }
        }
    } elseif ($action === 'test_port') {
        $host = trim((string) config('mail.host'));
        $p = (int) config('mail.port', 587);
        $target = (strtolower((string) config('mail.encryption')) === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $p;
        $t = microtime(true);
        $fp = $host === '' ? false : @stream_socket_client($target, $errno, $errstr, 8);
        if ($fp) {
            $greeting = trim((string) fgets($fp, 512));
            fclose($fp);
            $port = ['ok' => true, 'message' => sprintf('Connected to %s port %d in %d ms. Server said: %s', $host, $p, (microtime(true) - $t) * 1000, $greeting ?: '(nothing)')];
        } else {
            $port = ['ok' => false, 'message' => $host === '' ? 'SMTP_HOST is not set.' : sprintf('Could not connect to %s port %d: %s', $host, $p, ($errstr ?? '') ?: 'no response')];
        }
    } elseif ($action === 'test_whatsapp') {
        $phone = normalize_phone((string) ($_POST['phone'] ?? ''));
        if ($phone === null) {
            $result = ['type' => 'whatsapp', 'ok' => false, 'message' => 'Enter a valid mobile number.', 'hint' => '', 'transcript' => ''];
        } else {
            $sample = ['name' => $admin['name'] ?: 'Test', 'phone' => $phone, 'ref' => 'TEST' . date('His'), 'token' => 'test'];
            $status = send_ticket_whatsapp($sample);
            $ok = $status === 'sent';
            $hint = '';
            if ($status === 'skipped') {
                $hint = 'WhatsApp is switched off. Set WHATSAPP_PROVIDER=wati in .env.';
            } elseif (!$ok && str_contains(strtolower($status), 'template')) {
                $hint = 'Check the template name matches WATI exactly and that WATI shows it as Approved.';
            }
            $result = ['type' => 'whatsapp', 'ok' => $ok, 'message' => $ok ? 'Sent to ' . pretty_phone($phone) . '. It may take a minute to arrive.' : $status, 'hint' => $hint, 'transcript' => ''];
        }
    }
}

$envFile = ROOT_DIR . '/.env';
$envFound = is_file($envFile);
$envReadable = $envFound && is_readable($envFile);
$mailOn = (bool) config('mail.enabled', false);
$waProvider = (string) config('whatsapp.provider', 'none');
$recent = q("SELECT ref, name, email, phone, email_status, wa_status, paid_at FROM tk_bookings
             WHERE status = 'paid' ORDER BY paid_at DESC, id DESC LIMIT 8")->fetchAll();

$pageTitle = whatsapp_on() ? 'Email & WhatsApp' : 'Email';
render_header($pageTitle, ['nav' => 'admin', 'body_class' => 'page-admin']);
?>
<main class="wrap admin">
  <h1><?= e($pageTitle) ?></h1>

  <?php if ($result): ?>
  <section class="card delivery-result <?= $result['ok'] ? 'ok' : 'bad' ?>">
    <h2><?= $result['type'] === 'email' ? 'Test email' : 'Test WhatsApp' ?>: <?= $result['ok'] ? 'sent ✓' : 'failed' ?></h2>
    <p><strong><?= e($result['message']) ?></strong></p>
    <?php if ($result['hint']): ?><p class="hint">👉 <?= e($result['hint']) ?></p><?php endif; ?>
    <?php if ($result['transcript']): ?>
      <details<?= $result['ok'] ? '' : ' open' ?>><summary>Conversation with the mail server (passwords hidden)</summary><pre class="transcript"><?= e($result['transcript']) ?></pre></details>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php if ($port): ?>
  <section class="card delivery-result <?= $port['ok'] ? 'ok' : 'bad' ?>">
    <h2>Connection test: <?= $port['ok'] ? 'reachable ✓' : 'failed' ?></h2>
    <p><?= e($port['message']) ?></p>
    <?php if (!$port['ok']): ?><p class="hint">👉 Check SMTP_HOST, and try the other port pair (587 + tls or 465 + ssl).</p><?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="grid-2">
    <div class="card">
      <h2>Email settings the site is using</h2>
      <dl class="kv">
        <dt>.env file</dt><dd><?= $envReadable ? 'found ✓' : ($envFound ? 'found but not readable ✗' : 'not found ✗ (put .env next to index.php)') ?></dd>
        <dt>Email sending</dt><dd><?= $mailOn ? 'ON ✓' : 'OFF ✗ (set MAIL_ENABLED=true)' ?></dd>
        <dt>Server</dt><dd class="mono"><?= e((string) config('mail.host') ?: '— not set —') ?></dd>
        <dt>Port</dt><dd class="mono"><?= (int) config('mail.port', 587) ?> + <?= e(strtolower((string) config('mail.encryption')) === 'ssl' ? 'ssl' : 'tls') ?></dd>
        <dt>Username</dt><dd class="mono"><?= e((string) config('mail.username') ?: '— not set —') ?></dd>
        <dt>Password</dt><dd class="mono"><?= e(mask((string) config('mail.password'))) ?></dd>
        <dt>From</dt><dd class="mono"><?= e(trim(config('mail.from_name') . ' <' . config('mail.from_email') . '>')) ?></dd>
        <dt>Reply-to</dt><dd class="mono"><?= e((string) config('mail.reply_to') ?: '—') ?></dd>
      </dl>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="test_port">
        <button class="btn">Test connection to mail server</button>
      </form>
      <form method="post" class="test-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="test_email">
        <label class="field"><span>Send a test email to</span><input type="email" name="to" required value="<?= e((string) ($_POST['to'] ?? '')) ?>" placeholder="you@example.com"></label>
        <button class="btn btn-primary">Send test email</button>
      </form>
    </div>

    <?php if (whatsapp_on()): ?>
    <div class="card">
      <h2>WhatsApp settings the site is using</h2>
      <dl class="kv">
        <dt>Provider</dt><dd><?= $waProvider === 'none' || $waProvider === '' ? 'OFF (set WHATSAPP_PROVIDER=wati)' : e($waProvider) . ' ✓' ?></dd>
        <dt>Template</dt><dd class="mono"><?= e((string) config('whatsapp.template_name')) ?></dd>
        <?php if ($waProvider === 'wati'): ?>
        <dt>API endpoint</dt><dd class="mono"><?= e((string) config('whatsapp.wati_api_endpoint') ?: '— not set —') ?></dd>
        <dt>Access token</dt><dd class="mono"><?= e(mask(preg_replace('/^Bearer\s+/i', '', (string) config('whatsapp.wati_access_token')) ?? '')) ?></dd>
        <?php endif; ?>
      </dl>
      <form method="post" class="test-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="test_whatsapp">
        <label class="field"><span>Send a test WhatsApp to</span><input type="tel" name="phone" required value="<?= e((string) ($_POST['phone'] ?? '')) ?>" placeholder="98765 43210"></label>
        <button class="btn btn-primary">Send test WhatsApp</button>
      </form>
      <p class="muted small">The test uses your real template with sample values; its ticket link won't open a real ticket.</p>
    </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-head"><h2>Latest paid bookings: delivery status</h2><a href="/admin/bookings.php">All bookings →</a></div>
    <?php if (!$recent): ?>
      <p class="muted">No paid bookings yet.</p>
    <?php else: ?>
    <table class="table">
      <thead><tr><th>Booking</th><th>Name</th><th>Email</th><th>Email status</th><?php if (whatsapp_on()): ?><th>WhatsApp status</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($recent as $r): ?>
        <tr>
          <td class="mono"><a href="/admin/bookings.php?q=<?= e(rawurlencode($r['ref'])) ?>"><?= e($r['ref']) ?></a></td>
          <td><?= e($r['name']) ?></td>
          <td><?= e($r['email'] ?: '—') ?></td>
          <td><?= e($r['email_status'] ?: 'not tried') ?></td>
          <?php if (whatsapp_on()): ?><td><?= e($r['wa_status'] ?: 'not tried') ?></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small">"skipped" means that channel is switched off or the buyer gave no email. To resend one ticket, open the booking and press Resend.</p>
    <?php endif; ?>
  </section>
</main>
<?php render_footer(['nav' => 'admin']);
