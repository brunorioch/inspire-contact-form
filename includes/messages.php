<?php
/**
 * Saved messages: admin-only storage, automatic deletion, and WordPress's
 * personal-data export and erase tools.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
	$admin = 'manage_options';
	register_post_type( ICF_CPT, array(
		'labels'              => array(
			'name'               => __( 'Messages', 'inspire-contact-form' ),
			'singular_name'      => __( 'Message', 'inspire-contact-form' ),
			'menu_name'          => __( 'Contact Form', 'inspire-contact-form' ),
			'all_items'          => __( 'Messages', 'inspire-contact-form' ),
			'edit_item'          => __( 'Message', 'inspire-contact-form' ),
			'search_items'       => __( 'Search messages', 'inspire-contact-form' ),
			'not_found'          => __( 'No messages yet.', 'inspire-contact-form' ),
			'not_found_in_trash' => __( 'No messages in the bin.', 'inspire-contact-form' ),
		),
		'public'              => false,
		'publicly_queryable'  => false,
		'exclude_from_search' => true,
		'show_ui'             => true,
		'show_in_nav_menus'   => false,
		'show_in_admin_bar'   => false,
		'show_in_rest'        => false,
		'can_export'          => false,
		'has_archive'         => false,
		'rewrite'             => false,
		'query_var'           => false,
		'menu_icon'           => 'dashicons-email',
		'menu_position'       => 26,
		'supports'            => false,
		'map_meta_cap'        => false,
		// Messages hold personal details, so administrators only, for everything.
		'capabilities'        => array(
			'edit_post'              => $admin,
			'read_post'              => $admin,
			'delete_post'            => $admin,
			'edit_posts'             => $admin,
			'edit_others_posts'      => $admin,
			'publish_posts'          => $admin,
			'read_private_posts'     => $admin,
			'delete_posts'           => $admin,
			'delete_private_posts'   => $admin,
			'delete_published_posts' => $admin,
			'delete_others_posts'    => $admin,
			'edit_private_posts'     => $admin,
			'edit_published_posts'   => $admin,
			'create_posts'           => 'do_not_allow',
		),
	) );
	icf_schedule_cleanup();
} );

/** @return int Post ID, or 0. */
function icf_save_message( $values, $s, $about ) {
	$name  = icf_sender_name( $values, $s['fields'] );
	$email = icf_first_value( $values, $s['fields'], 'email' );
	$id    = wp_insert_post( wp_slash( array(
		'post_type'   => ICF_CPT,
		'post_status' => 'private',
		'post_author' => 0,
		'post_title'  => '' !== $name ? $name : ( $email ? $email : __( 'Message', 'inspire-contact-form' ) ),
		'meta_input'  => array(
			'_icf_rows'  => icf_rows( $values, $s, $about ),
			'_icf_email' => strtolower( $email ),
		),
	) ) );
	return is_wp_error( $id ) ? 0 : (int) $id;
}

/* ---------- Automatic deletion ---------- */

function icf_schedule_cleanup() {
	if ( ! wp_next_scheduled( ICF_CRON ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', ICF_CRON );
	}
}

add_action( ICF_CRON, 'icf_cleanup' );
function icf_cleanup() {
	icf_clear_old_counts();
	do {
		$ids = get_posts( array(
			'post_type'        => ICF_CPT,
			'post_status'      => array( 'private', 'trash', 'publish', 'draft', 'pending', 'future' ),
			'fields'           => 'ids',
			'posts_per_page'   => 100,
			'suppress_filters' => true,
			'date_query'       => array( array( 'column' => 'post_date', 'before' => icf_settings()['retention'] . ' days ago' ) ),
		) );
		$deleted = 0;
		foreach ( $ids as $id ) {
			$deleted += wp_delete_post( $id, true ) ? 1 : 0;
		}
	} while ( $deleted && 100 === count( $ids ) );
}

/* ---------- Tools → Export / Erase Personal Data ---------- */

function icf_messages_for( $email ) {
	return get_posts( array(
		'post_type'      => ICF_CPT,
		'post_status'    => array( 'private', 'trash', 'publish', 'draft' ),
		'posts_per_page' => 100,
		'meta_key'       => '_icf_email', // phpcs:ignore WordPress.DB.SlowDBQuery -- rare admin request.
		'meta_value'     => strtolower( $email ), // phpcs:ignore WordPress.DB.SlowDBQuery -- rare admin request.
	) );
}

add_filter( 'wp_privacy_personal_data_exporters', function ( $list ) {
	$list['inspire-contact-form'] = array(
		'exporter_friendly_name' => __( 'Contact form messages', 'inspire-contact-form' ),
		'callback'               => function ( $email ) {
			$items = array();
			foreach ( icf_messages_for( $email ) as $post ) {
				$data = array( array( 'name' => __( 'Sent', 'inspire-contact-form' ), 'value' => $post->post_date ) );
				foreach ( (array) get_post_meta( $post->ID, '_icf_rows', true ) as $row ) {
					$data[] = array( 'name' => $row[0], 'value' => $row[1] );
				}
				$items[] = array(
					'group_id'    => 'icf',
					'group_label' => __( 'Contact form messages', 'inspire-contact-form' ),
					'item_id'     => 'icf-' . $post->ID,
					'data'        => $data,
				);
			}
			return array( 'data' => $items, 'done' => true );
		},
	);
	return $list;
} );

add_filter( 'wp_privacy_personal_data_erasers', function ( $list ) {
	$list['inspire-contact-form'] = array(
		'eraser_friendly_name' => __( 'Contact form messages', 'inspire-contact-form' ),
		'callback'             => function ( $email ) {
			$posts   = icf_messages_for( $email );
			$removed = 0;
			foreach ( $posts as $post ) {
				$removed += wp_delete_post( $post->ID, true ) ? 1 : 0;
			}
			return array(
				'items_removed'  => $removed > 0,
				'items_retained' => $removed < count( $posts ),
				'messages'       => array(),
				'done'           => count( $posts ) < 100 || 0 === $removed,
			);
		},
	);
	return $list;
} );
