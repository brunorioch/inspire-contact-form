<?php
/**
 * Settings: defaults, reading, and sanitising on save.
 */
defined( 'ABSPATH' ) || exit;

const ICF_MAX_FIELDS  = 30;
const ICF_MAX_OPTIONS = 50;

/** Field types a form may contain. Anything else is refused on save and on submit. */
function icf_field_types() {
	return array(
		'text'     => __( 'Short text', 'inspire-contact-form' ),
		'email'    => __( 'Email', 'inspire-contact-form' ),
		'tel'      => __( 'Phone', 'inspire-contact-form' ),
		'textarea' => __( 'Long text', 'inspire-contact-form' ),
		'select'   => __( 'Dropdown', 'inspire-contact-form' ),
		'radio'    => __( 'Choose one', 'inspire-contact-form' ),
		'checkbox' => __( 'Tick box', 'inspire-contact-form' ),
	);
}

function icf_defaults() {
	return array(
		'fields'          => array(
			array( 'id' => 'name', 'type' => 'text', 'label' => 'Name', 'placeholder' => '', 'required' => 1, 'options' => array() ),
			array( 'id' => 'email', 'type' => 'email', 'label' => 'Email', 'placeholder' => '', 'required' => 1, 'options' => array() ),
			array( 'id' => 'phone', 'type' => 'tel', 'label' => 'Contact number', 'placeholder' => '', 'required' => 0, 'options' => array() ),
			array( 'id' => 'message', 'type' => 'textarea', 'label' => 'Message', 'placeholder' => '', 'required' => 1, 'options' => array() ),
		),
		'recipients'      => (string) get_option( 'admin_email' ),
		'subject'         => 'New message from {name}',
		'button'          => 'Send message',
		'success'         => 'Thanks for getting in touch. I’ll get back to you soon.',
		'consent'         => 1,
		'consent_text'    => 'I agree to my details being used to answer this message, as set out in the {privacy policy}.',
		'autoreply'       => 0,
		'autoreply_subject' => 'Thanks for your message',
		'autoreply_text'  => "Hello,\n\nThanks for getting in touch. Your message has arrived and I’ll reply as soon as I can.",
		'retention'       => 90,
		'turnstile_site'  => '',
		'turnstile_secret' => '',
	);
}

function icf_settings() {
	$saved = get_option( ICF_OPTION, array() );
	return array_merge( icf_defaults(), is_array( $saved ) ? $saved : array() );
}

/** Turnstile keys; wp-config.php constants win over the settings page. */
function icf_turnstile_keys() {
	$s = icf_settings();
	return array(
		'site'   => defined( 'ICF_TURNSTILE_SITE_KEY' ) ? (string) ICF_TURNSTILE_SITE_KEY : (string) $s['turnstile_site'],
		'secret' => defined( 'ICF_TURNSTILE_SECRET_KEY' ) ? (string) ICF_TURNSTILE_SECRET_KEY : (string) $s['turnstile_secret'],
	);
}

function icf_turnstile_on() {
	$k = icf_turnstile_keys();
	return '' !== $k['site'] && '' !== $k['secret'];
}

/** Comma-separated addresses → list of valid ones. */
function icf_parse_emails( $value ) {
	$list = array_filter( array_map( 'sanitize_email', explode( ',', (string) $value ) ), 'is_email' );
	return array_slice( array_values( array_unique( $list ) ), 0, 10 );
}

/** One field from the settings page → a clean field, or null if unusable. */
function icf_sanitize_field( $raw, &$used ) {
	if ( ! is_array( $raw ) ) {
		return null;
	}
	$scalar = function ( $key ) use ( $raw ) {
		return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
	};
	$type  = sanitize_key( $scalar( 'type' ) );
	$label = mb_substr( sanitize_text_field( $scalar( 'label' ) ), 0, 200 );
	if ( '' === $label || ! array_key_exists( $type, icf_field_types() ) ) {
		return null;
	}
	$id = substr( sanitize_key( $scalar( 'id' ) ), 0, 40 );
	while ( '' === $id || isset( $used[ $id ] ) ) {
		$id = 'f' . strtolower( wp_generate_password( 8, false ) );
	}
	$options = array();
	if ( in_array( $type, array( 'select', 'radio' ), true ) ) {
		$options = array_map( 'sanitize_text_field', explode( "\n", $scalar( 'options' ) ) );
		$options = array_slice( array_values( array_unique( array_filter( $options, 'strlen' ) ) ), 0, ICF_MAX_OPTIONS );
		if ( ! $options ) {
			return null;
		}
	}
	$used[ $id ] = true;
	return array(
		'id'          => $id,
		'type'        => $type,
		'label'       => $label,
		'placeholder' => mb_substr( sanitize_text_field( $scalar( 'placeholder' ) ), 0, 200 ),
		'required'    => empty( $raw['required'] ) ? 0 : 1,
		'options'     => $options,
	);
}

