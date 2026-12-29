<?php
/**
 * Offline regression checks using the real retrieval and answer pipelines.
 * Run: php wp-content/plugins/oncologynexus-askonconexus/tests/library-search.php
 * Requires PHP 7.4+ with mbstring; no WordPress, network or API credentials.
 */
define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
function apply_filters( $name, $value, ...$args ) { return $value; }
function do_action( ...$args ) {}
function get_transient( $key ) { return false; }
function set_transient( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['onx_test_options'][ $key ] ?? $default; }
function update_option( $key, $value, ...$args ) { $GLOBALS['onx_test_options'][ $key ] = $value; }
function delete_option( $key ) { unset( $GLOBALS['onx_test_options'][ $key ] ); }
function get_bloginfo( $key ) { return 'Test library'; }
function get_the_title( $post ) { return $post instanceof WP_Post ? $post->post_title : 'EGFR lung cancer'; }
function get_post_type_object( $type ) { return null; }
function get_post( $post ) { return $post instanceof WP_Post ? $post : null; }
function get_permalink( $post ) { return 'https://example.test/ras-glossary/'; }
function get_post_time( ...$args ) { return '2026-11-30'; }
function get_post_meta( ...$args ) { return array(); }
function get_object_taxonomies( ...$args ) { return array(); }
function wp_make_link_relative( $url ) { return parse_url( $url, PHP_URL_PATH ); }
function is_post_publicly_viewable( $post ) { return 'publish' === $post->post_status; }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function __( $text, $domain ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {
	private $code;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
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
	public $web_search_enabled = true;
	public $grok_key = 'test-key';
	public function get( $key, $default = null ) {
		if ( 'web_search_enabled' === $key ) { return $this->web_search_enabled; }
		return in_array( $key, array( 'enable_logging', 'enable_answer_cache' ), true ) ? false : $default;
	}
	public function api_key( $provider ) { return $this->grok_key; }
	public function is_enabled() { return true; }
	public function is_configured() { return $this->configured; }
	public function suggested_questions() { return array(); }
	public function post_types() { return array( 'post', 'glossary_term' ); }
	public function excluded_ids() { return array( 99 ); }
}
class OncologyNexus_Ask_Security {
	public function sanitize_question( $q ) { return $q; }
	public function sanitize_history( $h ) { return $h; }
	public function sanitize_post_types( $t ) { return $t; }
	public function check_rate_limit() { return true; }
}
class OncologyNexus_Ask_Embeddings {
	public $available = true;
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
	public static $get_request;
	public static $get_response = array();
	public static $calls = 0;
	public static function post_json( $url, array $body, ...$args ) {
		++self::$calls;
		self::$request = $body;
		return self::$response;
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
	public $rewrite_input = '';
	public $rewrite_calls = 0;
	public $rewrite_result = null;
	public $answer_input = '';
	public $published_answer = null;
	public function sanitize_messages( array $messages ) { return $messages; }
	public function complete_simple( $system, $user, array $args = array() ) {
		++$this->rewrite_calls;
		$this->rewrite_input = $user;
		return null !== $this->rewrite_result ? $this->rewrite_result : substr( $user, strrpos( $user, 'Latest question: ' ) + 17 );
	}
	public function complete( $system, array $messages, array $args = array() ) {
		++$this->calls;
		$this->answer_input = $messages[0]['content'];
		$answer = null !== $this->published_answer && false !== strpos( $this->answer_input, '/ras-glossary/' ) ? $this->published_answer : $this->answer;
		return array( 'text' => $answer, 'provider' => 'test', 'model' => 'test', 'usage' => array() );
	}
}

require __DIR__ . '/../includes/class-onx-ask-content.php';
require __DIR__ . '/../includes/class-onx-ask-chunker.php';
require __DIR__ . '/../includes/class-onx-ask-retriever.php';
require __DIR__ . '/../includes/class-onx-ask-service.php';

function check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo 'PASS: ' . $message . PHP_EOL;
}

$settings = new OncologyNexus_Ask_Settings();
$store = new OncologyNexus_Ask_Vector_Store();
$llm = new Test_Ask_LLM( $settings );
$embeddings = new OncologyNexus_Ask_Embeddings();
$retriever = new OncologyNexus_Ask_Retriever( $settings, $embeddings, $store, $llm );
$service = new OncologyNexus_Ask_Service( $settings, $retriever, $llm, $store, new OncologyNexus_Ask_Security() );

$old_history = array(
	array( 'role' => 'user', 'content' => 'Tell me about PRRT' ),
	array( 'role' => 'assistant', 'content' => 'NGS, Surveillance, SSA, PRRT, and Sequencing Strategies' ),
);
foreach ( array( 'hello', 'HELLO!', 'hi there', 'hello! how are you?', 'hola', '¡Buenos días!', '¿Cómo estás?', 'thanks', 'gracias', 'what can you do?', '¿Qué puedes hacer?' ) as $message ) {
	$response = $service->ask( array( 'question' => $message, 'current_post_id' => 1, 'conversation' => $old_history ) );
	check( '' !== $response['answer'] && empty( $response['sources'] ) && '' === $response['search_query'], 'Conversational input gets a direct citation-free response: ' . $message );
	check( 0 === $llm->calls && 0 === $llm->rewrite_calls && 0 === $store->reads, 'Greetings and help never invoke rewriting, retrieval or generation.' );
	check( strpos( $response['answer'], 'PRRT' ) === false && strpos( $response['answer'], 'NGS' ) === false, 'Old topics do not contaminate conversational replies.' );
}
$settings->configured = false;
$store->chunk_count = 0;
check( strpos( $service->ask( array( 'question' => 'hello' ) )['answer'], 'Hello!' ) === 0, 'Greetings also work without a configured model or built index.' );
$settings->configured = true;
$store->chunk_count = 2;

$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1 ) );
check( $response['sources'][0]['post_id'] === 2, 'A question from a lung article can cite a different breast article.' );
check( empty( $store->last_args['post_id'] ), 'Article context does not constrain library candidates.' );
check( 0 === $llm->rewrite_calls, 'An explicit clinical topic is not rewritten using the current page.' );
check( strpos( $llm->answer_input, 'Current page title' ) === false, 'Independent questions do not inherit page metadata.' );
$llm->rewrite_result = 'NGS Surveillance SSA PRRT';
$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1, 'conversation' => $old_history ) );
check( 'BRCA' === $response['search_query'] && 0 === $llm->rewrite_calls, 'Changing topic bypasses a potentially misleading rewrite.' );
check( strpos( $llm->answer_input, 'NGS' ) === false, 'Earlier assistant output is absent from answer generation.' );
$llm->rewrite_result = null;

