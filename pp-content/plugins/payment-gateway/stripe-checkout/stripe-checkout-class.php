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