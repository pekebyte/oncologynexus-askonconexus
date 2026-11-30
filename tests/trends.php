<?php
/** Offline behavioural regression checks. Run with PHP 7.4+ and mbstring. */
define( 'ABSPATH', __DIR__ );
define( 'ONX_ASK_OPTION', 'onx_ask_settings' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$options = array();
$transients = array();
$posts = array();
$scheduled = false;
function add_action( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function add_option( $key, $value, ...$args ) {
	if ( array_key_exists( $key, $GLOBALS['options'] ) ) { return false; }
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function update_option( $key, $value, ...$args ) { $GLOBALS['options'][ $key ] = $value; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; }
function wp_next_scheduled( $hook ) { return $GLOBALS['scheduled']; }
function wp_schedule_event( $time, $interval, $hook ) { $GLOBALS['scheduled'] = $time; }
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['scheduled'] = false; }
function sanitize_text_field( $text ) { return trim( strip_tags( $text ) ); }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function __( $text, $domain ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {
	private $message;
	public function __construct( $code, $message = '' ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
class OncologyNexus_Ask_Settings {
	public $enabled = true;
	public $key = 'test-secret';
	public function is_enabled() { return $this->enabled; }
	public function get( $key, $default = null ) { return 'grok_trends_model' === $key ? 'test-model' : $default; }
	public function has_key( $provider ) { return '' !== $this->key; }
	public function api_key( $provider ) { return $this->key; }
	public function post_types() { return array( 'post' ); }
	public function excluded_ids() { return array( 3 ); }
	public function flush_cache() {}
}
class OncologyNexus_Ask_Retriever {
	public $chunks = array();
	public function tokenize( $text ) { return array_values( array_filter( preg_split( '/\W+/', strtolower( $text ) ) ) ); }
	public function retrieve( $query, $args ) { return $this->chunks; }
}
class OncologyNexus_Ask_HTTP {
	public static $response;
	public static $calls = 0;
	public static $body;
	public static function post_json( $url, $body, $headers, $timeout, $retries ) {
		if ( 'https://api.x.ai/v1/responses' !== $url || 0 !== $retries ) { throw new RuntimeException( 'Unexpected provider request' ); }
		++self::$calls;
		self::$body = $body;
		return self::$response;
	}
}
require __DIR__ . '/../includes/class-onx-ask-trends.php';
function check( $value, $message ) {
	if ( ! $value ) { throw new RuntimeException( $message ); }
	echo 'PASS: ' . $message . PHP_EOL;
}
function post_url( $offset, $handle = 'doctor' ) {
	$id = ( ( time() + $offset ) * 1000 - 1288834974657 ) * 4194304;
	return 'https://x.com/' . $handle . '/status/' . $id;
}
$url1 = post_url( -60 );
$url2 = post_url( -120, 'researcher' );
$topic = array(
	'title' => 'KRAS G12C discussions', 'summary' => 'Clinicians are discussing KRAS G12C.',
	'question' => 'What does the site cover about KRAS G12C?', 'search_terms' => array( 'KRAS G12C' ),
	'x_sources' => array( $url1, $url2 ),
);
function provider_response( $items, $citations ) {
	return array(
		'status' => 'completed', 'citations' => $citations,
		'output' => array( array( 'type' => 'message', 'role' => 'assistant', 'content' => array( array( 'type' => 'output_text', 'text' => json_encode( array( 'items' => $items ) ) ) ) ) ),
	);
}
$settings = new OncologyNexus_Ask_Settings();
$retriever = new OncologyNexus_Ask_Retriever();
$trends = new OncologyNexus_Ask_Trends( $settings, $retriever );
$provider = provider_response( array( $topic ), array( $url1, $url2 ) );

check( count( $trends->parse_response( $provider ) ) === 1, 'Two recent independently cited X posts support a topic.' );
$uncited = provider_response( array( $topic ), array( $url1 ) );
check( is_wp_error( $trends->parse_response( $uncited ) ), 'Generated URLs absent from provider citations are rejected.' );
$annotated = $uncited;
$annotated['output'][0]['content'][0]['annotations'] = array( array( 'type' => 'url_citation', 'url' => $url2 ) );
check( count( $trends->parse_response( $annotated ) ) === 1, 'Responses API citation annotations also provide source provenance.' );
$duplicate = $topic;
$duplicate['x_sources'] = array( $url1, str_replace( '/doctor/', '/other/', $url1 ) );
check( is_wp_error( $trends->parse_response( provider_response( array( $duplicate ), $duplicate['x_sources'] ) ) ), 'The same post under different URL handles counts only once.' );
foreach ( array( post_url( -4 * DAY_IN_SECONDS ), post_url( DAY_IN_SECONDS ), 'https://x.com.evil.test/doctor/status/2000000000000000001', 'javascript:alert(1)' ) as $bad ) {
	$item = $topic;
	$item['x_sources'] = array( $url1, $bad );
	check( is_wp_error( $trends->parse_response( provider_response( array( $item ), $item['x_sources'] ) ) ), 'Old, future or unsafe source rejected: ' . $bad );
}
check( array() === $trends->parse_response( provider_response( array(), array() ) ), 'No supported trends is a legitimate empty result.' );
$incomplete = $provider;
$incomplete['status'] = 'incomplete';
check( is_wp_error( $trends->parse_response( $incomplete ) ), 'Incomplete output cannot replace a cached feed.' );

$trends->ensure_schedule();
check( false !== $scheduled, 'Configured trends schedule background refresh.' );
check( 'refreshing' === $trends->feed()['status'] && 0 === OncologyNexus_Ask_HTTP::$calls, 'A public read never makes a paid provider request.' );

foreach ( array( 1, 2, 3, 4 ) as $id ) {
	$posts[ $id ] = (object) array( 'post_status' => 4 === $id ? 'draft' : 'publish', 'post_type' => 'post', 'post_password' => '' );
	$retriever->chunks[] = array( 'post_id' => $id, 'title' => 2 === $id ? 'General oncology news' : 'KRAS G12C coverage', 'content' => 'Site editorial content', 'path' => '/post-' . $id . '/', 'url' => 'https://site.test/post-' . $id . '/', 'post_type' => 'post' );
}
OncologyNexus_Ask_HTTP::$response = $provider;
$result = $trends->refresh();
check( ! is_wp_error( $result ) && count( $result['items'] ) === 1, 'Successful refresh stores a public feed.' );
check( array_column( $result['items'][0]['related_content'], 'post_id' ) === array( 1 ), 'Only specific, public, nonexcluded site matches are linked.' );
check( OncologyNexus_Ask_HTTP::$body['tools'][0]['type'] === 'x_search', 'Grok is called with actual X Search enabled.' );
check( OncologyNexus_Ask_HTTP::$body['tools'][0]['to_date'] === gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 'Exclusive date end includes today.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
$trends->feed();
check( $calls === OncologyNexus_Ask_HTTP::$calls, 'Cached public reads never call Grok.' );
$posts[1]->post_status = 'private';
check( array() === $trends->feed()['items'][0]['related_content'], 'Cached related links disappear when a post becomes private.' );

foreach ( array( array( 'oncology', 'cancer' ), array( '2026' ) ) as $terms ) {
	$item = $topic;
	$item['search_terms'] = $terms;
	OncologyNexus_Ask_HTTP::$response = provider_response( array( $item ), array( $url1, $url2 ) );
	check( array() === $trends->refresh()['items'][0]['related_content'], 'Generic terms and shared years never create site references.' );
}

OncologyNexus_Ask_HTTP::$response = new WP_Error( 'upstream', 'Sensitive upstream error' );
check( is_wp_error( $trends->refresh() ), 'Provider failure is returned as a safe error.' );
check( 'ready' === $trends->feed()['status'], 'Provider failures retain the previous feed.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
$trends->refresh();
check( $calls === OncologyNexus_Ask_HTTP::$calls, 'A failed refresh enforces a retry cooldown.' );
check( strpos( get_option( 'onx_ask_trends_error' ), 'Sensitive' ) === false, 'Raw upstream error details are never saved for display.' );

$settings->key = 'different-key';
check( 'refreshing' === $trends->feed()['status'], 'Changing Grok credentials invalidates cached feed and retry state.' );
add_option( OncologyNexus_Ask_Trends::LOCK, time() + MINUTE_IN_SECONDS );
check( is_wp_error( $trends->refresh() ) && $calls === OncologyNexus_Ask_HTTP::$calls, 'A concurrent refresh cannot make another paid call.' );
delete_option( OncologyNexus_Ask_Trends::LOCK );
$settings->enabled = false;
$trends->ensure_schedule();
check( false === $scheduled && 'unavailable' === $trends->feed()['status'], 'Disabling the assistant cancels trends and hides the feed.' );
echo 'All trends checks passed.' . PHP_EOL;
