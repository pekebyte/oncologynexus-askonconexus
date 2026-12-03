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
$term_events = array();
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function add_option( $key, $value, ...$args ) {
	if ( array_key_exists( $key, $GLOBALS['options'] ) ) { return false; }
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function update_option( $key, $value, ...$args ) { $GLOBALS['options'][ $key ] = $value; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; }
function wp_get_scheduled_event( $hook ) { return $GLOBALS['scheduled']; }
function wp_schedule_event( $time, $interval, $hook ) {
	$GLOBALS['scheduled'] = (object) array( 'timestamp' => $time, 'schedule' => $interval, 'interval' => $GLOBALS['trends']->refresh_interval() );
}
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['scheduled'] = false; }
function get_taxonomies( $args, $output ) { return array( (object) array( 'name' => 'category', 'rest_base' => 'categories' ) ); }
function get_term( $id, $taxonomy ) { return 17 === $id && 'category' === $taxonomy ? (object) array( 'term_id' => 17, 'taxonomy' => 'category', 'name' => 'Lung cancer' ) : null; }
function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['term_events'][ implode( ':', $args ) ] ?? false; }
function wp_schedule_single_event( $time, $hook, $args = array() ) { $GLOBALS['term_events'][ implode( ':', $args ) ] = $time; return true; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function wp_safe_remote_get( $url, $args ) { if ( 0 !== strpos( $url, 'https://publish.x.com/oembed?' ) ) { throw new RuntimeException( 'X previews must use the current oEmbed endpoint.' ); } $GLOBALS['preview_request'] = $url; return array( 'body' => json_encode( array( 'html' => '<blockquote><p>Real post text &amp; evidence</p></blockquote>', 'author_name' => 'Researcher' ) ) ); }
function wp_remote_retrieve_response_code( $response ) { return 200; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function sanitize_text_field( $text ) { return trim( strip_tags( $text ) ); }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function get_the_post_thumbnail_url( $id, $size ) { return 'https://site.test/image.jpg'; }
function esc_url_raw( $url, $protocols ) { return $url; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function __( $text, $domain ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {
	private $message;
	private $code;
	public function __construct( $code, $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_message() { return $this->message; }
	public function get_error_code() { return $this->code; }
}
class OncologyNexus_Ask_Settings {
	public $enabled = true;
	public $trends_enabled = true;
	public $key = 'test-secret';
	public $minutes = null;
	public function is_enabled() { return $this->enabled; }
	public function get( $key, $default = null ) {
		if ( 'trends_enabled' === $key ) { return $this->trends_enabled; }
		if ( 'trends_refresh_minutes' === $key && null !== $this->minutes ) { return $this->minutes; }
		return 'grok_trends_model' === $key ? 'test-model' : $default;
	}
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
		if ( 'https://api.x.ai/v1/responses' !== $url || 240 !== $timeout || 0 !== $retries ) { throw new RuntimeException( 'Unexpected provider request' ); }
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

$settings->enabled = false;
check( 'onx_trends_assistant_disabled' === $trends->refresh()->get_error_code(), 'Assistant-disabled errors identify the actual setting.' );
$settings->enabled = true;
$settings->trends_enabled = false;
check( 'onx_trends_disabled' === $trends->refresh()->get_error_code(), 'Trends-disabled errors identify the actual setting.' );
$settings->trends_enabled = true;
$settings->key = '';
check( 'onx_trends_missing_key' === $trends->refresh()->get_error_code(), 'Missing saved keys have a distinct error.' );
$settings->key = 'test-secret';
check( 0 === OncologyNexus_Ask_HTTP::$calls, 'Configuration failures do not call the provider.' );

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

check( HOUR_IN_SECONDS === $trends->refresh_interval(), 'Sites without an interval setting default to one hour.' );
$schedules = $trends->cron_schedules( array( 'another_plugin' => array( 'interval' => 300 ) ) );
check( isset( $schedules['another_plugin'] ) && HOUR_IN_SECONDS === $schedules[ OncologyNexus_Ask_Trends::SCHEDULE ]['interval'], 'The custom schedule preserves other plugins and defaults to one hour.' );
$scheduled = (object) array( 'schedule' => 'hourly', 'interval' => 3600, 'timestamp' => time() + 3600 );
$trends->ensure_schedule();
check( OncologyNexus_Ask_Trends::SCHEDULE === $scheduled->schedule && 3600 === $scheduled->interval, 'Legacy hourly events migrate to the configurable schedule.' );
$existing = $scheduled;
$trends->ensure_schedule();
check( $existing === $scheduled, 'An unchanged interval does not recreate the scheduled event.' );
$settings->minutes = 90;
$trends->ensure_schedule();
check( 5400 === $scheduled->interval, 'Changing the interval replaces the old recurring event.' );
$settings->minutes = 0;
check( 900 === $trends->refresh_interval(), 'Invalid low intervals are clamped to fifteen minutes.' );
$settings->minutes = 99999;
check( DAY_IN_SECONDS === $trends->refresh_interval(), 'Invalid high intervals are clamped to twenty-four hours.' );
$settings->minutes = null;
check( 'unavailable' === $trends->feed()['status'] && 'awaiting_refresh' === $trends->feed()['reason'] && 0 === OncologyNexus_Ask_HTTP::$calls, 'An empty cache without a running worker is pending, not an endless refresh; public reads never call Grok.' );
add_option( OncologyNexus_Ask_Trends::LOCK, time() + MINUTE_IN_SECONDS );
check( 'refreshing' === $trends->feed()['status'], 'A live worker lock reports refreshing.' );
delete_option( OncologyNexus_Ask_Trends::LOCK );
add_option( OncologyNexus_Ask_Trends::LOCK, time() - MINUTE_IN_SECONDS );
check( 'unavailable' === $trends->feed()['status'], 'An expired worker lock does not report refreshing.' );
delete_option( OncologyNexus_Ask_Trends::LOCK );

foreach ( array( 1, 2, 3, 4 ) as $id ) {
	$posts[ $id ] = (object) array( 'post_status' => 4 === $id ? 'draft' : 'publish', 'post_type' => 'post', 'post_password' => '' );
	$retriever->chunks[] = array( 'post_id' => $id, 'title' => 2 === $id ? 'General oncology news' : 'KRAS G12C coverage', 'content' => 'Site editorial content', 'path' => '/post-' . $id . '/', 'url' => 'https://site.test/post-' . $id . '/', 'post_type' => 'post' );
}
$posts[1]->post_excerpt = '<p>New &amp; useful coverage</p>';
OncologyNexus_Ask_HTTP::$response = $provider;
$result = $trends->refresh();
check( ! is_wp_error( $result ) && count( $result['items'] ) === 1, 'Successful refresh stores a public feed.' );
foreach ( $transients as &$cached ) {
	if ( is_array( $cached ) && isset( $cached['generated_timestamp'] ) ) { $cached['generated_timestamp'] = time() - 70 * MINUTE_IN_SECONDS; }
}
unset( $cached );
$settings->minutes = 90;
check( false === $trends->feed()['stale'], 'Seventy-minute-old data remains fresh with a ninety-minute interval.' );
$trends->settings_changed();
check( abs( $scheduled->timestamp - ( time() + 20 * MINUTE_IN_SECONDS ) ) <= 1, 'Saving an interval schedules from the last refresh instead of starting a paid refresh immediately.' );
$settings->minutes = null;
check( true === $trends->feed()['stale'], 'The same cached data is stale at the default sixty-minute interval.' );
check( array_column( $result['items'][0]['related_content'], 'post_id' ) === array( 1 ), 'Only specific, public, nonexcluded site matches are linked.' );
check( 'New & useful coverage' === $result['items'][0]['related_content'][0]['excerpt'] && 'https://site.test/image.jpg' === $result['items'][0]['related_content'][0]['thumbnail'], 'Related public posts include a plain-text excerpt and thumbnail.' );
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

OncologyNexus_Ask_HTTP::$response = new WP_Error( 'upstream', 'HTTP 401: invalid credentials test-secret Bearer other-secret xai-another-secret' );
check( is_wp_error( $trends->refresh() ), 'Provider failure is returned as a safe error.' );
check( 'ready' === $trends->feed()['status'], 'Provider failures retain the previous feed.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
$trends->refresh();
check( $calls === OncologyNexus_Ask_HTTP::$calls, 'A failed refresh enforces a retry cooldown.' );
check( 'onx_trends_cooldown' === $trends->refresh()->get_error_code(), 'Cooldown is distinct from a missing key or disabled feature.' );
$error = get_option( 'onx_ask_trends_error' );
check( strpos( $error, 'HTTP 401' ) !== false && strpos( $error, 'test-secret' ) === false && strpos( $error, 'other-secret' ) === false && strpos( $error, 'xai-another-secret' ) === false, 'Admin diagnostics retain the provider cause while redacting all credentials.' );
OncologyNexus_Ask_HTTP::$response = $provider;
check( ! is_wp_error( $trends->refresh( true ) ) && $calls + 1 === OncologyNexus_Ask_HTTP::$calls, 'An explicit manual retry bypasses the automatic cooldown.' );
check( false === get_option( 'onx_ask_trends_error' ), 'A successful manual retry clears the previous error.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
check( ! is_wp_error( $trends->refresh() ) && $calls + 1 === OncologyNexus_Ask_HTTP::$calls, 'Successful manual retries also clear the automatic retry cooldown.' );
$calls = OncologyNexus_Ask_HTTP::$calls;

$settings->key = 'different-key';
check( 'awaiting_refresh' === $trends->feed()['reason'], 'Changing Grok credentials invalidates cached feed and retry state.' );
OncologyNexus_Ask_HTTP::$response = new WP_Error( 'upstream', 'Provider failed' );
$trends->refresh();
foreach ( array_keys( $transients ) as $key ) {
	if ( substr( $key, -6 ) === '_retry' ) { delete_transient( $key ); }
}
check( 'unavailable' === $trends->feed()['status'] && 'refresh_failed' === $trends->feed()['reason'], 'Provider failure does not turn back into refreshing when its five-minute cooldown expires.' );
check( ! isset( $trends->feed()['message'] ), 'Public feed does not disclose provider errors.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
add_option( OncologyNexus_Ask_Trends::LOCK, time() + MINUTE_IN_SECONDS );
check( is_wp_error( $trends->refresh() ) && $calls === OncologyNexus_Ask_HTTP::$calls, 'A concurrent refresh cannot make another paid call.' );
check( is_wp_error( $trends->refresh( true ) ) && $calls === OncologyNexus_Ask_HTTP::$calls, 'Manual retries still respect the concurrent-refresh lock.' );
delete_option( OncologyNexus_Ask_Trends::LOCK );
$settings->enabled = false;
$trends->ensure_schedule();
check( false === $scheduled && 'unavailable' === $trends->feed()['status'], 'Disabling the assistant cancels trends and hides the feed.' );
$settings->enabled = true;
$term = $trends->resolve_term( 'categories', '17' );
check( $term && 'Lung cancer' === $term->name, 'Public REST taxonomy resolves to the authoritative term.' );
check( null === $trends->resolve_term( 'private', '17' ) && null === $trends->resolve_term( 'categories', '18' ), 'Unknown taxonomies and terms are rejected.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
check( 'refreshing' === $trends->term_feed( $term )['status'] && $calls === OncologyNexus_Ask_HTTP::$calls, 'A cold term feed queues work without a provider call.' );
OncologyNexus_Ask_HTTP::$response = $provider;
foreach ( array_keys( $transients ) as $key ) { if ( 0 === strpos( $key, 'onx_ask_x_preview_' ) ) { delete_transient( $key ); } }
$trends->refresh_term( 'category', 17 );
check( false !== strpos( OncologyNexus_Ask_HTTP::$body['input'][1]['content'], 'Lung cancer' ), 'The term title scopes the provider request.' );
check( 'ready' === $trends->feed( $term )['status'], 'Term results are cached separately.' );
$source = $trends->feed( $term )['items'][0]['x_sources'][0];
check( 'pending' === $source['preview_status'], 'A scheduled X preview is reported as pending.' );
$trends->refresh_post_preview( $source['url'], $url1 );
check( 'ready' === $trends->feed( $term )['items'][0]['x_sources'][0]['preview_status'], 'The completed preview is marked ready.' );
check( 'Real post text & evidence' === $trends->feed( $term )['items'][0]['x_sources'][0]['text'], 'X previews contain plain text from the source response.' );
check( 0 === strpos( $GLOBALS['preview_request'], 'https://publish.x.com/oembed?' ), 'X previews use the current oEmbed endpoint without relying on redirects.' );
check( false !== strpos( $GLOBALS['preview_request'], rawurlencode( $url1 ) ), 'The oEmbed request uses the original cited post URL, including its author.' );
check( ! isset( $trends->feed( $term )['items'][0]['x_sources'][0]['original_url'] ), 'The original URL is not exposed in the public feed.' );
$calls = OncologyNexus_Ask_HTTP::$calls;
check( 'queued' === $trends->queue_manual_refresh()['status'] && $calls === OncologyNexus_Ask_HTTP::$calls, 'Manual refresh queues without waiting for Grok.' );
$trends->run_manual_refresh();
check( 'ready' === $trends->manual_refresh_status()['status'], 'Manual refresh reports completion after the worker finishes.' );
echo 'All trends checks passed.' . PHP_EOL;
