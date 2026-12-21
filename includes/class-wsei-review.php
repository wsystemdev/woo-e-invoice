<?php
/**
 * Dismissible in-app review ask on the W System settings page.
 *
 * Trigger: after the shop's 3rd valid e-invoice (failed or re-generated
 * invoices do not count). Never shown during invoice creation or settings
 * save, never blocks any action, never wp-admin-wide, no incentives.
 *
 * @package WSEI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Review notice state and rendering.
 */
class WSEI_Review {

	const OPTION      = 'wsei_review_state';
	const USER_META   = 'wsei_review_dismissed';
	const THRESHOLD   = 3;
	const SNOOZE_DAYS = 30;
	const MAX_ASKS    = 2;
	const REVIEW_URL  = 'https://wordpress.org/support/plugin/w-system-e-invoice/reviews/#new-post';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_post_wsei_review_action', array( __CLASS__, 'handle_action' ) );
	}

	/**
	 * Read normalized state from the plugin option.
	 *
	 * @return array{valid_count:int,asks:int,snooze_until:int,optout:bool}
	 */
	public static function state() {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'valid_count'  => isset( $raw['valid_count'] ) ? max( 0, (int) $raw['valid_count'] ) : 0,
			'asks'         => isset( $raw['asks'] ) ? max( 0, (int) $raw['asks'] ) : 0,
			'snooze_until' => isset( $raw['snooze_until'] ) ? max( 0, (int) $raw['snooze_until'] ) : 0,
			'optout'       => ! empty( $raw['optout'] ),
		);
	}

	/**
	 * Record a newly created valid e-invoice. Never renders or blocks.
	 */
	public static function record_valid_invoice() {
		$state                = self::state();
		$state['valid_count'] = $state['valid_count'] + 1;
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Whether the current admin screen is the W System settings page
	 * (or the WooCommerce > Invoices screen) and not a save/POST request.
	 *
	 * @param array<string,mixed>|null $get    Query parameters (defaults to $_GET).
	 * @param string|null              $method HTTP method (defaults to REQUEST_METHOD).
	 * @return bool
	 */
	public static function is_target_screen( $get = null, $method = null ) {
		if ( null === $method ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		}
		if ( 'POST' === strtoupper( (string) $method ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$q    = null === $get ? $_GET : $get;
		$page = isset( $q['page'] ) ? sanitize_key( (string) $q['page'] ) : '';
		$tab  = isset( $q['tab'] ) ? sanitize_key( (string) $q['tab'] ) : '';

		if ( 'wc-settings' === $page && 'wsei' === $tab ) {
			return true;
		}
		if ( 'wsei-invoices' === $page || 'wc-invoices' === $page ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the review notice should be shown for this user and request.
	 *
	 * @param int|null                 $user_id User id (defaults to current user).
	 * @param int|null                 $now     Unix timestamp (defaults to time()).
	 * @param array<string,mixed>|null $get     Query parameters.
	 * @param string|null              $method  HTTP method.
	 * @return bool
	 */
	public static function should_show( $user_id = null, $now = null, $get = null, $method = null ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		if ( ! self::is_target_screen( $get, $method ) ) {
			return false;
		}
		$uid = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( $uid > 0 && get_user_meta( $uid, self::USER_META, true ) ) {
			return false;
		}
		$state = self::state();
		if ( $state['valid_count'] < self::THRESHOLD ) {
			return false;
		}
		if ( $state['optout'] || $state['asks'] >= self::MAX_ASKS ) {
			return false;
		}
		$ts = null === $now ? time() : (int) $now;
		if ( $state['snooze_until'] > $ts ) {
			return false;
		}
		return true;
	}

	/**
	 * Persist the merchant's choice ("later" or "optout").
	 *
	 * @param string   $choice  later|optout.
	 * @param int|null $user_id User id (defaults to current user).
	 * @param int|null $now     Unix timestamp (defaults to time()).
	 */
	public static function record_choice( $choice, $user_id = null, $now = null ) {
		$state = self::state();
		$uid   = null === $user_id ? get_current_user_id() : (int) $user_id;
		$ts    = null === $now ? time() : (int) $now;

		if ( 'later' === $choice ) {
			$state['asks'] = $state['asks'] + 1;
			if ( $state['asks'] >= self::MAX_ASKS ) {
				$state['optout']       = true;
				$state['snooze_until'] = 0;
			} else {
				$state['snooze_until'] = $ts + ( self::SNOOZE_DAYS * 86400 );
			}
			update_option( self::OPTION, $state, false );
		} elseif ( 'optout' === $choice ) {
			$state['optout']       = true;
			$state['snooze_until'] = 0;
			update_option( self::OPTION, $state, false );
			if ( $uid > 0 ) {
				update_user_meta( $uid, self::USER_META, 1 );
			}
		}
	}

	/**
	 * Nonced admin-post URL for a notice action.
	 *
	 * @param string $choice later|optout.
	 * @return string
	 */
	public static function action_url( $choice ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'wsei_review_action',
					'choice' => $choice,
				),
				admin_url( 'admin-post.php' )
			),
			'wsei_review_' . $choice
		);
	}

	/**
	 * Handle "Maybe later" and "Don't ask again" clicks.
	 */
	public static function handle_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'w-system-e-invoice' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified right below.
		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		if ( ! in_array( $choice, array( 'later', 'optout' ), true ) ) {
			wp_die( esc_html__( 'Invalid request.', 'w-system-e-invoice' ), 400 );
		}
		check_admin_referer( 'wsei_review_' . $choice );
		self::record_choice( $choice );
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=wsei' ) );
		exit;
	}

	/**
	 * Render the dismissible notice on the W System settings page.
	 */
	public static function render_notice() {
		if ( ! self::should_show() ) {
			return;
		}
		echo '<div class="notice notice-info wsei-review-notice">';
		echo '<p>' . esc_html__( 'Enjoying W System E-Invoice? A review on WordPress.org helps other shops find it.', 'w-system-e-invoice' ) . '</p>';
		echo '<p>';
		echo '<a class="button button-primary" href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'w-system-e-invoice' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( self::action_url( 'later' ) ) . '">' . esc_html__( 'Maybe later', 'w-system-e-invoice' ) . '</a> ';
		echo '<a class="button-link" href="' . esc_url( self::action_url( 'optout' ) ) . '">' . esc_html__( "Don't ask again", 'w-system-e-invoice' ) . '</a>';
		echo '</p>';
		echo '</div>';
	}
}
