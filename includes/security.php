<?php
/**
 * Spam and abuse checks: signed form tokens, rate limits, visitor address, Turnstile.
 */
defined( 'ABSPATH' ) || exit;

const ICF_MIN_SECONDS   = 3;               // Faster than this isn't a person.
const ICF_TOKEN_LIFE    = 12 * HOUR_IN_SECONDS;
const ICF_PER_VISITOR   = 5;               // Messages per visitor per 10 minutes.
const ICF_PER_SITE      = 60;              // Messages per hour, whole site.

/**
 * Signed "when was this form opened" token: time.random.signature.
 * $backdate lets a form handed back with an error be re-sent straight away.
 */
function icf_make_token( $backdate = false ) {
	$payload = ( time() - ( $backdate ? ICF_MIN_SECONDS : 0 ) ) . '.' . bin2hex( random_bytes( 12 ) );
	return $payload . '.' . hash_hmac( 'sha256', 'icf|' . $payload, wp_salt( 'nonce' ) );
}

/** @return string 'ok', 'fast', 'expired' or 'bad'. */
function icf_check_token( $token ) {
	if ( ! is_string( $token ) || ! preg_match( '/^(\d{10})\.([a-f0-9]{24})\.([a-f0-9]{64})$/', $token, $m ) ) {
		return 'bad';
	}
	if ( ! hash_equals( hash_hmac( 'sha256', 'icf|' . $m[1] . '.' . $m[2], wp_salt( 'nonce' ) ), $m[3] ) ) {
		return 'bad';
	}
	$age = time() - (int) $m[1];
	if ( $age < ICF_MIN_SECONDS ) {
		return 'fast';
	}
	return $age > ICF_TOKEN_LIFE ? 'expired' : 'ok';
}

/**
 * Count something within a time window and return the new total.
 * One atomic query, so a burst of simultaneous requests can't slip past the limit.
 */
function icf_count( $what, $window ) {
	global $wpdb;
	$ends = ( (int) floor( time() / $window ) + 1 ) * $window;
	$name = 'icf_rl_' . $ends . '_' . substr( hash_hmac( 'sha256', $what, wp_salt( 'nonce' ) ), 0, 32 );
	$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic counter; the options API can't increment atomically.
		"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1",
		$name
	) );
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must bypass the cache to read the live count.
}

/** Remove counters whose window has ended. */
function icf_clear_old_counts() {
	global $wpdb;
	// Names start with the time they end, so everything sorting before "now" is finished with.
	$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counters aren't in the options cache.
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s",
		$wpdb->esc_like( 'icf_rl_' ) . '%',
		'icf_rl_' . time()
	) );
}

/**
 * True the first time a token is used, false for a repeat (double click or replay).
 * A count of 0 means the database refused the counter: carry on, so a real message
 * is never dropped while the visitor is told it was sent.
 */
function icf_claim_token( $token ) {
	return 1 >= icf_count( 'token|' . $token, 2 * DAY_IN_SECONDS );
}

/** Is an address inside a CIDR range? Works for IPv4 and IPv6. */
function icf_ip_in_range( $ip, $cidr ) {
	list( $net, $bits ) = explode( '/', $cidr );
	$ip  = inet_pton( $ip );
	$net = inet_pton( $net );
	if ( false === $ip || false === $net || strlen( $ip ) !== strlen( $net ) ) {
		return false;
	}
	$bytes = intdiv( (int) $bits, 8 );
	$rest  = (int) $bits % 8;
	if ( substr( $ip, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
		return false;
	}
	return 0 === $rest || ( ord( $ip[ $bytes ] ) >> ( 8 - $rest ) ) === ( ord( $net[ $bytes ] ) >> ( 8 - $rest ) );
}

/**
 * The visitor's address, used only (hashed) for rate limiting and never stored.
 * Cloudflare's header is believed only when the request really came from Cloudflare,
 * otherwise anyone could fake it to dodge the limit.
 */
function icf_client_ip() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated as an IP by filter_var().
	$ip = $ip ? $ip : '0.0.0.0';
	$cf = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? filter_var( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ), FILTER_VALIDATE_IP ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated as an IP by filter_var().
	if ( $cf ) {
		// https://www.cloudflare.com/ips/
		$ranges = array(
			'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
			'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
			'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
			'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
		);
		foreach ( $ranges as $range ) {
			if ( icf_ip_in_range( $ip, $range ) ) {
				$ip = $cf;
				break;
			}
		}
	}
	/** For hosts with another trusted proxy in front. */
	$ip = (string) apply_filters( 'icf_client_ip', $ip );
	// One household or server gets a whole IPv6 /64, so limit by that.
	$packed = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $ip ) : false;
	return $packed ? bin2hex( substr( $packed, 0, 8 ) ) : $ip;
}

/** Ask Cloudflare whether the Turnstile answer is genuine. Anything unclear is a no. */
function icf_verify_turnstile( $answer ) {
	if ( ! is_string( $answer ) || '' === $answer || strlen( $answer ) > 2048 ) {
		return false;
	}
	$response = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
		'timeout' => 8,
		'body'    => array( 'secret' => icf_turnstile_keys()['secret'], 'response' => $answer ),
	) );
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return false;
	}
	$result = json_decode( wp_remote_retrieve_body( $response ), true );
	return is_array( $result ) && true === ( $result['success'] ?? false );
}
