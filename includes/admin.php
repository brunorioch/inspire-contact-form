<?php
/**
 * WP Admin: the settings page and the read-only Messages screens.
 */
defined( 'ABSPATH' ) || exit;

/**
 * A mailto: link to one address and nothing else. Addresses may legally contain
 * ? and &, which would otherwise let a sender add a hidden BCC to your reply.
 */
function icf_mailto( $email ) {
	return 'mailto:' . str_replace( '%40', '@', rawurlencode( $email ) );
}

/* ---------- Messages list ---------- */

add_filter( 'manage_' . ICF_CPT . '_posts_columns', function () {
	return array(
		'cb'          => '<input type="checkbox">',
		'title'       => __( 'From', 'inspire-contact-form' ),
		'icf_email'   => __( 'Email', 'inspire-contact-form' ),
		'icf_message' => __( 'Message', 'inspire-contact-form' ),
		'icf_sent'    => __( 'Emailed to you', 'inspire-contact-form' ),
		'date'        => __( 'Date', 'inspire-contact-form' ),
	);
} );

add_action( 'manage_' . ICF_CPT . '_posts_custom_column', function ( $column, $id ) {
	if ( 'icf_email' === $column ) {
		$email = (string) get_post_meta( $id, '_icf_email', true );
		if ( $email ) {
			echo '<a href="' . esc_url( icf_mailto( $email ) ) . '">' . esc_html( $email ) . '</a>';
		}
	} elseif ( 'icf_message' === $column ) {
		$longest = '';
		foreach ( icf_saved_rows( $id ) as $row ) {
			if ( __( 'Agreed to', 'inspire-contact-form' ) !== $row[0] && strlen( $row[1] ) > strlen( $longest ) ) {
				$longest = $row[1];
			}
		}
		echo esc_html( icf_plain( wp_trim_words( $longest, 16 ) ) );
	} elseif ( 'icf_sent' === $column ) {
		if ( get_post_meta( $id, '_icf_emailed', true ) ) {
			esc_html_e( 'Yes', 'inspire-contact-form' );
		} else {
			echo '<strong style="color:#b32d2e">' . esc_html__( 'Failed', 'inspire-contact-form' ) . '</strong>';
		}
	}
}, 10, 2 );

add_filter( 'post_row_actions', function ( $actions, $post ) {
	if ( ICF_CPT !== $post->post_type ) {
		return $actions;
	}
	unset( $actions['inline hide-if-no-js'], $actions['view'] );
	if ( isset( $actions['edit'] ) ) {
		$actions['edit'] = '<a href="' . esc_url( get_edit_post_link( $post->ID ) ) . '">' . esc_html__( 'Read', 'inspire-contact-form' ) . '</a>';
	}
	return $actions;
}, 10, 2 );

add_filter( 'bulk_actions-edit-' . ICF_CPT, function ( $actions ) {
	unset( $actions['edit'] );
	return $actions;
} );

add_filter( 'display_post_states', function ( $states, $post ) {
	return ICF_CPT === $post->post_type ? array() : $states;
}, 10, 2 );

function icf_saved_rows( $id ) {
	$rows = get_post_meta( $id, '_icf_rows', true );
	return is_array( $rows ) ? $rows : array();
}

/* ---------- One message (read-only) ---------- */

add_action( 'add_meta_boxes_' . ICF_CPT, function () {
	remove_meta_box( 'submitdiv', ICF_CPT, 'side' );
	remove_meta_box( 'slugdiv', ICF_CPT, 'normal' );
	add_meta_box( 'icf-message', __( 'Message', 'inspire-contact-form' ), 'icf_message_box', ICF_CPT, 'normal', 'high' );
} );

function icf_message_box( $post ) {
	echo '<table class="widefat striped" style="border:0"><tbody>';
	foreach ( icf_saved_rows( $post->ID ) as $row ) {
		echo '<tr><th scope="row" style="width:160px;vertical-align:top"><strong>' . esc_html( $row[0] ) . '</strong></th><td>' . nl2br( esc_html( icf_plain( $row[1] ) ) ) . '</td></tr>';
	}
	echo '</tbody></table><p>';
	$email = (string) get_post_meta( $post->ID, '_icf_email', true );
	if ( $email ) {
		echo '<a class="button button-primary" href="' . esc_url( icf_mailto( $email ) ) . '">' . esc_html__( 'Reply by email', 'inspire-contact-form' ) . '</a> ';
	}
	echo '<a class="button" href="' . esc_url( get_delete_post_link( $post->ID ) ) . '">' . esc_html__( 'Move to bin', 'inspire-contact-form' ) . '</a></p>';
	$goes = get_post_timestamp( $post ) + icf_settings()['retention'] * DAY_IN_SECONDS;
	/* translators: %s: date */
	echo '<p class="description">' . esc_html( sprintf( __( 'Deleted automatically on %s.', 'inspire-contact-form' ), wp_date( (string) get_option( 'date_format' ), $goes ) ) ) . '</p>';
}

