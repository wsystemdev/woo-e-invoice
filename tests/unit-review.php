<?php
/**
 * Unit tests for WSEI_Review (specs/REVIEW_ASK_DRAFT_2026-11-22.md).
 * Run with: php tests/unit-review.php
 *
 * @package WSEI
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['wsei_test_options']   = array();
$GLOBALS['wsei_test_user_meta'] = array();
$GLOBALS['wsei_test_cap']       = true;
$GLOBALS['wsei_test_uid']       = 42;

function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['wsei_test_options'] ) ? $GLOBALS['wsei_test_options'][ $key ] : $default;
}
function update_option( $key, $val, $autoload = null ) {
	$GLOBALS['wsei_test_options'][ $key ] = $val;
	return true;
}
function get_user_meta( $uid, $key, $single = false ) {
	return isset( $GLOBALS['wsei_test_user_meta'][ $uid ][ $key ] ) ? $GLOBALS['wsei_test_user_meta'][ $uid ][ $key ] : '';
}
function update_user_meta( $uid, $key, $val ) {
	$GLOBALS['wsei_test_user_meta'][ $uid ][ $key ] = $val;
	return true;
}
function current_user_can( $cap ) {
	return (bool) $GLOBALS['wsei_test_cap'];
}
function get_current_user_id() {
	return (int) $GLOBALS['wsei_test_uid'];
}
function sanitize_key( $s ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_text_field( $s ) {
	return trim( (string) $s );
}
function wp_unslash( $s ) {
	return $s;
}
function __( $s, $d = '' ) {
	return $s;
}
function esc_html__( $s, $d = '' ) {
	return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $u ) {
	return htmlspecialchars( $u, ENT_QUOTES, 'UTF-8' );
}
function admin_url( $path = '' ) {
	return 'https://shop.example/wp-admin/' . ltrim( $path, '/' );
}
function add_query_arg( $args, $url ) {
	return $url . '?' . http_build_query( $args );
}
function wp_nonce_url( $url, $action ) {
	return $url . '&_wpnonce=test_' . $action;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) {}

require_once __DIR__ . '/../includes/class-wsei-review.php';

$checks = 0;
$failed = 0;
function ok( $cond, $msg ) {
	global $checks, $failed;
	++$checks;
	if ( ! $cond ) {
		++$failed;
		fwrite( STDERR, "FAIL: $msg\n" );
	}
}

$settings_get = array( 'page' => 'wc-settings', 'tab' => 'wsei' );
$now          = 1766313600; // 2026-12-21T10:40:00Z

// 1. Not shown before 3 valid invoices.
ok( ! WSEI_Review::should_show( 42, $now, $settings_get, 'GET' ), '0 valid invoices -> hidden' );
WSEI_Review::record_valid_invoice();
WSEI_Review::record_valid_invoice();
ok( ! WSEI_Review::should_show( 42, $now, $settings_get, 'GET' ), '2 valid invoices -> hidden' );

// 2. Shown on 3rd valid invoice on W System settings page.
WSEI_Review::record_valid_invoice();
ok( WSEI_Review::should_show( 42, $now, $settings_get, 'GET' ), '3 valid invoices on wc-settings&tab=wsei -> shown' );
ok( WSEI_Review::should_show( 42, $now, array( 'page' => 'wsei-invoices' ), 'GET' ), '3 valid invoices on wsei-invoices -> shown' );

// 3. Never shown wp-admin-wide or on other WC tabs or during POST/settings save.
ok( ! WSEI_Review::should_show( 42, $now, array(), 'GET' ), 'wp-admin dashboard -> hidden' );
ok( ! WSEI_Review::should_show( 42, $now, array( 'page' => 'wc-settings', 'tab' => 'general' ), 'GET' ), 'other WC tab -> hidden' );
ok( ! WSEI_Review::should_show( 42, $now, $settings_get, 'POST' ), 'POST settings save -> hidden' );

// 4. Capability check.
$GLOBALS['wsei_test_cap'] = false;
ok( ! WSEI_Review::should_show( 42, $now, $settings_get, 'GET' ), 'user without manage_woocommerce -> hidden' );
$GLOBALS['wsei_test_cap'] = true;

// 5. Render output: exact copy, exact WP.org URL, no incentives / 5 stars / calls / personal name.
$_GET                    = $settings_get;
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
WSEI_Review::render_notice();
$html = ob_get_clean();
ok( false !== strpos( $html, 'Enjoying W System E-Invoice? A review on WordPress.org helps other shops find it.' ), 'exact EN notice text' );
ok( false !== strpos( $html, 'https://wordpress.org/support/plugin/w-system-e-invoice/reviews/#new-post' ), 'exact WP.org review URL' );
ok( false !== strpos( $html, 'Leave a review' ) && false !== strpos( $html, 'Maybe later' ) && false !== strpos( $html, 'Don&#039;t ask again' ), 'all 3 buttons present' );
ok( ! preg_match( '/5\s*star|five\s*star|coupon|discount|free\s*month|bonus|reward|call|meeting|zifeng/i', $html ), 'no incentives, 5-star ask, calls, or personal name' );

// 6. "Maybe later" snoozes 30 days (ask #1).
WSEI_Review::record_choice( 'later', 42, $now );
ok( ! WSEI_Review::should_show( 42, $now + 29 * 86400, $settings_get, 'GET' ), 'snoozed at day 29 -> hidden' );
ok( WSEI_Review::should_show( 42, $now + 30 * 86400, $settings_get, 'GET' ), 'after 30 days -> shown (2nd ask)' );

// 7. Max 2 asks: 2nd "Maybe later" permanently stops asking.
WSEI_Review::record_choice( 'later', 42, $now + 30 * 86400 );
ok( ! WSEI_Review::should_show( 42, $now + 120 * 86400, $settings_get, 'GET' ), 'after 2nd ask -> permanently hidden' );

// 8. "Don't ask again" sets optout + per-user meta.
$GLOBALS['wsei_test_options']   = array( WSEI_Review::OPTION => array( 'valid_count' => 5, 'asks' => 0, 'snooze_until' => 0, 'optout' => false ) );
$GLOBALS['wsei_test_user_meta'] = array();
WSEI_Review::record_choice( 'optout', 42, $now );
ok( ! WSEI_Review::should_show( 42, $now + 365 * 86400, $settings_get, 'GET' ), 'optout hides for user 42' );
ok( ! empty( $GLOBALS['wsei_test_user_meta'][42][ WSEI_Review::USER_META ] ), 'per-user dismiss meta recorded' );
// Even if option were reset, per-user meta still suppresses for user 42.
$GLOBALS['wsei_test_options'][ WSEI_Review::OPTION ]['optout'] = false;
ok( ! WSEI_Review::should_show( 42, $now, $settings_get, 'GET' ), 'per-user dismiss persists even if option reset' );
ok( WSEI_Review::should_show( 99, $now, $settings_get, 'GET' ), 'other user unaffected when only user 42 meta set' );

echo "$checks checks, $failed failed\n";
exit( $failed > 0 ? 1 : 0 );
