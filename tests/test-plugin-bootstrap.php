<?php
/**
 * Tests for the plugin entry file, breeze-payment-gateway.php
 *
 * Covers:
 *   - WooCommerce-active gate: site, network (multisite) and inactive
 *   - gateway registration and breeze_payment_gateway_init()
 *   - modal checkout bootstrap by the checkout_display setting
 *   - Blocks payment method registration
 *   - plugin action links, subscription product fields, compatibility declarations
 *
 * Loads the REAL entry file. It defines constants and functions, so each
 * scenario runs in its own PHP process: this script re-invokes itself with the
 * scenario as a JSON argument and asserts on the JSON the child prints.
 *
 * Run: php tests/test-plugin-bootstrap.php
 */

// ─── Child process: load the entry file under one scenario ───────────────────

if ( isset( $argv[1] ) ) {
    $scenario = json_decode( $argv[1], true );

    define( 'ABSPATH', __DIR__ . '/' );

    $hooks  = array();
    $result = array();

    function add_action( $tag, $callback, $priority = 10 ) {
        global $hooks;
        $hooks[ $tag ][] = array( 'callback' => $callback, 'priority' => $priority );
    }
    function add_filter( $tag, $callback, $priority = 10 ) {
        add_action( $tag, $callback, $priority );
    }
    function apply_filters( $tag, $value ) { return $value; }
    function get_option( $name, $default = false ) {
        global $scenario;
        return array_key_exists( $name, $scenario['options'] ) ? $scenario['options'][ $name ] : $default;
    }
    function is_multisite() {
        global $scenario;
        return $scenario['multisite'];
    }
    function get_site_option( $name, $default = false ) {
        global $scenario;
        return 'active_sitewide_plugins' === $name ? $scenario['network_plugins'] : $default;
    }
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
    function plugin_dir_url( $file ) { return 'https://example.test/wp-content/plugins/breeze/'; }
    function plugin_basename( $file ) { return 'breeze/' . basename( $file ); }
    function load_plugin_textdomain( $domain, $deprecated, $path ) {
        global $result;
        $result['textdomain'] = array( $domain, $path );
    }
    function admin_url( $path ) { return 'https://example.test/wp-admin/' . $path; }
    function __( $text ) { return $text; }
    function wp_unslash( $value ) { return stripslashes( $value ); }
    function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
    function woocommerce_wp_text_input( $args ) {
        global $result;
        $result['inputs'][] = $args['id'];
    }
    function update_post_meta( $post_id, $key, $value ) {
        global $result;
        $result['meta'][] = array( $post_id, $key, $value );
    }

    if ( $scenario['gateway_base'] ) {
        class WC_Payment_Gateway {}
    }
    if ( $scenario['blocks'] ) {
        eval(
            'namespace Automattic\WooCommerce\Blocks\Payments\Integrations { abstract class AbstractPaymentMethodType {} }
            namespace Automattic\WooCommerce\Blocks\Payments {
                class PaymentMethodRegistry {
                    public $registered = array();
                    public function register( $method ) { $this->registered[] = get_class( $method ); }
                }
            }'
        );
    }
    if ( $scenario['features_util'] ) {
        eval(
            'namespace Automattic\WooCommerce\Utilities {
                class FeaturesUtil {
                    public static function declare_compatibility( $feature, $file, $compatible ) {
                        global $result;
                        $result["compat"][] = array( $feature, basename( $file ), $compatible );
                    }
                }
            }'
        );
    }

    require dirname( __DIR__ ) . '/breeze-payment-gateway.php';

    // Fire the registered hooks the way WordPress and WooCommerce would.
    $fire = function ( $tag, ...$args ) use ( &$hooks ) {
        foreach ( isset( $hooks[ $tag ] ) ? $hooks[ $tag ] : array() as $hook ) {
            call_user_func_array( $hook['callback'], $args );
        }
    };

    $result['hooks'] = array_keys( $hooks );

    if ( isset( $hooks['woocommerce_payment_gateways'] ) ) {
        $result['init_priority'] = $hooks['plugins_loaded'][0]['priority'];
        $result['gateways']      = call_user_func( $hooks['woocommerce_payment_gateways'][0]['callback'], array( 'WC_Gateway_BACS' ) );

        $fire( 'plugins_loaded' );
        $result['gateway_loaded']      = class_exists( 'WC_Breeze_Payment_Gateway', false );
        $result['subscription_loaded'] = class_exists( 'WC_Breeze_Subscription_Gateway', false );
        $result['modal_loaded']        = class_exists( 'WC_Breeze_Modal_Checkout', false );
        $result['modal_hooked']        = isset( $hooks['wp_ajax_breeze_create_modal_payment'] );

        $fire( 'woocommerce_blocks_loaded' );
        $result['blocks_hooked'] = isset( $hooks['woocommerce_blocks_payment_method_type_registration'] );
        if ( $result['blocks_hooked'] ) {
            $registry = new Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry();
            $fire( 'woocommerce_blocks_payment_method_type_registration', $registry );
            $result['registered'] = $registry->registered;
        }

        $result['links'] = call_user_func(
            $hooks['plugin_action_links_breeze/breeze-payment-gateway.php'][0]['callback'],
            array( 'deactivate' => 'Deactivate' )
        );

        $fire( 'woocommerce_product_options_general_product_data' );
        $_POST = $scenario['post'];
        $fire( 'woocommerce_process_product_meta', 42 );

        $fire( 'before_woocommerce_init' );
    }

    echo json_encode( $result );
    exit( 0 );
}

