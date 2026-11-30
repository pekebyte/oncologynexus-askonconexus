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
	public function get( $key, $default = null ) {
		return in_array( $key, array( 'enable_logging', 'enable_answer_cache' ), true ) ? false : $default;
	}
	public function is_enabled() { return true; }
	public function is_configured() { return true; }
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
	public function stats() { return array( 'chunks' => 2 ); }
	public function cosine( ...$args ) { return $this->similarity; }
	public function get_chunks( $args ) {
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
	public $rewrite_result = null;
	public $answer_input = '';
	public function sanitize_messages( $messages ) { return $messages; }
	public function complete_simple( $system, $user, $args ) {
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

$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1 ) );
check( $response['sources'][0]['post_id'] === 2, 'A question from a lung article can cite a different breast article.' );
check( empty( $store->last_args['post_id'] ), 'Article context does not constrain library candidates.' );
check( strpos( $llm->rewrite_input, 'EGFR lung cancer' ) !== false, 'The validated page title is available for reference resolution.' );
check( strpos( $llm->answer_input, 'Current page title' ) !== false, 'Answer generation can resolve this article references.' );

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

foreach ( array( 'Unsupported uncited claim.', 'An invented source. [999]' ) as $answer ) {
	$llm->answer = $answer;
	$response = $service->ask( array( 'question' => 'BRCA', 'current_post_id' => 1 ) );
	check( empty( $response['sources'] ) && strpos( $response['answer'], 'enough information' ) !== false, 'Unverifiable answer is replaced with insufficient information: ' . $answer );
}

$llm->rewrite_result = 'EGFR lung cancer summary';
check( $retriever->rewrite_query( 'Summarize this article', array(), 'EGFR lung cancer' ) === 'EGFR lung cancer summary', 'Page references can become standalone library searches.' );
echo 'All regression checks passed.' . PHP_EOL;
