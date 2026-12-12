<?php
/**
 * Core logic for Public Draft Share: routing, validation, headers, and cache purge.
 *
 * @package PublicDraftShare
 */

namespace PDS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core controller.
 */
class Core {
	const META_TOKEN     = '_pds_token';
	const META_EXPIRES   = '_pds_expires';
	const META_VERSIONS  = '_pds_versions';
	const QUERY_VAR      = 'pds_token';
	const QUERY_VAR_POST = 'pds_post';

	/**
	 * Maximum number of past ?v= versions remembered per share link.
	 */
	const MAX_VERSIONS = 20;

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance;

	/**
	 * Current request context when a valid token is present.
	 *
	 * @var array{post_id:int}|null
	 */
	private $pds_ctx = null;

	/**
	 * Error state for the current request: 'invalid', 'expired', or null.
	 *
	 * @var string|null
	 */
	private $pds_error = null;

	/**
	 * Singleton accessor.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
		// Inspect all policies set by ordinary send_headers callbacks first.
		add_action( 'send_headers', array( $this, 'maybe_no_cache_headers' ), PHP_INT_MAX );
		add_action( 'wp_head', array( $this, 'add_noindex_meta' ), 1 );
		add_action( 'parse_request', array( $this, 'detect_pds_request' ) );
		add_action( 'pre_get_posts', array( $this, 'shape_main_query' ) );
		add_filter( 'posts_pre_query', array( $this, 'short_circuit_posts' ), 10, 2 );
		add_filter( 'user_has_cap', array( $this, 'grant_read_cap' ), 10, 4 );
		add_action( 'template_redirect', array( $this, 'maybe_render_public_draft' ), 0 );
		add_filter( 'redirect_canonical', array( $this, 'bypass_canonical_on_pds' ), 10, 2 );
		// Remember the ?v= version in use before a save changes the modified time.
		add_action( 'pre_post_update', array( $this, 'remember_version' ) );
		// If the author saves the post, purge any cached shared URL so updates show up.
		add_action( 'save_post', array( $this, 'purge_on_save' ), 10, 2 );
		// Auto-expire link on first publish.
		add_action( 'transition_post_status', array( $this, 'auto_disable_on_publish' ), 10, 3 );
		// Scheduled cache purge on expiry.
		add_action( 'pds_purge_expired_url', array( $this, 'scheduled_purge_url' ), 10, 2 );
		// One-time rewrite upgrade (support /pds/{post}/{token} structure).
		add_action( 'admin_init', array( $this, 'maybe_upgrade_rewrites' ) );
	}

	/**
	 * Register custom query vars used by the share route.
	 *
	 * @param array $vars Query vars.
	 * @return array Modified vars.
	 */
	public function add_query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		$vars[] = self::QUERY_VAR_POST;
		return $vars;
	}

	/**
	 * Add pretty permalink rule for /pds/{post_id}/{token}.
	 */
	public function add_rewrite_rules() {
		$route_base = $this->get_route_base();
		add_rewrite_rule(
			'^' . preg_quote( $route_base, '/' ) . '/(\d+)/([A-Za-z0-9\-_=]+)/?$',
			'index.php?' . self::QUERY_VAR_POST . '=$matches[1]&' . self::QUERY_VAR . '=$matches[2]',
			'top'
		);
	}

	// ===== Token & Share URL =====.

	/**
	 * Generate a URL-safe token for sharing.
	 *
	 * @param int $length Token length (base string before base64url).
	 * @return string Token.
	 */
	public function generate_token( int $length = 32 ): string {
		$raw = '';
		if ( function_exists( 'random_bytes' ) ) {
			$raw = bin2hex( random_bytes( $length / 2 ) );
		} else {
			$raw = wp_generate_password( $length, false, false );
		}
		// Make URL friendly.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Used for token generation, not obfuscation.
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * Read the original token format or a token bound to its intended deadline.
	 *
	 * Legacy tokens never contain a colon. A new record and its separate expiry
	 * must agree, even if two editors' writes overlap. Keep the original deadline
	 * available for purging expired or inconsistent records.
	 *
	 * @param int $post_id Post ID.
	 * @return array{record:string,token:string,expires:int,active:bool}|null Share data.
	 */
	private function read_share( int $post_id ): ?array {
		$records = get_post_meta( $post_id, self::META_TOKEN, false );
		if ( ! is_array( $records ) || 1 !== count( $records ) || ! is_string( $records[0] ) ) {
			return null;
		}
		$dates  = get_post_meta( $post_id, self::META_EXPIRES, false );
		$expiry = $dates[0] ?? '';
		$token  = $records[0];
		if ( 0 === strpos( $token, 'v2:' ) ) {
			list( , $expiry, $token ) = array_pad( explode( ':', $token, 3 ), 3, '' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9\-_=]{1,128}$/D', $token ) ) {
			return null;
		}
		$valid = is_string( $expiry ) && (string) (int) $expiry === $expiry && array( $expiry ) === $dates;
		return array(
			'record'  => $records[0],
			'token'   => $token,
			'expires' => (int) $expiry,
			'active'  => $valid && ( '0' === $expiry || (int) $expiry > time() ),
		);
	}

	/**
	 * Get the active share URL, optionally for a specific creation operation.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $issued  Token just issued by this caller.
	 * @return string|null URL or null.
	 */
	public function get_share_url( int $post_id, ?string $issued = null ): ?string {
		$share = $this->read_share( $post_id );
		if ( ! $share || ! $share['active'] || ( null !== $issued && ! hash_equals( $share['token'], $issued ) ) ) {
			return null;
		}
		return $this->build_versioned_share_url( $post_id, $share['token'] );
	}

	/**
	 * Build the share URL with the cache-busting version parameter appended.
	 *
	 * This is the URL visitors actually receive; purges cover it and older
	 * versions via get_share_url_variants().
	 *
	 * @param int    $post_id Post ID.
	 * @param string $token   Token.
	 * @return string Share URL (with ?v= when a modified time is available).
	 */
	private function build_versioned_share_url( int $post_id, string $token ): string {
		// Append a version parameter based on last modified time to bust caches reliably.
		return $this->add_version_arg( $this->build_share_url_raw( $post_id, $token ), $this->get_current_version( $post_id ) );
	}

	/**
	 * Current ?v= version for a post (GMT modified timestamp, 0 if unset).
	 *
	 * @param int $post_id Post ID.
	 * @return int Version.
	 */
	private function get_current_version( int $post_id ): int {
		return (int) get_post_modified_time( 'U', true, $post_id );
	}

	/**
	 * Append the ?v= version argument to a share URL.
	 *
	 * @param string $url Raw share URL.
	 * @param int    $ver Version (0 leaves the URL unchanged).
	 * @return string URL.
	 */
	private function add_version_arg( string $url, int $ver ): string {
		return $ver ? add_query_arg( 'v', $ver, $url ) : $url;
	}

	/**
	 * All share URL variants visitors may hold for a token.
	 *
	 * The ?v= value changes on every save, so visitors may have received an
	 * older version than the current one. Include the raw URL, the current
	 * version, and every version remembered while this token was active.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $raw     Original URL without a version.
	 * @return string[] URLs.
	 */
	private function get_share_url_variants( int $post_id, string $raw ): array {
		$versions = (array) get_post_meta( $post_id, self::META_VERSIONS, true );
		$versions = array_merge( $versions, array( $this->get_current_version( $post_id ) ) );
		$urls     = array( $raw );
		foreach ( array_unique( array_map( 'intval', $versions ) ) as $ver ) {
			$urls[] = $this->add_version_arg( $raw, $ver );
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * Purge every share URL variant for the post's stored token, if any.
	 *
	 * @param int $post_id Post ID.
	 */
	private function purge_share_link( int $post_id ): void {
		$share = $this->read_share( $post_id );
		if ( $share ) {
			$raw = $this->build_share_url_raw( $post_id, $share['token'] );
			$this->purge_urls( $this->get_share_url_variants( $post_id, $raw ) );
		}
	}

	/**
	 * Before a post update, remember the ?v= version visitors may hold.
	 *
	 * Hooked to pre_post_update, which runs before the modified time changes,
	 * so later purges (save, first publish, disable) can still target it.
	 *
	 * @param int $post_id Post ID.
	 */
	public function remember_version( $post_id ): void {
		$post_id = (int) $post_id;
		if ( empty( $this->read_share( $post_id )['active'] ) ) {
			return;
		}
		$ver = $this->get_current_version( $post_id );
		if ( ! $ver ) {
			return;
		}
		$versions = array_map( 'intval', (array) get_post_meta( $post_id, self::META_VERSIONS, true ) );
		if ( in_array( $ver, $versions, true ) ) {
			return;
		}
		$versions[] = $ver;
		$versions   = array_slice( array_values( array_filter( $versions ) ), -self::MAX_VERSIONS );
		update_post_meta( $post_id, self::META_VERSIONS, $versions );
	}

	/**
	 * Build the complete share URL for a post and token.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $token   Token.
	 * @return string URL.
	 */
	private function build_share_url_raw( int $post_id, string $token ): string {
		if ( $this->has_pretty_permalinks() ) {
			return home_url( '/' . $this->get_route_base() . '/' . $post_id . '/' . rawurlencode( $token ) );
		}
		// Fallback to query string for plain permalink structure.
		return add_query_arg(
			array(
				self::QUERY_VAR_POST => $post_id,
				self::QUERY_VAR      => rawurlencode( $token ),
			),
			home_url( '/index.php' )
		);
	}

	/**
	 * Check if the site uses pretty permalinks.
	 *
	 * @return bool True if pretty permalinks enabled.
	 */
	private function has_pretty_permalinks(): bool {
		$structure = get_option( 'permalink_structure' );
		return ! empty( $structure );
	}

	/**
	 * Get the route base for share URLs (default: 'pds').
	 *
	 * Slashes are trimmed so the rewrite rule, the self-heal check, and the
	 * generated URLs all agree on the same value.
	 *
	 * @return string Route base.
	 */
	private function get_route_base(): string {
		$route_base = trim( (string) apply_filters( 'pds_route_base', 'pds' ), '/' );
		return '' === $route_base ? 'pds' : $route_base;
	}

	/**
	 * A new link must work for a visitor without the editor's password cookie.
	 *
	 * @param \WP_Post $post Post to share.
	 * @return bool Whether a link may be created for the saved post.
	 */
	public function can_create_link( \WP_Post $post ): bool {
		return 'publish' !== $post->post_status && $this->is_shareable( $post, true );
	}

	/**
	 * Apply the same post-type, status and password rules to both paths.
	 *
	 * @param \WP_Post $post     Saved post.
	 * @param bool     $creating Whether the editor is requesting a new link.
	 * @return bool Whether this post can be shared.
	 */
	private function is_shareable( \WP_Post $post, bool $creating = false ): bool {
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public || 'attachment' === $post->post_type
			|| ! get_post_status_object( $post->post_status )
			|| in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return false;
		}
		$protected = $creating ? '' !== $post->post_password : post_password_required( $post );
		return ! $protected || apply_filters( 'pds_allow_passworded', false, $post );
	}

	/**
	 * Create (or replace) a share link and set expiry.
	 *
	 * @param int $post_id    Post ID.
	 * @param int $expires_ts Expiry timestamp (0 for never).
	 * @return string Stored token, or an empty string on failure.
	 */
	public function set_share_link( int $post_id, int $expires_ts = 0 ): string {
		$post = get_post( $post_id );
		if ( $post_id <= 0 || ! $post || ! $this->can_create_link( $post ) || ( $expires_ts && $expires_ts <= time() ) ) {
			return '';
		}

		// Never change a deadline while a previous token can still use it.
		$token = $this->generate_token();
		if ( ! $this->retire_token( $post_id ) || ! $this->store_expiry( $post_id, $expires_ts ) ) {
			return '';
		}

		// One record binds the opaque bearer to its intended lifetime.
		$record = 'v2:' . $expires_ts . ':' . $token;
		$added  = add_post_meta( $post_id, self::META_TOKEN, $record, true );
		if ( ! $added ) {
			return '';
		}

		$scheduled = false;
		if ( $expires_ts ) {
			$args      = array( $this->build_share_url_raw( $post_id, $token ), $post_id );
			$scheduled = $this->schedule_purge( $post_id, $record, $expires_ts, $args );
		}
		// Also recheck after a custom scheduler and after a concurrent publish.
		wp_cache_delete( $post_id, 'posts' );
		$post = get_post( $post_id );
		if ( ( ! $expires_ts || $scheduled ) && $post && $this->can_create_link( $post ) && $this->owns_share( $post_id, $record ) ) {
			return $token;
		}

		// Roll back only this insert, never another editor's successful record.
		if ( is_int( $added ) ) {
			delete_metadata_by_mid( 'post', $added );
		}
		if ( $this->owns_share( $post_id, $record ) ) {
			update_post_meta( $post_id, self::META_EXPIRES, 1 );
		}
		if ( $scheduled ) {
			$this->cancel_purge( $post_id, $expires_ts, $args );
		}
		return '';
	}

	/**
	 * Persist one deadline, compensating for WordPress's check-then-insert race.
	 * Called only once any previous token has been retired.
	 *
	 * @param int $post_id Post ID.
	 * @param int $expires Intended deadline.
	 * @return bool Whether the sole deadline matches.
	 */
	private function store_expiry( int $post_id, int $expires ): bool {
		$previous = get_post_meta( $post_id, self::META_EXPIRES, false );
		$expected = array( (string) $expires );
		if ( $expected === $previous ) {
			return true;
		}
		if ( count( $previous ) > 1 ) {
			// An interrupted first insert can leave orphaned duplicate deadlines.
			if ( ! delete_post_meta( $post_id, self::META_EXPIRES ) ) {
				return false;
			}
			$previous = array();
		}

		$added = false;
		if ( $previous ) {
			update_post_meta( $post_id, self::META_EXPIRES, $expires, $previous[0] );
		} else {
			$added = add_post_meta( $post_id, self::META_EXPIRES, $expires, true );
			if ( ! $added ) {
				return false;
			}
		}
		if ( get_post_meta( $post_id, self::META_EXPIRES, false ) === $expected ) {
			return true;
		}
		if ( is_int( $added ) ) {
			delete_metadata_by_mid( 'post', $added );
		}
		return false;
	}

	/**
	 * Check ownership without relying on this request's earlier metadata cache.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $record  Exact record this operation wrote.
	 * @return bool Whether this is still the active share.
	 */
	private function owns_share( int $post_id, string $record ): bool {
		wp_cache_delete( $post_id, 'post_meta' );
		$share = $this->read_share( $post_id );
		return $share && $share['record'] === $record && $share['active'];
	}

	/**
	 * Avoid writing a superseded cron snapshot over another editor's new job.
	 * The temporary filter runs just before core commits this particular event.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $record  Exact record this operation wrote.
	 * @param int    $expires Scheduled time.
	 * @param array  $args    Original purge arguments.
	 * @return bool Whether the schedule was accepted.
	 */
	private function schedule_purge( int $post_id, string $record, int $expires, array $args ): bool {
		$guard = function ( $event ) use ( $post_id, $record, $args ) {
			if ( ! $event || 'pds_purge_expired_url' !== $event->hook || $event->args !== $args ) {
				return $event;
			}
			return $this->owns_share( $post_id, $record ) ? $event : false;
		};
		add_filter( 'schedule_event', $guard, PHP_INT_MAX );
		try {
			return wp_schedule_single_event( $expires, 'pds_purge_expired_url', $args );
		} finally {
			remove_filter( 'schedule_event', $guard, PHP_INT_MAX );
		}
	}

	/**
	 * Revoke a token before removing its purge job or version history.
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether the old token and cleanup are complete.
	 */
	private function retire_token( int $post_id ): bool {
		$share = $this->read_share( $post_id );
		if ( $share ) {
			$raw  = $this->build_share_url_raw( $post_id, $share['token'] );
			$urls = $this->get_share_url_variants( $post_id, $raw );
			if ( ! delete_post_meta( $post_id, self::META_TOKEN, $share['record'] ) || metadata_exists( 'post', $post_id, self::META_TOKEN ) ) {
				return false;
			}
			$event = $share['expires'] ? $this->get_purge_event( $post_id, $share['token'], $raw, $share['expires'] ) : false;
			if ( $event && $raw !== $event->args[0] ) {
				$urls = array_merge( $urls, $this->get_share_url_variants( $post_id, $event->args[0] ) );
			}
			$this->purge_urls( $urls );
			if ( $event && ! $this->cancel_purge( $post_id, $event->timestamp, $event->args ) ) {
				return false;
			}
		} elseif ( metadata_exists( 'post', $post_id, self::META_TOKEN ) || ! $this->retry_purge( $post_id ) ) {
			return false;
		}
		if ( metadata_exists( 'post', $post_id, self::META_TOKEN ) ) {
			return false;
		}
		if ( metadata_exists( 'post', $post_id, self::META_VERSIONS ) ) {
			delete_post_meta( $post_id, self::META_VERSIONS );
		}
		return ! metadata_exists( 'post', $post_id, self::META_VERSIONS );
	}

	/**
	 * Disable a share link. Retrying an already completed removal is safe.
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether revocation and cleanup succeeded.
	 */
	public function disable_share_link( int $post_id ): bool {
		if ( ! $this->retire_token( $post_id ) ) {
			return false;
		}
		delete_post_meta( $post_id, self::META_EXPIRES );
		return ! metadata_exists( 'post', $post_id, self::META_EXPIRES );
	}

	// ===== Frontend handling =====.

	/**
	 * On template_redirect, render an error page for invalid/expired links.
	 */
	public function maybe_render_public_draft(): void {
		// If we detected an error earlier, output a minimal error page.
		if ( $this->pds_error ) {
			// Normalize to a single 404 to avoid disclosing token state.
			$code = 404;
			$msg  = __( 'Invalid or expired link.', 'public-draft-share' );
			$this->render_error( $code, $msg );
			exit;
		}
		// Otherwise, do nothing and allow the theme/template loader to render the main query.
	}

	// Detect and validate PDS requests early.
	/**
	 * Parse request to validate token/post and capture context.
	 *
	 * @param \WP $wp WP request.
	 */
	public function detect_pds_request( \WP $wp ): void {
		$qv = $wp->query_vars;
		if ( ! isset( $qv[ self::QUERY_VAR ] ) ) {
			return;
		}
		$token_raw = $qv[ self::QUERY_VAR ];
		// Reject tokens over 128 chars to reduce overhead from pathological inputs.
		if ( ! is_string( $token_raw ) || strlen( $token_raw ) > 128 ) {
			$this->pds_error = 'invalid';
			return;
		}
		// Constrain to base64url charset we generate: A‑Z, a‑z, 0‑9, '-', '_', '='.
		if ( ! preg_match( '/^[A-Za-z0-9\-_=]+$/D', $token_raw ) ) {
			$this->pds_error = 'invalid';
			return;
		}
		$post_id = filter_var( $qv[ self::QUERY_VAR_POST ] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( ! $post_id ) {
			$this->pds_error = 'invalid';
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! $this->is_shareable( $post ) ) {
			$this->pds_error = 'invalid';
			return;
		}

		$share = $this->read_share( $post_id );
		if ( ! $share || ! hash_equals( $share['token'], $token_raw ) ) {
			$this->pds_error = 'invalid';
			return;
		}
		if ( ! $share['active'] ) {
			$this->pds_error = 'expired';
			return;
		}
		$this->pds_ctx = array( 'post_id' => $post_id );
	}

	// Shape the main query to load the target post via the template loader.
	/**
	 * Force main query to a single post view for the target post.
	 *
	 * @param \WP_Query $q Main query.
	 */
	public function shape_main_query( \WP_Query $q ): void {
		if ( is_admin() || ! $q->is_main_query() ) {
			return;
		}
		if ( ! $this->pds_ctx ) {
			return;
		}
		$post_id = (int) $this->pds_ctx['post_id'];
		$post    = get_post( $post_id );
		if ( ! $post ) {
			$this->pds_error = 'invalid';
			$this->pds_ctx   = null;
			return;
		}

		// WP_Query requires an explicit status for non-public editorial posts.
		$q->set( 'p', $post_id );
		$q->set( 'post_type', $post->post_type );
		$q->set( 'post_status', array( $post->post_status ) );
		$q->set( 'posts_per_page', 1 );
		$q->set( 'ignore_sticky_posts', true );

		// Clear archive/home/search contexts just in case.
		$q->is_home              = false;
		$q->is_front_page        = false;
		$q->is_archive           = false;
		$q->is_post_type_archive = false;
		$q->is_category          = false;
		$q->is_tag               = false;
		$q->is_tax               = false;
		$q->is_author            = false;
		$q->is_date              = false;
		$q->is_search            = false;
		$q->is_feed              = false;
		$q->is_paged             = false;
		$q->is_404               = false;

		// Singular flags.
		$q->is_singular = true;
		if ( 'page' === $post->post_type ) {
			$q->is_page   = true;
			$q->is_single = false;
		} else {
			$q->is_single = true;
			$q->is_page   = false;
		}
	}

	// Guarantee the post is returned even if other filters interfere.
	/**
	 * Short-circuit posts to ensure the target post is returned.
	 *
	 * @param mixed     $posts Posts or null.
	 * @param \WP_Query $q     Query.
	 * @return mixed Posts array or original value.
	 */
	public function short_circuit_posts( $posts, \WP_Query $q ) {
		if ( is_admin() || ! $q->is_main_query() || ! $this->pds_ctx ) {
			return $posts;
		}
		$post = get_post( $this->pds_ctx['post_id'] );
		if ( $post instanceof \WP_Post ) {
			// Ensure the query reports a single found post.
			$q->found_posts   = 1;
			$q->max_num_pages = 1;
			return array( $post );
		}
		return $posts;
	}

	// Grant read permission for this specific post to anonymous visitors.
	/**
	 * Temporarily grant read access for the shared post.
	 *
	 * 'read_post' is a meta capability: map_meta_cap() translates it into
	 * primitive caps (e.g. 'edit_others_posts' for drafts, 'read_private_posts'
	 * for private posts) and those primitives are what WordPress checks. So
	 * grant the mapped primitives in $caps, not the meta cap name.
	 *
	 * @param array $allcaps All caps.
	 * @param array $caps    Mapped primitive caps required for this check.
	 * @param array $args    Args: [0] cap, [1] user, [2] post_id.
	 * @param array $_user   User (unused).
	 * @return array Filtered caps.
	 */
	public function grant_read_cap( $allcaps, $caps, $args, $_user ) {
		// Avoid unused parameter warning.
		unset( $_user );
		if ( ! $this->pds_ctx ) {
			return $allcaps;
		}
		// phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- Documenting array structure, not commented code.
		// $args: [0] requested cap, [1] user ID, [2] post_id.
		if ( ! isset( $args[0], $args[2] ) || (int) $args[2] !== (int) $this->pds_ctx['post_id'] ) {
			return $allcaps;
		}
		if ( ! $this->is_read_cap_for_shared_post( (string) $args[0] ) ) {
			return $allcaps;
		}
		foreach ( (array) $caps as $mapped_cap ) {
			// Never satisfy a hard denial.
			if ( 'do_not_allow' === $mapped_cap ) {
				continue;
			}
			$allcaps[ $mapped_cap ] = true;
		}
		return $allcaps;
	}

	/**
	 * Whether the requested cap is a read meta cap for the shared post.
	 *
	 * Covers 'read_post', 'read_page', and custom post types whose
	 * read_post equivalent is renamed (e.g. 'read_book').
	 *
	 * @param string $cap Requested capability.
	 * @return bool True if this is a read check for the shared post.
	 */
	private function is_read_cap_for_shared_post( string $cap ): bool {
		if ( in_array( $cap, array( 'read_post', 'read_page' ), true ) ) {
			return true;
		}
		$post = get_post( (int) $this->pds_ctx['post_id'] );
		if ( ! $post ) {
			return false;
		}
		$post_type = get_post_type_object( $post->post_type );
		return $post_type && isset( $post_type->cap->read_post ) && $post_type->cap->read_post === $cap;
	}

	/**
	 * Output a minimal HTML error page with noindex headers.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Message.
	 */
	private function render_error( int $status, string $message ): void {
		status_header( $status );
		$this->send_strong_no_cache_headers();
		$this->send_security_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		echo '<!DOCTYPE html><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">';
		echo '<style>body{font:16px/1.4 -apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;margin:4rem;color:#2d3748} .box{max-width:640px;margin:auto;padding:1.5rem;border:1px solid #e2e8f0;border-radius:8px;background:#fff} h1{margin:0 0 .5rem;font-size:1.25rem}</style>';
		echo '<div class="box"><h1>' . esc_html( $message ) . '</h1>';
		echo '<p>' . esc_html__( 'Ask the author for a new link.', 'public-draft-share' ) . '</p></div>';
	}

	// Rendering is handled by the active theme. This plugin only controls.
	// Access and emits error pages for invalid/expired tokens.

	// ===== Caching helpers =====
	/**
	 * Send strong no-cache headers on valid PDS views.
	 */
	public function maybe_no_cache_headers(): void {
		// Before WordPress 6.1, send_headers runs before the main query.
		if ( $this->pds_ctx ) {
			$this->send_strong_no_cache_headers();
			$this->send_security_headers();
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
	}

	/**
	 * Add noindex meta tag in wp_head for PDS views (backup if headers stripped).
	 */
	public function add_noindex_meta(): void {
		if ( $this->pds_ctx ) {
			echo '<meta name="robots" content="noindex,nofollow">' . "\n";
		}
	}

	/**
	 * Disable canonical redirects on PDS requests to preserve tokens.
	 *
	 * @param string|false $redirect_url Redirect URL.
	 * @param string       $_requested_url Requested URL (unused).
	 * @return string|false Redirect URL or false.
	 */
	public function bypass_canonical_on_pds( $redirect_url, $_requested_url ) {
		// Avoid unused parameter warning.
		unset( $_requested_url );
		if ( $this->pds_ctx || $this->pds_error ) {
			return false;
		}
		return $redirect_url;
	}

	/**
	 * Emit a set of headers intended to defeat caches.
	 */
	private function send_strong_no_cache_headers(): void {
		nocache_headers();
		// Try to defeat aggressive reverse proxies / CDNs.
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'Pragma: no-cache', true );
		header( 'Expires: 0', true );
		header( 'Surrogate-Control: no-store', true );
		header( 'X-Accel-Expires: 0', true ); // Nginx.
	}

	/**
	 * Emit security-related headers for PDS views.
	 */
	private function send_security_headers(): void {
		// Prevent token leakage and clickjacking on PDS requests.
		header( 'Referrer-Policy: no-referrer', true );
		header( 'X-Content-Type-Options: nosniff', true );

		// Each enforced policy applies independently. Replacing or combining them
		// could relax a site's existing directives.
		$framing = false;
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'Content-Security-Policy:' )
				&& preg_match( '/(?:^|[;,])\s*frame-ancestors(?:\s|[;,]|$)/i', substr( $header, strlen( 'Content-Security-Policy:' ) ) ) ) {
				$framing = true;
				break;
			}
		}
		$policy = array();
		if ( ! $framing ) {
			header( 'X-Frame-Options: DENY', true );
			$policy[] = "frame-ancestors 'none'";
		}
		if ( apply_filters( 'pds_strict_csp', false ) ) {
			$policy[] = "default-src 'self'; script-src 'none'; base-uri 'self'";
		}
		if ( $policy ) {
			header( 'Content-Security-Policy: ' . implode( '; ', $policy ), false );
		}
	}

	/**
	 * Recognize an original purge target after changing the pretty or plain route.
	 *
	 * @param string $url     Scheduled URL.
	 * @param int    $post_id Post ID.
	 * @param string $token   Current token.
	 * @return bool Whether the URL identifies this particular share.
	 */
	private function matches_purge_url( string $url, int $post_id, string $token ): bool {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['path'] ) || ( $parts['host'] ?? '' ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return false;
		}
		if ( isset( $parts['query'] ) ) {
			$args = wp_parse_args( $parts['query'] );
			return ( $args[ self::QUERY_VAR_POST ] ?? null ) === (string) $post_id && ( $args[ self::QUERY_VAR ] ?? null ) === $token;
		}
		$suffix = '/' . $post_id . '/' . rawurlencode( $token );
		return substr( $parts['path'], -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Find the original job without scanning unrelated timestamps.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $token   Retired token.
	 * @param string $raw     Current unversioned URL.
	 * @param int    $expires Stored expiry timestamp.
	 * @return object|false Scheduled event or false.
	 */
	private function get_purge_event( int $post_id, string $token, string $raw, int $expires ) {
		$hook  = 'pds_purge_expired_url';
		$event = wp_get_scheduled_event( $hook, array( $raw, $post_id ), $expires );
		if ( $event ) {
			return $event;
		}
		// A route change alters the arguments WordPress uses to identify the job.
		$cron = get_option( 'cron', array() );
		foreach ( $cron[ $expires ][ $hook ] ?? array() as $job ) {
			$args = $job['args'];
			if ( ( $args[1] ?? null ) === $post_id && isset( $args[0] ) && $this->matches_purge_url( $args[0], $post_id, $token ) ) {
				return wp_get_scheduled_event( $hook, $args, $expires );
			}
		}
		return false;
	}

	/**
	 * After revocation, retain only a timestamp and fingerprint if cron fails.
	 *
	 * @param int   $post_id Post ID.
	 * @param int   $expires Scheduled time.
	 * @param array $args    Original event arguments.
	 * @return bool Whether the event is gone.
	 */
	private function cancel_purge( int $post_id, int $expires, array $args ): bool {
		$hook = 'pds_purge_expired_url';
		wp_unschedule_event( $expires, $hook, $args );
		if ( ! wp_get_scheduled_event( $hook, $args, $expires ) ) {
			return true;
		}
		// Never store a second copy of the private URL. Compare the previous
		// deadline so a retry marker cannot replace a different deadline.
		if ( ! metadata_exists( 'post', $post_id, self::META_TOKEN ) ) {
			update_post_meta( $post_id, self::META_EXPIRES, $expires . ':' . hash( 'sha256', $args[0] ), $expires );
		}
		return false;
	}

	/**
	 * Retry only the failed job, even if the route has since changed.
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether no matching job remains.
	 */
	private function retry_purge( int $post_id ): bool {
		$value = get_post_meta( $post_id, self::META_EXPIRES, true );
		if ( ! is_string( $value ) || ! preg_match( '/^(\d+):([a-f0-9]{64})$/D', $value, $match ) ) {
			return true;
		}
		$time = (int) $match[1];
		$cron = get_option( 'cron', array() );
		foreach ( $cron[ $time ]['pds_purge_expired_url'] ?? array() as $job ) {
			$args = $job['args'];
			if ( ( $args[1] ?? null ) === $post_id && hash( 'sha256', $args[0] ) === $match[2] ) {
				return $this->cancel_purge( $post_id, $time, $args );
			}
		}
		return true;
	}

	/**
	 * Scheduled action to purge a URL from cache.
	 *
	 * @param string $url     URL to purge.
	 * @param int    $post_id Post ID.
	 */
	public function scheduled_purge_url( string $url, int $post_id ): void {
		// A delayed event must never act on a replacement token.
		if ( ! $url ) {
			return;
		}
		$urls  = array( $url );
		$share = $this->read_share( $post_id );
		if ( $share && $this->matches_purge_url( $url, $post_id, $share['token'] ) ) {
			$urls = $this->get_share_url_variants( $post_id, $url );
			$raw  = $this->build_share_url_raw( $post_id, $share['token'] );
			if ( $raw !== $url ) {
				$urls = array_merge( $urls, $this->get_share_url_variants( $post_id, $raw ) );
			}
		}
		$this->purge_urls( $urls );
	}

	/**
	 * Purge page cache for the given URLs across popular plugins/services.
	 *
	 * @param string[] $input_urls URLs to purge.
	 */
	private function purge_urls( array $input_urls ): void {
		$urls = array();
		foreach ( $input_urls as $url ) {
			$urls[] = $url;
			// Also purge variant without query arguments in case cache ignores them.
			$urls[] = remove_query_arg( array_keys( wp_parse_args( wp_parse_url( $url, PHP_URL_QUERY ) ?: '' ) ), $url );
		}
		$urls = array_values( array_unique( array_filter( $urls ) ) );
		if ( ! $urls ) {
			return;
		}
		// WP Rocket.
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( $urls );
		}
		// LiteSpeed Cache.
		if ( function_exists( 'do_action' ) ) {
			foreach ( $urls as $u ) {
				do_action( 'litespeed_purge_url', $u );
				do_action( 'sg_cachepress_purge_url', $u );
					do_action( 'w3tc_flush_url', $u );
					// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- 3rd-party hook name uses dashes.
					do_action( 'kinsta-clear-cache-url', $u );
			}
		}
		// W3 Total Cache (direct).
		if ( function_exists( 'w3tc_flush_url' ) ) {
			foreach ( $urls as $u ) {
				w3tc_flush_url( $u );
			}
		}

		// Optional: aggressively flush Super Cache if enabled by filter.
		if ( apply_filters( 'pds_aggressive_cache_flush', false ) ) {
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				// Flush current blog only on multisite-aware caches.
				$blog_id = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
				@wp_cache_clear_cache( $blog_id ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * On save, purge the shared URL to ensure fresh content.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public function purge_on_save( int $post_id, \WP_Post $post ): void {
		// Skip autosave/revision.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		// Only for public post types (matches where meta box appears).
		$pt_obj = get_post_type_object( $post->post_type );
		if ( ! $pt_obj || empty( $pt_obj->public ) ) {
			return;
		}
		// Skip expired links (matches get_share_url()); scheduled purge covers expiry.
		if ( ! $this->get_share_url( $post_id ) ) {
			return;
		}
		// Purge the new version plus older ones remembered in remember_version().
		$this->purge_share_link( $post_id );
	}

	// Disable and purge on publish to avoid lingering public access after going live.
	/**
	 * Auto-disable and purge on first publish.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post object.
	 */
	public function auto_disable_on_publish( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return; // Only on first transition to publish.
		}
		// Allow site owners to opt-out.
		$enabled = apply_filters( 'pds_auto_expire_on_publish', true, $post );
		if ( ! $enabled ) {
			return;
		}
		// Only for public post types we support.
		$pt = get_post_type_object( $post->post_type );
		if ( ! $pt || empty( $pt->public ) ) {
			return;
		}
		$token = get_post_meta( $post->ID, self::META_TOKEN, true );
		if ( $token && ! $this->disable_share_link( $post->ID )
			&& get_post_meta( $post->ID, self::META_TOKEN, true ) === $token ) {
			// Publication has no AJAX caller to retry a failed token deletion.
			// Invalidate the surviving link even if the post later returns to draft.
			update_post_meta( $post->ID, self::META_EXPIRES, 1 );
			$this->purge_share_link( $post->ID );
		}
	}

	/**
	 * One-time rewrite rules upgrade with version flag.
	 */
	public function maybe_upgrade_rewrites(): void {
		$current    = get_option( 'pds_rewrite_version', '1' );
		$target     = '3';
		$need_flush = ( $current !== $target );

		// Self-heal: if custom PDS rule is missing from rewrite array, flush once.
		// Only applies when pretty permalinks are enabled, and the rule prefix
		// must honor a filtered route base; otherwise sites using pds_route_base
		// (or plain permalinks) would re-flush on every admin request.
		$rules = get_option( 'rewrite_rules' );
		if ( $this->has_pretty_permalinks() && is_array( $rules ) ) {
			$rule_prefix = '^' . preg_quote( $this->get_route_base(), '/' ) . '/';
			$has_pds     = false;
			foreach ( array_keys( $rules ) as $rule ) {
				if ( 0 === strpos( (string) $rule, $rule_prefix ) ) {
					$has_pds = true;
					break;
				}
			}
			if ( ! $has_pds ) {
				$need_flush = true;
			}
		}

		if ( $need_flush ) {
			$this->add_rewrite_rules();
			flush_rewrite_rules();
			update_option( 'pds_rewrite_version', $target );
		}
	}
}
