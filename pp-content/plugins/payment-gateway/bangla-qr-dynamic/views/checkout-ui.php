<?php

if (!defined('pp_allowed_access')) {
    die('Direct access not allowed');
}

// A copy of this gateway runs this same code under its own slug and settings.
$plugin_slug = pp_current_gateway_slug(BQR_DYNAMIC_SLUG);
$plugin_info = pp_get_plugin_info($plugin_slug);
$settings = pp_get_plugin_setting($plugin_slug);
$settings = is_array($settings) ? $settings : array();
$mobile_instructions = trim((string) ($settings['mobile_instructions'] ?? ''));
$transaction_details = pp_get_transation($payment_id);
$setting = pp_get_settings();

if (isset($_POST['bangla-qr-dynamic-slip'])) {
    header('Content-Type: application/json');
    if (pp_set_transaction_byslip($payment_id, $plugin_slug, $plugin_info['plugin_name'], $_FILES['payment_slip'] ?? null, 'pending')) {
        echo json_encode(array('status' => 'true', 'message' => 'Receipt uploaded'));
    } else {
        echo json_encode(array('status' => 'false', 'message' => 'Failed to upload receipt'));
    }
    exit();
}

if (isset($_POST['bqd-leave'])) {
    // The customer is heading back to pick a gateway. Free the reserved amount
    // now: left open, the cron would fail the whole transaction when the match
    // window ends, and a failed transaction cannot be paid by another gateway.
    header('Content-Type: application/json');
    $current = pp_get_transation($payment_id);
    if (($current['status'] ?? false) === true
        && ($current['response'][0]['transaction_status'] ?? '') === 'initialize') {
        try {
            bangla_qr_dynamic_release_amount(connectDatabase(), $GLOBALS['db_prefix'], (string) $payment_id, 'expired');
        } catch (Throwable $e) {
            error_log('bangla-qr-dynamic leave: ' . $e->getMessage());
        }
    }
    echo json_encode(array('status' => 'true'));
    exit();
}

if (isset($_POST['bangla-qr-dynamic'])) {
    header('Content-Type: application/json');
    // The number of the account the customer paid from: a bKash or Nagad
    // wallet, a bank account, and so on. Spaces and dashes are only formatting.
    $account = preg_replace('/[\s-]+/', '', (string) ($_POST['account'] ?? ''));
    $account = ltrim($account, '+');
    if (!preg_match('/^[0-9]{6,20}$/', $account)) {
        echo json_encode(array('status' => 'false', 'message' => 'Enter the account or wallet number you paid from (digits only).'));
        exit();
    }

    if (($settings['pending_payment'] ?? 'enable') !== 'enable') {
        echo json_encode(array('status' => 'false', 'message' => 'Automatic verification is unavailable. Please upload your payment receipt instead.'));
        exit();
    }

    // There is no transaction ID to record, so the account number doubles as
    // the reference the admin looks the payment up by.
    if (pp_set_transaction_byid($payment_id, $plugin_slug, $plugin_info['plugin_name'], $account, $account, 'pending')) {
        echo json_encode(array('status' => 'true', 'message' => 'Payment submitted for review'));
    } else {
        echo json_encode(array('status' => 'false', 'message' => 'Unable to submit this account number. Please try again.'));
    }
    exit();
}

if (isset($_POST['bqd-status'])) {
    // Kept for a page that was already open when this changed hands. Polling
    // now uses status.php, which cannot answer with HTML.
    header('Content-Type: application/json');
    $current = pp_get_transation($payment_id);
    $state = ($current['status'] ?? false) === true
        ? (string) ($current['response'][0]['transaction_status'] ?? '')
        : '';
    echo json_encode(array('status' => 'true', 'transaction_status' => $state));
    exit();
}

$payment = pp_calculate_gateway_payment_amount($payment_id, $plugin_slug);
$payable = ($payment['status'] ?? false) === true
    ? safeNumber($payment['total'] ?? 0)
    : safeNumber($transaction_details['response'][0]['transaction_amount'] ?? 0);

$currency_code = strtoupper((string) ($payment['currency'] ?? ($settings['currency'] ?? 'BDT')));

