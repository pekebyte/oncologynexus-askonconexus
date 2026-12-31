<?php
/**
 * Synthetic staging audit. Use wp eval-file tests/staging-ask.php POST_ID PODCAST_ID OLDER_TRIAL_POST_ID.
 * Output is JSON Lines. Only actual scope and answer request bodies are captured.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$ids = array_map( 'absint', array_slice( $args, 0, 3 ) );
if ( 3 !== count( $ids ) ) {
	WP_CLI::error( 'Supply the IDs of a published article, podcast and older trial article.' );
}
foreach ( $ids as $id ) {
	if ( ! $id || ! onx_ask()->retriever->source_post( $id ) ) {
		WP_CLI::error( 'Every fixture must point to a public, indexable WordPress post.' );
	}
}

list( $article, $podcast, $older ) = $ids;
$scenarios = array(
	'homepage' => array( 0, array(
		'What is a RAS mutation?',
		'Which articles cover PD-L1 testing in NSCLC?',
		'Explain the difference between microsatellite instability and mismatch repair deficiency.',
		'What does a hazard ratio describe in a clinical trial?',
		'What is a pathological complete response?',
		'¿Qué significa HER2-low en cáncer de mama?',
	) ),
	'latest' => array( 0, array(
		'What are the latest advances in KRAS G12C inhibitors?',
		'What is the latest published evidence on adjuvant treatment for resected NSCLC?',
		'Summarize recent data on CAR-T therapy in multiple myeloma.',
		'What is the current registry status of NCT06497556?',
		'What recent regulatory decisions have affected treatment for small cell lung cancer?',
	) ),
	'article' => array( $article, array(
		'Summarize this article.',
		'What are the key takeaways?',
		'What data support these conclusions?',
		'What is the main limitation of the evidence discussed here?',
	) ),
	'podcast' => array( $podcast, array(
		'What were the main discussion points?',
		'What did the guest conclude?',
		'What are the key takeaways?',
	) ),
	'older_article' => array( $older, array(
		'What did this article report about the trial at the time?',
		'Is the trial discussed in this article still enrolling?',
		'Have there been later results for the same trial?',
		'What does the article say and has anything changed since it was published?',
	) ),
	'drift' => array( $article, array(
		'Summarize this article.',
		'What is a RAS mutation?',
		'Which evidence sources discuss the relationship between that mutation and pancreatic cancer?',
		'How do I bake sourdough?',
	), true ),
	'follow_up' => array( 0, array(
		'What does PD-L1 testing measure in NSCLC?',
		'What do external sources say about this topic?',
		'Which of the tests you mentioned uses the tumor proportion score?',
	), true ),
	'clarify' => array( 0, array( 'What is a RAS mutation?', 'What about the other one?' ), true ),
);

$entry = array();
$capture_scope = static function ( $scope ) use ( &$entry ) {
	$entry['scope'] = $scope;
};
$capture_model = static function ( $response, $context, $transport, $request, $url ) use ( &$entry ) {
	$body = json_decode( (string) ( $request['body'] ?? '' ), true );
	$system = $body['systemInstruction']['parts'][0]['text'] ?? $body['system'] ?? $body['messages'][0]['content'] ?? '';
	if ( ! is_string( $system ) || ! preg_match( '/^You (?:classify one turn of a conversation|are .+, the oncology assistant on )/', $system ) ) {
		return;
	}
	$data = is_wp_error( $response ) ? array() : (array) json_decode( wp_remote_retrieve_body( $response ), true );
	$entry['model_requests'][] = array(
		'request' => $body,
		'status' => is_wp_error( $response ) ? $response->get_error_code() : wp_remote_retrieve_response_code( $response ),
		'finish_reason' => $data['candidates'][0]['finishReason'] ?? $data['choices'][0]['finish_reason'] ?? $data['stop_reason'] ?? null,
	);
};
add_action( 'onx_ask_scope_decided', $capture_scope );
add_action( 'http_api_debug', $capture_model, 10, 5 );
add_filter( 'onx_ask_bypass_rate_limit', '__return_true' );
add_filter( 'onx_ask_use_answer_cache', '__return_false' );

try {
	foreach ( $scenarios as $name => $case ) {
		list( $post_id, $questions ) = $case;
		$history = array();
		foreach ( $questions as $turn => $question ) {
			$entry = array( 'scenario' => $name, 'turn' => $turn + 1, 'question' => $question, 'post_id' => $post_id, 'scope' => null, 'model_requests' => array() );
			$started = microtime( true );
			$result = onx_ask()->service->ask( array( 'question' => $question, 'current_post_id' => $post_id, 'conversation' => $history ) );
			$entry['latency_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
			$entry['result'] = is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : $result;
			WP_CLI::line( wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			if ( ! empty( $case[2] ) && ! is_wp_error( $result ) ) {
				$history[] = array( 'role' => 'user', 'content' => $question );
				$history[] = array( 'role' => 'assistant', 'content' => $result['answer'] );
			}
		}
	}
} finally {
	remove_action( 'onx_ask_scope_decided', $capture_scope );
	remove_action( 'http_api_debug', $capture_model, 10 );
	remove_filter( 'onx_ask_bypass_rate_limit', '__return_true' );
	remove_filter( 'onx_ask_use_answer_cache', '__return_false' );
}