// ─── Parent process: assertions ──────────────────────────────────────────────

$pass = 0;
$fail = 0;

function assert_same( $expected, $actual, $message ) {
    global $pass, $fail;
    if ( $expected === $actual ) {
        $pass++;
        echo "  ✓ $message\n";
    } else {
        $fail++;
        echo "  ✗ $message\n    expected: " . var_export( $expected, true ) . "\n    actual:   " . var_export( $actual, true ) . "\n";
    }
}

function load_plugin_with( $overrides = array() ) {
    $scenario = array_merge(
        array(
            'options'         => array( 'active_plugins' => array( 'woocommerce/woocommerce.php' ) ),
            'multisite'       => false,
            'network_plugins' => array(),
            'gateway_base'    => true,
            'blocks'          => false,
            'features_util'   => false,
            'post'            => array(),
        ),
        $overrides
    );

    $command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( json_encode( $scenario ) );
    exec( $command, $output, $status );
    $result = json_decode( implode( "\n", $output ), true );

    if ( 0 !== $status || ! is_array( $result ) ) {
        echo "  ✗ child process failed (exit $status):\n" . implode( "\n", $output ) . "\n";
        exit( 1 );
    }
    return $result;
}

$without_wc  = array( 'active_plugins' => array( 'akismet/akismet.php' ) );
$network_wc  = array( 'woocommerce/woocommerce.php' => 1700000000 );
$with_option = function ( $settings ) {
    return array(
        'active_plugins' => array( 'woocommerce/woocommerce.php' ),
        'woocommerce_breeze_payment_gateway_settings' => $settings,
    );
};

echo "\nWooCommerce-active gate\n";

$inactive = load_plugin_with( array( 'options' => $without_wc ) );
assert_same( array(), $inactive['hooks'], 'WooCommerce inactive: no hooks registered' );

$stale = load_plugin_with( array( 'options' => $without_wc, 'network_plugins' => $network_wc ) );
assert_same( array(), $stale['hooks'], 'single site: network plugin list is ignored' );

$ms_off = load_plugin_with( array( 'options' => $without_wc, 'multisite' => true ) );
assert_same( array(), $ms_off['hooks'], 'multisite without WooCommerce: no hooks registered' );

$ms_network = load_plugin_with( array( 'options' => $without_wc, 'multisite' => true, 'network_plugins' => $network_wc ) );
assert_same( true, in_array( 'woocommerce_payment_gateways', $ms_network['hooks'], true ), 'multisite network activation: gateway filter registered' );

$ms_site = load_plugin_with( array( 'multisite' => true ) );
assert_same( true, in_array( 'woocommerce_payment_gateways', $ms_site['hooks'], true ), 'multisite site activation: gateway filter registered' );

