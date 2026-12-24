<?php
/** Standalone checks: php tests/accounts.php */
define( 'ABSPATH', __DIR__ );
define( 'ONX_ASK_URL', 'https://example.com/wp-content/plugins/oncologynexus-askonconexus/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
$options = $transients = array();
function add_action( ...$args ) {}
function add_option( $key, $value, ...$args ) { if ( isset( $GLOBALS['options'][$key] ) ) return false; $GLOBALS['options'][$key] = $value; return true; }
function update_option( $key, $value, ...$args ) { $GLOBALS['options'][$key] = $value; return true; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_url( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function delete_option( $key ) { if ( ! isset( $GLOBALS['options'][$key] ) ) return false; unset( $GLOBALS['options'][$key] ); return true; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][$key] = $value; }
function get_transient( $key ) { return $GLOBALS['transients'][$key] ?? false; }
function wp_schedule_single_event( ...$args ) { return true; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_email( $value ) { return filter_var( $value, FILTER_SANITIZE_EMAIL ); }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function wp_salt( $key ) { return 'test-salt'; }
function wp_mail( $email, $subject, $body, $headers = array() ) { $GLOBALS['mail'] = $body; $GLOBALS['mail_headers'] = $headers; return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return new WP_REST_Response( $value ); }
function rest_convert_error_to_response( $error ) { return new WP_REST_Response( array( 'code' => $error->code ), $error->status ); }
class WP_Error {
	public $code;
	public $status;
	function __construct( $code, $message = '', array $data = array() ) {
		$this->code = $code;
		$this->status = $data['status'] ?? 500;
	}
}
class WP_REST_Request { private $params; function __construct( $params ) { $this->params = $params; } function get_param( $key ) { return $this->params[$key] ?? null; } function get_header( $key ) { return $this->params['origin'] ?? ''; } }
class WP_REST_Response {
	public $data;
	public $status;
	public $headers = array();
	function __construct( $data, $status = 200 ) {
		$this->data = $data;
		$this->status = $status;
	}
	function header( $name, $value ) { $this->headers[ $name ] = $value; }
}
class FakeSecurity { function check_origin( $request ) { return true; } function ip_hash() { return 'test-ip'; } }
require __DIR__ . '/../includes/class-onx-ask-accounts.php';
require __DIR__ . '/../includes/class-onx-ask-conversations.php';
function check_account( $condition, $message ) { if ( ! $condition ) throw new RuntimeException( $message ); echo "PASS: $message\n"; }
$accounts = new OncologyNexus_Ask_Accounts( new FakeSecurity() );
check_account( is_wp_error( $accounts->send_link( new WP_REST_Request( array( 'first_name' => 'Jane', 'last_name' => '', 'email' => 'jane@example.com' ) ) ) ), 'Both name fields are required for the new registration.' );
check_account( is_wp_error( $accounts->send_link( new WP_REST_Request( array( 'first_name' => 'Jane', 'last_name' => 'Smith', 'npi' => '123', 'email' => 'jane@example.com' ) ) ) ), 'An invalid NPI is rejected.' );
$result = $accounts->send_link( new WP_REST_Request( array( 'first_name' => 'Jane', 'last_name' => 'Smith', 'npi' => '1234567890', 'email' => 'new@example.com' ) ) );
preg_match( '/#onx-ask-login=([a-f0-9]{64})/', $GLOBALS['mail'], $new_match );
$new_account = $accounts->verify( new WP_REST_Request( array( 'token' => $new_match[1] ) ) );
$new_key = 'onx_ask_account_' . hash_hmac( 'sha256', 'new@example.com', wp_salt( 'auth' ) );
check_account( $options[$new_key]['first_name'] === 'Jane' && $options[$new_key]['last_name'] === 'Smith' && $options[$new_key]['npi'] === '1234567890', 'Verified registration stores the separate fields.' );
unset( $transients['onx_ask_mail_test-ip'] );

check_account( is_wp_error( $accounts->send_link( new WP_REST_Request( array( 'name' => '', 'email' => 'bad' ) ) ) ), 'Invalid registration is rejected.' );
$result = $accounts->send_link( new WP_REST_Request( array( 'name' => 'Jane', 'email' => 'jane@example.com', 'origin' => 'https://develop.oncologynexus.com' ) ) );
check_account( ! is_wp_error( $result ) && preg_match( '/#onx-ask-login=([a-f0-9]{64})/', $GLOBALS['mail'], $match ), 'Sign-in email contains a one-time link.' );
check_account( strpos( $GLOBALS['mail'], 'https://example.com/wp-content/plugins/oncologynexus-askonconexus/assets/email-logo.png' ) !== false && strpos( $GLOBALS['mail'], 'alt="OncoNexus"' ) !== false, 'Email includes the site logo and accessible fallback.' );
check_account( strpos( $GLOBALS['mail'], 'https://develop.oncologynexus.com/ask/profile/' ) !== false && strpos( $GLOBALS['mail_headers'][0], 'text/html' ) !== false, 'Staging receives a styled HTML link to staging.' );
$result = $accounts->verify( new WP_REST_Request( array( 'token' => $match[1] ) ) );
check_account( ! is_wp_error( $result ) && $accounts->authenticated( $result->data['token'] ), 'A verified link creates an independent account session.' );
$session = $result->data['token'];
$profile = $accounts->profile( new WP_REST_Request( array( 'token' => $session, 'first_name' => 'Jane', 'last_name' => 'Smith', 'npi' => '1234567890' ) ) );
check_account( $profile->data['first_name'] === 'Jane' && $profile->data['last_name'] === 'Smith' && $profile->data['npi'] === '1234567890', 'Profile saves and returns separate fields.' );
check_account( is_wp_error( $accounts->profile( new WP_REST_Request( array( 'token' => $session, 'first_name' => 'Jane', 'last_name' => 'Smith', 'npi' => '123' ) ) ) ), 'Profile rejects an invalid NPI.' );
$profile = $accounts->profile( new WP_REST_Request( array( 'token' => $session, 'first_name' => 'Jane', 'last_name' => 'Smith', 'npi' => '' ) ) );
check_account( $profile->data['npi'] === '', 'Profile permits removing the optional NPI.' );

$profile = $accounts->profile( new WP_REST_Request( array( 'token' => $session, 'name' => 'Jane Smith' ) ) );
check_account( $profile->data['name'] === 'Jane Smith' && $profile->data['email'] === 'jane@example.com', 'Authenticated users can update their profile.' );
check_account( is_wp_error( $accounts->profile( new WP_REST_Request( array( 'token' => str_repeat( 'a', 64 ) ) ) ) ), 'Unknown sessions cannot access profiles.' );
check_account( is_wp_error( $accounts->verify( new WP_REST_Request( array( 'token' => $match[1] ) ) ) ), 'A sign-in link cannot be used twice.' );
check_account( ! $accounts->authenticated( str_repeat( 'a', 64 ) ), 'Unknown session tokens are rejected.' );
unset( $transients['onx_ask_mail_test-ip'] );
unset( $GLOBALS['mail'] );
$result = $accounts->send_link( new WP_REST_Request( array( 'mode' => 'signin', 'email' => 'unknown@example.com' ) ) );
check_account( ! is_wp_error( $result ) && ! isset( $GLOBALS['mail'] ), 'Unknown emails receive a generic response and do not create an account.' );
unset( $transients['onx_ask_mail_test-ip'] );
$result = $accounts->send_link( new WP_REST_Request( array( 'mode' => 'signin', 'email' => 'jane@example.com' ) ) );
check_account( ! is_wp_error( $result ) && preg_match( '/#onx-ask-login=([a-f0-9]{64})/', $GLOBALS['mail'], $match ), 'An existing user can request a link with email only.' );
$result = $accounts->verify( new WP_REST_Request( array( 'token' => $match[1] ) ) );
check_account( ! is_wp_error( $result ) && $accounts->authenticated( $result->data['token'] ), 'The email-only sign-in link creates a session.' );

// Conversation reads use the verified account on every request.
$wpdb = new class {
	public $prefix = 'wp_';
	public $last_error = '';
	public $rows = array();
	public function prepare( $query, ...$args ) { return $args; }
	public function get_row( $args, $format ) { return $this->rows[ $args[0] ][ $args[1] ] ?? null; }
	public function get_results( $args, $format ) {
		return array_values( array_map( static function ( $row ) {
			return array_intersect_key( $row, array_flip( array( 'session_id', 'title', 'updated_at' ) ) );
		}, $this->rows[ $args[0] ] ?? array() ) );
	}
};
$chat_id = 'chat-1234567890123456';
$first_question = 'What did the experts discuss?';
$wpdb->rows[ substr( $new_key, -64 ) ][ $chat_id ] = array(
	'session_id' => $chat_id,
	'post_id'    => '42',
	'title'      => $first_question,
	'updated_at' => time(),
	'turns'      => json_encode( array( array(
		'turn_id' => 'turn-1234567890123456', 'question' => $first_question, 'response' => array( 'answer' => 'First answer' ),
	) ) ),
);
$owner_token = $new_account->data['token'];
$history = $accounts->conversations( new WP_REST_Request( array( 'token' => $owner_token ) ) );
check_account( $history->data['conversations'][0]['title'] === $first_question && ! isset( $history->data['conversations'][0]['turns'] ), 'The account history lists its own conversations as summaries.' );
$chat = $accounts->conversations( new WP_REST_Request( array( 'token' => $owner_token, 'ask_session_id' => $chat_id ) ) );
check_account( $chat->data['post_id'] === 42 && $chat->data['turns'][0]['response']['answer'] === 'First answer', 'The owner can reopen the saved transcript and article context.' );
check_account( $chat->headers['Cache-Control'] === 'private, no-store' && ! isset( $chat->data['turns'][0]['turn_id'] ), 'Transcript responses are non-cacheable and omit retry IDs.' );
$chat = $accounts->conversations( new WP_REST_Request( array( 'token' => $session, 'ask_session_id' => $chat_id ) ) );
check_account( $chat->status === 404, 'A verified session for a different account cannot read a transcript by ID.' );
$history = $accounts->conversations( new WP_REST_Request( array( 'token' => $session ) ) );
check_account( array() === $history->data['conversations'], 'A different account cannot see the conversation in its history.' );
$history = $accounts->conversations( new WP_REST_Request( array() ) );
check_account( $history->status === 401, 'A guest cannot access saved conversations.' );

// Deleting and later recreating an account cannot revive a previous session or link.
unset( $transients['onx_ask_mail_test-ip'] );
$accounts->send_link( new WP_REST_Request( array( 'mode' => 'signin', 'email' => 'jane@example.com' ) ) );
preg_match( '/#onx-ask-login=([a-f0-9]{64})/', $GLOBALS['mail'], $pending );
$account_key = 'onx_ask_account_' . hash_hmac( 'sha256', 'jane@example.com', wp_salt( 'auth' ) );
update_option( 'onx_ask_generation_' . substr( $account_key, strlen( 'onx_ask_account_' ) ), 'deleted-generation', false );
delete_option( $account_key );
check_account( ! $accounts->authenticated( $session ), 'Deleting an account invalidates its active session.' );
check_account( is_wp_error( $accounts->verify( new WP_REST_Request( array( 'token' => $pending[1] ) ) ) ), 'Deleting an account invalidates outstanding links.' );
unset( $transients['onx_ask_mail_test-ip'] );
$accounts->send_link( new WP_REST_Request( array( 'name' => 'Jane', 'email' => 'jane@example.com' ) ) );
preg_match( '/#onx-ask-login=([a-f0-9]{64})/', $GLOBALS['mail'], $fresh );
$accounts->verify( new WP_REST_Request( array( 'token' => $fresh[1] ) ) );
check_account( ! $accounts->authenticated( $session ), 'Re-registering does not revive an old session.' );
