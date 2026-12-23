<?php
/**
 * Tests for WC_Breeze_Payment_Gateway::webhook_handler().
 *
 * Loads the REAL gateway class and calls the public webhook entry point. The
 * handler reads its body from php://input, so the test swaps in its own "php"
 * stream wrapper for the duration of each call; no production hook is needed.
 * Covers payload validation, the signature gate, and event-type routing.
 *
 * Run: php tests/test-webhook-handler.php
 */

// ─── Stubs/polyfills needed to load the real class standalone ────────────────

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

class WC_Payment_Gateway {
    public $id;
}

function __( $text, $domain = 'default' ) { return $text; }
function absint( $v ) { return abs( (int) $v ); }
function wp_json_encode( $data, $options = 0, $depth = 512 ) {
    return json_encode( $data, $options, $depth );
}

// The real wp_send_json_*() functions terminate the request; the stubs record.
$responses = array();
function wp_send_json_error( $data = null, $status = null ) {
    global $responses;
    $responses[] = array( 'success' => false, 'data' => $data, 'status' => $status );
}
function wp_send_json_success( $data = null, $status = null ) {
    global $responses;
    $responses[] = array( 'success' => true, 'data' => $data, 'status' => $status );
}

$orders = array();
function wc_get_order( $id ) {
    global $orders;
    return isset( $orders[ $id ] ) ? $orders[ $id ] : false;
}
function wc_get_orders( $args ) {
    global $orders;
    $found = array();
    foreach ( $orders as $order ) {
        if ( $order->get_meta( $args['meta_key'] ) === $args['meta_value'] ) {
            $found[] = $order;
        }
    }
    return $found;
}

class MockOrder {
    public $meta           = array();
    public $notes          = array();
    public $status         = 'pending';
    public $transaction_id = '';

    public function get_id() { return 42; }
    public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
    public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
    public function add_order_note( $note ) { $this->notes[] = $note; }
    public function update_status( $status, $note = '' ) { $this->status = $status; }
    public function is_paid() { return in_array( $this->status, array( 'processing', 'completed' ), true ); }
    public function get_transaction_id() { return $this->transaction_id; }
    public function payment_complete( $transaction_id = '' ) {
        $this->transaction_id = $transaction_id;
        $this->status         = 'processing';
    }
    public function save() {}
}

/** Serves $body as the contents of php://input. */
class InputStream {
    public static $body = '';
    public $context;
    private $position = 0;

    public function stream_open( $path, $mode, $options, &$opened_path ) {
        return 'php://input' === $path;
    }
    public function stream_read( $count ) {
        $chunk = (string) substr( self::$body, $this->position, $count );
        $this->position += strlen( $chunk );
        return $chunk;
    }
    public function stream_eof() { return $this->position >= strlen( self::$body ); }
    public function stream_stat() { return array(); }
}

require_once __DIR__ . '/../includes/class-wc-breeze-payment-gateway.php';

// ─── Tiny assert harness (matches the rest of the suite's output style) ──────

$passed = 0;
$failed = 0;

function check( $cond, $label ) {
    global $passed, $failed;
    if ( $cond ) { echo "  ✅ {$label}\n"; $passed++; }
    else         { echo "  ❌ {$label}\n"; $failed++; }
}

function check_eq( $expected, $actual, $label ) {
    $ok = $expected === $actual;
    check( $ok, $ok ? $label : sprintf( '%s (expected %s, got %s)', $label, var_export( $expected, true ), var_export( $actual, true ) ) );
}

// ─── Test helpers ────────────────────────────────────────────────────────────

const TEST_SECRET = 'whsec_test_4f8a2b1c9d0e';

/** Sign the data the way Breeze does: HMAC-SHA256 over key-sorted JSON. */
function sign( $data, $secret = TEST_SECRET ) {
    ksort( $data );
    return base64_encode( hash_hmac( 'sha256', json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $secret, true ) );
}

function signed_body( $type, $data ) {
    return json_encode( array( 'type' => $type, 'signature' => sign( $data ), 'data' => $data ) );
}

/** Reset the order store to a single fresh order #42. */
function fresh_order( $meta = array() ) {
    global $orders;
    $order       = new MockOrder();
    $order->meta = $meta;
    $orders      = array( 42 => $order );
    return $order;
}

/**
 * Run webhook_handler() against a raw request body and return every JSON
 * response it sent.
 */
function deliver( $body, $secret = TEST_SECRET ) {
    global $responses;
    $responses = array();

    $ref     = new ReflectionClass( 'WC_Breeze_Payment_Gateway' );
    $gateway = $ref->newInstanceWithoutConstructor();
    $gateway->id = 'breeze_payment_gateway';
    $prop = $ref->getProperty( 'webhook_secret' );
    if ( PHP_VERSION_ID < 80100 ) {
        $prop->setAccessible( true );
    }
    $prop->setValue( $gateway, $secret );

    InputStream::$body = $body;
    stream_wrapper_unregister( 'php' );
    stream_wrapper_register( 'php', 'InputStream' );
    try {
        $gateway->webhook_handler();
    } finally {
        stream_wrapper_restore( 'php' );
    }

    return $responses;
}

function error_response( $message ) {
    return array( array( 'success' => false, 'data' => array( 'message' => $message ), 'status' => 400 ) );
}

