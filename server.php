<?php

// ToggleWear Mini: a small storefront that shows how to use LaunchDarkly
// feature flags and targeting from PHP (this file) and from JavaScript
// in the browser (public/js/app.js).
//
// What to look for in this file:
//   1. Connecting to LaunchDarkly      -> "Connect to LaunchDarkly" below
//   2. Building a context              -> buildContext()
//   3. Evaluating a flag for a context -> getProducts()
//   4. Sending a custom event          -> addToCart()
//
// PHP runs this whole file again for every request. Run it with:
//   php -S 0.0.0.0:3000 server.php

require __DIR__ . '/vendor/autoload.php';

use LaunchDarkly\LDClient;
use LaunchDarkly\LDContext;

// ---------------------------------------------------------------------------
// Sample data
// ---------------------------------------------------------------------------

// The people you can "shop as". Each one becomes a LaunchDarkly context.
// `role` and `tier` are the attributes the targeting rules look at.
//   role: "shopper", "beta" or "developer"
//   tier: "none", "gold" or "platinum"
const SHOPPERS = [
    ['key' => 'guest',          'name' => 'Guest',          'role' => 'shopper',   'tier' => 'none',     'anonymous' => true],
    ['key' => 'alex-rivera',    'name' => 'Alex Rivera',    'role' => 'shopper',   'tier' => 'gold',     'anonymous' => false],
    ['key' => 'diane-whitaker', 'name' => 'Diane Whitaker', 'role' => 'shopper',   'tier' => 'platinum', 'anonymous' => false],
    ['key' => 'megan-caldwell', 'name' => 'Megan Caldwell', 'role' => 'beta',      'tier' => 'none',     'anonymous' => false],
    ['key' => 'chris-donovan',  'name' => 'Chris Donovan',  'role' => 'developer', 'tier' => 'none',     'anonymous' => false],
];

// `price` is in whole US dollars.
// `earlyAccess` means the product is part of the "early access drop".
const PRODUCTS = [
    ['name' => 'ToggleWear Hoodie',  'price' => 68, 'image' => 'hoodie.webp',     'earlyAccess' => true],
    ['name' => 'ToggleWear Tee',     'price' => 34, 'image' => 'tee.webp',        'earlyAccess' => true],
    ['name' => 'Bucket Hat',         'price' => 34, 'image' => 'bucket-hat.webp', 'earlyAccess' => true],
    ['name' => 'Checkerboard Socks', 'price' => 18, 'image' => 'socks.webp',      'earlyAccess' => true],
    ['name' => 'ToggleWear Cap',     'price' => 32, 'image' => 'cap.webp',        'earlyAccess' => false],
    ['name' => 'Enamel Mug Set',     'price' => 28, 'image' => 'mugs.webp',       'earlyAccess' => false],
    ['name' => 'Sticker Pack',       'price' => 12, 'image' => 'stickers.webp',   'earlyAccess' => false],
    ['name' => 'Canvas Tote',        'price' => 24, 'image' => 'tote.webp',       'earlyAccess' => false],
];

// ---------------------------------------------------------------------------
// LaunchDarkly
// ---------------------------------------------------------------------------

// Reads a key. If the key is missing, this answers the request with a
// message, writes it to the terminal too, and stops.
function readKey(string $name): string
{
    // getenv() reads a real environment variable. $_ENV has the values from
    // the .env file. The environment variable wins when both are set.
    $key = getenv($name) ?: ($_ENV[$name] ?? '');
    if ($key === '') {
        $message = "$name is not set. Add it to the .env file, or set it as an environment variable.";
        error_log($message);
        http_response_code(500);
        header('Content-Type: text/plain');
        exit($message);
    }
    return $key;
}

// Read LD_SDK_KEY and LD_CLIENT_KEY from a .env file, if there is one.
Dotenv\Dotenv::createImmutable(__DIR__)->safeLoad();
$sdkKey = readKey('LD_SDK_KEY');
$clientSideId = readKey('LD_CLIENT_KEY');

