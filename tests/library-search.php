<?php
/**
 * Offline regression checks using the real retrieval and answer pipelines.
 * Run: php wp-content/plugins/oncologynexus-askonconexus/tests/library-search.php
 * Requires PHP 7.4+ with mbstring; no WordPress, network or API credentials.
 */
define( 'ABSPATH', __DIR__ );
define( 'ONX_ASK_VERSION', 'test-version' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
function apply_filters( $name, $value, ...$args ) { return $value; }
function do_action( ...$args ) {}
function get_transient( $key ) { return $GLOBALS['onx_test_transients'][ $key ] ?? false; }
function set_transient( $key, $value, ...$args ) { $GLOBALS['onx_test_transients'][ $key ] = $value; }
function get_option( $key, $default = false ) { return $GLOBALS['onx_test_options'][ $key ] ?? $default; }
function update_option( $key, $value, ...$args ) { $GLOBALS['onx_test_options'][ $key ] = $value; }
function delete_option( $key ) { unset( $GLOBALS['onx_test_options'][ $key ] ); }
function get_bloginfo( $key ) { return 'Test library'; }
function get_the_title( $post ) { return get_post( $post )->post_title ?? 'EGFR lung cancer'; }
function get_post_type_object( $type ) { return null; }
function get_post( $post ) { return $post instanceof WP_Post ? $post : ( $GLOBALS['onx_test_posts'][ $post ] ?? null ); }
function get_permalink( $post ) {
	$id = get_post( $post )->ID;
	return 'https://example.test/' . ( 3 === $id ? 'ras-glossary' : 'article-' . $id ) . '/';
}
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function get_post_time( ...$args ) { return '2026-11-30'; }
function get_post_meta( ...$args ) { return array(); }
function get_object_taxonomies( ...$args ) { return array(); }
function wp_make_link_relative( $url ) { return parse_url( $url, PHP_URL_PATH ); }
function is_post_publicly_viewable( $post ) { return 'publish' === $post->post_status; }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function untrailingslashit( $url ) { return rtrim( $url, '/' ); }
function absint( $value ) { return abs( (int) $value ); }
function __( $text, $domain ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function current_user_can( ...$args ) { return false; }
function onx_ask() { return $GLOBALS['onx_test_plugin']; }
function rest_ensure_response( $value ) { return new Test_Ask_REST_Response( $value ); }
class Test_Ask_REST_Response {
	public $data;
	public $headers = array();
	public function __construct( $value ) { $this->data = $value; }
	public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}
class WP_REST_Request {
	private $params;
	public function __construct( array $params ) { $this->params = $params; }
	public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}
class WP_Error {
	private $code;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
	public function add_data( $data ) { $this->data = $data; }
}

class WP_Post {
	public $ID = 3;
	public $post_type = 'glossary_term';
	public $post_status = 'publish';
	public $post_password = '';
	public $post_title = 'RAS mutation glossary entry';
	public $post_content = '<p>Published glossary passage about the RAS biomarker.</p>';
	public $post_excerpt = '';
	public $post_author = 0;
	public $post_modified_gmt = '2026-11-30 00:00:00';
}
class WP_Query {
	public static $results = array();
	public static $args = array();
	public static $calls = 0;
	public $posts;
	public function __construct( $args ) {
		++self::$calls;
		self::$args = $args;
		$this->posts = self::$results;
	}
}

class OncologyNexus_Ask_Settings {
	public $configured = true;
	public $enable_answer_cache = false;
	public $web_search_enabled = true;
	public $web_search_blocklist = '';
	public $grok_key = 'test-key';
	public $chat_provider = 'test';
	public function get( $key, $default = null ) {
		if ( 'web_search_blocklist' === $key ) { return $this->web_search_blocklist; }
		if ( 'web_search_enabled' === $key ) { return $this->web_search_enabled; }
		if ( 'enable_answer_cache' === $key ) { return $this->enable_answer_cache; }
		return 'enable_logging' === $key ? false : $default;
	}
	public function chat_config() { return array( 'provider' => $this->chat_provider, 'model' => 'test-model', 'temperature' => 0.2, 'max_tokens' => 900 ); }
	public function api_key( $provider ) { return $this->grok_key; }
	public function is_enabled() { return true; }
	public function is_configured() { return $this->configured; }
	public function suggested_questions() { return array(); }
	public function post_types() { return array( 'post', 'podcast', 'glossary_term' ); }
	public function excluded_ids() { return array( 99 ); }
}
class OncologyNexus_Ask_Security {
	public function check_origin( $request ) { return true; }
	public function sanitize_question( $q ) { return $q; }
	public function sanitize_history( $h ) { return $h; }
	public function sanitize_post_types( $t ) { return $t; }
	public function check_rate_limit() { return true; }
}
class OncologyNexus_Ask_Embeddings {
	public $available = true;
	public function query_request( $text ) { return array(); }
	public function embed_text( $text ) { return $this->available ? array( 1.0 ) : new WP_Error(); }
}
class OncologyNexus_Ask_Vector_Store {
	public $similarity = 0.1;
	public $last_args;
	public $chunk_count = 2;
	public $reads = 0;
	public function stats() { return array( 'chunks' => $this->chunk_count ); }
	public function cosine( ...$args ) { return $this->similarity; }
	public function get_chunks( $args ) {
		++$this->reads;
		$this->last_args = $args;
		$rows = array();
		foreach ( array( 1 => 'EGFR lung cancer', 2 => 'BRCA breast cancer' ) as $id => $title ) {
			$rows[] = array(
				'id' => $id, 'post_id' => $id, 'title' => $title,
				'content' => $title . ' research from the site library.', 'heading' => '',
				'url' => 'https://example.test/' . $id, 'path' => '/' . $id,
				'post_type' => 'post', 'modified_gmt' => '2026-11-30 00:00:00',
				'embedding' => 'vector', 'embedding_scale' => 1,
			);
		}
		return $rows;
	}
}
class OncologyNexus_Ask_HTTP {
	public static $request;
	public static $response;
	public static $responses = array();
	public static $get_request;
	public static $get_response = array();
	public static $calls = 0;
	public static $model_requests = array();
	public static $batch = array();
	public static $batches = 0;
	public static $batch_results = array();
	public static function request_many( array $requests, ?callable $complete = null ) {
		self::$batch = $requests;
		if ( $requests ) { ++self::$batches; }
		return array_intersect_key( self::$batch_results, $requests );
	}
	public static function post_json( $url, array $body, ...$args ) {
		++self::$calls;
		self::$request = $body;
		self::$model_requests[] = $body;
		return empty( self::$responses ) ? self::$response : array_shift( self::$responses );
	}
	public static function get_json( $url, ...$args ) {
		self::$get_request = $url;
		return self::$get_response;
	}
}

require __DIR__ . '/../includes/class-onx-ask-llm.php';

class Test_Ask_LLM extends OncologyNexus_Ask_LLM {
	public $answer = 'The library covers BRCA breast cancer research. [1]';
	public $calls = 0;
	public $scope_input = '';
	public $scope_calls = 0;
	public $scope_result = null;
	public $answer_input = '';
	public function complete_simple( $system, $user, array $args = array() ) {
		++$this->scope_calls;
		$this->scope_input = $user;
		return $this->scope_result;
	}
	public function complete( $system, array $messages, array $args = array() ) {
		++$this->calls;
		$this->answer_input = $messages[0]['content'];
		return array( 'text' => $this->answer, 'provider' => 'test', 'model' => 'test', 'usage' => array() );
	}
}

require __DIR__ . '/../includes/class-onx-ask-content.php';
require __DIR__ . '/../includes/class-onx-ask-chunker.php';
require __DIR__ . '/../includes/class-onx-ask-retriever.php';
require __DIR__ . '/../includes/class-onx-ask-prompts.php';
require __DIR__ . '/../includes/class-onx-ask-external.php';
require __DIR__ . '/../includes/class-onx-ask-service.php';
require __DIR__ . '/../includes/class-onx-ask-conversations.php';
require __DIR__ . '/../includes/class-onx-ask-rest.php';

class OncologyNexus_Ask_Indexer {}
class OncologyNexus_Ask_Trends {}

function check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo 'PASS: ' . $message . PHP_EOL;
}

$settings = new OncologyNexus_Ask_Settings();
$store = new OncologyNexus_Ask_Vector_Store();
$llm = new Test_Ask_LLM( $settings );
$embeddings = new OncologyNexus_Ask_Embeddings();
$retriever = new OncologyNexus_Ask_Retriever( $settings, $embeddings, $store );
$service = new OncologyNexus_Ask_Service( $settings, $retriever, $llm, $store, new OncologyNexus_Ask_Security() );

function scope_json( $scope, $verify, $query, $clarify = '' ) {
	return wp_json_encode( array( 'scope' => $scope, 'verify' => $verify, 'rewritten_question' => $query, 'clarifying_question' => $clarify ) );
}
function gemini_response( $text, $reason = 'STOP' ) {
	return array( 'candidates' => array( array( 'finishReason' => $reason, 'content' => array( 'parts' => array( array( 'text' => $text ) ) ) ) ) );
}

$article = new WP_Post();
$article->ID = 1;
$article->post_type = 'podcast';
$article->post_title = 'EGFR lung cancer';
$article->post_content = '<p>' . str_repeat( 'The panel discussed the published article evidence and how the analysis was performed. ', 55 ) . '</p><p>The closing section covered study limitations.</p>';
$brca = clone $article;
$brca->ID = 2;
$brca->post_type = 'post';
$brca->post_title = 'BRCA breast cancer';
$glossary = new WP_Post();
$GLOBALS['onx_test_posts'] = array( 1 => $article, 2 => $brca, 3 => $glossary );

$settings->configured = false;
check( strpos( $service->ask( array( 'question' => 'hello' ) )['answer'], 'Hello!' ) === 0, 'Initial greetings work without a configured model.' );
$settings->configured = true;

$external_url = 'https://www.fda.gov/example';
OncologyNexus_Ask_HTTP::$batch_results = array(
	'grok' => array( 'status' => 'completed', 'output' => array( array(
		'type' => 'message', 'role' => 'assistant', 'content' => array( array(
			'type' => 'output_text', 'text' => "A report on BRCA testing.[[1]]($external_url)",
			'annotations' => array( array( 'type' => 'url_citation', 'url' => $external_url ) ),
		) ),
	) ) ),
	'publications' => array( 'resultList' => array( 'result' => array( array(
		'pmid' => '87654321', 'title' => 'Example NSCLC pathology publication', 'abstractText' => 'An example abstract about PD-L1 testing.',
		'firstPublicationDate' => '2025-08-03', 'authorString' => 'Example Author',
	) ) ) ),
);
$question = 'What is the latest BRCA evidence?';
$llm->answer = 'Evidence appears in the regulator record. [2] [999]';
$response = $service->ask( array( 'question' => $question ) );
check( 0 === $llm->scope_calls && 1 === $llm->calls, 'The first homepage question skips classification and sends one answer call.' );
check( isset( OncologyNexus_Ask_HTTP::$batch['grok'], OncologyNexus_Ask_HTTP::$batch['publications'] ), 'General questions request independent external sources in the same batch.' );
check( false !== strpos( $llm->answer_input, "SCOPE: general
OPEN PAGE: none" ) && false !== strpos( $llm->answer_input, 'origin: library' ) && false !== strpos( $llm->answer_input, 'origin: external' ), 'The answer receives the unified evidence format.' );
check( 2 === $response['sources'][0]['index'] && $external_url === $response['sources'][0]['url'] && false === strpos( $response['answer'], '[999]' ), 'Invalid citation numbers are removed without renumbering valid citations.' );
check( array( 2 ) === array_column( $response['further_reading'], 'post_id' ), 'Uncited library documents are returned as separate recommendations.' );

$history = array(
	array( 'role' => 'user', 'content' => 'Oldest question' ),
	array( 'role' => 'assistant', 'content' => 'Oldest answer' ),
	array( 'role' => 'user', 'content' => 'What did the podcast cover?' ),
	array( 'role' => 'assistant', 'content' => str_repeat( 'A', 600 ) . ' TRIMMED' ),
	array( 'role' => 'user', 'content' => 'How did the speaker explain it?' ),
	array( 'role' => 'assistant', 'content' => 'Recent assistant evidence must never go to the answer prompt.' ),
);
$llm->scope_result = scope_json( 'general', true, 'What is BRCA?' );
$llm->answer = 'The site covers BRCA. [1]';
$response = $service->ask( array( 'question' => 'What is BRCA?', 'current_post_id' => 1, 'conversation' => $history ) );
check( 2 === $response['sources'][0]['post_id'] && false !== strpos( $llm->answer_input, 'OPEN PAGE: none' ) && empty( $store->last_args['post_id'] ), 'An independent question on an article can drift to a different topic.' );
check( false !== strpos( $llm->scope_input, str_repeat( 'A', 600 ) ) && false === strpos( $llm->scope_input, 'TRIMMED' ) && false === strpos( $llm->scope_input, 'Oldest' ), 'Classification receives the latest two exchanges with bounded answers.' );
check( false === strpos( $llm->answer_input, 'Recent assistant evidence' ) && false === strpos( OncologyNexus_Ask_HTTP::$batch['grok']['body']['input'][1]['content'], 'Recent assistant evidence' ), 'Prior assistant text stays out of answer and search requests.' );

$llm->scope_result = scope_json( 'clarify', false, 'What about the other one?', 'Which drug do you mean?' );
$calls = $llm->calls;
$reads = $store->reads;
$batches = OncologyNexus_Ask_HTTP::$batches;
$response = $service->ask( array( 'question' => 'What about the other one?', 'conversation' => $history ) );
check( 'Which drug do you mean?' === $response['answer'] && $calls === $llm->calls && $reads === $store->reads && $batches === OncologyNexus_Ask_HTTP::$batches, 'Clarification skips retrieval and generation.' );
$llm->scope_result = scope_json( 'off_topic', false, 'How do I bake bread?' );
$response = $service->ask( array( 'question' => 'How do I bake bread?', 'current_post_id' => 1 ) );
check( false !== strpos( $response['answer'], 'I can help with oncology questions' ) && $calls === $llm->calls && $reads === $store->reads && $batches === OncologyNexus_Ask_HTTP::$batches, 'Off-topic classifications use the fixed reply and skip retrieval.' );
$llm->scope_result = '{"scope":"unknown","verify":false}';
$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1 ) );
check( 'BRCA' === $response['search_query'] && false !== strpos( $llm->answer_input, 'SCOPE: general' ) && isset( OncologyNexus_Ask_HTTP::$batch['grok'] ), 'Invalid classification falls back to general with the original question.' );

$llm->answer = 'No support [999].';
$batches = OncologyNexus_Ask_HTTP::$batches;
$response = $service->ask( array( 'question' => 'BRCA' ) );
check( empty( $response['sources'] ) && false !== strpos( $response['answer'], 'find reliable sources' ) && $batches + 1 === OncologyNexus_Ask_HTTP::$batches, 'No valid citations yields the fixed response without repeating an external search.' );
$llm->answer = 'The site covers BRCA. [1]';
$settings->web_search_blocklist = "fda.gov
clinicaltrials.gov";
$response = $service->ask( array( 'question' => 'What does the BRCA trial report?' ) );
check( ! isset( OncologyNexus_Ask_HTTP::$batch['registry'] ) && ! in_array( 'fda.gov', OncologyNexus_Ask_HTTP::$batch['grok']['body']['tools'][0]['filters']['allowed_domains'], true ) && false === strpos( $llm->answer_input, $external_url ), 'A blocked domain is excluded from lookups and evidence, including subdomain URLs.' );
$settings->web_search_blocklist = '';

$settings->chat_provider = 'gemini';
$provider = new OncologyNexus_Ask_LLM( $settings );
$page_service = new OncologyNexus_Ask_Service( $settings, $retriever, $provider, $store, new OncologyNexus_Ask_Security() );
$store->chunk_count = 0;
$page_question = 'What were the main discussion points?';
$page_scope = gemini_response( scope_json( 'page', false, 'What were the main discussion points in EGFR lung cancer?' ) );
$truncated = gemini_response( 'Cut off [1]', 'MAX_TOKENS' );
$finished = gemini_response( 'The panel discussed the analysis and study limitations. [1]' );
OncologyNexus_Ask_HTTP::$responses = array( $page_scope, $truncated, $finished );
OncologyNexus_Ask_HTTP::$model_requests = array();
$batches = OncologyNexus_Ask_HTTP::$batches;
$response = $page_service->ask( array( 'question' => $page_question, 'current_post_id' => 1 ) );
list( $classifier_request, $model_request, $retry_request ) = OncologyNexus_Ask_HTTP::$model_requests;
$model_text = $model_request['contents'][0]['parts'][0]['text'];
check( 'application/json' === $classifier_request['generationConfig']['responseMimeType'] && 300 === $classifier_request['generationConfig']['maxOutputTokens'], 'Gemini scope requests JSON with the configured schema and short output budget.' );
check( 1 === $response['sources'][0]['post_id'] && 'this_page' === $response['sources'][0]['origin'] && $batches === OncologyNexus_Ask_HTTP::$batches, 'The summary cites the open post with an empty index and no outside lookup.' );
check( strlen( $model_text ) > 3000 && false !== strpos( $model_text, 'The closing section covered study limitations.' ) && false !== strpos( $model_text, 'QUESTION (repeated):' ), 'The real Gemini request retains the late passage and both copies of the question.' );
check( $retry_request['systemInstruction'] === $model_request['systemInstruction'] && 1200 === $retry_request['generationConfig']['maxOutputTokens'], 'A token-limited response gets one shorter attempt with the same system prompt.' );

$settings->chat_provider = 'test';
$settings->web_search_enabled = false;
$store->chunk_count = 2;
$llm->scope_result = scope_json( 'page', true, 'What did the EGFR lung cancer podcast say about the study?' );
$response = $service->ask( array( 'question' => 'What did the trial find?', 'current_post_id' => 1 ) );
check( ! OncologyNexus_Ask_HTTP::$batch && 1 === $response['sources'][0]['post_id'], 'The external toggle takes precedence over page verification.' );

$embeddings->available = false;
check( count( $retriever->retrieve( 'BRCA' ) ) === 1, 'Lexical evidence works when embeddings are unavailable.' );
check( $retriever->retrieve( 'astronauts' ) === array(), 'Embedding failure does not turn unrelated content into evidence.' );
$embeddings->available = true;
$store->similarity = 0.8;
check( count( $retriever->retrieve( 'paraphrase' ) ) === 2, 'Strong semantic matches survive without exact lexical overlap.' );
$store->similarity = 0.1;
$store->chunk_count = 0;
WP_Query::$results = array( $glossary );
$llm->answer = 'A RAS mutation is defined in the glossary. [1]';
$response = $service->ask( array( 'question' => 'What is a RAS mutation?', 'post_types' => array( 'glossary_term' ) ) );
check( 3 === $response['sources'][0]['post_id'] && ! $response['index_ready'] && 'glossary' === $response['sources'][0]['evidence_type'], 'Published glossary entries work before indexing, with the correct source type.' );
$glossary->post_password = 'protected';
$response = $service->ask( array( 'question' => 'What is a RAS mutation?' ) );
check( empty( $response['sources'] ), 'Password-protected content never becomes evidence.' );
$glossary->post_password = '';
WP_Query::$results = array();
$store->chunk_count = 2;
$settings->web_search_enabled = true;
$article_history = array( array( 'role' => 'user', 'content' => 'What about BRCA testing?' ) );
$suggestion = 'What do external sources say about this topic?';
$llm->scope_result = scope_json( 'general', true, 'What does the evidence say about BRCA testing?' );
$llm->answer = 'An external result corroborates this. [2]';
// Replay a saved external failure from a version that did not emit retryable metadata.
$wpdb = new class {
	public $prefix = 'wp_';
	public $last_error = '';
	public $row;
	public $writes = 0;
	public function prepare( $query, ...$args ) { return $query; }
	public function get_var( $query ) { return '1'; }
	public function get_row( ...$args ) { return $this->row; }
	public function replace( $table, $row, $formats ) { $this->row = $row; return ++$this->writes; }
};
$GLOBALS['onx_test_plugin'] = (object) array( 'accounts' => new class {
	public function session_account( $token, $fresh = false ) { return 'onx_ask_account_' . str_repeat( 'f', 64 ); }
} );
$initial_turn = array( 'turn_id' => 'earlier-turn', 'question' => $article_history[0]['content'], 'response' => array( 'answer' => 'Earlier answer' ) );
$failed_turn = array( 'turn_id' => 'external-turn', 'question' => $suggestion, 'response' => array( 'answer' => 'I could not verify an answer with external sources right now.', 'sources' => array() ) );
$wpdb->row = array( 'post_id' => 0, 'turns' => wp_json_encode( array( $initial_turn, $failed_turn ) ) );
$rest = new OncologyNexus_Ask_REST( $settings, $service, new OncologyNexus_Ask_Indexer(), $store, $llm, $embeddings, new OncologyNexus_Ask_Security(), new OncologyNexus_Ask_Trends() );
$request = new WP_REST_Request( array( 'question' => $suggestion, 'ask_session_id' => 'test-session', 'turn_id' => 'external-turn', 'account_token' => 'test-token', 'mode' => 'general' ) );
$response = $rest->handle_ask( $request );
$updated_turns = json_decode( $wpdb->row['turns'], true );
check( 'test' === $response->data['provider'] && 1 === $wpdb->writes && count( $updated_turns ) === 2, 'The same saved failed turn is attempted again and replaced rather than appended.' );
check( $updated_turns[0] === $initial_turn && 'external-turn' === $updated_turns[1]['turn_id'], 'The retry preserves the prior turn and original turn ID.' );
$response = $rest->handle_ask( $request );
check( '1' === $response->headers['X-Onx-Ask-Replayed'] && 1 === $wpdb->writes, 'A successful saved turn continues to replay without regeneration.' );

check( array( 2 ) === array_column( $updated_turns[1]['response']['further_reading'], 'post_id' ), 'Further reading survives conversation persistence.' );
echo 'All regression checks passed.' . PHP_EOL;