$processed = array( array( 'success' => true, 'data' => array( 'message' => 'Webhook processed' ), 'status' => 200 ) );
$payment   = array( 'clientReferenceId' => 'order-42', 'pageId' => 'page_1' );

// ─── Test 1: malformed payloads are rejected ─────────────────────────────────
echo "\n🧪 Test 1: invalid webhook structure → 400\n";

$malformed = array(
    'empty body'        => '',
    'not JSON'          => 'not-json{',
    'JSON scalar'       => '"hello"',
    'missing signature' => json_encode( array( 'type' => 'payment.succeeded', 'data' => $payment ) ),
    'missing data'      => json_encode( array( 'type' => 'payment.succeeded', 'signature' => 'abc' ) ),
);
foreach ( $malformed as $label => $body ) {
    $order = fresh_order();
    check_eq( error_response( 'Invalid webhook structure' ), deliver( $body ), "{$label}: single 400 response" );
    check_eq( 'pending', $order->status, "{$label}: order untouched" );
}

// ─── Test 2: the signature gate ──────────────────────────────────────────────
echo "\n🧪 Test 2: bad signature → 400, no handler runs\n";

$tampered               = json_decode( signed_body( 'payment.succeeded', $payment ), true );
$tampered['data']['pageId'] = 'page_forged';
$forged = array(
    'wrong secret'  => array( json_encode( array( 'type' => 'payment.succeeded', 'signature' => sign( $payment, 'other' ), 'data' => $payment ) ), TEST_SECRET ),
    'tampered data' => array( json_encode( $tampered ), TEST_SECRET ),
    'no secret set' => array( signed_body( 'payment.succeeded', $payment ), '' ),
);
foreach ( $forged as $label => $case ) {
    $order = fresh_order();
    check_eq( error_response( 'Invalid webhook signature' ), deliver( $case[0], $case[1] ), "{$label}: single 400 response" );
    check_eq( 'pending', $order->status, "{$label}: order untouched" );
}

// ─── Test 3: payment events ──────────────────────────────────────────────────
echo "\n🧪 Test 3: payment event types route to the payment handlers\n";

foreach ( array( 'payment.succeeded', 'PAYMENT_SUCCEEDED' ) as $type ) {
    $order = fresh_order();
    check_eq( $processed, deliver( signed_body( $type, $payment ) ), "{$type}: 200 response" );
    check_eq( 'processing', $order->status, "{$type}: order paid" );
    check_eq( 'page_1', $order->transaction_id, "{$type}: pageId recorded as transaction" );
}

foreach ( array( 'payment.failed', 'PAYMENT_EXPIRED' ) as $type ) {
    $order = fresh_order();
    check_eq( $processed, deliver( signed_body( $type, $payment ) ), "{$type}: 200 response" );
    check_eq( 'failed', $order->status, "{$type}: order failed" );
}

// ─── Test 4: subscription and invoice events ─────────────────────────────────
echo "\n🧪 Test 4: subscription event types route to their handlers\n";

$order = fresh_order( array( '_breeze_subscription_id' => 'sub_1' ) );
check_eq( $processed, deliver( signed_body( 'SUBSCRIPTION_STATUS_UPDATED', array( 'id' => 'sub_1', 'status' => 'SUSPENDED' ) ) ), 'SUBSCRIPTION_STATUS_UPDATED: 200 response' );
check_eq( 'on-hold', $order->status, 'SUBSCRIPTION_STATUS_UPDATED: order put on hold' );

$order = fresh_order( array( '_breeze_subscription_id' => 'sub_1' ) );
check_eq( $processed, deliver( signed_body( 'INVOICE_STATUS_UPDATED', array( 'id' => 'inv_1', 'subscriptionId' => 'sub_1', 'status' => 'PAID' ) ) ), 'INVOICE_STATUS_UPDATED: 200 response' );
check_eq( 'processing', $order->status, 'INVOICE_STATUS_UPDATED: first invoice pays the order' );
check_eq( 'inv_1', $order->transaction_id, 'INVOICE_STATUS_UPDATED: invoice id recorded as transaction' );

// ─── Test 5: verified but unhandled events ───────────────────────────────────
echo "\n🧪 Test 5: unknown or missing type → acknowledged, order untouched\n";

$unhandled = array(
    'unknown type' => signed_body( 'refund.created', $payment ),
    'missing type' => json_encode( array( 'signature' => sign( $payment ), 'data' => $payment ) ),
);
foreach ( $unhandled as $label => $body ) {
    $order = fresh_order();
    check_eq( $processed, deliver( $body ), "{$label}: 200 response" );
    check_eq( 'pending', $order->status, "{$label}: status unchanged" );
    check_eq( array(), $order->notes, "{$label}: no notes added" );
}

// ─── Test 6: the real php:// wrapper is back ─────────────────────────────────
echo "\n🧪 Test 6: stream wrapper restored after delivery\n";

check( false !== file_get_contents( 'php://memory' ), 'php://memory readable again' );

// ─── Summary ─────────────────────────────────────────────────────────────────

echo "\n────────────────────────────────\n";
echo "Passed: {$passed}  Failed: {$failed}\n";
exit( $failed > 0 ? 1 : 0 );
