<?php
/**
 * Run with WP-CLI eval-file on a disposable local WordPress install only.
 *
 * @package PublicDraftShare
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || '1' !== getenv( 'PDS_TEST' ) ) {
	exit( 1 );
}

if ( ! class_exists( 'PDS\Core' ) ) {
	WP_CLI::error( 'Activate Public Draft Share first.' );
}

$pds_core = PDS\Core::instance();
$pds_id   = wp_insert_post(
	array(
		'post_title'  => 'Temporary PDS regression fixture',
		'post_status' => 'future',
		'post_date'   => wp_date( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
	)
);
if ( ! $pds_id ) {
	WP_CLI::error( 'Could not create a scheduled post.' );
}

$pds_failed   = 0;
$pds_check    = static function ( $ok, $label ) use ( &$pds_failed ) {
	WP_CLI::log( ( $ok ? 'PASS ' : 'FAIL ' ) . $label );
	if ( ! $ok ) {
		++$pds_failed;
	}
};
$pds_reject   = static function ( $key ) use ( $pds_id ) {
	return static function ( $result, $id, $meta_key ) use ( $pds_id, $key ) {
		return $pds_id === $id && $key === $meta_key ? false : $result;
	};
};
$pds_expiry   = $pds_reject( '_pds_expires' );
$pds_token    = $pds_reject( '_pds_token' );
$pds_deadline = time() + HOUR_IN_SECONDS;
$pds_hook     = 'pds_purge_expired_url';
$pds_route    = static function () {
	return 'pds-test-route';
};
$pds_purged   = array();
$pds_capture  = static function ( $url ) use ( &$pds_purged ) {
	$pds_purged[] = $url;
};

try {
	add_filter( 'update_post_metadata', $pds_expiry, 10, 3 );
	add_filter( 'add_post_metadata', $pds_expiry, 10, 3 );
	$pds_result = $pds_core->set_share_link( $pds_id, $pds_deadline );
	remove_filter( 'update_post_metadata', $pds_expiry );
	remove_filter( 'add_post_metadata', $pds_expiry );
	$pds_check( ! $pds_result && ! $pds_core->get_share_url( $pds_id ), 'Failed deadline write cannot issue a link' );

	$pds_core->set_share_link( $pds_id, $pds_deadline );
	$pds_link = $pds_core->get_share_url( $pds_id );
	$pds_args = array( remove_query_arg( 'v', $pds_link ), $pds_id );
	$pds_check( $pds_link && wp_next_scheduled( $pds_hook, $pds_args ) === $pds_deadline, 'Timed link has a matching purge' );

	add_filter( 'delete_post_metadata', $pds_token, 10, 3 );
	$pds_result = $pds_core->disable_share_link( $pds_id );
	$pds_check(
		! $pds_result && $pds_link === $pds_core->get_share_url( $pds_id )
		&& (int) get_post_meta( $pds_id, '_pds_expires', true ) === $pds_deadline
		&& wp_next_scheduled( $pds_hook, $pds_args ) === $pds_deadline,
		'Failed revocation preserves the deadline and purge'
	);
	$pds_result = $pds_core->set_share_link( $pds_id, 0 );
	remove_filter( 'delete_post_metadata', $pds_token );
	$pds_check( ! $pds_result && (int) get_post_meta( $pds_id, '_pds_expires', true ) === $pds_deadline, 'Failed retirement cannot extend access' );

	$pds_core->set_share_link( $pds_id, $pds_deadline );
	$pds_new = $pds_core->get_share_url( $pds_id );
	$pds_check( $pds_new && $pds_new !== $pds_link, 'Replacement accepts an unchanged deadline' );
	add_action( 'litespeed_purge_url', $pds_capture );
	do_action( $pds_hook, $pds_args[0], $pds_id );
	$pds_check( $pds_new === $pds_core->get_share_url( $pds_id ) && ! in_array( $pds_new, $pds_purged, true ), 'Delayed job leaves the replacement alone' );

	$pds_purged = array();
	$pds_args   = array( remove_query_arg( 'v', $pds_new ), $pds_id );
	add_filter( 'pds_route_base', $pds_route );
	$pds_core->disable_share_link( $pds_id );
	remove_filter( 'pds_route_base', $pds_route );
	$pds_check( ! wp_next_scheduled( $pds_hook, $pds_args ) && in_array( $pds_new, $pds_purged, true ), 'Disable purges and unschedules the original route' );

	$pds_core->set_share_link( $pds_id, $pds_deadline );
	add_filter( 'update_post_metadata', $pds_token, 10, 3 );
	add_filter( 'add_post_metadata', $pds_token, 10, 3 );
	$pds_result = $pds_core->set_share_link( $pds_id, 0 );
	remove_filter( 'update_post_metadata', $pds_token );
	remove_filter( 'add_post_metadata', $pds_token );
	$pds_check( ! $pds_result && ! $pds_core->get_share_url( $pds_id ), 'Failed replacement token cannot extend access' );

	$pds_core->set_share_link( $pds_id, 0 );
	$pds_check( (bool) $pds_core->get_share_url( $pds_id ), 'Explicit Never remains valid' );
	delete_post_meta( $pds_id, '_pds_expires' );
	$pds_check( ! $pds_core->get_share_url( $pds_id ), 'Missing deadline denies access' );
	update_post_meta( $pds_id, '_pds_expires', 'bad' );
	$pds_check( ! $pds_core->get_share_url( $pds_id ), 'Malformed deadline denies access' );
	update_post_meta( $pds_id, '_pds_expires', time() - 1 );
	$pds_core->remember_version( $pds_id );
	$pds_check( ! metadata_exists( 'post', $pds_id, '_pds_versions' ), 'Expired links stop collecting versions' );

	// Simulate a second editor completing a timed share during a Never request.
	$pds_core->disable_share_link( $pds_id );
	$pds_issued = null;
	$pds_nested = static function ( $result, $id, $key ) use ( $pds_core, $pds_id, $pds_deadline, &$pds_issued ) {
		if ( $id === $pds_id && '_pds_expires' === $key && null === $pds_issued ) {
			$pds_issued = false;
			$pds_issued = $pds_core->set_share_link( $id, $pds_deadline );
		}
		if ( $id === $pds_id && '_pds_token' === $key && $pds_issued ) {
			return false;
		}
		return $result;
	};
	add_filter( 'update_post_metadata', $pds_nested, 10, 3 );
	add_filter( 'add_post_metadata', $pds_nested, 10, 3 );
	$pds_result = $pds_core->set_share_link( $pds_id, 0 );
	remove_filter( 'update_post_metadata', $pds_nested );
	remove_filter( 'add_post_metadata', $pds_nested );
	$pds_check(
		$pds_issued && ! $pds_result && ( ! $pds_core->get_share_url( $pds_id ) || get_post_meta( $pds_id, '_pds_expires', true ) === (string) $pds_deadline ),
		'Overlapping creation cannot extend the other editor’s timed share'
	);

	$pds_core->set_share_link( $pds_id, $pds_deadline );
	$pds_args = array( remove_query_arg( 'v', $pds_core->get_share_url( $pds_id ) ), $pds_id );
	$pds_hold = static function ( $result, $time, $hook, $args ) use ( $pds_args, $pds_hook ) {
		return $hook === $pds_hook && $args === $pds_args ? false : $result;
	};
	add_filter( 'pre_unschedule_event', $pds_hold, 10, 4 );
	$pds_result = $pds_core->disable_share_link( $pds_id );
	remove_filter( 'pre_unschedule_event', $pds_hold );
	$pds_check( ! $pds_result && ! $pds_core->get_share_url( $pds_id ) && wp_next_scheduled( $pds_hook, $pds_args ), 'A failed unschedule revokes access and reports incomplete cleanup' );
	add_filter( 'pds_route_base', $pds_route );
	$pds_core->disable_share_link( $pds_id );
	remove_filter( 'pds_route_base', $pds_route );
	$pds_check( ! wp_next_scheduled( $pds_hook, $pds_args ), 'A retry finds the exact pending event across a route change' );

	// WordPress checks uniqueness before firing add_post_meta, then inserts.
	$pds_core->disable_share_link( $pds_id );
	$pds_first  = null;
	$pds_insert = static function ( $id, $key ) use ( $pds_id, $pds_deadline, $pds_core, &$pds_first ) {
		if ( $id === $pds_id && '_pds_expires' === $key && null === $pds_first ) {
			$pds_first = false;
			$pds_first = $pds_core->set_share_link( $id, $pds_deadline );
		}
	};
	add_action( 'add_post_meta', $pds_insert, 10, 2 );
	$pds_late = $pds_core->set_share_link( $pds_id, 0 );
	remove_action( 'add_post_meta', $pds_insert );
	$pds_check( ! $pds_late && $pds_first && $pds_core->get_share_url( $pds_id, $pds_first ), 'A competing first insert preserves the winning timed link' );
	$pds_check( (bool) $pds_core->set_share_link( $pds_id, 0 ), 'A normal creation still succeeds after an insert conflict' );
	$pds_core->disable_share_link( $pds_id );

	$pds_job     = null;
	$pds_disable = static function ( $result, $event ) use ( $pds_id, $pds_hook, $pds_core, &$pds_job ) {
		if ( $event->hook === $pds_hook && $event->args[1] === $pds_id ) {
			$pds_job = $event->args;
			$pds_core->disable_share_link( $pds_id );
		}
		return $result;
	};
	add_filter( 'pre_schedule_event', $pds_disable, 10, 2 );
	$pds_late = $pds_core->set_share_link( $pds_id, $pds_deadline );
	remove_filter( 'pre_schedule_event', $pds_disable );
	$pds_check( $pds_job && ! $pds_late && ! $pds_core->get_share_url( $pds_id ) && ! wp_next_scheduled( $pds_hook, $pds_job ), 'Disable during scheduling prevents a stale response and purge' );

	$pds_core->set_share_link( $pds_id, 0 );
	add_filter( 'delete_post_metadata', $pds_token, 10, 3 );
	wp_publish_post( $pds_id );
	remove_filter( 'delete_post_metadata', $pds_token );
	wp_update_post(
		array(
			'ID'          => $pds_id,
			'post_status' => 'draft',
		)
	);
	$pds_check( ! $pds_core->get_share_url( $pds_id ), 'Publication still revokes when token deletion fails' );
} finally {
	remove_filter( 'delete_post_metadata', $pds_token );
	remove_filter( 'update_post_metadata', $pds_token );
	remove_filter( 'add_post_metadata', $pds_token );
	remove_filter( 'update_post_metadata', $pds_expiry );
	remove_filter( 'add_post_metadata', $pds_expiry );
	remove_filter( 'pds_route_base', $pds_route );
	remove_action( 'litespeed_purge_url', $pds_capture );
	foreach ( _get_cron_array() as $pds_time => $pds_events ) {
		foreach ( $pds_events[ $pds_hook ] ?? array() as $pds_event ) {
			if ( ( $pds_event['args'][1] ?? null ) === $pds_id ) {
				wp_unschedule_event( $pds_time, $pds_hook, $pds_event['args'] );
			}
		}
	}
	wp_clear_scheduled_hook( 'publish_future_post', array( $pds_id ) );
	wp_delete_post( $pds_id, true );
}

if ( $pds_failed ) {
	WP_CLI::error( $pds_failed . ' regression checks failed.' );
}
