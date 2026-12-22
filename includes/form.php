<?php
/**
 * The form itself: shortcode, block and markup.
 */
defined( 'ABSPATH' ) || exit;

/** Result of a submission on this request, so the form can show errors and keep what was typed. */
function icf_state( $set = null ) {
	static $state = array( 'values' => array(), 'errors' => array(), 'message' => '', 'about' => 0 );
	if ( is_array( $set ) ) {
		$state = array_merge( $state, $set );
	}
	return $state;
}

add_action( 'init', function () {
	add_shortcode( 'inspire_contact_form', 'icf_render' );

	wp_register_style( 'icf-form', ICF_URL . 'assets/form.css', array(), ICF_VERSION );
	wp_register_script( 'icf-form', ICF_URL . 'assets/form.js', array(), ICF_VERSION, true );
	wp_register_script( 'icf-block', ICF_URL . 'assets/block.js', array( 'wp-blocks', 'wp-element', 'wp-server-side-render', 'wp-block-editor' ), ICF_VERSION, true );
	register_block_type( 'inspire/contact-form', array(
		'api_version'     => 3,
		'title'           => __( 'Contact Form', 'inspire-contact-form' ),
		'category'        => 'widgets',
		'icon'            => 'email',
		'supports'        => array( 'html' => false ),
		'editor_script'   => 'icf-block',
		'style'           => 'icf-form',
		'render_callback' => 'icf_render',
	) );
} );

/**
 * "Asking about" link target, e.g. /contact/?about=123.
 * Only the ID is accepted; the name shown comes from the published item itself,
 * so a crafted link can't put words on the page or in the email.
 */
function icf_about_post( $id ) {
	$post = $id ? get_post( $id ) : null;
	return $post && is_post_publicly_viewable( $post ) && '' === $post->post_password ? $post : null;
}

function icf_consent_html() {
	$text = esc_html( icf_settings()['consent_text'] );
	$url  = get_privacy_policy_url();
	return preg_replace_callback( '/\{([^{}]+)\}/', function ( $m ) use ( $url ) {
		return $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . $m[1] . '</a>' : $m[1];
	}, $text );
}