/** Runs on every save of the option, whoever makes it. */
function icf_sanitize_settings( $input ) {
	$old = icf_settings();
	if ( ! is_array( $input ) ) {
		return $old;
	}
	$text = function ( $key ) use ( $input ) {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
	};
	$notice = function ( $code, $message, $type = 'error' ) {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( ICF_OPTION, $code, $message, $type );
		}
	};
	$out = icf_defaults();

	// Fields.
	$used   = array();
	$fields = array();
	$rows   = isset( $input['fields'] ) && is_array( $input['fields'] ) ? array_slice( $input['fields'], 0, ICF_MAX_FIELDS ) : array();
	foreach ( $rows as $row ) {
		// Already-saved fields hold options as a list; the settings page sends one per line.
		if ( is_array( $row ) && isset( $row['options'] ) && is_array( $row['options'] ) ) {
			$row['options'] = implode( "\n", array_filter( $row['options'], 'is_scalar' ) );
		}
		$field = icf_sanitize_field( $row, $used );
		if ( $field ) {
			$fields[] = $field;
		} else {
			$notice( 'icf_field', __( 'A field was not saved: every field needs a label, and dropdown or choose-one fields need at least one option.', 'inspire-contact-form' ) );
		}
	}
	if ( ! $fields ) {
		$fields = $old['fields'];
		$notice( 'icf_nofields', __( 'The form needs at least one field, so your previous fields were kept.', 'inspire-contact-form' ) );
	}
	$out['fields'] = $fields;

	// Recipients: never end up with nowhere to send to.
	$emails = icf_parse_emails( $text( 'recipients' ) );
	if ( $emails ) {
		$out['recipients'] = implode( ', ', $emails );
	} else {
		$out['recipients'] = $old['recipients'];
		$notice( 'icf_recipients', __( 'That recipient was not a valid email address, so the previous one was kept.', 'inspire-contact-form' ) );
	}

	foreach ( array( 'subject', 'button', 'success', 'consent_text', 'autoreply_subject' ) as $key ) {
		$value = mb_substr( sanitize_text_field( $text( $key ) ), 0, 500 );
		if ( '' !== $value ) {
			$out[ $key ] = $value;
		}
	}
	$body = mb_substr( sanitize_textarea_field( $text( 'autoreply_text' ) ), 0, 5000 );
	if ( '' !== $body ) {
		$out['autoreply_text'] = $body;
	}

	$out['consent']   = empty( $input['consent'] ) ? 0 : 1;
	$out['autoreply'] = empty( $input['autoreply'] ) ? 0 : 1;
	$days             = absint( $text( 'retention' ) );
	$out['retention'] = in_array( $days, array( 30, 90, 180, 365 ), true ) ? $days : 90;

	// Turnstile. The secret is never printed back, so blank means "keep the saved one".
	$key_ok                  = '/^[A-Za-z0-9_-]{0,100}$/';
	$site                    = trim( $text( 'turnstile_site' ) );
	$secret                  = trim( $text( 'turnstile_secret' ) );
	$out['turnstile_site']   = preg_match( $key_ok, $site ) ? $site : $old['turnstile_site'];
	$out['turnstile_secret'] = '' !== $secret && preg_match( $key_ok, $secret ) ? $secret : $old['turnstile_secret'];
	if ( ! empty( $input['turnstile_clear'] ) || '' === $out['turnstile_site'] ) {
		$out['turnstile_secret'] = '';
	}
	return $out;
}

add_action( 'init', function () {
	register_setting( 'icf', ICF_OPTION, array(
		'type'              => 'array',
		'sanitize_callback' => 'icf_sanitize_settings',
		'show_in_rest'      => false,
		'default'           => array(),
	) );
} );