/* ---------- Settings page ---------- */

add_action( 'admin_menu', function () {
	$hook = add_submenu_page( 'edit.php?post_type=' . ICF_CPT, __( 'Contact Form settings', 'inspire-contact-form' ), __( 'Form & settings', 'inspire-contact-form' ), 'manage_options', 'icf-settings', 'icf_settings_page' );
	add_action( 'admin_enqueue_scripts', function ( $current ) use ( $hook ) {
		if ( $current === $hook ) {
			wp_enqueue_style( 'icf-admin', ICF_URL . 'assets/admin.css', array(), ICF_VERSION );
			wp_enqueue_script( 'icf-admin', ICF_URL . 'assets/admin.js', array(), ICF_VERSION, true );
		}
	} );
} );

add_filter( 'plugin_action_links_' . plugin_basename( ICF_FILE ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( icf_settings_url() ) . '">' . esc_html__( 'Settings', 'inspire-contact-form' ) . '</a>' );
	return $links;
} );

function icf_settings_url( $args = array() ) {
	return add_query_arg( $args + array( 'post_type' => ICF_CPT, 'page' => 'icf-settings' ), admin_url( 'edit.php' ) );
}

add_action( 'admin_post_icf_test_email', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'inspire-contact-form' ), 403 );
	}
	check_admin_referer( 'icf_test_email' );
	$to = icf_parse_emails( icf_settings()['recipients'] );
	$ok = $to && wp_mail( $to, icf_one_line( sprintf( /* translators: %s: site name */ __( 'Test from the contact form on %s', 'inspire-contact-form' ), get_bloginfo( 'name' ) ) ), __( 'If you can read this, contact form messages will reach you.', 'inspire-contact-form' ), array( 'Content-Type: text/plain; charset=UTF-8' ) );
	wp_safe_redirect( icf_settings_url( array( 'icf_test' => $ok ? 'ok' : 'failed' ) ) );
	exit;
} );

