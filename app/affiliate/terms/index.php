<?php
declare(strict_types=1);
// /affiliate/terms/ — public Affiliate Program Terms (refs #95). Served by the affiliate module (not a /files page):
// nginx reserves /affiliate/ for module PHP. The DW Alliance terms below are for the platform's own program on
// dwalliance.com; another brand's host shows that brand's program terms from its settings. Footer comes from the
// site's root menu.json via menu.js (<p class="links" data-footer-menu>).
require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwAffiliate.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');

$own = true;
$brandTerms = '';
$brandName = '';
try {
    $db = Dw::pdo();
    $brand = DwAffiliate::requestBrand($db);
    $dw = DwAffiliate::requestBrand($db, 'dwalliance.com');
    if ($brand !== null && $dw !== null && $brand !== $dw) {
        $own = false;
        $settings = DwAffiliate::programSettings($db, $brand);
        $brandTerms = (string)($settings['terms'] ?? '');
        $brandName = DwAffiliate::brandDisplayName($db, $brand);
    }
} catch (Throwable $e) {
    $own = true;
}
if (!$own) {
    $t = htmlspecialchars($brandName !== '' ? $brandName : 'Affiliate program', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Affiliate Program Terms — ' . $t . '</title></head><body style="font-family:system-ui,sans-serif;max-width:42rem;margin:0 auto;padding:2.5rem 1.25rem">'
        . '<p><a href="/affiliate/join/">Join as an affiliate</a></p><h1>Affiliate Program Terms</h1><p>' . nl2br(htmlspecialchars($brandTerms, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>'
        . '<p class="links" data-footer-menu></p><script src="/menu.js" defer></script></body></html>';
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Affiliate Program Terms — DW Alliance LLC</title>
  <meta name="description" content="DW Alliance affiliate program terms: 20% lifetime commission on each referred subscription, one-year last-click attribution, monthly PayPal payouts with a $5 minimum.">
  <link rel="canonical" href="https://dwalliance.com/affiliate/terms/">
  <style>
    :root { color-scheme: light; }
    body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; margin: 0; background: #f6f4f0; color: #1c1c1c; }
    main { max-width: 42rem; margin: 0 auto; padding: 2.5rem 1.25rem 4rem; }
    h1 { font-size: 1.75rem; margin: 0 0 .5rem; }
    h2 { font-size: 1.15rem; margin: 1.75rem 0 .75rem; }
    p, li { line-height: 1.5; }
    .intro { color: #444; margin: 0 0 1.25rem; }
    .terms { background: #fff; border: 1px solid #ddd6c8; border-radius: 8px; padding: 1.15rem 1.2rem 1.4rem; margin: 1rem 0 1.5rem; }
    .terms ol { padding-left: 1.25rem; }
    .terms li { margin: 0 0 .55rem; }
    .terms ul { margin: .4rem 0 .6rem; padding-left: 1.2rem; }
    nav.crumb { font-size: .95rem; margin: 0 0 1.25rem; }
    nav.crumb a { color: #173a2a; }
    .updated { font-size: .9rem; color: #555; margin: 0 0 1rem; }
      footer { margin-top: 2rem; padding-top: 1rem; border-top: 1px solid #ddd6c8; font-size: .95rem; }
    footer .links a { color: #173a2a; margin-right: .75rem; }
  </style>
</head>
<body>
  <main>
    <nav class="crumb"><a href="/">Home</a> · <a href="/affiliate/join/">Join as an affiliate</a> · Affiliate Program Terms</nav>
    <h1>Affiliate Program Terms</h1>
    <p class="updated">Last updated 4 December 2026. These terms apply to the DW Alliance LLC affiliate program at dwalliance.com.</p>
    <p class="intro">By joining the program, or by promoting DW Alliance after you join, you agree to these terms. If you do not agree, do not join and do not use a referral link.</p>

    <div class="terms">
      <h2>1. The program</h2>
      <p>DW Alliance LLC (“DW Alliance,” “we,” or “us”) operates an affiliate program. Affiliates may refer clients to paid DW Alliance subscription services and, when the referral qualifies under these terms, earn a commission. DW Alliance builds, maintains and extends the technology that lets clients' AIs build their dream websites. This document is the Affiliate Program Terms for that program.</p>

      <h2>2. Eligibility</h2>
      <p>The program is open only to individuals and businesses located in the United States. You must verify your email address to join. Everyone starts as an untrusted affiliate after email verification. To become a trusted affiliate, you must complete an identity check, a review of the channel or channels you will use, and a phone interview, and DW Alliance must approve the change. We may refuse, suspend, or end participation if you do not meet these requirements or if you breach these terms.</p>

      <h2>3. Commission</h2>
      <p>You earn 20% of what the referred client actually pays for subscription services, after any discount, and not including tax or other fees. The commission rate in effect when a client is referred is locked for the life of that client's subscription (lifetime recurring on that subscription). Clients you refer receive 20% off their first year of subscriptions.</p>
      <p>DW Alliance may change the commission rate for new referrals, including to a higher or lower rate. A change applies only to clients referred after the change. Referrals already recorded keep their locked rate.</p>

      <h2>4. Attribution</h2>
      <p>Credit is given on a last-click basis. When a visitor clicks your referral link, that click is recorded and a first-party cookie is set for 365 days. If the visitor becomes a paying referred client within one year (365 days) of their last click on your link, the referral is attributed to you. If the visitor later clicks another affiliate's link, the later click wins. A new click on your own link restarts the one-year window. Tracking uses public share links and a <code>?ref=</code> parameter on DW Alliance pages. Referral codes and links are sent only to your email.</p>

      <h2>5. Payouts</h2>
      <p>Commissions that become payable are paid through PayPal, monthly, with a $5.00 minimum. If your payable balance is below $5.00 at the monthly payout, it is carried forward until the minimum is met. To be paid you must have a PayPal email address and the United States as your country on file in your affiliate account.</p>
      <p>Holding periods run from the date the client pays:</p>
      <ul>
        <li>Trusted affiliates are paid 30 days after the client pays.</li>
        <li>Untrusted affiliates receive 50% of the commission 30 days after the client pays, and the remaining 50% 60 days after the client pays.</li>
      </ul>
      <p>The holding period that applies to a commission is set by your trust level on the day the client pays. Becoming trusted later does not shorten holds on commissions already recorded. If a payout cannot be delivered (for example, PayPal returns it or it is never claimed), the amount goes back into your balance for a later payout.</p>
      <p>You are responsible for maintaining a valid PayPal account that can receive payments in the United States. DW Alliance is not responsible for fees that PayPal may charge you.</p>

      <h2>6. Refunds and reversals</h2>
      <p>If a referred client's payment is refunded, voided, or reversed, including under the 30-day money-back guarantee, the related commission is reversed. Any part of it that has not been paid out is cancelled. Any part that has already been paid out is deducted from your later commissions. If your balance becomes negative, it is carried forward and netted against later commissions; a payout is never made from a negative balance. We may also request repayment.</p>

      <h2>7. Transfers</h2>
      <p>Affiliate rights may be transferred or inherited only when DW Alliance registers and approves the transfer. Commission on invoices paid after an approved transfer goes to the new owner. Commission already recorded stays with the previous owner.</p>

      <h2>8. Taxes</h2>
      <p>You are responsible for any taxes that apply to commissions you receive. DW Alliance may require a Form W-9 (or other tax form we reasonably request) before paying you, and may withhold or pause payment until a complete form is on file, as required by law.</p>

      <h2>9. How you must promote</h2>
      <p>You must follow applicable advertising law, including the Federal Trade Commission's rules on endorsements and testimonials. Disclose clearly, and near the referral link, that you may earn a commission if someone uses your link and pays for a subscription. Do not state or imply that you are employed by DW Alliance, or that we endorse, sponsor, or approve your services, except as these terms allow.</p>
      <p>You must not do any of the following, unless we give you prior written approval for that activity:</p>
      <ul>
        <li>Bid on “DW Alliance,” “dwalliance,” our domain names, trademarks, or any variation or misspelling of them, in paid search or other online advertising. Add those terms to your negative-keyword lists.</li>
        <li>Place your referral link directly in a paid advertisement, use a DW Alliance website as the ad's display URL, or send paid-ad clicks straight to a DW Alliance page (direct linking). Paid ads, if used at all, must first reach a page on a site you control, and must not impersonate DW Alliance or hijack our ads.</li>
        <li>Promote DW Alliance on coupon, deal, discount, cashback, or “get paid to click” sites, or through other incentivized traffic (rewards, cash, discounts, or similar offers meant to induce a signup or purchase). Do not invent discounts or describe the free plan, a standard price, or a free trial as a coupon or exclusive deal we have not published.</li>
        <li>Refer yourself, or a business or site you own or control, or use your own referral link (or a matching payment method or identity) so that you, a relative, or an employee is the paying client.</li>
        <li>Use spam or other unsolicited advertising, including email to people who have not agreed to hear from you, or unauthorized placement of links in forums, groups, or message boards.</li>
        <li>Make false or misleading claims about DW Alliance, our plans, prices, discounts, or features, or use deceptive links, redirects, or impersonation.</li>
        <li>Use cookie stuffing, cookie insertion, hidden iframes, pop-ups that drop a tracking cookie without an actual click, bots, toolbar traffic, or any method that places our referral cookie other than a clear click on your link. Do not mask or hide the referring site.</li>
        <li>Use “DW Alliance,” “dwalliance,” or a confusingly similar word in a domain name, subdomain, or social-media handle. A path on your own domain, such as /dw-alliance-review, is acceptable.</li>
        <li>Operate a sub-affiliate or third-party network, or promote through a browser extension, without our prior written approval.</li>
      </ul>
      <p>We may withhold, reverse, or cancel commissions, and may suspend or end your participation, if we reasonably believe you have broken these rules.</p>

      <h2>10. Changes</h2>
      <p>DW Alliance may change these terms by posting an updated version and giving notice, including by email or a notice on the affiliate pages. The updated terms apply to your later participation. They do not change the locked commission rate on referrals already recorded. If you do not agree to a change, you must stop promoting DW Alliance and may end your participation. Continued use of the program after the effective date of a change is acceptance of the updated terms.</p>

      <h2>11. Questions</h2>
      <p>Questions about these terms: <a href="mailto:support@dwalliance.com">support@dwalliance.com</a>. The public join page is <a href="https://dwalliance.com/affiliate/join/">https://dwalliance.com/affiliate/join/</a>.</p>
    </div>
    <footer>
    <p class="links" data-footer-menu></p>
  </footer>
  </main>
  <script src="/menu.js"></script>
</body>
</html>
