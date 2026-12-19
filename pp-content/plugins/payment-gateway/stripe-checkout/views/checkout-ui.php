<?php
    require_once __DIR__ . '/../vendor-stripe/autoload.php';

    $transaction_details = pp_get_transation($payment_id);
    $setting = pp_get_settings();

    // A copy of this gateway runs this same code under its own slug and settings.
    $plugin_slug = pp_current_gateway_slug('stripe-checkout');
    $plugin_info = pp_get_plugin_info($plugin_slug);
    $settings = pp_get_plugin_setting($plugin_slug);

    $transaction_amount = convertToDefault($transaction_details['response'][0]['transaction_amount'], $transaction_details['response'][0]['transaction_currency'], $settings['currency']);
    $transaction_fee = safeNumber($settings['fixed_charge']) + ($transaction_amount * (safeNumber($settings['percent_charge']) / 100));
    $transaction_amount = $transaction_amount+$transaction_fee;

    // Start the Stripe checkout before any HTML is printed. Printing the page first is what
    // made the branded checkout card sit on screen while checkout.stripe.com loaded, because
    // a client-side redirect cannot replace the page until the next one is ready to paint.
    // With a header redirect the browser goes straight to Stripe and nothing flashes.
    $stripe_checkout_url = '';
    $stripe_start_error = '';

    if (!isset($_GET['status'])) {
        \Stripe\Stripe::setApiKey($settings['stripe_secret_key']);

        $separator = (strpos(getCurrentUrl(), '?') !== false) ? '&' : '?';

        // The payable currency: the gateway's own currency, or the transaction's when it is
        // accepted directly. It is already converted above when the gateway allows conversion.
        $payable_currency = pp_normalize_currency_code($settings['currency'] ?? '');
        if ($payable_currency === '') {
            $payable_currency = pp_normalize_currency_code($transaction_details['response'][0]['transaction_currency'] ?? '');
        }
        $amount_in_minor = (int) round($transaction_amount * stripe_checkout_minor_units($payable_currency));

        // One gateway (or copy) can be locked to a single Stripe method, so a "UPI" tile
        // opens Checkout straight into UPI. Empty means "let Stripe decide": the field is
        // left out so Checkout offers whatever the dashboard allows for this currency.
        $configured_method = (string) ($settings['stripe_method'] ?? '');
        $configured_method = preg_match('/^[a-z_]{1,32}$/', $configured_method) ? $configured_method : '';

        // Pre-fill the email Stripe always asks for, using the one the merchant sent with
        // the charge. That field can hold a mobile number instead, which Stripe would
        // reject, so only a valid email is passed; otherwise the customer types it.
        $customer_email = trim((string) ($transaction_details['response'][0]['c_email_mobile'] ?? ''));
        $customer_email = filter_var($customer_email, FILTER_VALIDATE_EMAIL) ? $customer_email : '';

        try {
            $session_params = [
                // When no method is configured, payment_method_types is left out on purpose:
                // naming methods here replaces the dashboard settings, so ['card'] would hide
                // UPI, wallets and everything else the merchant enabled. Without it Checkout
                // offers whatever the dashboard allows for this currency and customer.
                'line_items' => [[
                    'price_data' => [
                        'currency' => strtolower($payable_currency),
                        'unit_amount' => $amount_in_minor,
                        'product_data' => [
                            'name' => 'Product',
                        ],
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'client_reference_id' => $payment_id,
                // Which gateway (or copy) started this, so the webhook records the payment
                // under the right tile even when its event reaches another copy's endpoint.
                'metadata' => ['pp_gateway_slug' => $plugin_slug],
                'success_url' => getCurrentUrl() . $separator . "status=success&session_id={CHECKOUT_SESSION_ID}",
                // Back out of Stripe lands the customer straight on the PipraPay payment
                // page, with every method shown, so someone who opened Card but wants
                // another method just picks it - no interim "cancelled" card to click
                // through. Falls back to this URL's cancel card if the link is unavailable.
                'cancel_url' => (pp_get_paymentlink($payment_id) ?: getCurrentUrl() . $separator . "status=cancel"),
            ];
            if ($configured_method !== '') {
                $session_params['payment_method_types'] = [$configured_method];
            }
            if ($customer_email !== '') {
                $session_params['customer_email'] = $customer_email;
            }

            $checkout_session = \Stripe\Checkout\Session::create($session_params);
            $stripe_checkout_url = (string) ($checkout_session->url ?? '');
        } catch (\Stripe\Exception\ApiErrorException $e) {
            // A currency Stripe cannot charge, a wrong key or an outage ends up here.
            error_log('Stripe checkout could not start: ' . $e->getMessage());
        }

        if ($stripe_checkout_url !== '') {
            if (!headers_sent()) {
                // A cached 302 would send a returning customer to an expired Stripe session.
                header('Cache-Control: no-store');
                header('Location: ' . $stripe_checkout_url, true, 302);
            } else {
                // Only if something already printed (a plugin echoing early): a bare page
                // instead of the branded card, so there is still nothing to flash.
                echo '<!DOCTYPE html><meta charset="utf-8"><title>Redirecting</title>'
                    . '<script>location.replace(' . json_encode($stripe_checkout_url) . ')</script>';
            }
            // payment/index.php fires this after the page runs; keep it for anything hooked to it.
            if (function_exists('pp_trigger_hook')) {
                pp_trigger_hook('pp_payment_initialize');
            }
            exit;
        }

        $stripe_start_error = 'Stripe did not accept this payment. Please go back and try another payment method.';
    }

    // ---- The one card this page can show -----------------------------------------
    // Stripe is a redirect gateway, so a customer only lands here when the payment did not
    // start, was cancelled, or is still settling. Anything that succeeds leaves for the
    // receipt straight away, which is why there is no "processing" markup to flash through.
    $retry_url = pp_get_paymentlink($payment_id);
    $amount_text = number_format($transaction_amount, 2) . ' ' . $settings['currency'];

    // ?status[]=x would be an array, and only a plain string means anything here.
    $status_param = (isset($_GET['status']) && is_string($_GET['status'])) ? $_GET['status'] : null;

    $status = [
        'tone'     => 'pending',
        'icon'     => 'fa-circle-info',
        'headline' => 'Payment Status',
        'sub'      => '',
        'action'   => ['label' => 'Back to payment page', 'icon' => 'fa-arrow-left', 'url' => $retry_url],
    ];

    if ($stripe_start_error !== '') {
        $status = [
            'tone'     => 'failed',
            'icon'     => 'fa-triangle-exclamation',
            'headline' => 'Payment Could Not Start',
            'sub'      => $stripe_start_error,
            'action'   => ['label' => 'Back to payment page', 'icon' => 'fa-arrow-left', 'url' => $retry_url],
        ];
    } elseif ($status_param !== null) {
        if ($status_param === 'cancel') {
            $status = [
                'tone'     => 'pending',
                'icon'     => 'fa-ban',
                'headline' => 'Payment Cancelled',
                'sub'      => 'You have not been charged. Go back and choose another payment method.',
                'action'   => ['label' => 'Choose another method', 'icon' => 'fa-rotate-left', 'url' => $retry_url],
            ];
        } else {
            \Stripe\Stripe::setApiKey($settings['stripe_secret_key']);

            $session_id = (isset($_GET['session_id']) && is_string($_GET['session_id'])) ? $_GET['session_id'] : '';
            $session = null;
            $payment_intent = null;

            if ($session_id !== '' && preg_match('/^cs_(test|live)_[A-Za-z0-9]+$/', $session_id)) {
                try {
                    $session = \Stripe\Checkout\Session::retrieve($session_id);
                    $payment_intent = \Stripe\PaymentIntent::retrieve($session->payment_intent);
                } catch (\Stripe\Exception\ApiErrorException $e) {
                    // Key revoked, Stripe unreachable: the webhook still records it.
                    error_log('Stripe return could not be checked: ' . $e->getMessage());
                }
            }

            $is_our_payment = $session && (string) ($session->client_reference_id ?? '') === (string) $payment_id;
            $intent_status = (string) ($payment_intent->status ?? '');

            if ($payment_intent === null) {
                $status = [
                    'tone'     => 'pending',
                    'icon'     => 'fa-circle-question',
                    'headline' => 'Still Confirming',
                    'sub'      => 'We could not confirm this payment with Stripe yet. If money left your account it will be recorded automatically, so please do not pay again.',
                    'action'   => ['label' => 'Check status', 'icon' => 'fa-rotate-right', 'url' => getCurrentUrl()],
                ];
            } elseif ($is_our_payment && $intent_status === 'processing') {
                // UPI and other bank redirects settle after the customer is sent back, so the
                // webhook records them a moment later. Calling this a cancellation would
                // invite the customer to pay twice.
                $status = [
                    'tone'     => 'pending',
                    'icon'     => 'fa-clock',
                    'headline' => 'Payment Processing',
                    'sub'      => 'UPI and other bank payments can take a moment to confirm. Check again shortly, once your bank has approved it.',
                    'action'   => ['label' => 'Check status', 'icon' => 'fa-rotate-right', 'url' => getCurrentUrl()],
                ];
            } elseif ($is_our_payment && $intent_status === 'succeeded') {
                $charge = $payment_intent->charges->data[0] ?? null;

                $trxID = $charge ? $charge->id : $payment_intent->id;
                // Checkout keeps the address the customer typed at customer_details;
                // customer_email only echoes what the merchant sent, and we send none.
                $payerAccount = $charge->billing_details->email ?? ($session->customer_details->email ?? 'Unknown');

                // Record the method Stripe actually charged (card brand, UPI, PayPal...),
                // so the transaction shows it rather than just the gateway name.
                $method_label = $charge ? stripe_checkout_method_label($charge->payment_method_details ?? null) : '';
                $method_name = stripe_checkout_method_name($plugin_info['plugin_name'] ?? 'Stripe Checkout', $method_label);

                $check_transactionid = pp_check_transaction_exits($trxID);
                if (($check_transactionid['status'] ?? false) == false) {
                    pp_set_transaction_byid($payment_id, $plugin_slug, $method_name, $payerAccount, $trxID, 'completed');
                }

                // Recorded by this call or by the webhook a moment earlier: either way the
                // receipt is the right page, and a header redirect leaves nothing to flash.
                $settled = pp_get_transation($payment_id);
                $settled_status = (string) ($settled['response'][0]['transaction_status'] ?? '');
                if (in_array($settled_status, ['completed', 'refunded'], true) && !headers_sent()) {
                    header('Cache-Control: no-store');
                    header('Location: ' . $retry_url, true, 302);
                    exit;
                }

                $status = [
                    'tone'     => 'pending',
                    'icon'     => 'fa-circle-info',
                    'headline' => 'Payment Received',
                    'sub'      => 'Stripe confirmed the payment and it is being recorded. Check again in a moment.',
                    'action'   => ['label' => 'Check status', 'icon' => 'fa-rotate-right', 'url' => getCurrentUrl()],
                ];
            } else {
                $status = [
                    'tone'     => 'failed',
                    'icon'     => 'fa-circle-xmark',
                    'headline' => 'Payment Not Completed',
                    'sub'      => 'This payment was not completed, so you have not been charged. You can go back and try again.',
                    'action'   => ['label' => 'Back to payment page', 'icon' => 'fa-arrow-left', 'url' => $retry_url],
                ];
            }
        }
    }

    $site_name = trim((string) ($setting['response'][0]['site_name'] ?? ''));
    if ($site_name === '') {
        $site_name = 'Payment';
    }
    $favicon = (string) ($setting['response'][0]['favicon'] ?? '');
    $brand_logo = ($favicon !== '' && $favicon !== '--') ? $favicon : '';
    $initial = function_exists('mb_substr')
        ? mb_strtoupper(mb_substr($site_name, 0, 1))
        : strtoupper(substr($site_name, 0, 1));

    // Settings colours go straight into CSS, so anything that is not a hex value is dropped.
    $primary_color = (string) ($setting['response'][0]['primary_button_color'] ?? '');
    if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $primary_color)) {
        $primary_color = '#6C63FF';
    }
    $primary_text_color = (string) ($setting['response'][0]['button_text_color'] ?? '');
    if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $primary_text_color)) {
        $primary_text_color = '#ffffff';
    }

    $tones = [
        'pending' => ['#fff8e6', '#f79009'],
        'failed'  => ['#ffecec', '#f04438'],
        'success' => ['#e8fff3', '#12b76a'],
    ];
    [$tone_bg, $tone_fg] = $tones[$status['tone']] ?? $tones['pending'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars($status['headline'] . ' - ' . $site_name) ?></title>
    <?php if ($brand_logo !== ''): ?><link rel="icon" href="<?= htmlspecialchars($brand_logo) ?>"><?php endif; ?>
    <!-- Icons and the font load without blocking the first paint. -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" media="print" onload="this.media='all'"><noscript><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"></noscript>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet" media="print" onload="this.media='all'"><noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet"></noscript>
    <style>
        *{box-sizing:border-box}
        body{margin:0;font-family:'Inter',system-ui,-apple-system,'Segoe UI',sans-serif;-webkit-font-smoothing:antialiased;background:#f4f7fb;color:#101828;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px}
        .card{width:100%;max-width:520px;background:#fff;border-radius:20px;box-shadow:0 24px 60px rgba(16,24,40,.08);overflow:hidden}
        .head{display:flex;align-items:center;gap:10px;padding:18px 22px;border-bottom:1px solid #edf2f7}
        .brand{width:34px;height:34px;border-radius:8px;object-fit:contain;flex:0 0 auto}
        .brand-initial{width:34px;height:34px;border-radius:8px;flex:0 0 auto;display:flex;align-items:center;justify-content:center;background:#efeeff;color:<?= $primary_color ?>;font-weight:800;font-size:16px}
        .site{margin:0;font-size:15px;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .body{padding:30px 22px 26px}
        .badge{width:74px;height:74px;border-radius:50%;margin:0 auto 18px;display:flex;align-items:center;justify-content:center;font-size:30px;background:<?= $tone_bg ?>;color:<?= $tone_fg ?>}
        h1{margin:0;font-size:25px;font-weight:900;text-align:center;letter-spacing:-.02em}
        .sub{margin:10px 0 22px;text-align:center;color:#667085;font-size:15px;line-height:1.55}
        .rows{border:1px solid #edf2f7;border-radius:14px;background:#fafbff;padding:14px 16px;margin-bottom:22px}
        .row{display:flex;justify-content:space-between;gap:14px;font-size:14px;color:#475467;padding:7px 0}
        .row:first-child{padding-top:0}
        .row:last-child{padding-bottom:0}
        .row strong{color:#101828;font-weight:600;text-align:right}
        .btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:14px 18px;border:0;border-radius:12px;font:inherit;font-size:15px;font-weight:700;text-decoration:none;cursor:pointer;background:<?= $primary_color ?>;color:<?= $primary_text_color ?>}
        .btn:hover{filter:brightness(.94)}
        .btn i{font-size:13px}
        @media (max-width:420px){body{padding:16px}.body{padding:26px 18px 22px}h1{font-size:22px}}
    </style>
</head>
<body>
    <div class="card">
        <div class="head">
            <?php if ($brand_logo !== ''): ?>
            <img class="brand" src="<?= htmlspecialchars($brand_logo) ?>" alt="">
            <?php else: ?>
            <span class="brand-initial"><?= htmlspecialchars($initial) ?></span>
            <?php endif; ?>
            <p class="site"><?= htmlspecialchars($site_name) ?></p>
        </div>

        <div class="body">
            <div class="badge"><i class="fas <?= htmlspecialchars($status['icon']) ?>"></i></div>
            <h1><?= htmlspecialchars($status['headline']) ?></h1>
            <p class="sub"><?= htmlspecialchars($status['sub']) ?></p>

            <div class="rows">
                <div class="row"><span>Amount</span><strong><?= htmlspecialchars($amount_text) ?></strong></div>
                <div class="row"><span>Payment method</span><strong><?= htmlspecialchars((string) ($plugin_info['plugin_name'] ?? 'Stripe Checkout')) ?></strong></div>
            </div>

            <a class="btn" href="<?= htmlspecialchars($status['action']['url']) ?>"><i class="fas <?= htmlspecialchars($status['action']['icon']) ?>"></i><?= htmlspecialchars($status['action']['label']) ?></a>
        </div>
    </div>
</body>
</html>