// Connect to LaunchDarkly. In PHP nothing stays in memory between requests,
// so each request creates its own client. The client does not keep a
// connection open: it asks LaunchDarkly for a flag's rules when you
// evaluate the flag, so every evaluation uses the latest rules.
$client = new LDClient($sdkKey);

// Note: the PHP SDK does not have flag change listeners, because a PHP
// script only lives for one request. The browser listens for changes
// instead (see public/js/app.js).

// A context tells LaunchDarkly who a flag is being evaluated for.
// Targeting rules match on its attributes (here: `role` and `tier`).
// The browser builds the same context in public/js/app.js.
function buildContext(array $shopper): LDContext
{
    return LDContext::builder($shopper['key'])
        ->kind('user')
        ->name($shopper['name'])
        ->anonymous($shopper['anonymous'])
        ->set('role', $shopper['role'])
        ->set('tier', $shopper['tier'])
        ->build();
}

// ---------------------------------------------------------------------------
// Routes
// ---------------------------------------------------------------------------

// GET /api/config
// Gives the browser what it needs to start the JavaScript SDK.
// The client-side ID is safe to share with browsers. The SDK key is not.
function getConfig(string $clientSideId): void
{
    header('Content-Type: application/json');
    echo json_encode(['clientSideId' => $clientSideId, 'shoppers' => SHOPPERS]);
}

// Finds the shopper the browser asked for. Falls back to the guest.
function findShopper(): array
{
    foreach (SHOPPERS as $shopper) {
        if ($shopper['key'] === ($_GET['shopper'] ?? '')) {
            return $shopper;
        }
    }
    return SHOPPERS[0];
}

// GET /api/products?shopper=alex-rivera
// Evaluates the `memberPricing` flag in PHP for the chosen shopper.
function getProducts(LDClient $client): void
{
    $context = buildContext(findShopper());

    // Evaluate the flag. The last argument is the fallback value, used when
    // the flag does not exist or LaunchDarkly cannot be reached.
    //
    // variation() gives only the value. variationDetail() also gives the
    // reason for the value, such as which rule matched.
    $detail = $client->variationDetail('memberPricing', $context, false);
    $memberPricing = $detail->getValue();

    $products = [];
    foreach (PRODUCTS as $product) {
        // Members get 15% off, rounded to the nearest dollar.
        $product['memberPrice'] = $memberPricing ? (int) round($product['price'] * 0.85) : null;
        $products[] = $product;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'memberPricing' => $memberPricing,
        'memberPricingReason' => $detail->getReason(),
        'products' => $products,
    ]);
}

// POST /api/cart?shopper=alex-rivera&product=Bucket%20Hat
// Sends a custom event to LaunchDarkly. Metrics count these events, so
// you can measure what a flag change does to your shoppers.
function addToCart(LDClient $client): void
{
    $context = buildContext(findShopper());
    $product = $_GET['product'] ?? '';

    // "add-to-cart" is the event key. A metric in LaunchDarkly listens for
    // this key. The data is optional and can be any JSON.
    $client->track('add-to-cart', $context, ['product' => $product]);

    // There is no need to call $client->flush() here. The PHP SDK sends its
    // events by itself when the request ends.

    header('Content-Type: application/json');
    echo json_encode(['event' => 'add-to-cart', 'product' => $product]);
}

// Everything that is not an API route is a plain file from the public
// folder. no-cache makes the browser check for a newer file each time, so
// edits show up on reload.
function getFile(string $path): void
{
    $types = [
        'html' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
    ];
    $public = __DIR__ . '/public';
    $file = realpath($public . ($path === '/' ? '/index.html' : $path));

    // Only send files that are inside the public folder.
    if ($file === false || !is_file($file) || !str_starts_with($file, $public . '/')) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'Not found';
        return;
    }

    $extension = pathinfo($file, PATHINFO_EXTENSION);
    header('Content-Type: ' . ($types[$extension] ?? 'application/octet-stream'));
    header('Cache-Control: no-cache');
    readfile($file);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/api/config') {
    getConfig($clientSideId);
} elseif ($path === '/api/products') {
    getProducts($client);
} elseif ($path === '/api/cart' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    addToCart($client);
} else {
    getFile($path);
}
