<?php
/**
 * Receiving a message: check, save, email.
 *
 * The form posts to the page it is on, so it works with and without JavaScript
 * and needs no public admin-ajax or REST endpoint.
 */
defined( 'ABSPATH' ) || exit;

function icf_max_length( $type ) {
	return 'textarea' === $type ? 5000 : 200;
}

function icf_text_length( $value ) {
	return mb_strlen( $value, 'UTF-8' );
}

/**
 * Check what was typed against the saved field list. Unknown fields are ignored.
 * @return array values, errors
 */
function icf_validate( $posted, $fields ) {
	$values = array();
	$errors = array();
	foreach ( $fields as $f ) {
		$raw = isset( $posted[ $f['id'] ] ) && is_string( $posted[ $f['id'] ] ) ? $posted[ $f['id'] ] : '';
		// Browsers send line breaks as two characters but count them as one.
		$raw   = wp_check_invalid_utf8( str_replace( "\r\n", "\n", $raw ) );
		$value = 'textarea' === $f['type'] ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );

		if ( 'checkbox' === $f['type'] ) {
			$value = '1' === $value ? '1' : '';
		} elseif ( icf_text_length( $raw ) > icf_max_length( $f['type'] ) ) {
			$value = mb_substr( $value, 0, icf_max_length( $f['type'] ) );
			/* translators: %d: number of characters */
			$errors[ $f['id'] ] = sprintf( __( 'Please keep this under %d characters.', 'inspire-contact-form' ), icf_max_length( $f['type'] ) );
		} elseif ( '' !== $value ) {
			if ( 'email' === $f['type'] && ! is_email( $value ) ) {
				$errors[ $f['id'] ] = __( 'Please enter a valid email address, like name@example.com.', 'inspire-contact-form' );
			} elseif ( 'tel' === $f['type'] && ! preg_match( '/^[0-9+()\-.\s\/x]{5,40}$/i', $value ) ) {
				$errors[ $f['id'] ] = __( 'Please enter a valid phone number.', 'inspire-contact-form' );
			} elseif ( in_array( $f['type'], array( 'select', 'radio' ), true ) && ! in_array( $value, $f['options'], true ) ) {
				$value              = '';
				$errors[ $f['id'] ] = __( 'Please choose one of the options.', 'inspire-contact-form' );
			}
		}
		if ( '' === $value && $f['required'] && ! isset( $errors[ $f['id'] ] ) ) {
			$errors[ $f['id'] ] = 'checkbox' === $f['type']
				? __( 'Please tick this box to continue.', 'inspire-contact-form' )
				/* translators: %s: field label */
				: sprintf( __( 'Please fill in “%s”.', 'inspire-contact-form' ), $f['label'] );
		}
		$values[ $f['id'] ] = $value;
	}
	return array( $values, $errors );
}

