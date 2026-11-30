<?php
/** PHP 7.4+ with mbstring. Reuses the real Settings checks and offline WP stubs. */
require __DIR__ . '/advertisement.php';
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {
	private $message;
	public function __construct( $code, $message = '' ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
class OncologyNexus_Ask_Retriever {}
class OncologyNexus_Ask_HTTP {
	public static $response = array( 'api_key_id' => 'fake-id' );
	public static $calls = 0;
	public static $authorization;
	public static function get_json( $url, $headers, $timeout, $retries ) {
		if ( 'https://api.x.ai/v1/api-key' !== $url || 0 !== $retries ) { throw new RuntimeException( 'Unexpected diagnostic request' ); }
		++self::$calls;
		self::$authorization = $headers['Authorization'];
		return self::$response;
	}
}
require __DIR__ . '/../includes/class-onx-ask-trends.php';
$token = 'xai-AbC123percent%2Fvalue-9876';
foreach ( array( $token, ' Bearer "' . $token . '" ', "'" . $token . "'", 'XAI_API_KEY="' . $token . '"', 'export XAI_API_KEY="' . $token . '"', '“' . $token . '”', 'Authorization: Bearer ' . $token, "\xEF\xBB\xBF" . $token . "\xC2\xA0", 'xai-' . "\xE2\x80\x8B" . substr( $token, 4 ) ) as $value ) {
	check( $token === OncologyNexus_Ask_Settings::normalize_grok_key( $value ), 'Paste formatting is removed while preserving exact token bytes and case.' );
}
$settings->update( $settings->defaults() );
$trends = new OncologyNexus_Ask_Trends( $settings, new OncologyNexus_Ask_Retriever() );
check( false === $trends->test_key()['ok'] && 0 === OncologyNexus_Ask_HTTP::$calls, 'Missing keys do not make a network request.' );
$input = $settings->all();
$input['grok_api_key'] = 'Bearer "' . $token . '"';
$settings->update( $settings->sanitize( $input ) );
check( $token === $settings->api_key( 'grok' ), 'Saving Grok preserves token bytes that HTML sanitizers could otherwise alter.' );
$result = $trends->test_key();
check( true === $result['ok'] && 'Bearer ' . $token === OncologyNexus_Ask_HTTP::$authorization, 'Authentication uses exactly one Bearer prefix and the effective saved token.' );
check( 'WordPress settings' === $result['key']['source'] && strlen( $token ) === $result['key']['length'] && '9876' === $result['key']['last_four'], 'Diagnostics identify the active saved credential without returning it.' );
check( false === strpos( json_encode( $result ), $token ), 'The full API token never appears in the diagnostic payload.' );

$input['grok_api_key'] = 'xai-internal whitespace';
$settings->update( $settings->sanitize( $input ) );
check( $token === $settings->api_key( 'grok' ) && in_array( 'onx_ask_grok_key_format', $errors, true ), 'Malformed pasted tokens preserve the previous saved key and explain the problem.' );
$old = $settings->all();
$old['grok_api_key'] = 'xai-legacy bad value';
$settings->update( $old );
$calls = OncologyNexus_Ask_HTTP::$calls;
check( false === $trends->test_key()['ok'] && $calls === OncologyNexus_Ask_HTTP::$calls, 'Malformed legacy credentials are identified before sending an invalid header.' );
$old['grok_api_key'] = $token;
$settings->update( $old );
OncologyNexus_Ask_HTTP::$response = new WP_Error( 'provider', 'HTTP 400: Incorrect API key provided ' . $token );
$result = $trends->test_key();
check( false === $result['ok'] && strpos( $result['message'], 'HTTP 400' ) !== false && strpos( $result['message'], $token ) === false, 'Provider errors remain informative while the credential is redacted.' );
foreach ( array( 'api_key_disabled', 'api_key_blocked', 'team_blocked' ) as $flag ) {
	OncologyNexus_Ask_HTTP::$response = array( 'api_key_id' => 'fake-id', $flag => true );
	$result = $trends->test_key();
	check( true === $result['authenticated'] && false === $result['ok'], 'Recognized but disabled or blocked keys are distinguished from rejected credentials.' );
}
OncologyNexus_Ask_HTTP::$response = array( 'unexpected' => 'response' );
check( false === $trends->test_key()['authenticated'], 'Unexpected provider data cannot falsely confirm authentication.' );
define( 'ONX_ASK_GROK_API_KEY', 'Bearer "xai-constant-example-4321"' );
check( 'xai-constant-example-4321' === $settings->api_key( 'grok' ) && $settings->key_is_constant( 'grok' ), 'Nonempty wp-config constants remain the effective credential and are normalized consistently.' );
check( 'ONX_ASK_GROK_API_KEY in wp-config.php' === $settings->grok_key_details()['source'], 'Diagnostics reveal when a constant overrides dashboard changes.' );
echo 'All Grok key checks passed.' . PHP_EOL;