$calls = $llm->calls;
$response = $service->ask( array( 'question' => 'astronauts', 'current_post_id' => 1 ) );
check( empty( $response['sources'] ) && $llm->calls === $calls, 'Unrelated low-similarity content never reaches answer generation.' );

$embeddings->available = false;
check( count( $retriever->retrieve( 'BRCA' ) ) === 1, 'Lexical evidence works when embeddings are unavailable.' );
check( $retriever->retrieve( 'astronauts' ) === array(), 'Embedding failure does not turn unrelated content into evidence.' );
$embeddings->available = true;
$store->similarity = 0.8;
check( count( $retriever->retrieve( 'paraphrase' ) ) === 2, 'Strong semantic matches survive without exact lexical overlap.' );
$store->similarity = 0.1;

$settings->web_search_enabled = false;
foreach ( array( 'Unsupported uncited claim.', 'An invented source. [999]', 'Based on the provided library content, the site’s library does not contain information regarding "NGS, Surveillance, SSA, PRRT, and Sequencing Strategies".\n\nConsult a qualified healthcare provider [1].' ) as $answer ) {
	$llm->answer = $answer;
	$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1 ) );
	check( empty( $response['sources'] ) && strpos( $response['answer'], 'enough information' ) !== false, 'Unverifiable answer is replaced with insufficient information: ' . $answer );
}

