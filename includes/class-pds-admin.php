<?php
/**
 * Admin UI and AJAX for Public Draft Share.
 *
 * @package PublicDraftShare
 */

namespace PDS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin controller for meta box, assets, and AJAX endpoints.
 */
class Admin {
	/**
	 * Singleton instance.
	 *
	 * @var self
	 */
	private static $instance;

	/**
	 * Get singleton instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register admin hooks.
	 */
	private function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );

		// AJAX handlers.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_pds_generate', array( $this, 'ajax_generate' ) );
		add_action( 'wp_ajax_pds_disable', array( $this, 'ajax_disable' ) );
	}

	/**
	 * Enqueue admin assets on editor screens.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ): void {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		global $post;
		if ( ! $post instanceof \WP_Post || ! $this->show_controls( $post ) ) {
			return;
		}
		// Styles.
		wp_register_style(
			'pds-admin-css',
			PDS_PLUGIN_URL . 'assets/admin.css',
			array(),
			PDS_VERSION
		);
		wp_enqueue_style( 'pds-admin-css' );

		wp_register_script(
			'pds-admin',
			PDS_PLUGIN_URL . 'assets/admin.js',
			array( 'jquery' ),
			PDS_VERSION,
			true
		);
		$expiry_options = $this->get_expiry_options();
		wp_localize_script(
			'pds-admin',
			'PDS',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'pds_ajax' ),
				'expiryOptions' => $expiry_options,
				'defaultExpiry' => $this->get_default_expiry_days( $expiry_options ),
				'i18n'          => array(
					'creating'      => __( 'Creating…', 'public-draft-share' ),
					'disabled'      => __( 'Link disabled.', 'public-draft-share' ),
					'error'         => __( 'Something went wrong. Please try again.', 'public-draft-share' ),
					'copied'        => __( 'Copied!', 'public-draft-share' ),
					'manualCopy'    => __( 'Copy manually', 'public-draft-share' ),
					'shareableLink' => __( 'Shareable link', 'public-draft-share' ),
					'expires'       => __( 'Expires', 'public-draft-share' ),
					'never'         => __( 'Never', 'public-draft-share' ),
					'copy'          => __( 'Copy', 'public-draft-share' ),
					'disable'       => __( 'Disable', 'public-draft-share' ),
					'expiresIn'     => __( 'Expires in', 'public-draft-share' ),
					'day'           => __( 'day', 'public-draft-share' ),
					'days'          => __( 'days', 'public-draft-share' ),
					'createLink'    => __( 'Create Link', 'public-draft-share' ),
					'description'   => __( 'Generate a secure link so anyone can view this draft without logging in.', 'public-draft-share' ),
				),
			)
		);
		wp_enqueue_script( 'pds-admin' );
	}

	/**
	 * Register the sidebar meta box only for the current eligible editor.
	 *
	 * @param string $post_type Current screen post type.
	 * @param mixed  $post      Object being edited.
	 */
	public function add_meta_box( $post_type, $post ): void {
		if ( $post instanceof \WP_Post && $this->show_controls( $post ) ) {
			add_meta_box( 'pds_meta', __( 'Public Draft Share', 'public-draft-share' ), array( $this, 'render_meta_box' ), $post_type, 'side', 'high' );
		}
	}

	/**
	 * Apply the site's sharing restriction before disclosing links or actions.
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return bool Whether this editor should see the sharing UI.
	 */
	private function show_controls( \WP_Post $post ): bool {
		$type = get_post_type_object( $post->post_type );
		return $type && $type->public && 'attachment' !== $post->post_type
			&& 'publish' !== $post->post_status && $this->can_share_post( $post->ID );
	}

	/**
	 * Render the sidebar meta box in the post editor.
	 *
	 * @param \WP_Post $post Current post.
	 */
	public function render_meta_box( \WP_Post $post ): void {
		if ( ! $this->show_controls( $post ) ) {
			return;
		}

		$core    = Core::instance();
		$expires = (int) get_post_meta( $post->ID, Core::META_EXPIRES, true );
		$link    = $core->get_share_url( $post->ID );

		echo '<div class="pds-box">';
		if ( $link ) {
			echo '<p class="pds-head"><strong>' . esc_html__( 'Shareable link', 'public-draft-share' ) . '</strong></p>';
			echo '<p class="pds-link-wrap"><input type="text" class="widefat pds-link" readonly value="' . esc_attr( $link ) . '" /></p>';
			echo '<p class="pds-expires">' . esc_html__( 'Expires', 'public-draft-share' ) . ': ' . esc_html( $this->format_expiry( $expires ) ) . '</p>';

			echo '<div class="pds-actions">';
			echo '<button type="button" class="button button-link pds-btn pds-copy" data-post="' . esc_attr( $post->ID ) . '">' . esc_html__( 'Copy', 'public-draft-share' ) . '</button> ';
			echo '<button type="button" class="button button-link-delete pds-btn pds-disable" data-post="' . esc_attr( $post->ID ) . '">' . esc_html__( 'Disable', 'public-draft-share' ) . '</button>';
			echo '</div>';
		} else {
			echo '<p class="pds-desc">' . esc_html__( 'Generate a secure link so anyone can view this draft without logging in.', 'public-draft-share' ) . '</p>';
			echo '<p class="pds-create-wrap"><label for="pds-expiry-' . esc_attr( $post->ID ) . '">' . esc_html__( 'Expires in', 'public-draft-share' ) . ' </label>';
			echo '<select id="pds-expiry-' . esc_attr( $post->ID ) . '" class="pds-expiry">';
			$expiry_options = $this->get_expiry_options();
			$default_days   = $this->get_default_expiry_days( $expiry_options );
			foreach ( $expiry_options as $d ) {
				/* translators: %d: number of days until the shared link expires. */
				$label = $d ? sprintf( _n( '%d day', '%d days', $d, 'public-draft-share' ), $d ) : __( 'Never', 'public-draft-share' );
				printf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr( (string) $d ),
					selected( $default_days === $d, true, false ),
					esc_html( $label )
				);
			}
			echo '</select></p>';
			echo '<button type="button" class="button button-primary pds-btn pds-create" data-post="' . esc_attr( $post->ID ) . '">' . esc_html__( 'Create Link', 'public-draft-share' ) . '</button>';
		}
		echo '</div>'; // .pds-box
	}

	// ===== AJAX =====
	/**
	 * AJAX: Create or regenerate a public draft link.
	 */
	public function ajax_generate(): void {
		check_ajax_referer( 'pds_ajax', 'nonce' );

		$post_id = $this->requested_post_id();
		if ( ! $post_id || ! $this->can_share_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'public-draft-share' ) ), 403 );
		}

		$post = get_post( $post_id );
		$core = Core::instance();
		if ( ! $post || ! $core->can_create_link( $post ) ) {
			$message = $post && 'auto-draft' === $post->post_status
				? __( 'Save the draft before creating a link.', 'public-draft-share' )
				: __( 'This content cannot be shared.', 'public-draft-share' );
			wp_send_json_error( array( 'message' => $message ), 400 );
		}

		$options = $this->get_expiry_options();
		$value   = filter_input( INPUT_POST, 'expiry_days', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^(0|[1-9][0-9]*)$/D' ) ) );
		$days    = null === $value ? $this->get_default_expiry_days( $options ) : $this->parse_days( $value );
		if ( ! in_array( $days, $options, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a valid expiry period.', 'public-draft-share' ) ), 400 );
		}

		$expires = $days ? time() + DAY_IN_SECONDS * $days : 0;
		$token   = $core->set_share_link( $post_id, $expires );
		$link    = $token ? $core->get_share_url( $post_id, $token ) : null;
		if ( ! $link ) {
			wp_send_json_error( array( 'message' => __( 'Could not create the link. Reload the editor and try again.', 'public-draft-share' ) ), 500 );
		}

		wp_send_json_success(
			array(
				'link'      => $link,
				'expires'   => $expires,
				'expires_h' => $this->format_expiry( $expires ),
			)
		);
	}

	/**
	 * AJAX: Disable a public draft link for a post.
	 */
	public function ajax_disable(): void {
		check_ajax_referer( 'pds_ajax', 'nonce' );

		$post_id = $this->requested_post_id();
		if ( ! $post_id || ! $this->can_share_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'public-draft-share' ) ), 403 );
		}

		if ( ! Core::instance()->disable_share_link( $post_id ) ) {
			$message = metadata_exists( 'post', $post_id, Core::META_TOKEN )
				? __( 'Could not confirm removal. The link may still work. Reload the editor and try again.', 'public-draft-share' )
				: __( 'Link disabled. Cleanup is pending. Click Disable again to retry.', 'public-draft-share' );
			wp_send_json_error( array( 'message' => $message ), 500 );
		}

		wp_send_json_success( array( 'disabled' => true ) );
	}

	// ===== Helpers =====
	/**
	 * Read a positive post ID without coercing an invalid value to another post.
	 *
	 * @return int Requested post ID or zero.
	 */
	private function requested_post_id(): int {
		return (int) filter_input( INPUT_POST, 'post_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	}

	/**
	 * Format a Unix timestamp in the site's timezone.
	 *
	 * @param int $expires Deadline, or zero for Never.
	 * @return string Localized label.
	 */
	private function format_expiry( int $expires ): string {
		return $expires ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires ) : __( 'Never', 'public-draft-share' );
	}

	/**
	 * Accept only whole days that fit in a Unix timestamp. Only 0 means Never.
	 *
	 * @param mixed $value Posted value or filtered option.
	 * @return int|null Number of days or null for invalid input.
	 */
	private function parse_days( $value ): ?int {
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return null;
		}
		$days = (int) $value;
		return (string) $days === (string) $value && $days >= 0 && $days <= intdiv( PHP_INT_MAX - time(), DAY_IN_SECONDS ) ? $days : null;
	}

	/**
	 * Get filterable expiry day options.
	 *
	 * @return int[] Array of day values (0 = never).
	 */
	private function get_expiry_options(): array {
		$defaults = array( 1, 3, 7, 14, 30, 0 );
		$options  = (array) apply_filters( 'pds_expiry_days_options', $defaults );
		$days     = array_map( array( $this, 'parse_days' ), $options );
		return array_values( array_unique( array_filter( $days, 'is_int' ) ) );
	}

	/**
	 * Get the default expiry days.
	 *
	 * @param int[] $options Available expiry periods.
	 * @return int Default days (0 = never).
	 */
	private function get_default_expiry_days( array $options ): int {
		$default = $this->parse_days( apply_filters( 'pds_default_expiry_days', 7 ) );
		if ( in_array( $default, $options, true ) ) {
			return $default;
		}
		$timed = array_values( array_filter( $options ) );
		return in_array( 7, $options, true ) ? 7 : ( $timed[0] ?? 0 );
	}

	/**
	 * Check if the current user can share a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool True if allowed.
	 */
	private function can_share_post( int $post_id ): bool {
		$can = current_user_can( 'edit_post', $post_id );
		return (bool) apply_filters( 'pds_can_share_post', $can, $post_id );
	}
}
