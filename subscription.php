<?php
/**
 * Link the local site to its paid Lantern Stoat subscription.
 *
 * @package LanternStoat
 */

defined( 'ABSPATH' ) || exit;

const LANTERN_STOAT_CHECKOUT_ORIGIN = 'https://checkout.purposebuiltautomation.com';
const LANTERN_STOAT_LOOPBACK_HOSTS  = array( 'localhost', '127.0.0.1', '[::1]' );

/**
 * Validate both names, even when the preferred override is present. A bad
 * development configuration must never send a test binding to checkout.
 *
 * @return string Empty when the configured test endpoint is invalid.
 */
function lantern_stoat_service_base() {
	$base = null;
	foreach ( array( 'LANTERN_STOAT_LOCAL_API_BASE', 'LEADFLOW_GUARD_LOCAL_API_BASE' ) as $name ) {
		if ( ! defined( $name ) || '' === constant( $name ) ) {
			continue;
		}
		$value    = constant( $name );
		$origin   = is_string( $value ) ? rtrim( $value, '/' ) : '';
		$endpoint = wp_parse_url( $origin );
		if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			|| ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), LANTERN_STOAT_LOOPBACK_HOSTS, true )
			|| ! in_array( $endpoint['scheme'] ?? '', array( 'http', 'https' ), true )
			|| ! in_array( $endpoint['host'] ?? '', array_merge( LANTERN_STOAT_LOOPBACK_HOSTS, array( 'host.containers.internal' ) ), true ) ) {
			return '';
		}
		// Require an exact origin, including any port. Reject even empty URL
		// components, credentials or characters a parser might normalize away.
		$port = isset( $endpoint['port'] ) ? ':' . $endpoint['port'] : '';
		if ( ':0' === $port || $origin !== $endpoint['scheme'] . '://' . $endpoint['host'] . $port ) {
			return '';
		}
		$base = $base ?? $origin;
	}
	return $base ?? LANTERN_STOAT_CHECKOUT_ORIGIN;
}

/**
 * Create a private, non-autoloaded installation key. Only the authenticated service receives it.
 *
 * @return string Site key, or empty when storage is unavailable.
 */
function lantern_stoat_site_key() {
	$key = get_option( 'lantern_stoat_site_key', '' );
	if ( '' === $key ) {
		add_option( 'lantern_stoat_site_key', bin2hex( random_bytes( 32 ) ), '', false );
		$key = get_option( 'lantern_stoat_site_key', '' );
	}
	return is_string( $key ) && preg_match( '/^[a-f0-9]{64}$/D', $key ) ? $key : '';
}

/**
 * Send only the fields declared for this operation to the bounded PBA endpoint.
 *
 * @param string $operation Service operation.
 * @param array  $attributes Operational attributes provided by this plugin.
 * @return array Empty on transport, schema or parsing failure.
 */
function lantern_stoat_site_request( $operation, $attributes = array() ) {
	$operations = array(
		'checkout' => array(),
		'status'   => array(),
		'list'     => array( 'offset' ),
		'portal'   => array(),
		'record'   => array( 'reference', 'form_id', 'native_mail' ),
		'pickup'   => array( 'reference', 'site_admin' ),
		'mcp-pair' => array( 'site_admin' ),
	);
	if ( ! isset( $operations[ $operation ] ) || array_keys( $attributes ) !== $operations[ $operation ] ) {
		return array();
	}
	if ( 'list' === $operation && ( ! is_int( $attributes['offset'] ) || $attributes['offset'] < 0 || $attributes['offset'] > 1000000 ) ) {
		return array();
	}
	$base    = lantern_stoat_service_base();
	$session = get_option( 'lantern_stoat_session', '' );
	if ( ! $base || ( 'checkout' !== $operation && '' === $session ) ) {
		return array();
	}
	$key = lantern_stoat_site_key();
	if ( ! $key ) {
		return array();
	}
	$site_url = untrailingslashit( home_url() );
	$linked   = get_option( 'lantern_stoat_billing_site', '' );
	if ( 'portal' === $operation || 'mcp-pair' === $operation ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}
	}
	if ( 'portal' === $operation ) {
		// Billing recovery is the only operation permitted to use the address of a migrated site.
		$site_url = $linked ? $linked : $site_url;
	} elseif ( '' !== $session && $linked && $site_url !== $linked ) {
		return array();
	}
	$data = array_merge( $attributes, array( 'site_url' => $site_url, 'site_key' => $key ) );
	if ( '' !== $session ) {
		if ( ! is_string( $session ) || ! preg_match( '/^cs_(?:test|live)_[A-Za-z0-9]{8,220}$/D', $session ) ) {
			return array();
		}
		$data['session_id'] = $session;
	}
	$url  = $base . '/v1/leadflow/sites/' . $operation;
	$args = array(
		'timeout'             => 8,
		'redirection'         => 0,
		'limit_response_size' => 65536,
		'headers'             => array( 'Content-Type' => 'application/json' ),
		'body'                => wp_json_encode( $data ),
	);
	if ( LANTERN_STOAT_CHECKOUT_ORIGIN === $base ) {
		$response = wp_safe_remote_post( $url, $args );
	} else {
		// Only a validated development origin can reach this branch.
		$response = wp_remote_post( $url, $args );
	}
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}
	$result = json_decode( wp_remote_retrieve_body( $response ), true );
	return is_array( $result ) ? $result : array();
}

