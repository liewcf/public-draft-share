<?php
/**
 * Uninstall routine for Public Draft Share.
 *
 * @package PublicDraftShare
 */

// If uninstall not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Cleanup for a single site: delete meta and options.
 *
 * @return void
 */
function pds_uninstall_site() {
	// Scheduled arguments contain private links, including links on older routes.
	wp_unschedule_hook( 'pds_purge_expired_url' );
	delete_post_meta_by_key( '_pds_token' );
	delete_post_meta_by_key( '_pds_expires' );
	delete_post_meta_by_key( '_pds_versions' );
	delete_option( 'pds_rewrite_version' );
}

// Handle single site or multisite network uninstall.
if ( is_multisite() ) {
	$pds_offset = 0;
	do {
		$pds_site_ids = get_sites(
			array(
				'fields'  => 'ids',
				'orderby' => 'id',
				'order'   => 'ASC',
				'number'  => 100,
				'offset'  => $pds_offset,
			)
		);
		foreach ( $pds_site_ids as $pds_site_id ) {
			switch_to_blog( (int) $pds_site_id );
			try {
				pds_uninstall_site();
			} finally {
				restore_current_blog();
			}
		}
		$pds_count   = count( $pds_site_ids );
		$pds_offset += $pds_count;
	} while ( 100 === $pds_count );
} else {
	pds_uninstall_site();
}