function icf_render() {
	static $n = 0;
	$n++;
	$s     = icf_settings();
	$state = icf_state();
	$uid   = 'icf-' . $n;

	wp_enqueue_style( 'icf-form' );

	// After a successful send without JavaScript.
	if ( isset( $_GET['icf'] ) && 'sent' === $_GET['icf'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only, compared to a fixed word.
		return '<div class="icf" id="' . esc_attr( $uid ) . '"><p class="icf__message icf__message--ok" role="status">' . esc_html( $s['success'] ) . '</p></div>';
	}

	wp_enqueue_script( 'icf-form' );
	$turnstile = icf_turnstile_on();
	if ( $turnstile ) {
		wp_enqueue_script( 'icf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'strategy' => 'defer', 'in_footer' => true ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters -- Cloudflare's URL must not be versioned or self-hosted.
	}

	$about_id = $state['about'] ? $state['about'] : ( isset( $_GET['about'] ) && is_scalar( $_GET['about'] ) ? absint( $_GET['about'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only, public posts only.
	$about    = icf_about_post( $about_id );

	ob_start();
	?>
	<div class="icf" id="<?php echo esc_attr( $uid ); ?>">
		<form class="icf__form" method="post" action="#<?php echo esc_attr( $uid ); ?>" data-offline="<?php esc_attr_e( 'Sorry, your message couldn’t be sent. Please check your connection and try again.', 'inspire-contact-form' ); ?>" novalidate>
			<p class="icf__message icf__message--error" role="alert"<?php echo $state['message'] ? '' : ' hidden'; ?>><?php echo esc_html( $state['message'] ); ?></p>

			<?php if ( $about ) : ?>
				<p class="icf__about"><?php esc_html_e( 'Asking about:', 'inspire-contact-form' ); ?> <strong><?php echo esc_html( wp_strip_all_tags( get_the_title( $about ) ) ); ?></strong></p>
				<input type="hidden" name="icf_about" value="<?php echo esc_attr( (string) $about->ID ); ?>">
			<?php endif; ?>

			<?php
			foreach ( $s['fields'] as $field ) {
				icf_render_field( $field, $uid, $state );
			}
			if ( $s['consent'] ) :
				$error = $state['errors']['consent'] ?? '';
				?>
				<div class="icf__field icf__field--checkbox" data-icf-field="consent">
					<label class="icf__check"><input type="checkbox" name="icf_consent" value="1" required aria-required="true"<?php icf_error_attrs( $uid . '-consent', $error ); ?>> <span><?php echo wp_kses( icf_consent_html(), array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) ) ); ?></span></label>
					<?php icf_error_line( $uid . '-consent', $error ); ?>
				</div>
			<?php endif; ?>

			<div class="icf__extra" aria-hidden="true">
				<label><?php esc_html_e( 'Leave this empty', 'inspire-contact-form' ); ?> <input type="text" name="icf_extra" value="" tabindex="-1" autocomplete="off"></label>
			</div>

			<?php if ( $turnstile ) : ?>
				<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( icf_turnstile_keys()['site'] ); ?>" data-theme="light"></div>
			<?php endif; ?>

			<input type="hidden" name="icf_form" value="1">
			<input type="hidden" name="icf_token" value="<?php echo esc_attr( icf_make_token( (bool) $state['message'] ) ); ?>">
			<input type="hidden" name="icf_nonce" value="<?php echo esc_attr( wp_create_nonce( 'icf_send' ) ); ?>">
			<button type="submit" class="icf__button"><?php echo esc_html( $s['button'] ); ?></button>
		</form>
	</div>
	<?php
	return (string) ob_get_clean();
}

function icf_error_attrs( $id, $error ) {
	echo ' aria-describedby="' . esc_attr( $id ) . '-error"';
	if ( $error ) {
		echo ' aria-invalid="true"';
	}
}

function icf_error_line( $id, $error ) {
	echo '<span class="icf__error" id="' . esc_attr( $id ) . '-error"' . ( $error ? '' : ' hidden' ) . '>' . esc_html( $error ) . '</span>';
}

function icf_render_field( $field, $uid, $state ) {
	$id       = $uid . '-' . $field['id'];
	$name     = 'icf[' . $field['id'] . ']';
	$value    = $state['values'][ $field['id'] ] ?? '';
	$error    = $state['errors'][ $field['id'] ] ?? '';
	$required = $field['required'] ? ' required aria-required="true"' : '';
	$optional = $field['required'] ? '' : ' <span class="icf__optional">' . esc_html__( '(optional)', 'inspire-contact-form' ) . '</span>';
	$auto     = array( 'email' => 'email', 'tel' => 'tel' );
	$auto     = $auto[ $field['type'] ] ?? ( 'name' === $field['id'] ? 'name' : '' );
	?>
	<div class="icf__field icf__field--<?php echo esc_attr( $field['type'] ); ?>" data-icf-field="<?php echo esc_attr( $field['id'] ); ?>">
	<?php if ( 'checkbox' === $field['type'] ) : ?>
		<label class="icf__check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1"<?php checked( $value, '1' ); ?><?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed string. ?><?php icf_error_attrs( $id, $error ); ?>> <span><?php echo esc_html( $field['label'] ); ?></span></label>
	<?php elseif ( 'radio' === $field['type'] ) : ?>
		<fieldset<?php icf_error_attrs( $id, $error ); ?>>
			<legend><?php echo esc_html( $field['label'] ) . $optional; // phpcs:ignore WordPress.Security.EscapeOutput -- $optional is built from escaped text. ?></legend>
			<?php foreach ( $field['options'] as $option ) : ?>
				<label class="icf__check"><input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $option ); ?>"<?php checked( $value, $option ); ?><?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed string. ?>> <span><?php echo esc_html( $option ); ?></span></label>
			<?php endforeach; ?>
		</fieldset>
	<?php else : ?>
		<label class="icf__label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ) . $optional; // phpcs:ignore WordPress.Security.EscapeOutput -- $optional is built from escaped text. ?></label>
		<?php if ( 'textarea' === $field['type'] ) : ?>
			<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="5" maxlength="<?php echo (int) icf_max_length( 'textarea' ); ?>" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>"<?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed string. ?><?php icf_error_attrs( $id, $error ); ?>><?php echo esc_textarea( $value ); ?></textarea>
		<?php elseif ( 'select' === $field['type'] ) : ?>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"<?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed string. ?><?php icf_error_attrs( $id, $error ); ?>>
				<option value=""><?php echo esc_html( $field['placeholder'] ? $field['placeholder'] : __( 'Please choose', 'inspire-contact-form' ) ); ?></option>
				<?php foreach ( $field['options'] as $option ) : ?>
					<option value="<?php echo esc_attr( $option ); ?>"<?php selected( $value, $option ); ?>><?php echo esc_html( $option ); ?></option>
				<?php endforeach; ?>
			</select>
		<?php else : ?>
			<input type="<?php echo esc_attr( $field['type'] ); ?>" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" maxlength="<?php echo (int) icf_max_length( $field['type'] ); ?>" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>"<?php echo $auto ? ' autocomplete="' . esc_attr( $auto ) . '"' : ''; ?><?php echo $required; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed string. ?><?php icf_error_attrs( $id, $error ); ?>>
		<?php endif; ?>
	<?php endif; ?>
		<?php icf_error_line( $id, $error ); ?>
	</div>
	<?php
}
