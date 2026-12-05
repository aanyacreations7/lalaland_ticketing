<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

/* CSV of bookings (?kind=paid|free to limit). UTF-8 BOM so Excel shows ₹ and Indian names correctly. */

require_role('admin');

$label = setting('extra_field_label') ?: 'Extra';
$users = [];
foreach (q('SELECT id, name FROM tk_users')->fetchAll() as $u) {
    $users[(int) $u['id']] = $u['name'];
}

$kind = in_array($_GET['kind'] ?? '', ['paid', 'free'], true) ? $_GET['kind'] : '';
$batch = preg_match('/^[A-Z0-9]{4,16}$/', (string) ($_GET['batch'] ?? '')) ? (string) $_GET['batch'] : '';
$filename = preg_replace('/[^A-Za-z0-9]+/', '-', setting('event_name')) . '-' . ($kind === 'free' ? 'free-tickets' : 'bookings')
    . ($batch !== '' ? '-' . $batch : '') . '-' . date('Y-m-d-Hi') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Booking ID', 'Name', 'Phone', 'Email', $label, 'Tickets', 'Adults', 'Children', 'Group of 2', 'Group of 4', 'Amount (₹)', 'Channel', 'Payment method', 'Status',
    'Created', 'Paid', 'Entered at', 'Entered by', 'Sold by', 'Razorpay order', 'Razorpay payment', 'Email status', 'WhatsApp status',
    'Free pass category', 'Note', 'Batch', 'Ticket link'], ',', '"', '');

$where = $kind === 'free' ? "WHERE source = 'free'" : ($kind === 'paid' ? "WHERE source <> 'free'" : '');
$params = [];
if ($batch !== '') {
    $where .= ($where ? ' AND' : 'WHERE') . ' batch = ?';
    $params[] = $batch;
}
$stmt = q("SELECT * FROM tk_bookings $where ORDER BY id", $params);
while ($b = $stmt->fetch()) {
    fputcsv($out, array_map('csv_cell', [
        // "91 98765 43210": the spaces keep Excel from turning it into 9.19877E+11
        $b['ref'], $b['name'], $b['phone'] !== '' ? ltrim(pretty_phone($b['phone']), '+') : '', $b['email'], $b['extra_value'] ?? '', $b['quantity'],
        ...booking_people($b),
        number_format($b['amount_paise'] / 100, 2, '.', ''), $b['source'], $b['payment_method'], $b['status'],
        $b['created_at'], $b['paid_at'] ?? '', $b['checked_in_at'] ?? '',
        $users[(int) $b['checked_in_by']] ?? '', $users[(int) $b['created_by']] ?? '',
        $b['rzp_order_id'] ?? '', $b['rzp_payment_id'] ?? '', $b['email_status'] ?? '', $b['wa_status'] ?? '',
        $b['source'] === 'free' ? (FREE_CATEGORIES[$b['category']] ?? 'Other') : '', $b['note'] ?? '', $b['batch'] ?? '',
        $b['status'] === 'paid' ? ticket_url($b) : '',
    ]), ',', '"', '');
}
fclose($out);