/** One row of the field builder. $i is a number, or __i__ in the blank template. */
function icf_builder_row( $i, $f ) {
	$n = ICF_OPTION . '[fields][' . $i . ']';
	?>
	<li class="icf-row">
		<input type="hidden" name="<?php echo esc_attr( $n ); ?>[id]" value="<?php echo esc_attr( $f['id'] ); ?>">
		<label><span><?php esc_html_e( 'Label', 'inspire-contact-form' ); ?></span><input type="text" name="<?php echo esc_attr( $n ); ?>[label]" value="<?php echo esc_attr( $f['label'] ); ?>" maxlength="200" data-icf-label></label>
		<label><span><?php esc_html_e( 'Type', 'inspire-contact-form' ); ?></span><select name="<?php echo esc_attr( $n ); ?>[type]" data-icf-type>
			<?php foreach ( icf_field_types() as $type => $label ) : ?>
				<option value="<?php echo esc_attr( $type ); ?>"<?php selected( $f['type'], $type ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select></label>
		<label data-icf-placeholder><span><?php esc_html_e( 'Placeholder (optional)', 'inspire-contact-form' ); ?></span><input type="text" name="<?php echo esc_attr( $n ); ?>[placeholder]" value="<?php echo esc_attr( $f['placeholder'] ); ?>" maxlength="200"></label>
		<label class="icf-row__req"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[required]" value="1"<?php checked( $f['required'], 1 ); ?>> <?php esc_html_e( 'Required', 'inspire-contact-form' ); ?></label>
		<span class="icf-row__buttons">
			<button type="button" class="button" data-icf-move="-1" aria-label="<?php esc_attr_e( 'Move up', 'inspire-contact-form' ); ?>">↑</button>
			<button type="button" class="button" data-icf-move="1" aria-label="<?php esc_attr_e( 'Move down', 'inspire-contact-form' ); ?>">↓</button>
			<button type="button" class="button" data-icf-remove><?php esc_html_e( 'Remove', 'inspire-contact-form' ); ?></button>
		</span>
		<label class="icf-row__options" data-icf-options><span><?php esc_html_e( 'Options, one per line', 'inspire-contact-form' ); ?></span><textarea name="<?php echo esc_attr( $n ); ?>[options]" rows="4"><?php echo esc_textarea( implode( "\n", $f['options'] ) ); ?></textarea></label>
	</li>
	<?php
}

function icf_text_row( $key, $label, $value, $help = '', $type = 'text' ) {
	$id = 'icf-' . $key;
	echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
	if ( 'textarea' === $type ) {
		echo '<textarea class="large-text" rows="5" id="' . esc_attr( $id ) . '" name="' . esc_attr( ICF_OPTION . '[' . $key . ']' ) . '">' . esc_textarea( $value ) . '</textarea>';
	} else {
		echo '<input type="text" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( ICF_OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( $value ) . '">';
	}
	echo $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '';
	echo '</td></tr>';
}

function icf_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s         = icf_settings();
	$constants = defined( 'ICF_TURNSTILE_SITE_KEY' ) || defined( 'ICF_TURNSTILE_SECRET_KEY' );
	$test      = isset( $_GET['icf_test'] ) ? sanitize_key( $_GET['icf_test'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
	?>
	<div class="wrap icf-admin">
		<h1><?php esc_html_e( 'Contact Form', 'inspire-contact-form' ); ?></h1>
		<?php settings_errors( ICF_OPTION ); ?>
		<?php if ( isset( $_GET['settings-updated'] ) && ! get_settings_errors( ICF_OPTION ) ) : // phpcs:ignore WordPress.Security.NonceVerification -- display only. ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'inspire-contact-form' ); ?></p></div>
		<?php endif; ?>
		<?php if ( 'ok' === $test ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Test email handed to your mail service. Check your inbox.', 'inspire-contact-form' ); ?></p></div>
		<?php elseif ( 'failed' === $test ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The test email could not be sent. Check your site’s email (SMTP) settings.', 'inspire-contact-form' ); ?></p></div>
		<?php endif; ?>

		<?php if ( ! icf_parse_emails( $s['recipients'] ) ) : ?>
			<div class="notice notice-error"><p><?php esc_html_e( 'Messages aren’t being emailed to anyone: add a valid address under “Send messages to”. They are still saved under Messages.', 'inspire-contact-form' ); ?></p></div>
		<?php endif; ?>

		<p><?php esc_html_e( 'Add the “Contact Form” block to any page, or use the shortcode', 'inspire-contact-form' ); ?> <code>[inspire_contact_form]</code>.</p>

		<form method="post" action="options.php">
			<?php settings_fields( 'icf' ); ?>

			<h2><?php esc_html_e( 'Fields', 'inspire-contact-form' ); ?></h2>
			<ol class="icf-rows" id="icf-rows" data-max="<?php echo (int) ICF_MAX_FIELDS; ?>">
				<?php
				foreach ( $s['fields'] as $i => $field ) {
					icf_builder_row( $i, $field );
				}
				?>
			</ol>
			<template id="icf-row-template"><?php icf_builder_row( '__i__', array( 'id' => '', 'type' => 'text', 'label' => '', 'placeholder' => '', 'required' => 0, 'options' => array() ) ); ?></template>
			<p><button type="button" class="button" id="icf-add"><?php esc_html_e( 'Add a field', 'inspire-contact-form' ); ?></button></p>

			<h2><?php esc_html_e( 'Email to you', 'inspire-contact-form' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				icf_text_row( 'recipients', __( 'Send messages to', 'inspire-contact-form' ), $s['recipients'], __( 'Separate several addresses with commas.', 'inspire-contact-form' ) );
				icf_text_row( 'subject', __( 'Subject', 'inspire-contact-form' ), $s['subject'], __( '{name} is replaced with the sender’s name.', 'inspire-contact-form' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Wording', 'inspire-contact-form' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				icf_text_row( 'button', __( 'Button', 'inspire-contact-form' ), $s['button'] );
				icf_text_row( 'success', __( 'Message after sending', 'inspire-contact-form' ), $s['success'] );
				?>
			</table>

			<h2><?php esc_html_e( 'Privacy', 'inspire-contact-form' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Consent', 'inspire-contact-form' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( ICF_OPTION ); ?>[consent]" value="1"<?php checked( $s['consent'], 1 ); ?>> <?php esc_html_e( 'Show a required consent tick box', 'inspire-contact-form' ); ?></label></td></tr>
				<?php icf_text_row( 'consent_text', __( 'Consent wording', 'inspire-contact-form' ), $s['consent_text'], __( 'Words in {curly brackets} link to your privacy policy page.', 'inspire-contact-form' ) ); ?>
				<tr><th scope="row"><label for="icf-retention"><?php esc_html_e( 'Delete saved messages after', 'inspire-contact-form' ); ?></label></th><td><select id="icf-retention" name="<?php echo esc_attr( ICF_OPTION ); ?>[retention]">
					<?php foreach ( array( 30, 90, 180, 365 ) as $days ) : ?>
						<option value="<?php echo (int) $days; ?>"<?php selected( $s['retention'], $days ); ?>><?php /* translators: %d: number of days */ echo esc_html( sprintf( __( '%d days', 'inspire-contact-form' ), $days ) ); ?></option>
					<?php endforeach; ?>
				</select></td></tr>
			</table>

			<h2><?php esc_html_e( 'Cloudflare Turnstile (optional)', 'inspire-contact-form' ); ?></h2>
			<p><?php echo esc_html( icf_turnstile_on() ? __( 'Turnstile is on.', 'inspire-contact-form' ) : __( 'Turnstile is off. The honeypot, timing check and rate limits are always on; add keys here for stronger protection.', 'inspire-contact-form' ) ); ?></p>
			<?php if ( $constants ) : ?>
				<p><?php esc_html_e( 'The keys are set in wp-config.php.', 'inspire-contact-form' ); ?></p>
				<input type="hidden" name="<?php echo esc_attr( ICF_OPTION ); ?>[turnstile_site]" value="<?php echo esc_attr( $s['turnstile_site'] ); ?>">
			<?php else : ?>
				<table class="form-table" role="presentation">
					<?php icf_text_row( 'turnstile_site', __( 'Site key', 'inspire-contact-form' ), $s['turnstile_site'] ); ?>
					<tr><th scope="row"><label for="icf-turnstile_secret"><?php esc_html_e( 'Secret key', 'inspire-contact-form' ); ?></label></th><td>
						<input type="password" class="large-text" id="icf-turnstile_secret" name="<?php echo esc_attr( ICF_OPTION ); ?>[turnstile_secret]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $s['turnstile_secret'] ? __( 'Saved. Leave blank to keep it.', 'inspire-contact-form' ) : '' ); ?>">
						<?php if ( $s['turnstile_secret'] ) : ?>
							<p><label><input type="checkbox" name="<?php echo esc_attr( ICF_OPTION ); ?>[turnstile_clear]" value="1"> <?php esc_html_e( 'Remove the saved secret key', 'inspire-contact-form' ); ?></label></p>
						<?php endif; ?>
					</td></tr>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Auto-reply (optional)', 'inspire-contact-form' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Auto-reply', 'inspire-contact-form' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( ICF_OPTION ); ?>[autoreply]" value="1"<?php checked( $s['autoreply'], 1 ); ?>> <?php esc_html_e( 'Email the sender to say their message arrived', 'inspire-contact-form' ); ?></label>
				<p class="description"><?php esc_html_e( 'Only sent while Turnstile is on, and at most once a day to each address, so the form can’t be used to email strangers.', 'inspire-contact-form' ); ?></p></td></tr>
				<?php
				icf_text_row( 'autoreply_subject', __( 'Subject', 'inspire-contact-form' ), $s['autoreply_subject'] );
				icf_text_row( 'autoreply_text', __( 'Message', 'inspire-contact-form' ), $s['autoreply_text'], '', 'textarea' );
				?>
			</table>

			<?php submit_button(); ?>
		</form>

		<h2><?php esc_html_e( 'Check it works', 'inspire-contact-form' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="icf_test_email">
			<?php wp_nonce_field( 'icf_test_email' ); ?>
			<p><button class="button"><?php esc_html_e( 'Send a test email', 'inspire-contact-form' ); ?></button> <?php /* translators: %s: email addresses */ echo esc_html( sprintf( __( 'to %s', 'inspire-contact-form' ), $s['recipients'] ) ); ?></p>
		</form>
	</div>
	<?php
}