$settings->web_search_enabled = true;

$llm->rewrite_result = 'EGFR lung cancer summary';
check( $retriever->needs_context( 'And PRRT?' ), 'A follow-up can retain context even when it contains a clinical acronym.' );
check( $retriever->rewrite_query( 'Summarize this article', array(), 'EGFR lung cancer' ) === 'EGFR lung cancer summary', 'Page references can become standalone library searches.' );
$llm->answer = 'The article discusses EGFR lung cancer research. [1]';
$response = $service->ask( array( 'question' => 'Summarize this article', 'current_post_id' => 1, 'conversation' => $old_history ) );
check( strpos( $llm->rewrite_input, 'EGFR lung cancer' ) !== false && strpos( $llm->answer_input, 'Current page title' ) !== false, 'Explicit references retain the current article context.' );
check( strpos( $llm->rewrite_input, 'Sequencing Strategies' ) === false && strpos( $llm->answer_input, 'Sequencing Strategies' ) === false, 'Previous generated answers are never used as search subjects or answer evidence.' );
$reads = $store->reads;
$response = $service->ask( array( 'question' => 'What are the key takeaways?' ) );
check( $reads === $store->reads && strpos( $response['answer'], 'Which article' ) === 0, 'Vague requests without a topic ask for clarification instead of searching random articles.' );
$response = $service->ask( array( 'question' => 'WHAT ARE THE KEY TAKEAWAYS?', 'conversation' => array(
	array( 'role' => 'user', 'content' => 'hello' ), array( 'role' => 'assistant', 'content' => 'Hello!' ),
) ) );
check( $reads === $store->reads && strpos( $response['answer'], 'Which article' ) === 0, 'A previous greeting is not treated as a clinical topic, including uppercase follow-ups.' );
$llm->answer = 'The site covers BRCA research. [1]';
$response = $service->ask( array( 'question' => 'Hello, what does the site say about BRCA?' ) );
check( ! empty( $response['sources'] ) && 'Hello, what does the site say about BRCA?' === $response['search_query'], 'A greeting combined with a clinical question still searches the library.' );

$source = 'https://www.fda.gov/example';
$web_content = array(
	'type' => 'output_text',
	'text' => "Un avance reciente.[[3]]($source) Otra frase con la misma fuente.[[3]]($source)",
	'annotations' => array( array( 'type' => 'url_citation', 'title' => 'Source title', 'url' => $source ) ),
);
OncologyNexus_Ask_HTTP::$response = array(
	'status' => 'completed',
	'output' => array( array( 'type' => 'message', 'role' => 'assistant', 'content' => array( $web_content ) ) ),
);
$web_calls = OncologyNexus_Ask_HTTP::$calls;
$reads = $store->reads;
$published_reads = WP_Query::$calls;
$response = $service->ask( array( 'question' => 'What are the latest developments in BRCA research?' ) );
check( 'test' === $response['provider'] && $store->reads > $reads && OncologyNexus_Ask_HTTP::$calls === $web_calls, 'A current oncology question uses a grounded library answer first.' );
check( WP_Query::$calls === $published_reads, 'A supported indexed answer skips the direct WordPress search.' );
check( 'What do external sources say about this topic?' === $response['follow_up_questions'][0], 'Grounded library answers invite a conversational external follow-up.' );

$reads = $store->reads;
$generation_calls = $llm->calls;
$response = $service->ask( array( 'question' => 'Define glioblastoma' ) );
check( $store->reads > $reads && $llm->calls === $generation_calls && 'grok' === $response['provider'], 'A general oncology question with no matching library sources falls back after retrieval.' );
check( false !== strpos( $response['answer'], 'checked external sources' ) && 'web' === $response['sources'][0]['type'], 'The handoff is labeled and includes external citations.' );

foreach ( array( 'INSUFFICIENT', 'Unsupported claim with a mismatched citation [999].' ) as $answer ) {
	$llm->answer = $answer;
	$response = $service->ask( array( 'question' => 'What does BRCA testing measure?' ) );
	check( 'grok' === $response['provider'] && false === strpos( $response['answer'], $answer ), 'A library response without supporting citations is replaced with cited external evidence.' );
}

