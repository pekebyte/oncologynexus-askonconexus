<?php
/** Run with PHP 7.4+: php tests/advertisement.php (no WordPress or network). */
define( 'ABSPATH', __DIR__ );
define( 'ONX_ASK_OPTION', 'onx_ask_settings' );
$options = array();
$can_edit_scripts = true;
$errors = array();
function apply_filters( $name, $value ) { return $value; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, ...$args ) { $GLOBALS['options'][ $key ] = $value; }
function current_user_can( $cap ) { return $GLOBALS['can_edit_scripts']; }
function add_settings_error( $option, $code, $message ) { $GLOBALS['errors'][] = $code; }
function sanitize_text_field( $value ) { return strip_tags( $value ); }
function sanitize_textarea_field( $value ) { return strip_tags( $value ); }
function wp_kses_post( $value ) { return $value; }
function esc_url_raw( $value, ...$args ) { return $value; }
function sanitize_key( $value ) { return strtolower( $value ); }
function absint( $value ) { return abs( (int) $value ); }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function get_post_types( ...$args ) { return array( 'post' => (object) array( 'labels' => (object) array( 'singular_name' => 'Article' ) ) ); }
function __( $value, $domain ) { return $value; }
require __DIR__ . '/../includes/class-onx-ask-settings.php';
function check( $value, $message ) {
	if ( ! $value ) { throw new RuntimeException( $message ); }
	echo 'PASS: ' . $message . PHP_EOL;
}
$settings = new OncologyNexus_Ask_Settings();
check( array( 'code' => '' ) === $settings->advertisement(), 'Ads are disabled until a snippet is saved.' );
$snippet = '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1234567890123456" crossorigin="anonymous"></script>' . "\n"
	. '<ins class="adsbygoogle" style="display:block" data-ad-client="ca-pub-1234567890123456" data-ad-slot="1234567890" data-ad-format="auto" data-full-width-responsive="true"></ins>' . "\n"
	. '<script>(adsbygoogle = window.adsbygoogle || []).push({});</script>';
$input = $settings->defaults();
$input['ad_code'] = $snippet;
$input['leaderboard_ad_code'] = '<div>Leaderboard</div>';
$input['grok_api_key'] = 'private-test-secret';
$settings->update( $settings->sanitize( $input ) );
check( $snippet === $settings->get( 'ad_code' ), 'Authorized saves preserve complete AdSense scripts, attributes and newlines.' );
check( array( 'code' => $snippet ) === $settings->advertisement(), 'The public payload contains only the advertising snippet, never provider credentials.' );
check( array( 'code' => '<div>Leaderboard</div>' ) === $settings->advertisement( 'leaderboard' ), 'The fixed banner has independent configuration.' );
$can_edit_scripts = false;
$input['ad_code'] = '<script>unauthorizedChange()</script>';
$input['leaderboard_ad_code'] = '<script>unauthorizedChange()</script>';
$settings->update( $settings->sanitize( $input ) );
check( $snippet === $settings->get( 'ad_code' ) && in_array( 'onx_ask_ad_permission', $errors, true ), 'Accounts without script permission cannot replace the saved code.' );
check( '<div>Leaderboard</div>' === $settings->get( 'leaderboard_ad_code' ), 'Accounts without script permission cannot replace the fixed banner.' );
unset( $input['ad_code'] );
$settings->update( $settings->sanitize( $input ) );
check( $snippet === $settings->get( 'ad_code' ), 'A settings save without the field preserves the existing code.' );
$can_edit_scripts = true;
$input['enabled'] = false;
$settings->update( $settings->sanitize( $input ) );
check( array( 'code' => '' ) === $settings->advertisement() && $snippet === $settings->get( 'ad_code' ), 'Disabling the assistant hides ads while preserving the saved snippet.' );
$input['enabled'] = true;
$input['ad_code'] = '';
$settings->update( $settings->sanitize( $input ) );
check( array( 'code' => '' ) === $settings->advertisement(), 'Clearing the advertising field disables the ad.' );
echo 'All advertising settings checks passed.' . PHP_EOL;