/**
 * Look up the current paid entitlement. The remote service owns both payment and inbox readiness.
 *
 * @return array State and readiness.
 */
function lantern_stoat_subscription() {
	if ( ! get_option( 'lantern_stoat_session', '' ) ) {
		return array( 'state' => 'unlinked', 'service_ready' => false );
	}
	$reply = lantern_stoat_site_request( 'status' );
	$state = $reply['state'] ?? '';
	if ( ! in_array( $state, array( 'pending', 'inactive', 'paid' ), true ) ) {
		$state = 'unavailable';
	} elseif ( ! get_option( 'lantern_stoat_billing_site', '' ) ) {
		// Upgrade an existing authenticated binding while its original site address is still in use.
		add_option( 'lantern_stoat_billing_site', untrailingslashit( home_url() ), '', false );
	}
	return array(
		'state'         => $state,
		'service_ready' => 'paid' === $state && true === ( $reply['service_ready'] ?? false ),
	);
}

/**
 * Validate official Stripe hosts immediately before redirect.
 *
 * @param mixed  $url Destination returned by PBA.
 * @param string $host Expected Stripe host.
 */
function lantern_stoat_stripe_redirect( $url, $host ) {
	$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
	if ( ! $parts || 'https' !== ( $parts['scheme'] ?? '' ) || $host !== ( $parts['host'] ?? '' )
		|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
		wp_die( esc_html__( 'Stripe is unavailable. Return to Lantern Stoat and try again.', 'lantern-stoat' ) );
	}
	add_filter(
		'allowed_redirect_hosts',
		static function ( $hosts ) use ( $host ) {
			$hosts[] = $host;
			return $hosts;
		}
	);
	wp_safe_redirect( $url );
	exit;
}

/**
 * Send a consenting site administrator to the PBA subscription Checkout created for this installation.
 */
function lantern_stoat_start_checkout() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Administrator access is required.', 'lantern-stoat' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'lantern_stoat_checkout' );
	$config = lantern_stoat_settings();
	if ( ! $config['sync'] || ! $config['form_id'] ) {
		wp_die( esc_html__( 'Choose a quote form and authorize receipt sharing before starting checkout.', 'lantern-stoat' ) );
	}
	$current = lantern_stoat_subscription();
	if ( in_array( $current['state'], array( 'paid', 'unavailable' ), true ) ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=lantern-stoat' ) );
		exit;
	}
	$reply   = lantern_stoat_site_request( 'checkout' );
	$url     = $reply['checkout_url'] ?? '';
	$session = $reply['session_id'] ?? '';
	if ( ! is_string( $session ) || ! preg_match( '/^cs_(?:test|live)_[A-Za-z0-9]{8,220}$/D', $session ) ) {
		wp_die( esc_html__( 'Checkout is unavailable. Your local receipts are still active. Return to Lantern Stoat and try again.', 'lantern-stoat' ) );
	}
	$origin = untrailingslashit( home_url() );
	update_option( 'lantern_stoat_billing_site', $origin, false );
	if ( get_option( 'lantern_stoat_billing_site' ) !== $origin ) {
		wp_die( esc_html__( 'WordPress could not save the billing site address. Please try again.', 'lantern-stoat' ) );
	}
	update_option( 'lantern_stoat_session', $session, false );
	if ( get_option( 'lantern_stoat_session' ) !== $session ) {
		wp_die( esc_html__( 'WordPress could not save the checkout connection. Please try again.', 'lantern-stoat' ) );
	}
	lantern_stoat_stripe_redirect( $url, 'checkout.stripe.com' );
}