$llm->answer = 'INSUFFICIENT';
$store->similarity = 0.8;
foreach ( array( 'what is a RAS mutation?', '¿Qué es una mutación en RAS?', 'What is an NRAS mutation?', 'What is BRAF V600E?' ) as $question ) {
	$generation_calls = $llm->calls;
	$response = $service->ask( array( 'question' => $question ) );
	check( $llm->calls > $generation_calls && 'grok' === $response['provider'] && $source === $response['sources'][0]['url'], 'Biomarker definitions use cited external evidence when related library passages are insufficient: ' . $question );
}
$store->similarity = 0.1;

$glossary = new WP_Post();
WP_Query::$results = array( $glossary );
$llm->published_answer = 'The published glossary explains the biomarker. [1]';
$store->similarity = 0.8;
$web_calls = OncologyNexus_Ask_HTTP::$calls;
$generation_calls = $llm->calls;
$ras_question = 'what is a RAS mutation?';
$response = $service->ask( array( 'question' => $ras_question, 'post_types' => array( 'glossary_term' ) ) );
check( $llm->calls === $generation_calls + 2 && 3 === $response['sources'][0]['post_id'] && $response['sources'][0]['cited'], 'An insufficient indexed answer retries with the published glossary and cites it.' );
check( OncologyNexus_Ask_HTTP::$calls === $web_calls && 'ras mutation' === WP_Query::$args['s'], 'The direct search uses the biomarker terms and precedes external sources.' );
check( array( 'glossary_term' ) === WP_Query::$args['post_type'] && 'publish' === WP_Query::$args['post_status'] && ! WP_Query::$args['has_password'] && array( 99 ) === WP_Query::$args['post__not_in'], 'The WordPress search respects post types, publication status, password protection and exclusions.' );

$store->chunk_count = 0;
$settings->web_search_enabled = false;
$response = $service->ask( array( 'question' => $ras_question ) );
check( ! $response['index_ready'] && 3 === $response['sources'][0]['post_id'], 'Published pages remain available with an empty index and external search off.' );

$draft = clone $glossary;
$draft->post_status = 'draft';
$protected = clone $glossary;
$protected->post_password = 'protected';
WP_Query::$results = array( $draft, $protected );
$generation_calls = $llm->calls;
$response = $service->ask( array( 'question' => $ras_question ) );
check( empty( $response['sources'] ) && $llm->calls === $generation_calls, 'Draft and password-protected pages never reach the model.' );

WP_Query::$results = array( $glossary );
$llm->published_answer = 'INSUFFICIENT';
$settings->web_search_enabled = true;
$response = $service->ask( array( 'question' => $ras_question ) );
check( 'grok' === $response['provider'] && $source === $response['sources'][0]['url'], 'External research still runs when the published passages cannot answer.' );
WP_Query::$results = array();
$llm->published_answer = null;
$store->chunk_count = 2;
$store->similarity = 0.1;

$history = array(
	array( 'role' => 'user', 'content' => 'Explain BRCA testing' ),
	array( 'role' => 'assistant', 'content' => 'Previous generated text must stay out of web search.' ),
);
$llm->rewrite_result = 'BRCA testing evidence and clinical limitations';
$question = 'Any new evidence?';
$response = $service->ask( array( 'question' => $question, 'conversation' => $history ) );
$input = OncologyNexus_Ask_HTTP::$request['input'][1]['content'];
check( 'grok' === $response['provider'] && 0 === strpos( $input, $question ) && false !== strpos( $input, $llm->rewrite_result ), 'A short follow-up falls back with the latest question and its resolved clinical subject.' );
check( false === strpos( $input, $history[0]['content'] ) && false === strpos( $input, $history[1]['content'] ), 'The web request excludes the prior user and assistant messages.' );

