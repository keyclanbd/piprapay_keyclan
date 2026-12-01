<?php
    require_once __DIR__ . '/../vendor-stripe/autoload.php';

    $transaction_details = pp_get_transation($payment_id);
    $setting = pp_get_settings();
    $faq_list = pp_get_faq();
    $support_links = pp_get_support_links();

    $plugin_slug = 'stripe-checkout';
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

        try {
            $checkout_session = \Stripe\Checkout\Session::create([
                // payment_method_types is left out on purpose: naming methods here replaces
                // the dashboard settings, so ['card'] hid UPI, wallets and everything else
                // the merchant enabled. Without it Checkout offers whatever the dashboard
                // allows for this currency and customer.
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
                'success_url' => getCurrentUrl() . $separator . "status=success&session_id={CHECKOUT_SESSION_ID}",
                'cancel_url' => getCurrentUrl() . $separator . "status=cancel",
            ]);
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

        $stripe_start_error = 'Stripe could not start this payment. Please go back and try another payment method.';
    }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $settings['display_name']?> - <?php echo $setting['response'][0]['site_name']?></title>
    <link rel="icon" type="image/x-icon" href="<?php if(isset($setting['response'][0]['favicon'])){if($setting['response'][0]['favicon'] == "--"){echo 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAoMBgDTD2qgAAAAASUVORK5CYII=';}else{echo $setting['response'][0]['favicon'];};}else{echo 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAoMBgDTD2qgAAAAASUVORK5CYII=';}?>">
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" media="print" onload="this.media='all'"><noscript><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"></noscript>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'"><noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet"></noscript>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.4.1/jquery.min.js"></script>
    <style>
        :root {
            --secondary: #00cec9;
            --success: #00b894;
            --danger: #d63031;
            --warning: #fdcb6e;
            --dark: #2d3436;
            --light: #f5f6fa;
            --gray: #636e72;
            --border: #dfe6e9;
        }
        
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f8f9fa;
            color: var(--dark);
            line-height: 1.6;
        }
        
        .accordion-button:not(.collapsed) {
            color: var(--bs-accordion-active-color);
            background-color: transparent;
            box-shadow: inset 0 calc(-1 * transparent) 0 transparent;
        }
        
        .payment-container {
            max-width: 600px;
            margin: 2rem auto;
            background: white;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            overflow: hidden;
        }
        
        .payment-header {
            display: flex;
            background: var(--light);
            border-radius: 8px;
            padding: 1rem;
            align-items: center;
            margin-top: 1.5rem;
            margin-left: 1.5rem;
            color: <?php echo $setting['response'][0]['global_text_color']?>;
            margin-right: 1.5rem;
            justify-content: space-between;
        }
        
        .payment-logo {
            font-weight: 700;
            font-size: 1.5rem;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }
        
        .payment-logo img {
            height: 30px;
        }
        
        .merchant-info {
            margin-top: 1rem;
            font-size: 0.9rem;
            opacity: 0.9;
        }
        
        .payment-body {
            padding: 1.5rem;
        }
        
        /* Updated Payment Amount Section */
        .payment-amount {
            display: flex;
            background: var(--light);
            border-radius: 8px;
            padding: 1rem;
            margin-bottom: 1.5rem;
            align-items: center;
            position: relative;
        }
        
        .merchant-logo {
            width: 50px;
            height: 50px;
            border-radius: 8px;
            object-fit: cover;
            margin-right: 1rem;
            background: white;
            padding: 5px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05);
        }
        
        .merchant-details {
            flex: 1;
        }
        
        .merchant-name {
            font-weight: 600;
            margin-bottom: 0.25rem;
        }
        
        .amount-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: <?php echo $setting['response'][0]['global_text_color']?>;
        }
        
        .amount-label {
            font-size: 0.8rem;
            color: var(--gray);
        }
        
        .payment-actions {
            display: flex;
            gap: 0.5rem;
            position: absolute;
            right: 1rem;
            bottom: 1rem;
        }
        
        .action-btn {
            width: 30px;
            height: 30px;
            border-radius: 50%;
            background: white;
            border: none;
            color: var(--gray);
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.2s;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05);
        }
        
        .action-btn:hover {
            background: <?php echo $setting['response'][0]['active_tab_color']?>;
            color: <?php echo $setting['response'][0]['active_tab_text_color']?>;
            transform: translateY(-2px);
        }
        
        .action-btn i {
            font-size: 0.8rem;
        }
        
        .method-tabs {
            display: flex;
            border-bottom: 1px solid var(--border);
            margin-bottom: 1rem;
        }
        
        .method-tab {
            padding: 0.75rem 1rem;
            font-weight: 500;
            cursor: pointer;
            border-bottom: 2px solid transparent;
            transition: all 0.2s;
        }
        
        .method-tab.active {
            border-bottom-color: <?php echo $setting['response'][0]['active_tab_color']?>;
            color: <?php echo $setting['response'][0]['active_tab_color']?>;
        }
        
        .method-content {
            display: none;
        }
        
        .method-content.active {
            display: block;
        }
        
        .card-form .form-group {
            margin-bottom: 1rem;
        }
        
        .form-label {
            font-size: 0.85rem;
            font-weight: 500;
            margin-bottom: 0.5rem;
            display: block;
        }
        
        .form-control {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-size: 1rem;
            transition: all 0.2s;
        }
        
        .form-control:focus {
            border-color: <?php echo $setting['response'][0]['global_text_color']?>;
            box-shadow: 0 0 0 3px rgba(108, 92, 231, 0.1);
            outline: none;
        }
        
        .card-icons {
            display: flex;
            gap: 0.5rem;
            margin-top: 0.5rem;
        }
        
        .card-icon {
            width: 40px;
            height: 25px;
            object-fit: contain;
            opacity: 0.3;
            transition: opacity 0.2s;
        }
        
        .card-icon.active {
            opacity: 1;
        }
        
        .row {
            display: flex;
            gap: 1rem;
        }
        
        .col {
            flex: 1;
        }
        
        .btn-pay {
            width: 100%;
            padding: 1rem;
            background: <?php echo $setting['response'][0]['primary_button_color']?>;
            color: <?php echo $setting['response'][0]['button_text_color']?>;
            border: none;
            border-radius: 8px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }
        
        .btn-pay:hover {
            background: <?php echo $setting['response'][0]['button_hover_color']?>;
            color: <?php echo $setting['response'][0]['button_hover_text_color']?>;
            transform: translateY(-1px);
        }
        
        .btn-pay:active {
            transform: translateY(0);
        }
        
        .upi-form {
            text-align: center;
        }
        
        .upi-id {
            background: var(--light);
            border-radius: 8px;
            padding: 1rem;
            font-weight: 500;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }
        
        .qr-code {
            width: 200px;
            height: 200px;
            margin: 1rem auto;
            background: #f0f0f0;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--gray);
        }
        
        .netbanking-form select {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-size: 1rem;
            margin-bottom: 1rem;
        }
        
        .payment-footer {
            padding: 1rem 1.5rem;
            border-top: 1px solid var(--border);
            font-size: 0.8rem;
            color: var(--gray);
            text-align: center;
        }
        
        .secure-badge {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            margin-top: 0.5rem;
        }
        
        .processing {
            display: none;
            text-align: center;
            padding: 2rem;
        }
        
        .spinner {
            width: 40px;
            height: 40px;
            border: 4px solid rgba(0, 0, 0, 0.1);
            border-left-color: <?php echo $setting['response'][0]['global_text_color']?>;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin: 0 auto 1rem;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        @media (max-width: 576px) {
            .payment-container {
                margin: 0;
                border-radius: 0;
                min-height: 100vh;
            }
            
            .payment-amount {
                flex-direction: column;
                align-items: flex-start;
            }
            
            .merchant-logo {
                margin-right: 0;
                margin-bottom: 1rem;
            }
            
            .payment-actions {
                position: static;
                margin-top: 1rem;
                align-self: flex-end;
            }
        }
                
        .custom-contact-grid {
          display: flex;
          flex-wrap: wrap;
          gap: 16px;
        }
        .contact-box {
          flex: 1 1 calc(50% - 8px);
          text-decoration: none;
        }
        .contact-inner {
          display: flex;
          align-items: center;
          padding: 16px;
          background: #f8f9fa;
          border-radius: 12px;
          box-shadow: 0 2px 5px rgba(0,0,0,0.05);
          transition: 0.3s;
        }
        .contact-inner:hover {
          background-color: #e2e6ea;
        }
        .contact-inner img {
          width: 28px;
          height: 28px;
          margin-right: 12px;
        }
        .contact-inner span {
          font-size: 14px;
          color: #212529;
        }
        @media (max-width: 767px) {
          .contact-box {
            flex: 1 1 100%;
          }
        }
        .list-unstyled{
            border: 1px solid #dddddd;
            border-radius: 8px;
            padding: 19px;
        }
        .list-unstyled li{
            height: 40px;
            font-size: 15px;
            align-items: center;
        }
        .list-unstyled li button{
            font-size: 10px;
        }
        
        .bg-primary{
            background-color: <?php echo hexToRgba($setting['response'][0]['global_text_color'], 0.1);?> !important;
        }
        .text-primary{
            color: <?php echo $setting['response'][0]['global_text_color']?> !important;
        }
        
        .btn-primary{
            background-color: <?php echo $setting['response'][0]['primary_button_color'];?> !important;
            border: 1px solid <?php echo $setting['response'][0]['primary_button_color'];?> !important;
            color: <?php echo $setting['response'][0]['button_text_color'];?> !important;
        }
    </style>
</head>
<body>
    <div class="payment-container">
        <div class="payment-header">
            <i class="fas fa-arrow-left" style=" cursor: pointer; " onclick="location.href='<?php echo pp_get_paymentlink($payment_id)?>'"></i>
        </div>
        
        <div class="payment-body">
            <!-- Updated Payment Amount Section -->
            <center><img src="<?php echo pp_get_site_url().'/pp-content/plugins/'.$plugin_info['plugin_dir'].'/'.$plugin_slug.'/assets/icon.png';?>" style=" height: 50px; margin-bottom: 20px; "></center>

            <div class="payment-amount">
                <img src="<?php if(isset($setting['response'][0]['favicon'])){if($setting['response'][0]['favicon'] == "--"){echo 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAoMBgDTD2qgAAAAASUVORK5CYII=';}else{echo $setting['response'][0]['favicon'];};}else{echo 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAoMBgDTD2qgAAAAASUVORK5CYII=';}?>" alt="Merchant Logo" class="merchant-logo">
                <div class="merchant-details">
                    <div class="merchant-name"><?php echo $setting['response'][0]['site_name']?></div>
                    <div class="amount-value"><?php echo number_format($transaction_amount,2).' '.$settings['currency']?></div>
                </div>
            </div>
            
            <div class="payment-form">
                <?php
                    if($stripe_start_error !== ''){
                ?>
                        <div class="alert alert-danger" role="alert">
                          <?= htmlspecialchars($stripe_start_error) ?>
                        </div>
                <?php
                    }elseif(isset($_GET['status'])){
                        if($_GET['status'] == "cancel"){
                   ?>
                            <div class="alert alert-danger" role="alert">
                              Transaction Canceled
                            </div>
                   <?php
                        }else{
                            \Stripe\Stripe::setApiKey($settings['stripe_secret_key']);
                            
                            $session_id = $_GET['session_id'] ?? '';
                            
                            if ($session_id && preg_match('/^cs_(test|live)_[A-Za-z0-9]+$/', $session_id)) {
                                $payment_intent = null;
                                try {
                                    $session = \Stripe\Checkout\Session::retrieve($session_id);
                                    $payment_intent = \Stripe\PaymentIntent::retrieve($session->payment_intent);
                                } catch (\Stripe\Exception\ApiErrorException $e) {
                                    // Key revoked, Stripe unreachable: the webhook still records it.
                                    error_log('Stripe return could not be checked: ' . $e->getMessage());
                                }
                            
                                if ($payment_intent === null) {
                   ?>
                                    <div class="alert alert-warning" role="alert">
                                      We could not confirm this payment with Stripe. Please refresh this page in a moment and do not pay again. If it stays unconfirmed, contact support.
                                    </div>
                   <?php
                                } elseif ((string) ($payment_intent->status ?? '') === 'processing' && (string) ($session->client_reference_id ?? '') === (string) $payment_id) {
                                    // UPI and other bank redirects settle after the customer is sent
                                    // back, so the webhook records them a moment later. Calling this
                                    // a cancellation would invite the customer to pay twice.
                   ?>
                                    <div class="alert alert-info" role="alert">
                                      Your payment is being processed. UPI and other bank payments can take a moment to confirm. Refresh this page shortly. Please do not pay again.
                                    </div>
                   <?php
                                } elseif ($payment_intent->status === 'succeeded' && (string) ($session->client_reference_id ?? '') === (string) $payment_id) {
                                    $charge = $payment_intent->charges->data[0] ?? null;
                        
                                    $trxID = $charge ? $charge->id : $payment_intent->id;
                                    // Checkout keeps the address the customer typed at customer_details;
                                    // customer_email only echoes what the merchant sent, and we send none.
                                    $payerAccount = $charge->billing_details->email ?? ($session->customer_details->email ?? 'Unknown');
                                
                                    $check_transactionid = pp_check_transaction_exits($trxID);
                                    if($check_transactionid['status'] == false){
                                        if(pp_set_transaction_byid($payment_id, $plugin_slug, $plugin_info['plugin_name'], $payerAccount, $trxID, 'completed')){
                                            echo '<script>location.href="'.pp_get_paymentlink($payment_id).'";</script>';
                                        }else{
                                            // The webhook can record the same payment a moment before this page does.
                                            $settled = pp_get_transation($payment_id);
                                            if(in_array($settled['response'][0]['transaction_status'] ?? '', ['completed', 'refunded'], true)){
                                                echo '<script>location.href="'.pp_get_paymentlink($payment_id).'";</script>';
                                            }
                                        }
                                    }else{
                   ?>
                                        <div class="alert alert-danger" role="alert">
                                          Transaction ID already exits
                                        </div>
                   <?php
                                    }
                                } else {
                   ?>
                                    <div class="alert alert-danger" role="alert">
                                      Transaction Canceled
                                    </div>
                   <?php
                                }
                            } else {
                   ?>
                                <div class="alert alert-danger" role="alert">
                                  Transaction Canceled
                                </div>
                   <?php
                            }
                        }
                    }
                ?>
            </div>
        </div>
        
        <div class="payment-footer">
            <div>Your payment is secured with 256-bit encryption</div>
            <div class="secure-badge">
                <span>Powered by <a href="https://piprapay.com/" target="blank" style="color: <?php echo $setting['response'][0]['global_text_color']?>; text-decoration: none"><strong style="cursor: pointer">PipraPay</strong></a></span>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS Bundle with Popper -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>