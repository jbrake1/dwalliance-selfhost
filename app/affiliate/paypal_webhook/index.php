<?php
declare(strict_types=1);
// PayPal Payouts webhook (refs #95): PAYMENT.PAYOUTSBATCH.* / PAYMENT.PAYOUTS-ITEM.* events.
// Verifies the PayPal webhook signature via DwPayPal::verifyWebhook() before syncing and always returns a uniform 200.
require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwPayPal.php';
require_once '/var/www/html/lib/DwStore.php';
require_once '/var/www/html/lib/DwAffiliatePayout.php';
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    Dw::jsonOut(405, ['ok' => false, 'error' => 'POST only']);
    exit;
}
$raw = (string)file_get_contents('php://input', false, null, 0, 65536);
$ev = json_decode($raw, true);
if (!is_array($ev) || !preg_match('/^PAYMENT\.PAYOUTS(BATCH|-ITEM)\./', (string)($ev['event_type'] ?? ''))) {
    Dw::jsonOut(200, ['ok' => true]);
    exit;
}
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with((string)$k, 'HTTP_PAYPAL_')) {
        $name = str_replace('_', '-', substr((string)$k, 5));
        $headers[$name] = (string)$v;
    }
}
try {
    $db = Dw::pdo();
    $seller = DwStore::fastPathSeller($db);
    $companyId = (string)($seller['company'] ?? '');
    if ($companyId !== '') {
        DwPayPal::requireConfiguredApi();
        if (DwPayPal::verifyWebhook($companyId, $headers, $raw)) {
            DwAffiliatePayout::onWebhook($db, $ev);
        } else {
            error_log('affiliate payout webhook: unverified signature');
        }
    }
} catch (Throwable $e) {
    error_log('affiliate payout webhook: ' . get_class($e));
}
Dw::jsonOut(200, ['ok' => true]);