// Reserve a payable total that no other live checkout is using. The tag is what
// lets an incoming bank SMS be matched back to this exact transaction.
$qr_minutes = bangla_qr_dynamic_setting_int($settings, 'qr_lifetime_minutes', 3, 1, 30);
$grace_minutes = bangla_qr_dynamic_setting_int($settings, 'match_grace_minutes', 2, 1, 60);
$cooldown_minutes = bangla_qr_dynamic_setting_int($settings, 'reuse_cooldown_minutes', 10, 2, 120);
$claim = bangla_qr_dynamic_claim_amount($payment_id, $payable, $qr_minutes * 60, $grace_minutes * 60, $cooldown_minutes * 60, null, null, $plugin_slug);

$amount_locked = ($claim['ok'] ?? false) === true;
$amount_degraded = ($claim['degraded'] ?? false) === true;
$qr_expires_at = $amount_locked ? (int) $claim['expires_at'] : 0;
// The browser counts down from this, not from an absolute timestamp, so a
// wrong device clock cannot make the window shorter than it really is.
$qr_seconds_left = $amount_locked ? max(0, $qr_expires_at - time()) : 0;
// Automatic confirmation keeps listening after the QR stops being valid, so a
// payment made just before the deadline still confirms itself.
$match_seconds_left = $amount_locked ? max(0, (int) ($claim['match_until'] ?? 0) - time()) : 0;
$claim_error = '';

if ($amount_locked) {
    $payable = safeNumber($claim['payable']);
} elseif ($amount_degraded) {
    // The reservation table is unavailable. The gateway still works, but the
    // payment has to be confirmed by transaction ID like before.
    $payable = $payable;
} else {
    $claim_error = (string) ($claim['error'] ?? 'This payment is not available.');
}

// With a reserved amount the tag must survive, so cents are always shown.
$trim_zero_cents = !$amount_locked
    && strtolower((string) ($settings['trim_zero_cents'] ?? 'disable')) === 'enable';

$built = $claim_error === ''
    ? bangla_qr_dynamic_build_payload($settings, $payable, $trim_zero_cents)
    : array('ok' => false, 'payload' => '', 'error' => $claim_error, 'fields' => array());

$qr_src = '';
$qr_error = '';
// The Bangla QR logo sits over the centre of the code, so the code needs enough
// error correction to read through it. H recovers 30% of the modules; the logo
// covers about 5%.
$qr_level = 'H';
if (($built['ok'] ?? false) === true) {
    try {
        $matrix = BqrQrEncoder::encode(
            $built['payload'],
            $qr_level
        );
        // Two modules of quiet zone: the white frame around it supplies the
        // rest, so the code does not sit in a fat white band.
        $qr_src = bqr_render_data_uri($matrix, (int) ($settings['qr_scale'] ?? 8), 2);
    } catch (Throwable $e) {
        $qr_error = 'The payment QR could not be generated.';
    }
} else {
    $qr_error = (string) ($built['error'] ?? 'The payment QR is not available.');
}

$encoded_amount = $built['ok'] ? (bqr_parse_emv($built['payload'])['fields']['amount'] ?? '') : '';
$display_amount = number_format($payable, 2, '.', '');
$qr_download_name = 'bangla-qr-' . preg_replace('/[^0-9.]/', '', $display_amount) . '.png';
$logo = pp_get_site_url() . '/pp-content/plugins/' . ($plugin_info['plugin_dir'] ?? 'payment-gateway') . '/' . BQR_DYNAMIC_SLUG . '/assets/icon.png';
$status_url = pp_get_site_url() . '/pp-content/plugins/' . ($plugin_info['plugin_dir'] ?? 'payment-gateway') . '/'
    . BQR_DYNAMIC_SLUG . '/status.php?id=' . rawurlencode((string) $payment_id);
