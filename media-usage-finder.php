<?php
/**
 * Plugin Name: Media Usage Finder
 * Description: Find posts and pages that use a file from the Media Library.
 * Version: 1.0.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: media-usage-finder
 */

namespace Media_Usage_Finder;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-usage-matcher.php';

const AJAX_ACTION = 'media_usage_finder_lookup';
const BATCH_SIZE = 75;

add_filter( 'attachment_fields_to_edit', __NAMESPACE__ . '\\add_usage_link', 10, 2 );
add_action( 'wp_enqueue_media', __NAMESPACE__ . '\\enqueue_assets' );
add_action( 'wp_ajax_' . AJAX_ACTION, __NAMESPACE__ . '\\lookup' );

function add_usage_link( array $fields, \WP_Post $attachment ): array {
	if ( ! current_user_can( 'edit_post', $attachment->ID ) ) {
		return $fields;
	}

	$fields['media-usage-finder'] = array(
		'label' => esc_html__( 'Media usage', 'media-usage-finder' ),
		'input' => 'html',
		'html'  => sprintf(
			'<a id="attachments-%1$d-media-usage-finder" href="#media-usage-finder-dialog" class="media-usage-finder-link" data-attachment-id="%1$d" aria-haspopup="dialog">%2$s</a>',
			$attachment->ID,
			esc_html__( 'View media usage', 'media-usage-finder' )
		),
		'show_in_edit' => false,
	);

	return $fields;
}

function enqueue_assets(): void {
	wp_enqueue_style( 'media-usage-finder', plugins_url( 'assets/dialog.css', __FILE__ ), array(), '1.0.0' );
	wp_enqueue_script( 'media-usage-finder', plugins_url( 'assets/dialog.js', __FILE__ ), array(), '1.0.0', true );
	wp_localize_script(
		'media-usage-finder',
		'MediaUsageFinder',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'action' => AJAX_ACTION,
			'nonce' => wp_create_nonce( AJAX_ACTION ),
			'strings' => array(
				'title' => __( 'Media usage', 'media-usage-finder' ),
				'close' => __( 'Close', 'media-usage-finder' ),
				'searching' => __( 'Checking posts and pages…', 'media-usage-finder' ),
				'empty' => __( 'No references found in the posts and pages you can access.', 'media-usage-finder' ),
				'done' => __( 'Search complete.', 'media-usage-finder' ),
				'error' => __( 'The search could not finish. Close this window and try again.', 'media-usage-finder' ),
			),
		)
	);
}

function lookup(): void {
	check_ajax_referer( AJAX_ACTION, 'nonce' );

	$attachment_id = request_id( 'attachment' );
	$attachment = get_post( $attachment_id );
	if ( ! $attachment_id || ! $attachment || 'attachment' !== $attachment->post_type || ! current_user_can( 'edit_post', $attachment_id ) ) {
		wp_send_json_error( null, 403 );
	}

	$source_site = get_current_blog_id();
	$site_id = request_id( 'site' );
	$after = request_id( 'after' );
	$matcher = new Usage_Matcher( $attachment_id );
	$results = array();
	$next = null;

	if ( ! is_multisite() ) {
		list( $results, $after ) = scan_posts( $matcher, $after, true );
		if ( $after ) {
			$next = array( 'site' => $source_site, 'after' => $after );
		}
	} else {
		$network_id = get_current_network_id();
		$site = $after ? get_site( $site_id ) : next_site( $network_id, $site_id );

		if ( $site && (int) $site->site_id === $network_id ) {
			$site_id = (int) $site->blog_id;
			$local = $site_id === $source_site;
			$after_id = 0;

			if ( $local || ( ! $site->archived && ! $site->spam && ! $site->deleted &&
				( is_super_admin() || is_user_member_of_blog( get_current_user_id(), $site_id ) ) ) ) {
				if ( ! $local ) {
					switch_to_blog( $site_id );
				}

				try {
					if ( $local || current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'upload_files' ) ) {
						list( $results, $after_id ) = scan_posts( $matcher, $after, $local );
					}
				} finally {
					if ( ! $local ) {
						restore_current_blog();
					}
				}
			}

			$next = array( 'site' => $site_id, 'after' => $after_id );
		}
	}

	wp_send_json_success( array( 'results' => $results, 'next' => $next ) );
}

function request_id( string $key ): int {
	$value = $_POST[ $key ] ?? '';
	return is_string( $value ) && ctype_digit( $value ) ? (int) $value : 0;
}

function next_site( int $network_id, int $after ): ?\WP_Site {
	global $wpdb;

	if ( ! is_super_admin() ) {
		$site_ids = array_keys( get_blogs_of_user( get_current_user_id() ) );
		$site_ids[] = get_current_blog_id();
		sort( $site_ids, SORT_NUMERIC );
		foreach ( $site_ids as $id ) {
			if ( $id <= $after ) {
				continue;
			}

			$site = get_site( $id );
			if ( $site && (int) $site->site_id === $network_id && ! $site->archived && ! $site->spam && ! $site->deleted ) {
				return $site;
			}
		}
		return null;
	}

	// Keyset pagination keeps the lookup independent of network size.
	$id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT blog_id FROM {$wpdb->blogs} WHERE site_id = %d AND blog_id > %d AND archived = '0' AND spam = '0' AND deleted = '0' ORDER BY blog_id LIMIT 1",
			$network_id,
			$after
		)
	);

	return $id ? get_site( (int) $id ) : null;
}

function scan_posts( Usage_Matcher $matcher, int $after, bool $local ): array {
	global $wpdb;

	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			WHERE ID > %d AND post_type IN ('post', 'page')
			AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
			ORDER BY ID ASC LIMIT %d",
			$after,
			BATCH_SIZE + 1
		)
	);

	$more = count( $ids ) > BATCH_SIZE;
	$ids = array_map( 'intval', array_slice( $ids, 0, BATCH_SIZE ) );
	_prime_post_caches( $ids, false, true );

	$results = array();
	$site_name = is_multisite() ? get_bloginfo( 'name', 'raw' ) : '';
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			continue;
		}

		$can_edit = current_user_can( 'edit_post', $id );
		$status = get_post_status_object( $post->post_status );
		$public = $status && $status->public && '' === $post->post_password;
		if ( ! $can_edit && ! $public && ( ! $status || ! $status->private || ! current_user_can( 'read_post', $id ) || $post->post_password ) ) {
			continue;
		}

		if ( ! $matcher->matches_post( $post, $local ) ) {
			continue;
		}

		$type = get_post_type_object( $post->post_type );
		$results[] = array(
			'title' => display_text( $post->post_title ) ?: __( '(no title)', 'media-usage-finder' ),
			'type' => $type ? $type->labels->singular_name : $post->post_type,
			'status' => $status ? $status->label : $post->post_status,
			'site' => display_text( $site_name ),
			'url' => $can_edit ? ( get_edit_post_link( $id, 'raw' ) ?: '' ) : ( $public ? get_permalink( $post ) : '' ),
		);
	}

	return array( $results, $more ? end( $ids ) : 0 );
}

function display_text( string $value ): string {
	return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}
