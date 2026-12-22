<?php
/**
 * Runs when the plugin is deleted from the Plugins screen: removes its settings,
 * saved messages and counters, so no personal data is left behind.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'icf_settings' );
wp_clear_scheduled_hook( 'icf_daily_cleanup' );

$icf_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'icf_message' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the post type isn't registered during uninstall.
foreach ( $icf_ids as $icf_id ) {
	wp_delete_post( (int) $icf_id, true );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'icf_rl_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counters aren't in the options cache.
