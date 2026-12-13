<?php
    if (!defined('pp_allowed_access')) {
        die('Direct access not allowed');
    }

    require_once __DIR__ . '/vendor-stripe/autoload.php';
    // For stripe_checkout_method_label() / stripe_checkout_method_name(); the webhook
    // endpoint loads only this file, so pull in the gateway's shared helpers.
    require_once __DIR__ . '/stripe-checkout-class.php';

    // Stripe calls this for every Checkout payment, signed with the endpoint's signing
    // secret. The browser return in checkout-ui.php records a payment the customer watched
    // finish; this records the ones where the browser never came back (closed tab, dropped
    // connection, bank app redirect). Both end in pp_set_transaction_byid(), which refuses
    // a second write, so whichever arrives first wins and the other is a no-op.

    function stripe_checkout_webhook_handle($slug) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Allow: POST');
            stripe_checkout_webhook_reply(405, ['error' => 'Method not allowed']);
        }

        $payload = file_get_contents('php://input');
        if (!is_string($payload) || $payload === '') {
            stripe_checkout_webhook_reply(400, ['error' => 'Empty request body']);
        }
        // A real event is a few kilobytes; anything huge is not Stripe.
        if (strlen($payload) > 1048576) {
            stripe_checkout_webhook_reply(413, ['error' => 'Request body too large']);
        }

        $signature = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        if ($signature === '') {
            stripe_checkout_webhook_reply(400, ['error' => 'Missing Stripe-Signature header']);
        }

        $result = stripe_checkout_webhook_process($slug, $payload, $signature);
        stripe_checkout_webhook_reply((int) $result['code'], (array) $result['body']);
    }

    function stripe_checkout_webhook_reply($code, array $body) {
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode($body);
        exit;
    }

    // Everything after the request plumbing, so it can be exercised without a web server.
    // Returns ['code' => int, 'body' => array] instead of replying, and never exits.
    function stripe_checkout_webhook_process($slug, $payload, $signature) {
        $settings = pp_get_plugin_setting($slug, false);
        $secret = is_array($settings) ? trim((string) ($settings['stripe_webhook_secret'] ?? '')) : '';
        if ($secret === '') {
            // Nothing can be trusted without it. 400 stops Stripe retrying for days.
            return ['code' => 400, 'body' => ['error' => 'No webhook secret is saved for this gateway']];
        }

        try {
            $event = \Stripe\Webhook::constructEvent($payload, $signature, $secret, 300);
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            return ['code' => 400, 'body' => ['error' => 'Signature verification failed']];
        } catch (\Stripe\Exception\UnexpectedValueException $e) {
            return ['code' => 400, 'body' => ['error' => 'Invalid event payload']];
        }

        $type = (string) ($event->type ?? '');
        $handledTypes = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];
        if (!in_array($type, $handledTypes, true)) {
            // Acknowledge everything else so Stripe does not resend events we ignore.
            return ['code' => 200, 'body' => ['received' => true, 'ignored' => $type]];
        }

        // Parsed by the SDK against the "object" field, so this is a Checkout Session.
        $session = $event->data->object ?? null;
        if (!is_object($session)) {
            return ['code' => 200, 'body' => ['received' => true, 'ignored' => 'no-session']];
        }

        return stripe_checkout_webhook_complete($slug, $session);
    }

    function stripe_checkout_webhook_complete($slug, $session) {
        // Set by this app when the session was created, so it names the transaction and
        // cannot be pointed at someone else's checkout.
        $paymentId = (string) ($session->client_reference_id ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/i', $paymentId)) {
            return ['code' => 200, 'body' => ['received' => true, 'ignored' => 'not-a-checkout-payment']];
        }

        $transaction = pp_get_transation($paymentId);
        if (($transaction['status'] ?? false) !== true) {
            return ['code' => 200, 'body' => ['received' => true, 'ignored' => 'unknown-payment']];
        }

        $current = (string) ($transaction['response'][0]['transaction_status'] ?? '');
        if (in_array($current, ['completed', 'refunded'], true)) {
            // The normal answer to a second delivery of the same event.
            return ['code' => 200, 'body' => ['received' => true, 'status' => $current]];
        }

        if ((string) ($session->payment_status ?? '') !== 'paid') {
            // Async methods fire "completed" before the money arrives; the
            // async_payment_succeeded event that follows is the one that counts.
            return ['code' => 200, 'body' => ['received' => true, 'status' => 'not-paid']];
        }

        // The same id the browser return stores, so both paths agree on the reference.
        // payment_status is Stripe's own word, covered by the signature we just checked,
        // so this endpoint never needs the secret key and keeps working if that key is
        // rotated or temporarily rejected.
        $intentId = (string) ($session->payment_intent ?? '');
        if (!preg_match('/^pi_[A-Za-z0-9]+$/', $intentId)) {
            return ['code' => 200, 'body' => ['received' => true, 'status' => 'no-payment-intent']];
        }

        // Record under the gateway (or copy) that actually started this checkout, which
        // the session carries in its metadata. Stripe delivers every event to every
        // registered endpoint, so without this a copy's payment could be recorded under
        // whichever copy's endpoint the event happened to reach. The URL $slug still
        // chose the signing secret above, so the signature is already verified; this only
        // decides the name and slug the payment is stored under. Falls back to $slug when
        // the metadata is missing (an older session) or not one of this gateway's copies.
        $recordSlug = $slug;
        $metaSlug = (string) ($session->metadata->pp_gateway_slug ?? '');
        if (preg_match('/^[a-z0-9-]{1,64}$/', $metaSlug) && pp_gateway_code_slug($metaSlug) === 'stripe-checkout') {
            $recordSlug = $metaSlug;
        }

        $pluginInfo = pp_get_plugin_info($recordSlug);
        $paymentMethod = (string) ($pluginInfo['plugin_name'] ?? 'Stripe Checkout');

        // Append the method Stripe actually charged (card brand, UPI, PayPal...). This
        // needs the secret key to expand the charge, which the rest of this endpoint
        // avoids - so it is best-effort: on any failure the gateway name is recorded
        // alone rather than letting the payment go unrecorded.
        $recordSettings = pp_get_plugin_setting($recordSlug, false);
        $secretKey = is_array($recordSettings) ? trim((string) ($recordSettings['stripe_secret_key'] ?? '')) : '';
        if ($secretKey !== '') {
            try {
                \Stripe\Stripe::setApiKey($secretKey);
                $intent = \Stripe\PaymentIntent::retrieve(['id' => $intentId, 'expand' => ['latest_charge']]);
                // charges->data[0] is what the browser-return path reads; latest_charge
                // covers API versions where charges is not returned without expanding.
                $charge = $intent->charges->data[0] ?? ($intent->latest_charge ?? null);
                if (is_object($charge)) {
                    $paymentMethod = stripe_checkout_method_name($paymentMethod, stripe_checkout_method_label($charge->payment_method_details ?? null));
                }
            } catch (\Throwable $e) {
                error_log('Stripe method lookup failed: ' . $e->getMessage());
            }
        }
        // Checkout stores the address the customer actually typed on the hosted page.
        $payer = trim((string) ($session->customer_details->email ?? ''));
        if ($payer === '') {
            $payer = 'Unknown';
        }

        pp_set_transaction_byid($paymentId, $recordSlug, $paymentMethod, $payer, $intentId, 'completed');

        $after = pp_get_transation($paymentId);
        $status = (string) ($after['response'][0]['transaction_status'] ?? '');
        if (in_array($status, ['completed', 'refunded'], true)) {
            return ['code' => 200, 'body' => ['received' => true, 'status' => 'completed']];
        }

        // Still open: the write lost a race or failed, and a retry can still fix it.
        return ['code' => 500, 'body' => ['error' => 'The payment could not be recorded']];
    }
