<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * Step 1 of a purchase: validate, hold seats, create a pending booking and a
 * Razorpay order. Returns what Checkout.js needs. Nothing here issues a ticket.
 */

require_method('POST');
require_csrf();
session_write_close(); // nothing below writes the session; don't block this buyer's other tabs

$in = json_input();
$s = settings();
$source = ($in['source'] ?? '') === 'gate' ? 'gate' : 'online';

// Honeypot: bots fill every field. Pretend nothing happened.
if (trim((string) ($in['website'] ?? '')) !== '') {
    json_error('Please try again.', 400);
}

// Rate limit per connection per 10 minutes. Gate buyers often share the
// venue Wi-Fi (one IP for everyone), so the gate page gets a much higher limit.
$limit = $source === 'gate'
    ? max(1, (int) config('gate_orders_per_10min', 150))
    : max(1, (int) config('online_orders_per_10min', 10));
$bucket = 'order:' . $source . ':' . client_ip();
if (rate_count($bucket, 600) >= $limit) {
    json_error('Too many attempts from your connection. Please wait a few minutes.', 429);
}
rate_hit($bucket);

$open = $source === 'gate' ? $s['gate_sales_open'] === '1' : $s['sales_open'] === '1';
if (!$open) {
    json_error('Ticket sales are closed right now.', 409);
}

// ---- Validate -----------------------------------------------------------------
$errors = [];
$name = trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')) ?? '');
$email = mb_strtolower(trim((string) ($in['email'] ?? '')));
$phone = normalize_phone((string) ($in['phone'] ?? ''));
// Adults and children. Older clients send only "quantity" (all adults).
$adults = filter_var($in['adults'] ?? ($in['quantity'] ?? null), FILTER_VALIDATE_INT);
$children = child_tickets_on() ? filter_var($in['children'] ?? 0, FILTER_VALIDATE_INT) : 0;
// Group packs (number of packs). Ignored unless that pack is switched on in Admin → Event.
$packs = group_packs();
$g2 = isset($packs[2]) ? filter_var($in['group2'] ?? 0, FILTER_VALIDATE_INT) : 0;
$g4 = isset($packs[4]) ? filter_var($in['group4'] ?? 0, FILTER_VALIDATE_INT) : 0;
$qty = ($adults === false || $children === false || $g2 === false || $g4 === false)
    ? false : $adults + $children + 2 * $g2 + 4 * $g4;
$extra = trim((string) ($in['extra_value'] ?? ''));

if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
    $errors['name'] = 'Please enter your full name.';
}
if ($phone === null) {
    $errors['phone'] = 'Please enter a valid mobile number.';
}
if ($email === '') {
    $errors['email'] = 'Please enter your email.';
} elseif ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)) {
    $errors['email'] = 'Please enter a valid email.';
}
$max = max_per_booking();
if ($qty === false || $adults < 0 || $children < 0 || $g2 < 0 || $g4 < 0 || $qty < 1 || $qty > $max) {
    $errors['quantity'] = "You can book up to $max people at a time (a Group of 4 counts as 4).";
}
if ($source === 'online' && trim($s['extra_field_label']) !== '') {
    if ($s['extra_field_required'] === '1' && $extra === '') {
        $errors['extra_value'] = 'Please fill in ' . $s['extra_field_label'] . '.';
    }
    $extra = mb_substr($extra, 0, 255);
} else {
    $extra = '';
}
if ($source === 'online' && trim($s['terms']) !== '' && empty($in['terms'])) {
    $errors['terms'] = 'Please accept the terms.';
}
if ($errors) {
    json_error(reset($errors), 422, ['fields' => $errors]);
}

// ---- Hold seats + create pending booking (serialised) ---------------------------
$amount = price_paise($source) * (int) $adults + child_price_paise() * (int) $children
    + ($packs[2] ?? 0) * (int) $g2 + ($packs[4] ?? 0) * (int) $g4;
if ($amount < 100 || ($adults > 0 && price_paise($source) < 100)) {
    json_error('Ticket price is not set up yet.', 409);
}

try {
    $booking = with_capacity_lock(static function () use ($name, $email, $phone, $extra, $qty, $children, $g2, $g4, $amount, $source) {
        $left = tickets_left();
        if ($qty > $left) {
            return $left <= 0 ? 'sold_out' : $left;
        }
        return create_booking([
            'name' => $name, 'email' => $email, 'phone' => $phone, 'extra_value' => $extra ?: null,
            'quantity' => $qty, 'child_qty' => (int) $children, 'group2_qty' => (int) $g2, 'group4_qty' => (int) $g4,
            'amount_paise' => $amount, 'source' => $source,
            'payment_method' => 'razorpay', 'status' => 'pending',
        ]);
    });
} catch (CapacityBusy) {
    json_error('Lots of people are booking right now. Please tap Pay again in a few seconds.', 503);
}

if ($booking === 'sold_out') {
    json_error('Sorry, tickets just sold out.', 409, ['sold_out' => true]);
}
if (is_int($booking)) {
    json_error("Only $booking " . ($booking === 1 ? 'ticket is' : 'tickets are') . ' left. Please lower the quantity.', 409);
}

// ---- Razorpay order -----------------------------------------------------------
try {
    $order = rzp_create_order($amount, $booking['ref'], ['booking_ref' => $booking['ref']]);
} catch (RazorpayError $e) {
    // No order was created, so release the held seats immediately
    // (failed bookings without an order id don't count towards capacity).
    q("UPDATE tk_bookings SET status = 'failed' WHERE id = ?", [$booking['id']]);
    if ($e->isAuthFailure()) {
        app_log('error', 'Razorpay rejected the API keys: check RAZORPAY_KEY_ID / RAZORPAY_KEY_SECRET in .env', ['ref' => $booking['ref']]);
        json_error('Online payments are not set up correctly. Please contact the organiser.', 401);
    }
    json_error('Payment service unavailable, please try again.', 500);
}

q('UPDATE tk_bookings SET rzp_order_id = ? WHERE id = ?', [$order['id'], $booking['id']]);

json_out([
    'key_id'      => config('razorpay.key_id'),
    'order_id'    => $order['id'],
    'amount'      => $amount,
    'currency'    => 'INR',
    'name'        => $name,
    'email'       => $email,
    'phone'       => $phone,
    'ref'         => $booking['ref'],
    'event_name'  => $s['event_name'],
    'description' => people_label((int) $adults, (int) $children, (int) $g2, (int) $g4),
    'brand'       => (string) config('organiser_name'),
    'color'       => accent_color(),
]);
