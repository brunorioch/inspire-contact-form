<?php
/**
 * Plugin Name:       INSPIRE Contact Form
 * Plugin URI:        https://inspiredm.co.uk
 * Description:       One simple, secure contact form. Add, reorder and remove fields from a settings page, place it with a block or [inspire_contact_form]. Honeypot, timing check, rate limiting and optional Cloudflare Turnstile. Messages are emailed and kept for a limited time.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Tested up to:      7.2
 * Requires PHP:      7.4
 * Author:            INSPIRE
 * Author URI:        https://inspiredm.co.uk
 * License:           GPL-2.0-or-later
 * Text Domain:       inspire-contact-form
 */

defined( 'ABSPATH' ) || exit;

define( 'ICF_VERSION', '1.0.0' );
define( 'ICF_FILE', __FILE__ );
define( 'ICF_PATH', plugin_dir_path( __FILE__ ) );
define( 'ICF_URL', plugin_dir_url( __FILE__ ) );
define( 'ICF_OPTION', 'icf_settings' );
define( 'ICF_CPT', 'icf_message' );
define( 'ICF_CRON', 'icf_daily_cleanup' );
define( 'ICF_UPDATE_REPO', 'https://github.com/brunorioch/inspire-contact-form/' );

require_once ICF_PATH . 'includes/settings.php';
require_once ICF_PATH . 'includes/security.php';
require_once ICF_PATH . 'includes/form.php';
require_once ICF_PATH . 'includes/submit.php';
require_once ICF_PATH . 'includes/messages.php';
if ( is_admin() ) {
	require_once ICF_PATH . 'includes/admin.php';
}

/**
 * Self-updates from GitHub releases (Plugin Update Checker library).
 * To release: see release.sh.
 */
function icf_init_updater() {
	$file = ICF_PATH . 'lib/plugin-update-checker/plugin-update-checker.php';
	if ( ! file_exists( $file ) ) {
		return;
	}
	require_once $file;
	$checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker( ICF_UPDATE_REPO, __FILE__, 'inspire-contact-form' );
	$checker->getVcsApi()->enableReleaseAssets( '/inspire-contact-form.*\.zip($|[?&#])/i' );
	if ( defined( 'ICF_GITHUB_TOKEN' ) && ICF_GITHUB_TOKEN ) {
		$checker->setAuthentication( ICF_GITHUB_TOKEN );
	}
}
icf_init_updater();

register_activation_hook( __FILE__, 'icf_schedule_cleanup' );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( ICF_CRON );
} );
