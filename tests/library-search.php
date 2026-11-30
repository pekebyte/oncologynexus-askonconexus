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
function get_option( $key, $default = false ) { return $default; }
function get_bloginfo( $key ) { return 'Test library'; }
function get_the_title( $id ) { return 'EGFR lung cancer'; }
function get_post_type_object( $type ) { return null; }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function absint( $value ) { return abs( (int) $value ); }
function __( $text, $domain ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {}

class OncologyNexus_Ask_Settings {
	public $configured = true;
	public function get( $key, $default = null ) {
		return in_array( $key, array( 'enable_logging', 'enable_answer_cache' ), true ) ? false : $default;
	}
	public function is_enabled() { return true; }
	public function is_configured() { return $this->configured; }
	public function suggested_questions() { return array(); }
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
class OncologyNexus_Ask_LLM {
	public $answer = 'The library covers BRCA breast cancer research. [1]';
	public $calls = 0;
	public $rewrite_input = '';
	public $rewrite_calls = 0;
	public $rewrite_result = null;
	public $answer_input = '';
	public function sanitize_messages( $messages ) { return $messages; }
	public function complete_simple( $system, $user, $args ) {
		++$this->rewrite_calls;
		$this->rewrite_input = $user;
		return null !== $this->rewrite_result ? $this->rewrite_result : substr( $user, strrpos( $user, 'Latest question: ' ) + 17 );
	}
	public function complete( $system, $messages, $args ) {
		++$this->calls;
		$this->answer_input = $messages[0]['content'];
		return array( 'text' => $this->answer, 'provider' => 'test', 'model' => 'test', 'usage' => array() );
	}
}

require __DIR__ . '/../includes/class-onx-ask-retriever.php';
require __DIR__ . '/../includes/class-onx-ask-service.php';

function check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo 'PASS: ' . $message . PHP_EOL;
}

$settings = new OncologyNexus_Ask_Settings();
$store = new OncologyNexus_Ask_Vector_Store();
$llm = new OncologyNexus_Ask_LLM();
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

foreach ( array( 'Unsupported uncited claim.', 'An invented source. [999]', 'Based on the provided library content, the site’s library does not contain information regarding "NGS, Surveillance, SSA, PRRT, and Sequencing Strategies".\n\nConsult a qualified healthcare provider [1].' ) as $answer ) {
	$llm->answer = $answer;
	$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1 ) );
	check( empty( $response['sources'] ) && strpos( $response['answer'], 'enough information' ) !== false, 'Unverifiable answer is replaced with insufficient information: ' . $answer );
}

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
echo 'All regression checks passed.' . PHP_EOL;