$reads = $store->reads;
$response = $service->ask( array( 'question' => 'What do external sources say about this topic?', 'conversation' => $history ) );
check( 'grok' === $response['provider'] && $store->reads === $reads && false === strpos( $response['answer'], 'checked external sources' ), 'An explicitly requested external follow-up respects the source choice and skips the handoff explanation.' );
$llm->rewrite_result = null;

$web_calls = OncologyNexus_Ask_HTTP::$calls;
foreach ( array( 'What are the latest findings in this BRCA study?', 'What recent BRCA news has this site covered?', 'Explain BRCA without using external sources', 'What does the library say about RAS mutations?', 'What is RAS networking?', 'What is the latest football news?' ) as $question ) {
	$response = $service->ask( array( 'question' => $question, 'current_post_id' => 1 ) );
	check( empty( $response['sources'] ) && OncologyNexus_Ask_HTTP::$calls === $web_calls, 'Site-scoped and unrelated questions stay outside external oncology search: ' . $question );
}

$store->chunk_count = 0;
$settings->configured = false;
foreach ( array( 'que es lo ultimo en oncologia', '¿Qué es lo último en oncología?', 'What is the latest in oncology?', 'Busca en internet información sobre melanoma' ) as $question ) {
	$response = $service->ask( array( 'question' => $question, 'current_post_id' => 1, 'conversation' => $old_history ) );
	check( 'grok' === $response['provider'] && ! $response['index_ready'], 'Eligible questions use web search without a built library index: ' . $question );
	check( 1 === count( $response['sources'] ) && $source === $response['sources'][0]['url'] && 2 === substr_count( $response['answer'], '[1]' ), 'Repeated annotations produce one linked source with consistent numbering.' );
	check( 'web_search' === OncologyNexus_Ask_HTTP::$request['tools'][0]['type'] && ! OncologyNexus_Ask_HTTP::$request['store'], 'The request uses the web tool with response storage disabled.' );
	check( array( 'role' => 'user', 'content' => $question ) === OncologyNexus_Ask_HTTP::$request['input'][1] && 2 === count( OncologyNexus_Ask_HTTP::$request['input'] ), 'Only the current question goes to web search.' );
}

OncologyNexus_Ask_HTTP::$response['output'][0]['content'][0]['annotations'] = array();
OncologyNexus_Ask_HTTP::$response['citations'] = array( $source );
$response = $service->ask( array( 'question' => 'What are the latest advances in KRAS G12C inhibitors?' ) );
check( $source === $response['sources'][0]['url'], 'Top-level provider citations can verify inline links when message annotations are missing.' );
unset( OncologyNexus_Ask_HTTP::$response['citations'] );
$response = $service->ask( array( 'question' => 'que es lo ultimo en oncologia' ) );
check( empty( $response['sources'] ) && false !== strpos( $response['answer'], 'ni en fuentes externas' ), 'An unannotated fallback explains in Spanish that neither source could verify the answer.' );
OncologyNexus_Ask_HTTP::$response['output'][0]['content'][0] = array(
	'type' => 'output_text',
	'text' => 'An unsupported claim.[[1]](https://example.test/claim)',
	'annotations' => array( array( 'type' => 'url_citation', 'title' => '1', 'url' => 'https://example.test/claim' ) ),
);
$response = $service->ask( array( 'question' => 'What is the latest in oncology?' ) );
check( empty( $response['sources'] ), 'Even a provider-annotated citation must be on the allowed domain list.' );

$web_calls = OncologyNexus_Ask_HTTP::$calls;
$settings->grok_key = '';
$response = $service->ask( array( 'question' => 'What is the latest in oncology?' ) );
check( empty( $response['sources'] ) && OncologyNexus_Ask_HTTP::$calls === $web_calls, 'A missing Grok key skips Grok and an empty literature lookup returns an honest fallback.' );
$settings->grok_key = 'test-key';
$settings->configured = true;
$store->chunk_count = 2;
$llm->answer = 'The site covers BRCA research. [1]';
foreach ( array( 'What is the latest news about football?', 'Explain BRCA', 'What recent BRCA news has this site covered?', 'What are the latest findings in this BRCA study?' ) as $question ) {
	$service->ask( array( 'question' => $question, 'current_post_id' => 1 ) );
	check( OncologyNexus_Ask_HTTP::$calls === $web_calls, 'The question stays in the library path: ' . $question );
}