echo "\nGateway registration and init\n";

$active = load_plugin_with();
assert_same(
    array( 'WC_Gateway_BACS', 'WC_Breeze_Payment_Gateway', 'WC_Breeze_Subscription_Gateway' ),
    $active['gateways'],
    'both Breeze gateways appended after existing ones'
);
assert_same( 11, $active['init_priority'], 'init runs on plugins_loaded at priority 11' );
assert_same( array( 'breeze-payment-gateway', 'breeze/languages' ), $active['textdomain'], 'textdomain loaded from languages/' );
assert_same( true, $active['gateway_loaded'], 'payment gateway class loaded' );
assert_same( true, $active['subscription_loaded'], 'subscription gateway class loaded' );

$no_base = load_plugin_with( array( 'gateway_base' => false, 'options' => $with_option( array( 'checkout_display' => 'modal' ) ) ) );
assert_same( false, $no_base['gateway_loaded'], 'no WC_Payment_Gateway: gateway class not loaded' );
assert_same( false, $no_base['modal_loaded'], 'no WC_Payment_Gateway: modal checkout not loaded' );

echo "\nModal checkout bootstrap\n";

assert_same( false, $active['modal_loaded'], 'no saved settings: modal class not loaded' );

$redirect = load_plugin_with( array( 'options' => $with_option( array( 'checkout_display' => 'redirect' ) ) ) );
assert_same( false, $redirect['modal_loaded'], 'redirect display: modal class not loaded' );

$modal = load_plugin_with( array( 'options' => $with_option( array( 'checkout_display' => 'modal' ) ) ) );
assert_same( true, $modal['modal_loaded'], 'modal display: modal class loaded' );
assert_same( true, $modal['modal_hooked'], 'modal display: modal AJAX hook registered' );

echo "\nBlocks registration\n";

assert_same( false, $active['blocks_hooked'], 'Blocks unavailable: nothing registered' );

$blocks = load_plugin_with( array( 'blocks' => true ) );
assert_same( array( 'WC_Breeze_Blocks_Support' ), $blocks['registered'], 'Blocks available: payment method registered' );

echo "\nPlugin action links\n";

assert_same( 'Deactivate', $active['links']['deactivate'], 'existing links kept' );
assert_same(
    '<a href="https://example.test/wp-admin/admin.php?page=wc-settings&tab=checkout&section=breeze_payment_gateway">Settings</a>',
    $active['links'][0],
    'Settings link points to the gateway section'
);
assert_same( 0, array_search( 0, array_keys( $active['links'] ), true ), 'Settings link listed first' );

echo "\nSubscription product fields\n";

assert_same( array( '_breeze_price_id', '_breeze_product_id' ), $active['inputs'], 'price ID and product ID inputs rendered' );
assert_same(
    array( array( 42, '_breeze_price_id', '' ), array( 42, '_breeze_product_id', '' ) ),
    $active['meta'],
    'fields absent from POST are saved as empty strings'
);

$saved = load_plugin_with( array( 'post' => array( '_breeze_price_id' => ' <b>price_1</b> ', '_breeze_product_id' => 'prod\\_1' ) ) );
assert_same(
    array( array( 42, '_breeze_price_id', 'price_1' ), array( 42, '_breeze_product_id', 'prod_1' ) ),
    $saved['meta'],
    'posted values are unslashed and sanitized before saving'
);

echo "\nCompatibility declarations\n";

assert_same( false, isset( $active['compat'] ), 'FeaturesUtil unavailable: nothing declared' );

$compat = load_plugin_with( array( 'features_util' => true ) );
assert_same(
    array(
        array( 'custom_order_tables', 'breeze-payment-gateway.php', true ),
        array( 'cart_checkout_blocks', 'breeze-payment-gateway.php', true ),
    ),
    $compat['compat'],
    'HPOS and Cart/Checkout Blocks compatibility declared for the entry file'
);

echo "\n" . str_repeat( '-', 50 ) . "\n";
echo "Results: $pass passed, $fail failed\n";

exit( $fail > 0 ? 1 : 0 );