$site_name = (string) ($setting['response'][0]['site_name'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars((string) ($settings['display_name'] ?? $plugin_info['plugin_name'])); ?> - <?php echo htmlspecialchars($site_name); ?></title>
<link rel="icon" href="<?php echo isset($setting['response'][0]['favicon']) && $setting['response'][0]['favicon'] !== '--' ? htmlspecialchars($setting['response'][0]['favicon']) : 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAoMBgDTD2qgAAAAASUVORK5CYII='; ?>">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet" media="print" onload="this.media='all'"><noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet"></noscript>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" media="print" onload="this.media='all'"><noscript><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"></noscript>
<style>
:root{--green:#006A4E;--green2:#00805E;--red:#F42A41;--ink:#1A1A1A;--muted:#70757D;--line:#F1F2F5}
*{box-sizing:border-box}
body{margin:0;background:#FAFAFC;color:var(--ink);font-family:Inter,sans-serif}
.page{width:min(620px,calc(100% - 32px));margin:34px auto 48px;background:#fff;border-radius:24px;padding:0 20px 24px;box-shadow:0 14px 40px rgba(26,26,26,.06)}
.top{display:grid;grid-template-columns:88px 1fr 88px;align-items:center;gap:12px;padding:18px 20px 0;margin-bottom:24px}
.top img{height:44px;justify-self:center}
.top .back{justify-self:start}
.back{width:auto;height:auto;padding:0;border:0;background:transparent;color:var(--muted);cursor:pointer;display:flex;align-items:center;gap:7px;font:600 14px Inter,sans-serif}
.back i{font-size:18px}
.card{background:#fff;border:1px solid var(--line);border-radius:24px;box-shadow:0 14px 40px rgba(26,26,26,.06)}
.amount{position:relative;overflow:hidden;padding:20px 30px;background:radial-gradient(circle at 85% 50%,rgba(0,0,0,.08),transparent 45%),linear-gradient(90deg,#006A4E 0%,#00805E 60%,#F42A41 160%);color:#fff;border-radius:16px 16px 0 0;box-shadow:none}
.eyebrow{font-size:13px;font-weight:600;opacity:.85}
.price{font-size:36px;font-weight:800;letter-spacing:-1.5px;margin-top:4px}
.main{padding:30px;border-radius:0 0 16px 16px;border-top:0}
.scan{text-align:center}
.scan h2{font-size:22px;font-weight:700;margin:0 0 10px;letter-spacing:-.3px}
.steps{display:flex;align-items:center;justify-content:center;gap:12px;flex-wrap:wrap;margin:0 0 20px;font-size:15px;color:var(--muted)}
.steps i{font-size:13px;color:var(--ink)}
.qr-frame{position:relative;width:272px;height:272px;margin:0 auto 34px;padding:6px}
/* Four corner brackets, the same frame the manual gateway draws. */
.qr-frame:before{content:'';position:absolute;z-index:2;inset:0;pointer-events:none;background:linear-gradient(var(--green),var(--green)) top left/18px 3px no-repeat,linear-gradient(var(--green),var(--green)) top left/3px 18px no-repeat,linear-gradient(var(--green),var(--green)) top right/18px 3px no-repeat,linear-gradient(var(--green),var(--green)) top right/3px 18px no-repeat,linear-gradient(var(--green),var(--green)) bottom left/18px 3px no-repeat,linear-gradient(var(--green),var(--green)) bottom left/3px 18px no-repeat,linear-gradient(var(--green),var(--green)) bottom right/18px 3px no-repeat,linear-gradient(var(--green),var(--green)) bottom right/3px 18px no-repeat}
.qr{position:relative;z-index:1;display:block;width:260px;height:260px;max-width:100%;margin:auto;padding:0;border:0;border-radius:0;box-shadow:none;background:#fff}
.qr-logo{position:absolute;z-index:2;left:50%;top:50%;width:52px;height:auto;transform:translate(-50%,-50%);background:#fff;padding:3px 4px;pointer-events:none}
.qr,.qr-logo{transition:filter .5s ease,opacity .4s ease}
.qr-tick{position:absolute;z-index:4;left:50%;top:50%;width:84px;height:84px;margin:-42px 0 0 -42px;border-radius:50%;background:#1E8E3E;display:flex;align-items:center;justify-content:center;box-shadow:0 8px 24px rgba(30,142,62,.35);opacity:0;transform:scale(.3);pointer-events:none}
.qr-tick svg{width:44px;height:44px}
.qr-tick path{fill:none;stroke:#fff;stroke-width:5;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:40;stroke-dashoffset:40}
/* Payment confirmed: the code blurs out and a tick pops in over it. */
.qr-frame.verified .qr{filter:blur(5px);opacity:.55}
.qr-frame.verified .qr-logo,.qr-frame.verified .qr-dl{opacity:0}
.qr-frame.verified .qr-tick{animation:bqd-pop .45s cubic-bezier(.2,1.4,.4,1) .15s forwards}
.qr-frame.verified .qr-tick path{animation:bqd-draw .4s ease-out .5s forwards}
@keyframes bqd-pop{to{opacity:1;transform:scale(1)}}
@keyframes bqd-draw{to{stroke-dashoffset:0}}
.qr-status-label .done{display:none;color:#1E8E3E}
.qr-status.verified .qr-status-label{color:#1E8E3E}
.qr-status.verified .ring{display:none}
.qr-status.verified .done{display:inline}
.qr-status.verified .qr-timer{display:none}
.qr-dl{position:absolute;z-index:3;right:-36px;bottom:-36px;width:34px;height:34px;border-radius:50%;border:1px solid var(--line);background:#fff;color:var(--green);cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 6px 18px rgba(26,26,26,.12)}
.alert{background:#FFF4F5;color:#9B1C2B;border:1px solid #FFD5DA;border-radius:12px;padding:12px 14px;font-size:14px;font-weight:600;margin:14px 0 0}
.verify-tabs{display:flex;gap:8px;margin:26px 0 16px;background:#F6F7F9;padding:5px;border-radius:14px}
.verify-tab{flex:1;border:0;background:transparent;padding:10px;border-radius:10px;font:600 13px Inter,sans-serif;color:var(--muted);cursor:pointer}
.verify-tab.active{background:#fff;color:var(--ink);box-shadow:0 4px 12px rgba(26,26,26,.08)}
.verify-pane{display:none}
.verify-pane.active{display:block}
.field label{display:block;font-size:13px;color:var(--muted);font-weight:600;margin-bottom:8px}
.input{width:100%;padding:13px 14px;border:1px solid var(--line);border-radius:12px;font:500 15px Inter,sans-serif;color:var(--ink);background:#fff}
.input:focus{outline:2px solid rgba(0,106,78,.25);border-color:var(--green)}
.btn-pay{width:100%;margin-top:12px;padding:14px;border:0;border-radius:14px;background:var(--green);color:#fff;font:700 15px Inter,sans-serif;cursor:pointer}
.btn-pay:disabled{opacity:.7;cursor:default}
.field label.upload-box{display:flex;align-items:center;gap:12px;justify-content:space-between;border:1px dashed #C9CDD4;border-radius:14px;padding:14px;cursor:pointer;background:#FCFCFD}
.upload-box.has-file{border-color:var(--green);background:#F3FBF8}
.upload-copy{display:flex;align-items:center;gap:10px;font-size:14px;font-weight:600}
.upload-icon{width:34px;height:34px;border-radius:50%;background:#EAF6F1;color:var(--green);display:flex;align-items:center;justify-content:center}
.upload-title{font-weight:600}
.choose-file{font:700 12px Inter,sans-serif;color:var(--green);border:1px solid rgba(0,106,78,.25);padding:7px 10px;border-radius:9px;white-space:nowrap}
.file-helper,.file-name{display:block;font-size:12px;color:var(--muted);font-weight:500}
.file-name{margin-top:2px}
.slip-input{display:none}
.response,.response-slip{display:block;margin-top:10px;font-size:13px;font-weight:600;color:#9B1C2B}
.footer{text-align:center;font-size:12px;color:var(--muted);margin-top:22px}
.qr-timer{margin-top:12px;font:600 13px Inter,sans-serif;color:var(--muted);display:inline-flex;gap:7px;align-items:center;background:#F6F7F9;border-radius:999px;padding:7px 13px}
.qr-timer.low{color:#9B1C2B;background:#FFF4F5}
.qr-status{display:flex;flex-direction:column;align-items:center;gap:14px;margin-top:16px}
.qr-status .qr-timer{margin-top:0}
.qr-note{display:flex;align-items:flex-start;gap:10px;width:min(100%,590px);padding:12px 14px;border:1px solid #D8EEE1;border-radius:12px;background:#EEF8F2;color:#265D45;font:500 14px/1.45 Inter,sans-serif;text-align:left}
.qr-note i{flex:0 0 auto;margin-top:2px;color:var(--green)}
.qr-status-label{display:inline-flex;align-items:center;gap:12px;font:700 18px Inter,sans-serif;color:var(--ink);letter-spacing:-.3px}
.ring{width:22px;height:22px;border-radius:50%;border:3px solid transparent;border-top-color:var(--green);border-right-color:var(--green);animation:bqd-spin .9s linear infinite}
@keyframes bqd-spin{to{transform:rotate(360deg)}}
.other-method{text-align:center;font-size:14px;color:var(--ink);margin:18px 0 0}
.other-method a{color:#1A73E8;text-decoration:underline}
.qr-expired{margin-top:14px;display:flex;flex-direction:column;gap:10px;align-items:center;background:#FFF4F5;border:1px solid #FFD5DA;border-radius:14px;padding:18px;font-size:14px;color:#9B1C2B;text-align:center}
/* display:flex above would otherwise beat the hidden attribute. */
.qr-expired[hidden]{display:none}
.qr-expired strong{font-size:15px}
.qr-expired .btn-pay{background:#9B1C2B;margin-top:2px}
@media(max-width:520px){.qr-frame{width:232px;height:232px}.qr{width:220px;height:220px}.qr-logo{width:44px}.steps{font-size:13px;gap:8px}.qr-status-label{font-size:18px}.qr-frame:before{background:linear-gradient(var(--green),var(--green)) top left/15px 3px no-repeat,linear-gradient(var(--green),var(--green)) top left/3px 15px no-repeat,linear-gradient(var(--green),var(--green)) top right/15px 3px no-repeat,linear-gradient(var(--green),var(--green)) top right/3px 15px no-repeat,linear-gradient(var(--green),var(--green)) bottom left/15px 3px no-repeat,linear-gradient(var(--green),var(--green)) bottom left/3px 15px no-repeat,linear-gradient(var(--green),var(--green)) bottom right/15px 3px no-repeat,linear-gradient(var(--green),var(--green)) bottom right/3px 15px no-repeat}.main{padding:22px}}
</style>
</head>
<body>
<main class="page">
  <header class="top">
    <button class="back" type="button" id="bqd-back" aria-label="Back"><i class="fa-solid fa-arrow-left"></i><span>Back</span></button>
    <img src="<?php echo htmlspecialchars($logo); ?>" alt="Bangla QR">
    <span aria-hidden="true"></span>
  </header>

  <section class="card amount">
    <div class="eyebrow">Amount to Pay</div>
    <div class="price"><?php echo htmlspecialchars($display_amount . ' ' . $currency_code); ?></div>
  </section>

  <section class="card main">
    <div class="scan">
      <?php if ($qr_src !== ''): ?>
        <div id="bqd-scan-title">
          <div class="steps"><span>Open App</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Scan QR</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Confirm</span></div>
        </div>
        <div class="qr-frame" id="bqd-qr-wrap">
          <img class="qr" id="bqd-qr-img" src="<?php echo $qr_src; ?>" alt="Payment QR code" data-download="<?php echo htmlspecialchars($qr_download_name); ?>">
          <img class="qr-logo" src="<?php echo htmlspecialchars($logo); ?>" alt="" aria-hidden="true">
          <div class="qr-tick" aria-hidden="true"><svg viewBox="0 0 44 44"><path d="M12 23l7 7 14-15"/></svg></div>
          <button type="button" class="qr-dl" id="bqd-qr-dl" aria-label="Download QR code" title="Download QR"><i class="fa-solid fa-download"></i></button>
        </div>
        <?php if ($amount_locked): ?>
          <div class="qr-status" id="bqd-status-row">
            <span class="qr-timer" id="bqd-timer"><i class="fa-regular fa-clock" aria-hidden="true"></i> <span>QR expires in</span> <span id="bqd-timer-text">--:--</span></span>
            <span class="qr-status-label" id="bqd-status-label" aria-live="polite"><span id="bqd-status-text">Waiting for payment confirmation</span> <span class="ring" aria-hidden="true"></span><i class="fa-solid fa-circle-check done" aria-hidden="true"></i></span>
            <?php if ($mobile_instructions !== ''): ?>
              <div class="qr-note" role="note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span><?php echo nl2br(htmlspecialchars($mobile_instructions, ENT_QUOTES, 'UTF-8')); ?></span></div>
            <?php endif; ?>
          </div>
          <div class="qr-expired" id="bqd-expired" style="display:none">
            <strong>This QR has expired.</strong>
            <span>Already paid? Enter the account number you paid from, or upload the receipt, below.</span>
            <span class="qr-timer low" id="bqd-grace"><i class="fa-regular fa-clock"></i> Returning to payment methods in <span id="bqd-grace-text">--:--</span></span>
          </div>
        <?php endif; ?>
        <?php if ($encoded_amount !== '' && abs((float) $encoded_amount - (float) $payable) > 0.004): ?>
          <div class="alert">The QR was generated for <?php echo htmlspecialchars($encoded_amount); ?> but the total is <?php echo htmlspecialchars($display_amount); ?>.</div>
        <?php endif; ?>
      <?php else: ?>
        <div class="alert"><?php echo htmlspecialchars($qr_error !== '' ? $qr_error : 'Payment QR is not available right now. Please go back and choose another payment method.'); ?></div>
      <?php endif; ?>
    </div>

    <?php
    // While the QR is live the customer should scan, not type. The manual forms
    // appear only when the window closes, or straight away when there is no QR.
    $manual_hidden = $amount_locked && $qr_src !== '';
    ?>
    <div id="bqd-manual"<?php echo $manual_hidden ? ' style="display:none"' : ''; ?>>
    <div class="verify-tabs" id="bqd-verify-wrap" role="tablist" aria-label="Verification method">
      <button type="button" class="verify-tab active" data-pane="trxid-pane" role="tab" aria-selected="true"><i class="fa-solid fa-wallet"></i> Account Number</button>
      <button type="button" class="verify-tab" data-pane="slip-pane" role="tab" aria-selected="false"><i class="fa-solid fa-cloud-arrow-up"></i> Upload Receipt</button>
    </div>

    <div class="verify-pane active" id="trxid-pane">
      <div class="field">
        <label for="bqd-account">Account / bKash / Nagad / etc. number you paid from</label>
        <input class="input" id="bqd-account" name="bqd-account" placeholder="e.g. 01XXXXXXXXX" inputmode="numeric" autocomplete="off">
      </div>
      <span class="response" id="bqd-response" aria-live="polite"></span>
      <button class="btn-pay" type="button" id="bqd-verify"><i class="fa-solid fa-shield-halved"></i>&nbsp; Verify Payment</button>
    </div>

    <div class="verify-pane" id="slip-pane">
      <div class="field">
        <label class="upload-label" for="bqd-slip" style="color:var(--ink)">Upload payment receipt</label>
        <label class="upload-box" for="bqd-slip" id="bqd-slip-box">
          <span class="upload-copy"><span class="upload-icon"><i class="fa-solid fa-cloud-arrow-up"></i></span><span><span class="upload-title">Choose your receipt</span><span class="file-helper">JPG &bull; PNG &bull; PDF &bull; Max 5MB</span><span class="file-name" aria-live="polite"></span></span></span>
          <span class="choose-file">Browse</span>
        </label>
        <input id="bqd-slip" name="payment_slip" class="slip-input" type="file" accept="image/jpeg,image/png,application/pdf">
      </div>
      <span class="response-slip" id="bqd-slip-response" aria-live="polite"></span>
      <button class="btn-pay" type="button" id="bqd-slip-submit"><i class="fa-solid fa-cloud-arrow-up"></i>&nbsp; Upload Receipt</button>
    </div>
    </div>

    <p class="other-method" id="bqd-other-method">Having trouble with QR payment? <a id="bqd-other-link" href="<?php echo htmlspecialchars(pp_get_paymentlink($payment_id)); ?>">Try another payment method.</a></p>
  </section>

  <footer class="footer">Secure payment verification &middot; Powered by <strong>KeyClan</strong></footer>
</main>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.4.1/jquery.min.js"></script>
<script>
(function () {
    // ppstatus makes the core still route a transaction that already moved to
    // failed back here, so a late receipt or transaction ID can still be taken.
    var endpoint = <?php echo json_encode(pp_get_paymentlink($payment_id) . '?method=' . $plugin_slug . '&ppstatus=1'); ?>;
    var paymentId = <?php echo json_encode((string) $payment_id); ?>;
    var secondsLeft = <?php echo (int) $qr_seconds_left; ?>;
    var matchSeconds = <?php echo (int) $match_seconds_left; ?>;
    var startedAt = Date.now();
    var locked = <?php echo $amount_locked ? 'true' : 'false'; ?>;

    var downloadButton = document.getElementById('bqd-qr-dl');
    if (downloadButton) {
        downloadButton.addEventListener('click', function () {
            var img = document.getElementById('bqd-qr-img');
            if (!img || !img.src) { return; }
            var link = document.createElement('a');
            link.href = img.src;
            link.download = img.getAttribute('data-download') || 'bangla-qr-payment.png';
            document.body.appendChild(link);
            link.click();
            link.remove();
        });
    }

    // ---- Leaving the page ---------------------------------------------------
    // Every way back to the gateway list frees the reserved amount first, so
    // the transaction stays open for whichever gateway the customer picks next.
    var paymentUrl = <?php echo json_encode(pp_get_paymentlink($payment_id)); ?>;
    var leaving = false;
    var submitting = false;
    var leaveWhenIdle = false;

    function leave() {
        if (leaving) { return; }
        leaving = true;
        polling = false;
        $.ajax({ type: 'POST', url: endpoint, data: { 'bqd-leave': 1 }, timeout: 4000 })
            .always(function () { location.href = paymentUrl; });
    }

    $('#bqd-back, #bqd-other-link').on('click', function (event) {
        event.preventDefault();
        leave();
    });

    // A submission that fails after the deadline passed still sends the
    // customer back; one that succeeds moves them on by itself.
    function submitFailed() {
        submitting = false;
        if (leaveWhenIdle) { leave(); }
    }

    $('.verify-tab').on('click', function () {
        var pane = $(this).data('pane');
        $('.verify-tab').removeClass('active').attr('aria-selected', 'false');
        $(this).addClass('active').attr('aria-selected', 'true');
        $('.verify-pane').removeClass('active');
        $('#' + pane).addClass('active');
    });

    var slipInput = document.getElementById('bqd-slip');
    if (slipInput) {
        slipInput.addEventListener('change', function () {
            var file = this.files[0];
            var box = document.getElementById('bqd-slip-box');
            var name = box ? box.querySelector('.file-name') : null;
            if (!file) { return; }
            if (box) { box.classList.add('has-file'); }
            if (name) { name.textContent = file.name; }
        });
    }

    $('#bqd-slip-submit').on('click', function () {
        var button = this;
        var box = $('#bqd-slip-response');
        var file = slipInput ? slipInput.files[0] : null;
        box.text('');
        if (!file) {
            box.text('Please choose your payment receipt first.');
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            box.text('Your receipt must be smaller than 5MB.');
            return;
        }

        var original = button.innerHTML;
        submitting = true;
        button.disabled = true;
        button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>&nbsp; Uploading...';

        var data = new FormData();
        data.append('bangla-qr-dynamic-slip', paymentId);
        data.append('payment_slip', file);

        $.ajax({
            type: 'POST',
            url: endpoint,
            data: data,
            contentType: false,
            processData: false,
            success: function (response) {
                var result = null;
                try { result = JSON.parse(response); } catch (e) { result = null; }
                if (result && result.status === 'true') {
                    location.href = <?php echo json_encode(pp_get_paymentlink($payment_id)); ?>;
                } else {
                    box.text((result && result.message) ? result.message : 'Upload failed.');
                    button.disabled = false;
                    button.innerHTML = original;
                    submitFailed();
                }
            },
            error: function () {
                box.text('Unable to upload the receipt. Please try again.');
                button.disabled = false;
                button.innerHTML = original;
                submitFailed();
            }
        });
    });

    $('#bqd-verify').on('click', function () {
        var button = this;
        var field = $('#bqd-response');
        var account = ($('#bqd-account').val() || '').replace(/[\s-]+/g, '').replace(/^\+/, '');
        field.text('');

        if (!/^[0-9]{6,20}$/.test(account)) {
            field.text('Enter the account or wallet number you paid from (digits only).');
            return;
        }

        var original = button.innerHTML;
        submitting = true;
        button.disabled = true;
        button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>&nbsp; Verifying...';

        $.ajax({
            type: 'POST',
            url: endpoint,
            data: { 'bangla-qr-dynamic': paymentId, account: account },
            success: function (response) {
                var result = null;
                try { result = JSON.parse(response); } catch (e) { result = null; }
                if (result && result.status === 'true') {
                    location.href = <?php echo json_encode(pp_get_paymentlink($payment_id)); ?>;
                    return;
                }
                field.text((result && result.message) ? result.message : 'Request failed.');
                button.disabled = false;
                button.innerHTML = original;
                submitFailed();
            },
            error: function () {
                field.text('Unable to verify the payment. Please try again.');
                button.disabled = false;
                button.innerHTML = original;
                submitFailed();
            }
        });
    });

    // ---- Payment window -----------------------------------------------------
    // The amount is reserved for a short while. Once the QR stops being valid
    // the page says so instead of letting the customer pay a stale code.
    var windowOpen = locked;
    var polling = true;
    var pollCount = 0;
    var timerText = document.getElementById('bqd-timer-text');
    var timerBox = document.getElementById('bqd-timer');
    var expiredBox = document.getElementById('bqd-expired');
    var qrWrap = document.getElementById('bqd-qr-wrap');
    var scanTitle = document.getElementById('bqd-scan-title');
    var statusRow = document.getElementById('bqd-status-row');
    var verifyWrap = document.getElementById('bqd-verify-wrap');
    var manualBox = document.getElementById('bqd-manual');

    function closeWindow() {
        windowOpen = false;
        if (qrWrap) { qrWrap.style.display = 'none'; }
        // The heading and the countdown row describe a QR that is no longer
        // there, so they go with it.
        if (scanTitle) { scanTitle.style.display = 'none'; }
        if (statusRow) { statusRow.style.display = 'none'; }
        if (timerBox) { timerBox.style.display = 'none'; }
        // Now that the QR is gone, offer the two ways to report a payment.
        if (manualBox) { manualBox.style.display = ''; }
        if (expiredBox) { expiredBox.style.display = ''; }
        // Polling continues until the match window ends, so a payment that
        // confirms a little late still settles the page on its own.
    }

    var graceText = document.getElementById('bqd-grace-text');

    function formatLeft(left) {
        var m = Math.floor(left / 60);
        var s = left % 60;
        return m + ':' + (s < 10 ? '0' + s : s);
    }

    // After the QR closes the customer has until the match window ends to
    // report a payment; then the page goes back to the gateway list.
    function graceTick() {
        if (!locked || verified || leaving) { return; }
        var left = matchSeconds - Math.floor((Date.now() - startedAt) / 1000);
        if (left <= 0) {
            if (submitting) { leaveWhenIdle = true; } else { leave(); }
            return;
        }
        if (graceText) { graceText.textContent = formatLeft(left); }
        setTimeout(graceTick, 1000);
    }

    function tick() {
        if (!locked || !windowOpen) { return; }
        // Elapsed time is measured locally; the length of the window comes from
        // the server, so clock drift between the two cannot shorten it.
        var left = secondsLeft - Math.floor((Date.now() - startedAt) / 1000);
        if (left <= 0) {
            closeWindow();
            graceTick();
            return;
        }
        if (timerText) { timerText.textContent = formatLeft(left); }
        if (timerBox && left <= 30) { timerBox.classList.add('low'); }
        setTimeout(tick, 1000);
    }
    tick();

    // ---- Confirmation polling ----------------------------------------------
    // The bank SMS confirms the payment server side; this just notices it.
    // It asks a small endpoint that always answers JSON: the payment page itself
    // replies with HTML for a dozen different reasons, and treating that as
    // "payment finished" sent customers back to the checkout mid-payment.
    var statusUrl = <?php echo json_encode($status_url); ?>;

    var verified = false;

    function showVerified() {
        verified = true;
        // Stop the countdown so it cannot close the window under the tick.
        windowOpen = false;
        if (manualBox) { manualBox.style.display = 'none'; }
        if (expiredBox) { expiredBox.style.display = 'none'; }
        // A late match can land after the QR was hidden; bring it back for this.
        if (qrWrap) { qrWrap.style.display = ''; qrWrap.classList.add('verified'); }
        if (scanTitle) { scanTitle.style.display = ''; }
        if (statusRow) { statusRow.style.display = ''; statusRow.classList.add('verified'); }
        var other = document.getElementById('bqd-other-method');
        if (other) { other.style.display = 'none'; }
        var text = document.getElementById('bqd-status-text');
        if (text) { text.textContent = 'Payment Verified'; }
    }

    function poll() {
        if (!polling) { return; }
        // Stop once the server will no longer match anything to this payment.
        if (Math.floor((Date.now() - startedAt) / 1000) > matchSeconds) {
            polling = false;
            return;
        }
        $.ajax({
            type: 'GET',
            url: statusUrl,
            dataType: 'json',
            cache: false,
            success: function (result) {
                // Only a status the server actually reported moves the customer.
                if (result && result.status === true
                    && result.transaction_status
                    && result.transaction_status !== 'initialize') {
                    polling = false;
                    if (result.transaction_status === 'completed') {
                        showVerified();
                        // Long enough to see the tick, short enough not to wait on it.
                        setTimeout(function () { location.href = paymentUrl; }, 2500);
                    } else {
                        location.href = paymentUrl;
                    }
                    return;
                }
                setTimeout(poll, 5000);
            },
            error: function () {
                // A failed check is not a payment failure: keep waiting.
                setTimeout(poll, 8000);
            }
        });
    }
    if (locked) { setTimeout(poll, 5000); }
})();
</script>
</body>
</html>
