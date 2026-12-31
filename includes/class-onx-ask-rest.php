<?php
/**
 * REST API.
 *
 * Public (consumed by the static Next.js export):
 *   POST /oncologynexus/v1/ask
 *   GET  /oncologynexus/v1/ask/status
 *   GET  /oncologynexus/v1/ask/suggestions
 *   GET  /oncologynexus/v1/ask/trends
 *   GET  /oncologynexus/v1/ask/advertisement
 *
 * Admin (cookie auth + X-WP-Nonce, manage_options):
 *   POST /oncologynexus/v1/ask/reindex
 *   GET  /oncologynexus/v1/ask/index-status
 *   POST /oncologynexus/v1/ask/flush
 *   POST /oncologynexus/v1/ask/test
 *   POST /oncologynexus/v1/ask/trends/refresh
 *   POST /oncologynexus/v1/ask/trends/test-key
 *   GET  /oncologynexus/v1/ask/logs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OncologyNexus_Ask_REST {

	/** @var OncologyNexus_Ask_Settings */
	private $settings;

	/** @var OncologyNexus_Ask_Service */
	private $service;

	/** @var OncologyNexus_Ask_Indexer */
	private $indexer;

	/** @var OncologyNexus_Ask_Vector_Store */
	private $store;

	/** @var OncologyNexus_Ask_LLM */
	private $llm;

	/** @var OncologyNexus_Ask_Embeddings */
	private $embeddings;

	/** @var OncologyNexus_Ask_Security */
	private $security;

	/** @var OncologyNexus_Ask_Trends */
	private $trends;

	public function __construct(
		OncologyNexus_Ask_Settings $settings,
		OncologyNexus_Ask_Service $service,
		OncologyNexus_Ask_Indexer $indexer,
		OncologyNexus_Ask_Vector_Store $store,
		OncologyNexus_Ask_LLM $llm,
		OncologyNexus_Ask_Embeddings $embeddings,
		OncologyNexus_Ask_Security $security,
		OncologyNexus_Ask_Trends $trends
	) {
		$this->settings   = $settings;
		$this->service    = $service;
		$this->indexer    = $indexer;
		$this->store      = $store;
		$this->llm        = $llm;
		$this->embeddings = $embeddings;
		$this->security   = $security;
		$this->trends     = $trends;

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route( 'oncologynexus/v1', '/ask/trends/test-key', array(
			'methods' => 'POST',
			'callback' => array( $this, 'handle_test_grok_key' ),
			'permission_callback' => array( $this, 'can_manage' ),
		) );
		register_rest_route( 'oncologynexus/v1', '/ask/advertisement', array(
			'methods' => 'GET',
			'callback' => array( $this, 'handle_advertisement' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'oncologynexus/v1', '/ask/trends', array(
			'methods' => 'GET',
			'callback' => array( $this, 'handle_trends' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'oncologynexus/v1', '/ask/trends/refresh', array(
			'methods' => 'POST',
			'callback' => array( $this, 'handle_refresh_trends' ),
			'permission_callback' => array( $this, 'can_manage' ),
		) );
		register_rest_route( 'oncologynexus/v1', '/ask/trends/refresh/status', array(
			'methods' => 'GET',
			'callback' => array( $this, 'handle_refresh_trends_status' ),
			'permission_callback' => array( $this, 'can_manage' ),
		) );
		register_rest_route(
			'oncologynexus/v1',
			'/ask',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_ask' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'ask_session_id' => array(
						'type' => 'string',
						'pattern' => '^[A-Za-z0-9_-]{16,128}$',
					),
					'turn_id' => array(
						'type' => 'string',
						'pattern' => '^[A-Za-z0-9_-]{16,128}$',
					),
					'mode' => array(
						'type' => 'string',
						'enum' => array( 'general', 'article' ),
						'default' => 'general',
					),
					'page' => array(
						'type' => 'object',
						'properties' => array(
							'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						),
					),
					'question'    => array(
						'required' => true,
						'type'     => 'string',
					),
					'conversation' => array(
						'required' => false,
						'type'     => 'array',
						'default'  => array(),
					),
					'post_types'  => array(
						'required' => false,
						'type'     => 'array',
						'default'  => array(),
					),
					'session_id'  => array(
						'required' => false,
						'type'     => 'string',
						'default'  => '',
					),
				),
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_status' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/suggestions',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_suggestions' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/reindex',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_reindex' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'mode'    => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'all',
						'enum'     => array( 'all', 'recent', 'single' ),
					),
					'post_id' => array(
						'required' => false,
						'type'     => 'integer',
						'default'  => 0,
					),
					'days'    => array(
						'required' => false,
						'type'     => 'integer',
						'default'  => 7,
					),
				),
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/index-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_index_status' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/flush',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_flush' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_test' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'target'   => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'chat',
						'enum'     => array( 'chat', 'embedding' ),
					),
					'provider' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => '',
					),
				),
			)
		);

		register_rest_route(
			'oncologynexus/v1',
			'/ask/logs',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_logs' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'limit' => array(
						'required' => false,
						'type'     => 'integer',
						'default'  => 25,
					),
				),
			)
		);
	}

	/**
	 * @return bool
	 */
	public function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_ask( WP_REST_Request $request ) {
		// The admin playground runs from wp-admin, whose origin may differ from
		// the public frontend allow-list. Authenticated admins skip the check.
		if ( ! current_user_can( 'manage_options' ) ) {
			$origin = $this->security->check_origin( $request );
			if ( is_wp_error( $origin ) ) {
				return $this->error_response( $origin );
			}
		}

		$page = (array) $request->get_param( 'page' );
		$post_id = 'article' === $request->get_param( 'mode' ) && isset( $page['post_id'] ) ? absint( $page['post_id'] ) : 0;
		if ( 'article' === $request->get_param( 'mode' ) ) {
			$post = $post_id ? get_post( $post_id ) : null;
			if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) || ! in_array( $post->post_type, $this->settings->post_types(), true ) ) {
				return $this->error_response( new WP_Error( 'onx_ask_invalid_page', 'This article is not available to the assistant.', array( 'status' => 400 ) ) );
			}
		}
		$session_id = (string) $request->get_param( 'ask_session_id' );
		$token = $request->get_param( 'account_token' );
		$accounts = onx_ask()->accounts;
		$account = $accounts->session_account( $token );
		$auth_error = new WP_Error( 'onx_ask_registration_required', 'Sign in again to continue this chat.', array( 'status' => 403 ) );
		if ( ! $account && ! empty( $token ) ) {
			return $this->error_response( $auth_error );
		}
		if ( '' === $session_id && ! current_user_can( 'manage_options' ) ) {
			return $this->error_response( new WP_Error( 'onx_ask_session_required', 'A chat session is required.', array( 'status' => 400 ) ) );
		}
		// Guest history remains temporary and scoped to the client and article.
		$session_key = ! $account && '' !== $session_id
			? 'onx_ask_s_' . hash( 'sha256', $this->security->ip_hash() . '|' . $session_id . '|' . $post_id )
			: '';
		$saved_chat = $account && '' !== $session_id;
		global $wpdb;
		$lock = $saved_chat ? OncologyNexus_Ask_Conversations::lock_name( $account )
			: ( $session_key ? 'onx_' . substr( hash( 'sha256', $session_key ), 0, 48 ) : '' );
		if ( $lock && '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 1 ) ) ) {
			return $this->error_response( new WP_Error( 'onx_ask_busy', 'A question is already being processed in this chat.', array( 'status' => 429 ) ) );
		}
		try {
			$session = $session_key ? get_transient( $session_key ) : false;
			$session = is_array( $session ) ? $session : array( 'history' => array(), 'turns' => 0 );
			$turns = array();
			$question = $request->get_param( 'question' );
			$turn_id = $request->get_param( 'turn_id' );
			if ( $saved_chat ) {
				if ( $account !== $accounts->session_account( $token, true ) ) {
					return $this->error_response( $auth_error );
				}
				$conversation = OncologyNexus_Ask_Conversations::find( $account, $session_id );
				if ( is_wp_error( $conversation ) ) { return $this->error_response( $conversation ); }
				if ( $conversation && $post_id !== $conversation['post_id'] ) {
					return $this->error_response( new WP_Error( 'onx_ask_invalid_page', 'This chat belongs to a different article.', array( 'status' => 400 ) ) );
				}
				$question = $this->security->sanitize_question( $question );
				if ( is_wp_error( $question ) ) { return $this->error_response( $question ); }

				$turns = $conversation['turns'] ?? array();
				$last_turn = array_key_last( $turns );
				foreach ( $turns as $key => $turn ) {
					if ( $turn_id && $turn_id === $turn['turn_id'] && $question === $turn['question'] ) {
						if ( $key !== $last_turn || ! OncologyNexus_Ask_Service::is_retryable_response( $turn['response'] ) ) {
							$response = $this->answer_response( $turn['response'] );
							$response->header( 'X-Onx-Ask-Replayed', '1' );
							return $response;
						}
						// Replace only the latest failed turn. Leave the stored copy until save succeeds.
						array_pop( $turns );
						break;
					}
					$session['history'][] = array( 'role' => 'user', 'content' => $turn['question'] );
					$session['history'][] = array( 'role' => 'assistant', 'content' => $turn['response']['answer'] );
				}
				$session['turns'] = count( $turns );
			}
			if ( ! $account && ! current_user_can( 'manage_options' ) && $session['turns'] >= 3 ) {
				return $this->error_response( new WP_Error( 'onx_ask_registration_required', 'Register to continue asking questions.', array( 'status' => 403 ) ) );
			}
			if ( ( $session_key || $saved_chat ) && $session['turns'] >= 10 ) {
				return $this->error_response( new WP_Error( 'onx_ask_session_limit', 'Please start a new chat to ask more questions.', array( 'status' => 429 ) ) );
			}

			$result = $this->service->ask(
				array(
					'question'     => $question,
					'conversation' => ( $session_key || $saved_chat ) ? $session['history'] : $request->get_param( 'conversation' ),
					'current_post_id' => $post_id,
					'post_types'   => $request->get_param( 'post_types' ),
					'session_id'   => $request->get_param( 'session_id' ),
				)
			);

			if ( is_wp_error( $result ) ) {
				return $this->error_response( $result );
			}

			if ( $saved_chat && ! empty( $result['answer'] ) ) {
				$turns[] = array(
					'turn_id'  => $turn_id,
					'question' => $question,
					'response' => array_intersect_key( $result, array_flip( array( 'answer', 'sources', 'further_reading', 'follow_up_questions', 'refused', 'retryable' ) ) ),
				);
				if ( ! OncologyNexus_Ask_Conversations::save( $account, $session_id, $post_id, $turns ) ) {
					return $this->error_response( OncologyNexus_Ask_Conversations::storage_error() );
				}
			} elseif ( $session_key && isset( $result['answer'] ) ) {
				$session['history'][] = array( 'role' => 'user', 'content' => $question );
				$session['history'][] = array( 'role' => 'assistant', 'content' => $result['answer'] );
				$session['history'] = $this->security->sanitize_history( $session['history'] );
				++$session['turns'];
				set_transient( $session_key, $session, 20 * MINUTE_IN_SECONDS );
			}

			return $this->answer_response( $result );
		} finally {
			if ( $lock ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
		}
	}

	private function answer_response( array $result ) {
		$response = rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		$response->header( 'X-Onx-Ask-Version', ONX_ASK_VERSION );
		return $response;
	}

	/**
	 * @return WP_REST_Response
	 */
	public function handle_status() {
		$response = rest_ensure_response( $this->service->status() );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	/**
	 * @return WP_REST_Response
	 */
	public function handle_suggestions() {
		$response = rest_ensure_response(
			array(
				'brand'       => (string) $this->settings->get( 'brand_name', 'Ask OncoNexus' ),
				'suggestions' => $this->settings->suggested_questions(),
				'disclaimer'  => wp_strip_all_tags( (string) $this->settings->get( 'disclaimer', '' ) ),
			)
		);
		$response->header( 'Cache-Control', 'public, max-age=300' );
		return $response;
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_trends( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		if ( is_wp_error( $origin ) ) { return $this->error_response( $origin ); }
		$taxonomy = $request->get_param( 'taxonomy' );
		$term_id = $request->get_param( 'term_id' );
		if ( null !== $taxonomy || null !== $term_id ) {
			$term = $this->trends->resolve_term( $taxonomy, $term_id );
			if ( ! $term ) { return new WP_Error( 'onx_invalid_trend_term', 'Invalid taxonomy term.', array( 'status' => 400 ) ); }
			$feed = $this->trends->term_feed( $term );
		} else {
			$feed = $this->trends->feed();
		}
		$response = rest_ensure_response( $feed );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function handle_advertisement( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		if ( is_wp_error( $origin ) ) { return $this->error_response( $origin ); }
		$response = rest_ensure_response( $this->settings->advertisement( 'leaderboard' === $request->get_param( 'placement' ) ? 'leaderboard' : 'chat' ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function handle_test_grok_key() {
		$response = rest_ensure_response( $this->trends->test_key() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function handle_refresh_trends_status() {
		$response = rest_ensure_response( $this->trends->manual_refresh_status() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function handle_refresh_trends() {
		$result = $this->trends->queue_manual_refresh();
		if ( is_wp_error( $result ) ) { return $this->error_response( $result ); }
		return rest_ensure_response( $result );
	}

	public function handle_reindex( WP_REST_Request $request ) {
		$mode = (string) $request->get_param( 'mode' );
		$count = $this->indexer->queue_reindex(
			$mode,
			array(
				'post_id' => (int) $request->get_param( 'post_id' ),
				'days'    => (int) $request->get_param( 'days' ),
			)
		);

		return rest_ensure_response(
			array(
				'queued' => (int) $count,
				'mode'   => $mode,
				'status' => $this->indexer->status(),
			)
		);
	}

	/**
	 * @return WP_REST_Response
	 */
	public function handle_index_status() {
		$status = $this->indexer->status();
		$status['stats']  = $this->store->stats();
		$status['config'] = array(
			'chat'       => $this->settings->chat_config(),
			'embedding'  => $this->settings->embedding_config(),
			'configured' => $this->settings->is_configured(),
		);
		$status['logs'] = $this->store->get_logs( 15 );

		return rest_ensure_response( $status );
	}

	/**
	 * @return WP_REST_Response
	 */
	public function handle_flush() {
		$this->indexer->flush();
		return rest_ensure_response(
			array(
				'flushed' => true,
				'status'  => $this->indexer->status(),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_test( WP_REST_Request $request ) {
		$target   = (string) $request->get_param( 'target' );
		$provider = (string) $request->get_param( 'provider' );

		if ( 'embedding' === $target ) {
			$provider = $provider ? $provider : $this->settings->embedding_config()['provider'];
			$result   = $this->embeddings->test_connection( $provider, 'embedding' );
		} else {
			$provider = $provider ? $provider : $this->settings->chat_config()['provider'];
			$result   = $this->llm->test_connection( $provider );
		}

		return rest_ensure_response(
			array(
				'target'   => $target,
				'provider' => $provider,
				'ok'       => ! empty( $result['ok'] ),
				'message'  => isset( $result['message'] ) ? $result['message'] : '',
				'details'  => $result,
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_logs( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'logs' => $this->store->get_logs( (int) $request->get_param( 'limit' ) ),
			)
		);
	}

	/**
	 * Convert a WP_Error to a predictable JSON error envelope.
	 *
	 * @param WP_Error $error Error.
	 * @return WP_REST_Response
	 */
	private function error_response( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;

		$payload = array(
			'code'    => $error->get_error_code(),
			'message' => $error->get_error_message(),
			'data'    => is_array( $data ) ? $data : array(),
		);

		$response = new WP_REST_Response( $payload, $status );
		if ( is_array( $data ) && ! empty( $data['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) max( 1, (int) $data['retry_after'] ) );
		}
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'X-Robots-Tag', 'noindex' );

		return $response;
	}
}