/** Priority 0: before themes and SEO plugins redirect. */
add_action( 'template_redirect', 'icf_handle', 0 );
function icf_handle() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['icf_form'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- checked in icf_process().
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	nocache_headers();

	$result = icf_process( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- icf_process() verifies the nonce and token, and sanitises each field by type.

	if ( isset( $_POST['icf_js'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only chooses the reply format.
		if ( ! $result['ok'] ) {
			$result['token'] = icf_make_token( true );
			$result['nonce'] = wp_create_nonce( 'icf_send' );
		}
		unset( $result['values'], $result['about'] );
		wp_send_json( $result );
	}
	if ( $result['ok'] ) {
		$back = is_singular() ? get_permalink( get_queried_object_id() ) : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'icf', 'sent', $back ) . '#icf-1', 303 );
		exit;
	}
	icf_state( $result );
}

/** @return array ok, message, errors, values, about, retry */
function icf_process( $post ) {
	$s     = icf_settings();
	$get   = function ( $key ) use ( $post ) {
		return isset( $post[ $key ] ) && is_string( $post[ $key ] ) ? $post[ $key ] : '';
	};
	$about = icf_about_post( absint( $get( 'icf_about' ) ) );
	list( $values, $errors ) = icf_validate( isset( $post['icf'] ) && is_array( $post['icf'] ) ? $post['icf'] : array(), $s['fields'] );
	if ( $s['consent'] && '1' !== $get( 'icf_consent' ) ) {
		$errors['consent'] = __( 'Please tick this box to continue.', 'inspire-contact-form' );
	}

	$reply = array( 'ok' => false, 'message' => '', 'errors' => array(), 'values' => $values, 'about' => $about ? $about->ID : 0, 'retry' => false );
	$fail  = function ( $message, $extra = array() ) use ( $reply ) {
		return array_merge( $reply, array( 'message' => $message ), $extra );
	};
	$done  = array_merge( $reply, array( 'ok' => true, 'message' => $s['success'] ) );

	// 1. Honeypot. Say "sent" so the bot learns nothing.
	if ( '' !== $get( 'icf_extra' ) || ! isset( $post['icf_extra'] ) ) {
		return $done;
	}
	// 2. Signed token and nonce: the form must have come from this site, recently.
	$token = $get( 'icf_token' );
	$check = icf_check_token( $token );
	if ( 'fast' === $check ) {
		return $fail( __( 'That was very quick! Please check your message and send it again.', 'inspire-contact-form' ) );
	}
	if ( 'ok' !== $check || ! wp_verify_nonce( $get( 'icf_nonce' ), 'icf_send' ) ) {
		// Usually a page left open overnight or served from a cache. The form gets fresh codes and tries again.
		return $fail( __( 'This page had been open for a while. Please send your message again.', 'inspire-contact-form' ), array( 'retry' => true ) );
	}
	// 3. What was typed.
	if ( $errors ) {
		return $fail( __( 'Please check the highlighted fields.', 'inspire-contact-form' ), array( 'errors' => $errors ) );
	}
	// 4. Limits.
	$busy = __( 'Too many messages have been sent just now. Please try again in a little while.', 'inspire-contact-form' );
	if ( icf_count( 'ip|' . icf_client_ip(), 10 * MINUTE_IN_SECONDS ) > (int) apply_filters( 'icf_limit_per_visitor', ICF_PER_VISITOR ) ) {
		return $fail( $busy );
	}
	// 5. Turnstile.
	if ( icf_turnstile_on() && ! icf_verify_turnstile( $get( 'cf-turnstile-response' ) ) ) {
		return $fail( __( 'The security check didn’t complete. Please try again.', 'inspire-contact-form' ) );
	}
	// 6. Each form can be sent once, so double clicks and replays do nothing.
	if ( ! icf_claim_token( $token ) ) {
		return $done;
	}
	if ( icf_count( 'site', HOUR_IN_SECONDS ) > (int) apply_filters( 'icf_limit_per_site', ICF_PER_SITE ) ) {
		return $fail( $busy );
	}

	$saved = icf_save_message( $values, $s, $about );
	$sent  = icf_send_email( $values, $s, $about );
	if ( $saved ) {
		update_post_meta( $saved, '_icf_emailed', $sent ? 1 : 0 );
	}
	if ( ! $saved && ! $sent ) {
		return $fail( __( 'Sorry, your message couldn’t be sent. Please try again later.', 'inspire-contact-form' ) );
	}
	icf_send_autoreply( $values, $s );
	return $done;
}

/** First value of a given type, e.g. the visitor's email address. */
function icf_first_value( $values, $fields, $type ) {
	foreach ( $fields as $f ) {
		if ( $type === $f['type'] && '' !== ( $values[ $f['id'] ] ?? '' ) ) {
			return $values[ $f['id'] ];
		}
	}
	return '';
}

/** The visitor's name: the "name" field, or else the first short text field. */
function icf_sender_name( $values, $fields ) {
	return ! empty( $values['name'] ) ? $values['name'] : icf_first_value( $values, $fields, 'text' );
}

/** Label/value rows as shown in the email and on the Messages screen. */
function icf_rows( $values, $s, $about ) {
	$rows = array();
	if ( $about ) {
		$rows[] = array( __( 'Asking about', 'inspire-contact-form' ), wp_strip_all_tags( get_the_title( $about ) ) . ' – ' . get_permalink( $about ) );
	}
	foreach ( $s['fields'] as $f ) {
		$value  = $values[ $f['id'] ];
		$rows[] = array( $f['label'], 'checkbox' === $f['type'] ? ( $value ? __( 'Yes', 'inspire-contact-form' ) : __( 'No', 'inspire-contact-form' ) ) : $value );
	}
	if ( $s['consent'] ) {
		$rows[] = array( __( 'Agreed to', 'inspire-contact-form' ), str_replace( array( '{', '}' ), '', $s['consent_text'] ) );
	}
	return $rows;
}

function icf_plain( $text ) {
	return html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/** One line only: nothing a visitor types can add an email header. */
function icf_one_line( $text ) {
	return trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', icf_plain( $text ) ) );
}

/**
 * Plain-text email to the site owner. Sent from the site's own address (so it
 * passes spam checks); replying goes to the visitor.
 */
function icf_send_email( $values, $s, $about ) {
	$to = icf_parse_emails( $s['recipients'] );
	if ( ! $to ) {
		return false; // Nowhere to send it: the saved copy is marked "Failed".
	}
	$body = '';
	foreach ( icf_rows( $values, $s, $about ) as $row ) {
		$body .= $row[0] . ":\n" . ( '' === $row[1] ? '-' : $row[1] ) . "\n\n";
	}
	$body   .= "--\n" . sprintf( /* translators: %s: site address */ __( 'Sent from the contact form on %s', 'inspire-contact-form' ), home_url( '/' ) );
	$name    = icf_sender_name( $values, $s['fields'] );
	$subject = str_replace( '{name}', '' !== $name ? $name : __( 'a visitor', 'inspire-contact-form' ), $s['subject'] );
	$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
	$email   = sanitize_email( icf_first_value( $values, $s['fields'], 'email' ) );
	if ( is_email( $email ) ) {
		$headers[] = 'Reply-To: ' . $email;
	}
	return (bool) wp_mail( $to, icf_one_line( $subject ), icf_plain( $body ), $headers );
}

/**
 * Optional thank-you to the visitor. Contains none of what was typed, goes to any
 * one address at most once a day and only runs with Turnstile on, so the form
 * can't be used to send someone else spam.
 */
function icf_send_autoreply( $values, $s ) {
	$email = sanitize_email( icf_first_value( $values, $s['fields'], 'email' ) );
	$owner = icf_parse_emails( $s['recipients'] );
	if ( ! $s['autoreply'] || ! icf_turnstile_on() || ! is_email( $email ) || ! $owner ) {
		return;
	}
	// name+anything@ is the same mailbox as name@, so count them together.
	if ( icf_count( 'reply|' . preg_replace( '/\+[^@]*@/', '@', strtolower( $email ) ), DAY_IN_SECONDS ) > 1 ) {
		return;
	}
	wp_mail( $email, icf_one_line( $s['autoreply_subject'] ), icf_plain( $s['autoreply_text'] ), array(
		'Content-Type: text/plain; charset=UTF-8',
		'Reply-To: ' . $owner[0],
		'Auto-Submitted: auto-replied',
	) );
}
