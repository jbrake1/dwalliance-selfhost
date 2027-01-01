<?php
declare(strict_types=1);
// Monthly affiliate payout run + status sync (refs #95). CLI only (infra/ is 404 on the web).
//
//   docker exec php-nginx-staging php /var/www/html/infra/affiliates/affiliate_payout_run.php --all [--period=YYYY-MM] [--dry-run]
//   docker exec php-nginx-staging php /var/www/html/infra/affiliates/affiliate_payout_run.php --sync-only
//   ... --brand=<code>         one brand instead of --all
//   ... --as-of="YYYY-MM-DD HH:MM:SS"   sandbox test aid only (a future date is refused unless the PayPal env is sandbox)
//
// Rerunning the same month never pays twice (one batch per brand + month + env). Prints JSON; never prints
// credentials, brand codes or full payout emails. Suggested cron (host, Hawaii time), after go-live:
//   15 8 1 * *  docker exec php-nginx php /var/www/html/infra/affiliates/affiliate_payout_run.php --all
//   45 8 * * *  docker exec php-nginx php /var/www/html/infra/affiliates/affiliate_payout_run.php --sync-only
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwAffiliatePayout.php';
$o = getopt('', ['all', 'brand:', 'period:', 'as-of:', 'dry-run', 'sync-only']);
$db = Dw::pdo();
$out = ['ok' => true, 'ran_at' => date('c'), 'dry_run' => isset($o['dry-run']), 'runs' => []];
if (isset($o['sync-only'])) {
    $out['synced'] = DwAffiliatePayout::syncOpen($db, isset($o['brand']) ? (string)$o['brand'] : null);
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}
if (!isset($o['brand']) && !isset($o['all'])) {
    fwrite(STDERR, "usage: --all | --brand=CODE [--period=YYYY-MM] [--dry-run] | --sync-only\n");
    exit(2);
}
// --all = every brand with a commission or ledger row; none yet is a normal, successful no-op run.
$brands = isset($o['brand']) ? [(string)$o['brand']] : DwAffiliatePayout::brandsWithLedger($db);
$fail = false;
foreach ($brands as $i => $b) {
    $r = DwAffiliatePayout::run($db, (string)$b, ['period' => $o['period'] ?? null, 'as_of' => $o['as-of'] ?? null,
        'dry_run' => isset($o['dry-run']), 'by' => 'cron', 'via' => 'cli']);
    $fail = $fail || empty($r['ok']);
    $out['runs'][] = ['brand' => 'brand#' . ($i + 1)] + $r;   // brand codes stay out of logs
}
$out['synced'] = isset($o['dry-run']) ? [] : DwAffiliatePayout::syncOpen($db);
$out['ok'] = !$fail;
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
exit($fail ? 1 : 0);
