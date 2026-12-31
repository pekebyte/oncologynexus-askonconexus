<?php
/**
 * Orchestrates a question: guardrails → scope → retrieval → grounded
 * prompt → provider completion → citations → cache + analytics.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OncologyNexus_Ask_Service {

	/** @var OncologyNexus_Ask_Settings */
	private $settings;

	/** @var OncologyNexus_Ask_Retriever */
	private $retriever;

	/** @var OncologyNexus_Ask_LLM */
	private $llm;

	/** @var OncologyNexus_Ask_Vector_Store */
	private $store;

	/** @var OncologyNexus_Ask_Security */
	private $security;

	public function __construct(
		OncologyNexus_Ask_Settings $settings,
		OncologyNexus_Ask_Retriever $retriever,
		OncologyNexus_Ask_LLM $llm,
		OncologyNexus_Ask_Vector_Store $store,
		OncologyNexus_Ask_Security $security
	) {
		$this->settings  = $settings;
		$this->retriever = $retriever;
		$this->llm       = $llm;
		$this->store     = $store;
		$this->security  = $security;
	}

	/**
	 * Answer a question.
	 *
	 * @param array<string,mixed> $params question, conversation, post_types, current_post_id, session_id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function ask( array $params ) {
		$started = microtime( true );
		if ( ! $this->settings->is_enabled() ) {
			return new WP_Error( 'onx_ask_disabled', __( 'The assistant is currently disabled.', 'onx-ask' ), array( 'status' => 503 ) );
		}
		$question = $this->security->sanitize_question( $params['question'] ?? '' );
		if ( is_wp_error( $question ) ) {
			return $question;
		}
		$rate = $this->security->check_rate_limit();
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}

		$history = $this->security->sanitize_history( $params['conversation'] ?? array() );
		$page = ! empty( $params['current_post_id'] ) ? $this->retriever->source_post( absint( $params['current_post_id'] ) ) : null;
		$index_version = (string) get_option( 'onx_ask_index_version', '0' );
		$index_ready = (int) $this->store->stats()['chunks'] > 0;
		$site = get_bloginfo( 'name' );

		if ( ! $page && ! $history && '' !== ( $reply = $this->conversational_reply( $question ) ) ) {
			return $this->fallback( $reply, array(), $index_ready, $started, $question, $index_version );
		}
		if ( ! $this->settings->is_configured() ) {
			return new WP_Error( 'onx_ask_not_configured', __( 'The assistant is not configured yet. Add an API key in WordPress → Ask OncoNexus.', 'onx-ask' ), array( 'status' => 503 ) );
		}

		$scope = $this->classify( $question, $history, $page, $site );
		if ( 'page' === $scope['scope'] && preg_match( '/\b(?:external sources|outside sources|fuentes externas)\b/iu', $question ) && ! $this->restricts_external_sources( $question ) ) {
			$scope['verify'] = true;
		}
		/** Record classification in an explicitly attached staging probe. */
		do_action( 'onx_ask_scope_decided', $scope );
		$query = $scope['rewritten_question'];
		if ( 'clarify' === $scope['scope'] || 'off_topic' === $scope['scope'] ) {
			$message = 'clarify' === $scope['scope'] ? $scope['clarifying_question'] : sprintf(
				/* translators: %s: site name. */
				__( 'I can help with oncology questions and with content on %s. What would you like to know?', 'onx-ask' ), $site
			);
			return $this->fallback( $message, array(), $index_ready, $started, $question, $index_version, $query );
		}

		$on_page = 'page' === $scope['scope'];
		$page_only = $on_page && ! $scope['verify'];
		$use_external = ! $page_only && $this->settings->get( 'web_search_enabled', true ) && ! $this->restricts_external_sources( $question );
		$external = new OncologyNexus_Ask_External( $this->settings, $this->llm );
		$lookup = $use_external ? $external->requests( $query ) : array();
		$post_types = $this->security->sanitize_post_types( $params['post_types'] ?? array() );
		$system = strtr( OncologyNexus_Ask_Prompts::ANSWER, array(
			'{site}' => $site, '{brand}' => (string) $this->settings->get( 'brand_name', 'Ask OncoNexus' ), '{date}' => gmdate( 'Y-m-d' ),
		) );

		$cache_key = '';
		if ( ! $on_page && $index_ready && apply_filters( 'onx_ask_use_answer_cache', $this->settings->get( 'enable_answer_cache', true ) ) ) {
			$cache_key = 'onx_ask_a_' . md5( wp_json_encode( array(
				ONX_ASK_VERSION, $site, $question, $query, $post_types, $use_external, $index_version, $system, $this->settings->chat_config(),
				$this->settings->get( 'max_context_chars', 12000 ), $this->settings->get( 'context_chunks', 8 ),
				$this->settings->get( 'web_search_blocklist', '' ), $this->settings->get( 'grok_trends_model', '' ), array_keys( $lookup ),
			) ) );
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['answer'] ) ) {
				$cached['cached'] = true;
				$this->log( $question, $cached, true, $started, $index_version );
				return $cached;
			}
		}

		$context_limit = max( 1000, (int) $this->settings->get( 'max_context_chars', 12000 ) );
		$chunk_limit = (int) $this->settings->get( 'context_chunks', 8 );
		$args = array( 'post_types' => $post_types, 'context_chunks' => $on_page ? min( 3, $chunk_limit ) : $chunk_limit );
		$page_chunks = $on_page ? $this->retriever->retrieve_current_post( $page['post_id'], array( 'context_chunks' => max( 1, min( $page_only ? 6 : 4, $chunk_limit, intdiv( $context_limit, max( 400, (int) $this->settings->get( 'chunk_size', 1800 ) ) + 400 ) ) ) ) ) : array();
		// All permitted outside lookups run on the first attempt, so a miss needs no duplicate lookup.
		list( $chunks, $results ) = $this->retriever->retrieve_with_external( $query, $args, $lookup, $index_ready );
		if ( ! $chunks || ( ! $on_page && '' !== OncologyNexus_Ask_LLM::definition_subject( $query ) ) ) {
			$live = $this->retriever->retrieve_published( $query, $args );
			if ( $live ) {
				$live_ids = array_fill_keys( array_column( $live, 'post_id' ), true );
				$chunks = array_merge( $live, array_filter( $chunks, static function ( $chunk ) use ( $live_ids ) {
					return ! isset( $live_ids[ $chunk['post_id'] ] );
				} ) );
				$cache_key = '';
			}
		}

		$library = $this->retriever->source_documents( $chunks, 'library', $on_page ? $page['post_id'] : 0 );
		$page_docs = $this->retriever->source_documents( $page_chunks, 'this_page' );
		$outside = $use_external ? $external->evidence( $results, $query ) : array( 'sources' => array(), 'errors' => array() );
		foreach ( array( 'grok' => 'onx_ask_web_error', 'publications' => 'onx_ask_publications_error' ) as $provider => $option ) {
			if ( isset( $lookup[ $provider ] ) ) {
				update_option( $option, isset( $outside['errors'][ $provider ] ) ? wp_json_encode( $outside['errors'][ $provider ] ) : '', false );
			}
		}
		$documents = $page_docs;
		if ( ! $page_only ) {
			$outside_docs = $this->rank_external( $outside['sources'], $query );
			while ( $library || $outside_docs ) {
				if ( $library ) {
					$documents[] = array_shift( $library );
				}
				if ( $outside_docs ) {
					$documents[] = array_merge( array( 'origin' => 'external', 'external' => true ), array_shift( $outside_docs ) );
				}
			}
		}
		$built = $this->build_evidence( $documents, $context_limit );
		$result = $on_page && ! $page_docs ? null : $this->grounded_completion( $system, $question, $scope, $on_page ? $page : null, $built );

		if ( is_wp_error( $result ) && OncologyNexus_Ask_LLM::OUTPUT_LIMIT_ERROR !== $result->get_error_code() ) {
			$this->log_error( $question, $result->get_error_message() );
			return new WP_Error( 'onx_ask_provider_error', __( 'The assistant could not reach its language model.', 'onx-ask' ), array( 'status' => 502 ) );
		}
		if ( null === $result || is_wp_error( $result ) ) {
			$message = is_wp_error( $result )
				? __( 'I couldn’t finish the answer within the response limit. Try asking for a shorter summary.', 'onx-ask' )
				: __( 'I couldn’t find reliable sources to answer that. Try naming the drug, trial or tumor type you’re asking about.', 'onx-ask' );
			$response = $this->fallback( $message, array(), $index_ready, $started, $question, $index_version, $query );
			if ( is_wp_error( $result ) || array_intersect( array_column( $outside['errors'], 'code' ), array( 'onx_ask_http_error', 'onx_ask_provider_error', 'onx_ask_bad_json', 'onx_ask_http_blocked', 'onx_ask_web_incomplete' ) ) ) {
				$response['retryable'] = true;
			}
			if ( $outside['errors'] ) {
				$response['external_errors'] = $outside['errors'];
			}
			return $response;
		}

		$response = $this->answer_payload( $result['answer'], $result['sources'], $question, $index_version, $index_ready );
		if ( ! $on_page ) {
			$response['further_reading'] = $this->further_reading( $documents, $result['sources'] );
		}
		$response['provider'] = $result['provider'];
		$response['model'] = $result['model'];
		$response['search_query'] = $query;
		$response['usage'] = $result['usage'];
		return $this->publish_answer( $response, $question, array_merge( $page_chunks, $chunks ), $started, $cache_key );
	}

	private function classify( $question, array $history, ?array $page, $site ) {
		$default = array( 'scope' => 'general', 'verify' => true, 'rewritten_question' => $question, 'clarifying_question' => '' );
		if ( ! $page && ! $history ) {
			return $default;
		}

		$exchanges = array();
		foreach ( $history as $message ) {
			if ( 'user' === $message['role'] ) {
				$exchanges[] = 'User: ' . $message['content'];
			} elseif ( $exchanges ) {
				$key = array_key_last( $exchanges );
				$exchanges[ $key ] .= "\nAssistant: " . mb_substr( $message['content'], 0, 600, 'UTF-8' );
			}
		}
		$page_label = $page ? $page['title'] . ' (' . $page['evidence_type'] . ')' : 'none';
		$input = 'PAGE: ' . $page_label . "\n\nHISTORY:\n" . implode( "\n", array_slice( $exchanges, -2 ) ) . "\n\nLATEST: " . $question;
		$schema = array(
			'type' => 'object',
			'properties' => array(
				'scope' => array( 'type' => 'string', 'enum' => array( 'page', 'general', 'clarify', 'off_topic' ) ),
				'verify' => array( 'type' => 'boolean' ),
				'rewritten_question' => array( 'type' => 'string' ),
				'clarifying_question' => array( 'type' => 'string' ),
			),
			'required' => array_keys( $default ),
		);
		$result = $this->llm->complete_simple( str_replace( '{site}', $site, OncologyNexus_Ask_Prompts::SCOPE ), $input, array(
			'temperature' => 0, 'max_tokens' => 300, 'timeout' => 8, 'retries' => 0,
			'json_schema' => $schema, 'low_reasoning' => true,
		) );
		$data = is_string( $result ) ? json_decode( trim( $result ), true ) : null;
		if ( ! is_array( $data ) || count( $data ) !== count( $default )
			|| ! in_array( $data['scope'] ?? null, $schema['properties']['scope']['enum'], true )
			|| ! is_bool( $data['verify'] ?? null ) || ! is_string( $data['rewritten_question'] ?? null )
			|| ! is_string( $data['clarifying_question'] ?? null ) || ( ! $page && 'page' === $data['scope'] ) ) {
			return $default;
		}
		$data['rewritten_question'] = sanitize_text_field( $data['rewritten_question'] );
		$data['clarifying_question'] = sanitize_text_field( $data['clarifying_question'] );
		if ( 'clarify' === $data['scope'] && '' === $data['clarifying_question'] ) {
			return $default;
		}
		if ( '' === $data['rewritten_question'] ) {
			if ( in_array( $data['scope'], array( 'page', 'general' ), true ) ) {
				return $default;
			}
			$data['rewritten_question'] = $question;
		}
		return $data;
	}

	/** Merge external feeds by query relevance before interleaving with ranked library hits. */
	private function rank_external( array $sources, $query ) {
		$terms = array_unique( $this->retriever->tokenize( $query ) );
		$ranked = array();
		foreach ( $sources as $index => $source ) {
			$title = $this->retriever->tokenize( $source['title'] );
			$text = $this->retriever->tokenize( $source['text'] );
			$ranked[] = array(
				'relevance' => 2 * count( array_intersect( $terms, $title ) ) + count( array_intersect( $terms, $text ) ),
				'order' => $index,
				'source' => $source,
			);
		}
		usort( $ranked, static function ( $a, $b ) {
			return ( $b['relevance'] <=> $a['relevance'] ) ?: ( $a['order'] <=> $b['order'] );
		} );
		return array_column( $ranked, 'source' );
	}

	private function build_evidence( array $documents, $budget ) {
		$built = array( 'context' => '', 'sources' => array() );
		foreach ( $documents as $source ) {
			if ( '' === $source['text'] ) {
				continue;
			}
			$number = count( $built['sources'] ) + 1;
			$source['published'] = preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $source['published'] ?? '' ) ? $source['published'] : 'unknown';
			$source['speaker_or_author'] = sanitize_text_field( $source['speaker_or_author'] ?? '' ) ?: 'unknown';
			$block = sprintf(
				"[%d]\norigin: %s\ntype: %s\ntitle: %s\npublished: %s\nspeaker_or_author: %s\nurl: %s\ntext: %s\n\n",
				$number, $source['origin'], $source['evidence_type'], sanitize_text_field( $source['title'] ),
				$source['published'], $source['speaker_or_author'], $source['url'], $source['text']
			);
			if ( strlen( $built['context'] ) + strlen( $block ) > $budget ) {
				break;
			}
			unset( $source['text'] );
			$source['index'] = $number;
			$source['cited'] = false;
			$built['sources'][] = $source;
			$built['context'] .= $block;
		}
		return $built;
	}

	private function grounded_completion( $system, $question, array $scope, $page, array $built ) {
		if ( ! $built['sources'] ) {
			return null;
		}
		$page_label = $page ? sprintf( '%s (%s, published %s)', $page['title'], $page['evidence_type'], $page['published'] ?: 'unknown' ) : 'none';
		$query = $scope['rewritten_question'];
		$user = sprintf( "QUESTION: %s\nUSER'S ORIGINAL MESSAGE: %s\nSCOPE: %s\nOPEN PAGE: %s\n\nSOURCES\n\n%sQUESTION (repeated): %s", $query, $question, $scope['scope'], $page_label, $built['context'], $query );
		$args = array(
			'max_tokens' => max( 1200, (int) $this->settings->get( 'max_output_tokens', 1200 ) ), 'temperature' => 0.2,
			'timeout' => 17, 'retries' => 0, 'low_reasoning' => true,
		);
		$result = $this->llm->complete( $system, array( array( 'role' => 'user', 'content' => $user ) ), $args );
		if ( is_wp_error( $result ) && OncologyNexus_Ask_LLM::OUTPUT_LIMIT_ERROR === $result->get_error_code() ) {
			$short_user = str_replace( "\n\nSOURCES\n", "\n\nANSWER LENGTH: Use at most 100 words while keeping the citations.\n\nSOURCES\n", $user );
			$result = $this->llm->complete( $system, array( array( 'role' => 'user', 'content' => $short_user ) ), $args );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$answer = $this->clean_answer( $result['text'] );
		if ( preg_match( '/^INSUFFICIENT\b/i', $answer ) ) {
			return null;
		}
		$cited = array();
		$answer = preg_replace_callback( '/\[\s*([0-9]+)\s*\]/', static function ( $match ) use ( $built, &$cited ) {
			$number = (int) $match[1];
			if ( ! isset( $built['sources'][ $number - 1 ] ) ) {
				return '';
			}
			$cited[ $number ] = true;
			return '[' . $number . ']';
		}, $answer );
		if ( ! $cited ) {
			return null;
		}
		$result['answer'] = trim( preg_replace( '/[ \t]+([.,;:!?\n])/', '$1', $answer ) );
		$result['sources'] = array_values( array_filter( $built['sources'], static function ( $source ) use ( $cited ) {
			return isset( $cited[ $source['index'] ] );
		} ) );
		foreach ( $result['sources'] as &$source ) {
			$source['cited'] = true;
		}
		unset( $source );
		return $result;
	}

	private function further_reading( array $documents, array $cited ) {
		$urls = array_fill_keys( array_column( $cited, 'url' ), true );
		$posts = array_fill_keys( array_column( $cited, 'post_id' ), true );
		$reading = array();
		foreach ( $documents as $source ) {
			if ( 'library' !== $source['origin'] || isset( $urls[ $source['url'] ] ) || isset( $posts[ $source['post_id'] ] ) ) {
				continue;
			}
			unset( $source['text'] );
			$reading[] = $source;
			$urls[ $source['url'] ] = true;
			if ( count( $reading ) >= 3 ) {
				break;
			}
		}
		return $reading;
	}

	private function publish_answer( array $response, $question, array $chunks, $started, $cache_key = '' ) {
		/**
		 * Filter the final answer payload before it is cached and returned.
		 *
		 * @param array<string,mixed> $response Response.
		 * @param string              $question Question.
		 * @param array<int,array<string,mixed>> $chunks Retrieved chunks.
		 */
		$response = apply_filters( 'onx_ask_answer', $response, $question, $chunks );

		if ( '' !== $cache_key ) {
			$ttl = (int) $this->settings->get( 'cache_ttl', 3600 );
			if ( $ttl > 0 ) {
				set_transient( $cache_key, $response, $ttl );
			}
		}

		$this->log( $question, $response, false, $started, $response['index_version'] );

		/**
		 * Fires after a successful answer.
		 *
		 * @param array<string,mixed> $response Response.
		 * @param string              $question Question.
		 */
		do_action( 'onx_ask_answered', $response, $question );

		return $response;
	}

	/** Respect explicit requests to keep research inside this site. */
	private function restricts_external_sources( $question ) {
		return (bool) preg_match(
			'/(*UCP)\b(?:(?:without|don.t|do not|never) (?:use|using|cite|citing|consult|consulting) (?:any )?(?:external|outside|web) sources|(?:without|don.t|do not) (?:search(?:ing)?|brows(?:e|ing)) (?:the web|the internet|online)|(?:only|exclusively) (?:use )?(?:the )?(?:site|library|oncologynexus)|(?:on|in|from|use) (?:the )?(?:site|library|oncologynexus) only|(?:no|sin) (?:usar|uses|consultar|consultes) fuentes externas)\b/iu',
			$question
		);
	}

	private static function external_failure_message( $spanish, $library_first ) {
		if ( $library_first ) {
			return $spanish
				? 'No encontré suficiente evidencia en OncologyNexus ni en fuentes externas para responder a esta pregunta.'
				: __( 'I couldn’t find enough evidence in OncologyNexus or in external sources to answer that.', 'onx-ask' );
		}
		return $spanish
			? 'No pude verificar una respuesta con fuentes externas en este momento.'
			: __( 'I could not verify an answer with external sources right now.', 'onx-ask' );
	}

	/** Recognize both new retryable failures and responses stored before the flag existed. */
	public static function is_retryable_response( array $response ) {
		return empty( $response['sources'] ) && ( ! empty( $response['retryable'] ) || in_array( $response['answer'] ?? '', array(
			self::external_failure_message( false, false ),
			self::external_failure_message( false, true ),
			self::external_failure_message( true, false ),
			self::external_failure_message( true, true ),
		), true ) );
	}

	/**
	 * Public status payload for the Next.js widget.
	 *
	 * @return array<string,mixed>
	 */
	public function status() {
		$stats = $this->store->stats();

		return array(
			'enabled'        => (bool) $this->settings->is_enabled(),
			'configured'     => (bool) $this->settings->is_configured(),
			'index_ready'    => (int) $stats['chunks'] > 0,
			'documents'      => (int) $stats['documents'],
			'chunks'         => (int) $stats['chunks'],
			'last_indexed'   => (string) $stats['last_indexed'],
			'index_version'  => (string) get_option( 'onx_ask_index_version', '' ),
			'brand'          => (string) $this->settings->get( 'brand_name', 'Ask OncoNexus' ),
			'suggestions'    => $this->settings->suggested_questions(),
			'disclaimer'     => wp_strip_all_tags( (string) $this->settings->get( 'disclaimer', '' ) ),
			'chat_provider'  => $this->settings->chat_config()['provider'],
			'embedding_provider' => $this->settings->embedding_config()['provider'],
		);
	}

	private function conversational_reply( $question ) {
		$text = mb_strtolower( trim( preg_replace( '/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $question ) ), 'UTF-8' );
		if ( preg_match( '/^(?:hello(?: there)?|hi(?: there)?|hey|good (?:morning|afternoon|evening)|(?:(?:hello|hi|hey)[\p{P}\s]+)?how are you(?: doing)?)$/u', $text ) ) {
			return 'Hello! I can help you find and explain OncologyNexus articles, videos, podcasts and expert interviews. What would you like to explore?';
		}
		if ( preg_match( '/^(?:hola|saludos|buenas|buenos d[ií]as|buenas (?:tardes|noches)|(?:hola[\p{P}\s]+)?c[oó]mo est[aá]s)$/u', $text ) ) {
			return '¡Hola! Puedo ayudarte a encontrar y explicar artículos, vídeos, podcasts y entrevistas de OncologyNexus. ¿Qué tema te interesa?';
		}
		if ( preg_match( '/^(?:thanks|thank you|thanks a lot|thank you very much)$/u', $text ) ) { return 'You’re welcome! What else would you like to explore in the site library?'; }
		if ( preg_match( '/^(?:gracias|muchas gracias)$/u', $text ) ) { return '¡De nada! ¿Qué más te gustaría consultar en el contenido del sitio?'; }
		if ( preg_match( '/^(?:help|what can you do|how can you help(?: me)?|what is this(?: site)?|what is oncologynexus)$/u', $text ) ) {
			return 'I help you search and understand the OncologyNexus content library. Ask about a cancer type, biomarker, drug, trial, or a specific article, video or podcast. I link to the relevant site sources and say when I cannot find enough information.';
		}
		if ( preg_match( '/^(?:ayuda|qu[eé] puedes hacer|c[oó]mo puedes ayudarme|qu[eé] es oncologynexus)$/u', $text ) ) {
			return 'Puedo buscar y explicar el contenido de OncologyNexus. Pregúntame por un tipo de cáncer, biomarcador, fármaco, ensayo o contenido concreto. Incluyo enlaces a las fuentes del sitio y te indico si no encuentro información suficiente.';
		}
		if ( preg_match( '/^(?:bye|goodbye|see you)$/u', $text ) ) { return 'Goodbye! Come back whenever you’d like to explore the site library.'; }
		if ( preg_match( '/^(?:adi[oó]s|hasta luego)$/u', $text ) ) { return '¡Hasta luego! Aquí estaré cuando quieras explorar el contenido del sitio.'; }
		return '';
	}

	/**
	 * @param string $answer Raw answer.
	 * @return string
	 */
	private function clean_answer( $answer ) {
		$answer = trim( (string) $answer );
		$answer = preg_replace( '/^Answer\s*:\s*/i', '', $answer );
		// Models sometimes append a duplicate bibliography; the UI renders the
		// real sources separately.
		$answer = preg_replace( '/\n\s*(Sources|References|Citations)\s*:\s*\n?.*$/is', '', $answer );
		return trim( (string) $answer );
	}

	/**
	 * @param string $question Question.
	 * @return string[]
	 */
	private function follow_ups( $question ) {
		$suggestions = $this->settings->suggested_questions();
		$out         = array();
		foreach ( $suggestions as $suggestion ) {
			if ( 0 === strcasecmp( trim( $suggestion ), trim( $question ) ) ) {
				continue;
			}
			$out[] = $suggestion;
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Friendly answer when retrieval has nothing useful. Still goes through the
	 * same response shape so the frontend never needs a special case.
	 *
	 * @param string                         $message       Message.
	 * @param array<int,array<string,mixed>> $sources       Sources.
	 * @param bool                           $index_ready   Index state.
	 * @param float                          $started       Start time.
	 * @param string                         $question      Question.
	 * @param string                         $index_version Index version.
	 * @param string                         $search_query  Resolved subject, when available.
	 * @return array<string,mixed>
	 */
	private function fallback( $message, array $sources, $index_ready, $started, $question, $index_version, $search_query = '' ) {
		$response = $this->answer_payload( $message, $sources, $question, $index_version, $index_ready );
		$response['search_query'] = $search_query;
		$this->log( $question, $response, false, $started, $index_version );
		return $response;
	}

	private function answer_payload( $answer, array $sources, $question, $index_version, $index_ready ) {
		return array(
			'answer'              => $answer,
			'sources'             => $sources,
			'further_reading'     => array(),
			'follow_up_questions' => $this->follow_ups( $question ),
			'provider'            => '',
			'model'               => '',
			'cached'              => false,
			'index_ready'         => (bool) $index_ready,
			'index_version'       => (string) $index_version,
			'search_query'        => '',
			'usage'               => array(),
			'disclaimer'          => wp_strip_all_tags( (string) $this->settings->get( 'disclaimer', '' ) ),
		);
	}

	/**
	 * @param string              $question      Question.
	 * @param array<string,mixed> $response      Response.
	 * @param bool                $cache_hit     Cache hit.
	 * @param float               $started       Start time.
	 * @param string              $index_version Index version.
	 */
	private function log( $question, array $response, $cache_hit, $started, $index_version ) {
		if ( ! $this->settings->get( 'enable_logging', true ) ) {
			return;
		}

		$chat = $this->settings->chat_config();
		$this->store->log_query(
			array(
				'question'      => mb_substr( (string) $question, 0, 1000 ),
				'provider'      => ! empty( $response['provider'] ) ? (string) $response['provider'] : $chat['provider'],
				'model'         => ! empty( $response['model'] ) ? (string) $response['model'] : $chat['model'],
				'cache_hit'     => (bool) $cache_hit,
				'sources_count' => isset( $response['sources'] ) ? count( (array) $response['sources'] ) : 0,
				'answer_chars'  => isset( $response['answer'] ) ? mb_strlen( (string) $response['answer'], 'UTF-8' ) : 0,
				'latency_ms'    => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'ip_hash'       => $this->security->ip_hash(),
			)
		);
	}

	/**
	 * @param string $question Question.
	 * @param string $message  Error.
	 */
	private function log_error( $question, $message ) {
		update_option( 'onx_ask_last_answer_error', (string) $message, false );
	}
}
