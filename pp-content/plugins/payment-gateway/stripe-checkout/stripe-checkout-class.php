<?php
$plugin_meta = [
    'Plugin Name'       => 'Stripe Checkout',
    'Description'       => 'Accept Stripe Checkout payments directly from customers. Perfect for freelancers and small businesses.',
    'Version'           => '1.0.0',
    'Author'            => 'PipraPay',
    'Author URI'        => 'https://piprapay.com/',
    'License'           => 'GPL-2.0+',
    'License URI'       => 'http://www.gnu.org/licenses/gpl-2.0.txt',
    'Requires at least' => '1.0.0',
    'Plugin URI'        => '',
    'Text Domain'       => '',
    'Domain Path'       => '',
    'Requires PHP'      => ''
];

// This gateway reads its settings through pp_current_gateway_slug(), so the admin can
// make copies of it. Each copy is one Stripe method shown as its own checkout entry
// (a "UPI" tile, a "Cards" tile...), all opening the same Stripe account.
function stripe_checkout_supports_copies() {
    return true;
}

// A human label for the method Stripe actually charged, from a charge's
// payment_method_details (card shows the brand and any wallet). Returns '' when the
// details are missing, so the caller can fall back to the gateway name alone.
if (!function_exists('stripe_checkout_method_label')) {
    function stripe_checkout_method_label($details) {
        if (!is_object($details)) {
            return '';
        }
        $type = (string) ($details->type ?? '');
        if ($type === '') {
            return '';
        }

        if ($type === 'card' && isset($details->card)) {
            $brand = (string) ($details->card->brand ?? '');
            $label = $brand !== '' ? ucfirst(str_replace('_', ' ', $brand)) . ' card' : 'Card';
            $wallet = (string) ($details->card->wallet->type ?? '');
            if ($wallet !== '') {
                $wallets = [
                    'apple_pay'   => 'Apple Pay',
                    'google_pay'  => 'Google Pay',
                    'samsung_pay' => 'Samsung Pay',
                    'link'        => 'Link',
                ];
                $label .= ' · ' . ($wallets[$wallet] ?? ucwords(str_replace('_', ' ', $wallet)));
            }
            return $label;
        }

        $known = [
            'upi'               => 'UPI',
            'paypal'            => 'PayPal',
            'link'              => 'Link',
            'ideal'             => 'iDEAL',
            'bancontact'        => 'Bancontact',
            'blik'              => 'BLIK',
            'p24'               => 'Przelewy24',
            'sepa_debit'        => 'SEPA Direct Debit',
            'klarna'            => 'Klarna',
            'alipay'            => 'Alipay',
            'wechat_pay'        => 'WeChat Pay',
            'cashapp'           => 'Cash App Pay',
            'us_bank_account'   => 'US bank account',
            'affirm'            => 'Affirm',
            'afterpay_clearpay' => 'Afterpay',
        ];
        return $known[$type] ?? ucwords(str_replace('_', ' ', $type));
    }
}

// The gateway name with the charged method appended ("Stripe Checkout — UPI"), unless
// the name already says it (a method-locked "UPI" copy stays "UPI").
if (!function_exists('stripe_checkout_method_name')) {
    function stripe_checkout_method_name($baseName, $methodLabel) {
        $baseName = (string) $baseName;
        $methodLabel = (string) $methodLabel;
        if ($methodLabel === '' || stripos($baseName, $methodLabel) !== false) {
            return $baseName;
        }
        return $baseName . ' — ' . $methodLabel;
    }
}

// Load the admin UI rendering function
function stripe_checkout_admin_page() {
    $viewFile = __DIR__ . '/views/admin-ui.php';

    if (file_exists($viewFile)) {
        include $viewFile;
    } else {
        echo "<div class='alert alert-warning'>Admin UI not found.</div>";
    }
}

// Load the checkout UI rendering function
function stripe_checkout_checkout_page($payment_id) {
    $viewFile = __DIR__ . '/views/checkout-ui.php';

    if (file_exists($viewFile)) {
        include $viewFile;
    } else {
        echo "<div class='alert alert-warning'>Checkout UI not found.</div>";
    }
}

// Stripe takes the amount in the currency's smallest unit, which is not cents everywhere:
// these currencies have no minor unit, and a few have three decimal places. A flat *100
// would overcharge a JPY payment by 100x.
function stripe_checkout_minor_units($currency) {
    $currency = strtoupper(trim((string) $currency));

    $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    if (in_array($currency, $zeroDecimal, true)) {
        return 1;
    }

    $threeDecimal = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];
    if (in_array($currency, $threeDecimal, true)) {
        return 1000;
    }

    return 100;
}