$trend = 'What does the site library cover about intismeran, INTerpath-005, and pembrolizumab in muscle-invasive urothelial cancer?';
OncologyNexus_Ask_HTTP::$response = new WP_Error( 'onx_ask_provider_error', 'Private upstream response', array( 'status' => 429 ) );
OncologyNexus_Ask_HTTP::$get_response = array( 'studies' => array(
	array(
		'hasResults' => false,
		'protocolSection' => array(
			'identificationModule' => array( 'nctId' => 'NCT12345678', 'briefTitle' => 'Example study' ),
			'descriptionModule' => array( 'briefSummary' => 'An example study description.' ),
		),
	),
) );
$llm->answer = 'The registry describes a planned study. [1]';
$reads = $store->reads;
$response = $service->ask( array( 'question' => $trend ) );
check( $store->reads > $reads && false !== strpos( $response['answer'], 'external sources' ), 'A trends question checks the library and labels the external fallback.' );
check( 'https://clinicaltrials.gov/study/NCT12345678' === $response['sources'][0]['url'], 'A named trend can use an independently fetched trial registration.' );
check( false !== strpos( urldecode( OncologyNexus_Ask_HTTP::$get_request ), 'query.term="INTerpath-005"' ), 'The registry query uses the study identifier.' );
check( 'onx_ask_provider_error (HTTP 429)' === get_option( 'onx_ask_web_error' ), 'Admin diagnosis records the failure code and HTTP status.' );

OncologyNexus_Ask_HTTP::$get_response = array( 'resultList' => array( 'result' => array(
	array( 'pmid' => '12345678', 'title' => 'Example KRAS G12C publication', 'abstractText' => 'An example research abstract.' ),
) ) );
$llm->answer = 'The supplied publication reports preliminary research. [1]';
$response = $service->ask( array( 'question' => 'What are the latest advances in KRAS G12C inhibitors?' ) );
check( 'https://pubmed.ncbi.nlm.nih.gov/12345678/' === $response['sources'][0]['url'], 'The exact KRAS question can fall back to a retrieved publication.' );
check( false !== strpos( urldecode( OncologyNexus_Ask_HTTP::$get_request ), '(KRAS G12C inhibitors) AND SRC:MED' ), 'The literature query removes conversational wording and searches the topic.' );
$llm->answer = 'The supplied publication defines the condition. [1]';
$response = $service->ask( array( 'question' => 'What is glioblastoma?' ) );
check( 'https://pubmed.ncbi.nlm.nih.gov/12345678/' === $response['sources'][0]['url'], 'General oncology questions can also fall back to a retrieved publication.' );
check( false !== strpos( urldecode( OncologyNexus_Ask_HTTP::$get_request ), '(glioblastoma) AND SRC:MED' ), 'A conversational definition question searches the topic in the literature.' );
$response = $service->ask( array( 'question' => 'what is a RAS mutation?' ) );
check( 'https://pubmed.ncbi.nlm.nih.gov/12345678/' === $response['sources'][0]['url'], 'The original RAS question can use a cited publication when web search fails.' );
check( false !== strpos( urldecode( OncologyNexus_Ask_HTTP::$get_request ), '(RAS mutation) AND SRC:MED' ), 'The RAS publication search keeps the full biomarker phrase.' );
$web_calls = OncologyNexus_Ask_HTTP::$calls;

$settings->web_search_enabled = false;
$llm->answer = 'INSUFFICIENT';
$response = $service->ask( array( 'question' => 'What is the latest on BRCA?' ) );
check( empty( $response['sources'] ) && OncologyNexus_Ask_HTTP::$calls === $web_calls, 'The settings toggle prevents external fallback even without library evidence.' );
echo 'All regression checks passed.' . PHP_EOL;
