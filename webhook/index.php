<?php
// Provider callbacks that are not tied to one payment page. Stripe posts a signed event
// here once per Checkout payment; the URL is registered once in the Stripe dashboard, so
// it cannot carry the payment id the way the browser return does.
//
// A gateway is handled by pp-content/plugins/payment-gateway/<slug>/<slug>-webhook.php,
// which defines <slug>_webhook_handle($slug). Anything else 404s.

if (!file_exists(__DIR__ . '/../pp-config.php')) {
    http_response_code(503);
    exit();
}

// Answer 503 until a handler says otherwise. Stripe retries everything that is not 2xx,
// so a crash, a fatal error or a database outage must not look like "delivered" — that is
// how a paid transaction gets dropped.
http_response_code(503);
header('Content-Type: application/json');
header('Cache-Control: no-store');

// The maintenance page is HTML and exits with 200, which Stripe would read as success.
if (file_exists(__DIR__ . '/../maintenance.lock')) {
    echo json_encode(['error' => 'System is under maintenance']);
    exit();
}

include_once(__DIR__ . '/../pp-include/pp-controller.php');

if (!defined('pp_allowed_access')) {
    echo json_encode(['error' => 'Unavailable']);
    exit();
}

function pp_webhook_reply($code, array $body) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit();
}

// The slug also answers as /webhook/?name=<slug>, for hosts without the rewrite.
$slug = isset($_GET['name']) ? trim((string) $_GET['name']) : '';
if (!preg_match('/^[a-z0-9_-]{1,64}$/i', $slug)) {
    pp_webhook_reply(404, ['error' => 'Unknown webhook']);
}

// A copied gateway runs its original's code; the slug still selects its own settings.
$codeSlug = pp_gateway_code_slug($slug);
$handlerFile = __DIR__ . '/../pp-content/plugins/payment-gateway/' . $codeSlug . '/' . $codeSlug . '-webhook.php';

if (!is_file($handlerFile)) {
    pp_webhook_reply(404, ['error' => 'Unknown webhook']);
}

include $handlerFile;

$handler = str_replace('-', '_', $codeSlug) . '_webhook_handle';
if (!function_exists($handler)) {
    pp_webhook_reply(404, ['error' => 'Unknown webhook']);
}

try {
    $handler($slug);
} catch (Throwable $exception) {
    error_log('Gateway webhook failed: ' . $exception->getMessage());
    pp_webhook_reply(500, ['error' => 'Webhook could not be processed']);
}

// Handlers reply and exit. Reaching this line means one returned early, so report a
// failure and let the provider try again.
pp_webhook_reply(500, ['error' => 'Webhook could not be processed']);
