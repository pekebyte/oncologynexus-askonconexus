<?php
/**
 * Settings storage, defaults and sanitisation.
 *
 * API keys can live in the database (admin UI) or, preferably, in wp-config.php:
 *
 *   define( 'ONX_ASK_OPENAI_API_KEY', 'sk-...' );
 *   define( 'ONX_ASK_ANTHROPIC_API_KEY', 'sk-ant-...' );
 *   define( 'ONX_ASK_GEMINI_API_KEY', 'AIza...' );
 *
 * Constants always win over the database value, so keys never need to be copied
 * into the database on production.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OncologyNexus_Ask_Settings {

	const OPTION = ONX_ASK_OPTION;

	/** @var array<string,mixed>|null */
	private static $cache = null;

	/**
	 * Default configuration.
	 *
	 * @return array<string,mixed>
	 */
	public function defaults() {
		$defaults = array(
			// General.
			'enabled'                 => true,
			'brand_name'              => 'Ask OncoNexus',
			'disclaimer'              => 'Educational content only — not medical advice. Always consult a qualified clinician.',
			'suggested_questions'     => "What are the latest advances in KRAS G12C inhibitors?\nWhich articles cover PD-L1 testing in NSCLC?\nSummarize recent conference highlights on CAR-T therapy.",
			'ad_code'                 => '',
			'leaderboard_ad_code'     => '',

			// Chat provider.
			'chat_provider'           => 'openai',
			'chat_model'              => 'gpt-4o-mini',
			'temperature'             => 0.2,
			'max_output_tokens'       => 1200,

			// Embeddings.
			'embedding_provider'      => 'openai',
			'embedding_model'         => 'text-embedding-3-small',
			'embedding_dimensions'    => 0,

			// Credentials / endpoints.
			'openai_api_key'          => '',
			'anthropic_api_key'       => '',
			'gemini_api_key'          => '',
			'grok_api_key'            => '',
			'web_search_enabled'      => true,
			'web_search_blocklist'    => '',
			'trends_enabled'          => true,
			'trends_refresh_minutes'  => 60,
			'grok_trends_model'       => 'grok-4.7',
			'openai_base_url'         => 'https://api.openai.com/v1',
			'anthropic_base_url'      => 'https://api.anthropic.com/v1',
			'gemini_base_url'         => 'https://generativelanguage.googleapis.com/v1beta',

			// Indexed content.
			'post_types'              => array( 'post', 'page', 'doctor', 'podcast', 'video', 'conference-post', 'glossary_term' ),
			'exclude_ids'             => '',

			// Chunking.
			'chunk_size'              => 1800,
			'chunk_overlap'           => 0.15,
			'max_chunks_per_doc'      => 80,

			// Retrieval.
			'top_k'                   => 40,
			'context_chunks'          => 8,
			'max_per_doc'             => 2,
			'max_context_chars'       => 12000,
			'max_scan_chunks'         => 5000,
			'dense_weight'            => 0.65,
			'lexical_weight'          => 0.35,
			'recency_weight'          => 0.05,
			'mmr_lambda'              => 0.70,

			// Answer cache.
			'enable_answer_cache'     => true,
			'cache_ttl'               => 3600,

			// Public access.
			'allowed_origins'         => '*',
			'rate_limit_requests'     => 20,
			'rate_limit_window'       => 600,
			'daily_request_limit'     => 1000,
			'max_question_chars'      => 500,

			// Privacy / lifecycle.
			'enable_logging'          => true,
			'delete_data'             => true,
		);

		/**
		 * Filter the default settings before they are merged with the stored option.
		 *
		 * @param array<string,mixed> $defaults Defaults.
		 */
		return apply_filters( 'onx_ask_default_settings', $defaults );
	}

	/**
	 * Full settings array (defaults + stored values).
	 *
	 * @return array<string,mixed>
	 */
	public function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		self::$cache = array_merge( $this->defaults(), $stored );
		return self::$cache;
	}

	/**
	 * Read a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is missing.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$all = $this->all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		return $default;
	}

	public function is_enabled() {
		return (bool) $this->get( 'enabled', true );
	}

	/** Advertising is separate from questions, model prompts and provider keys. */
	public function advertisement( $placement = 'chat' ) {
		$key = 'leaderboard' === $placement ? 'leaderboard_ad_code' : 'ad_code';
		return array( 'code' => $this->is_enabled() ? (string) $this->get( $key, '' ) : '' );
	}

	/**
	 * API key for a provider. Constants take precedence over the database.
	 *
	 * @param string $provider openai|anthropic|gemini|grok.
	 * @return string
	 */
	public function api_key( $provider ) {
		$constant = 'ONX_ASK_' . strtoupper( $provider ) . '_API_KEY';
		$value = $this->key_is_constant( $provider ) ? constant( $constant ) : $this->get( $provider . '_api_key', '' );
		return 'grok' === $provider ? self::normalize_grok_key( $value ) : trim( (string) $value );
	}

	public function has_key( $provider ) {
		return '' !== $this->api_key( $provider );
	}

	public function key_is_constant( $provider ) {
		$constant = 'ONX_ASK_' . strtoupper( $provider ) . '_API_KEY';
		if ( ! defined( $constant ) ) { return false; }
		$value = 'grok' === $provider ? self::normalize_grok_key( constant( $constant ) ) : trim( (string) constant( $constant ) );
		return '' !== $value;
	}

	/** Remove copy/paste wrappers; never truncate, HTML-sanitise or log the token. */
	public static function normalize_grok_key( $value ) {
		if ( ! is_string( $value ) ) { return ''; }
		$value = preg_replace( '/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value ) ?? $value;
		for ( $i = 0; $i < 3; $i++ ) {
			$value = preg_replace( '/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value ) ?? trim( $value );
			$value = preg_replace( '/^(?:export\s+)?XAI_API_KEY\s*=\s*/i', '', $value );
			$value = preg_replace( '/^(?:Authorization\s*:\s*)?Bearer[ \t]+/i', '', $value );
			$value = preg_replace( '/^([\x22\x27\x60])(.*)\1$/s', '$2', $value );
			$value = preg_replace( '/^“(.*)”$|^‘(.*)’$/us', '$1$2', $value ) ?? $value;
		}
		return trim( $value );
	}

	/** Admin-only diagnostics: safe comparison metadata, never the full key. */
	public function grok_key_details() {
		$key = $this->api_key( 'grok' );
		return array(
			'source' => $this->key_is_constant( 'grok' ) ? 'ONX_ASK_GROK_API_KEY in wp-config.php' : 'WordPress settings',
			'last_four' => '' !== $key ? substr( $key, -4 ) : '',
			'length' => strlen( $key ),
			'fingerprint' => '' !== $key ? substr( hash( 'sha256', $key ), 0, 12 ) : '',
		);
	}

	/**
	 * Chat provider configuration.
	 *
	 * @return array{provider:string,model:string,temperature:float,max_tokens:int}
	 */
	public function chat_config() {
		$provider = $this->get( 'chat_provider', 'openai' );
		if ( ! in_array( $provider, array( 'openai', 'anthropic', 'gemini' ), true ) ) {
			$provider = 'openai';
		}

		return array(
			'provider'    => $provider,
			'model'       => (string) $this->get( 'chat_model', 'gpt-4o-mini' ),
			'temperature' => (float) $this->get( 'temperature', 0.2 ),
			'max_tokens'  => (int) $this->get( 'max_output_tokens', 1200 ),
		);
	}

	/**
	 * Embedding provider configuration.
	 *
	 * @return array{provider:string,model:string,dimensions:int}
	 */
	public function embedding_config() {
		$provider = $this->get( 'embedding_provider', 'openai' );
		if ( ! in_array( $provider, array( 'openai', 'gemini', 'local' ), true ) ) {
			$provider = 'local';
		}

		return array(
			'provider'   => $provider,
			'model'      => (string) $this->get( 'embedding_model', 'text-embedding-3-small' ),
			'dimensions' => max( 0, (int) $this->get( 'embedding_dimensions', 0 ) ),
		);
	}

	/**
	 * Whether chat + embeddings are usable with the current credentials.
	 */
	public function is_configured() {
		$chat = $this->chat_config();
		if ( ! $this->has_key( $chat['provider'] ) ) {
			return false;
		}

		$embeddings = $this->embedding_config();
		if ( 'local' !== $embeddings['provider'] && ! $this->has_key( $embeddings['provider'] ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Selected post types, intersected with post types that actually exist.
	 *
	 * @return string[]
	 */
	public function post_types() {
		$selected = $this->get( 'post_types', array() );
		if ( ! is_array( $selected ) ) {
			$selected = array();
		}
		$selected = array_map( 'sanitize_key', $selected );
		$available = array_keys( $this->available_post_types() );

		/**
		 * Filter the post types that are indexed for RAG.
		 *
		 * @param string[] $types Post type names.
		 */
		return array_values( array_intersect( $selected, $available ) );
	}

	/**
	 * Public post types available to index, keyed by name.
	 *
	 * @return array<string,string> name => label
	 */
	public function available_post_types() {
		$objects = get_post_types( array( 'public' => true ), 'objects' );
		$skip    = array(
			'attachment',
			'wp_block',
			'wp_navigation',
			'wp_template',
			'wp_template_part',
			'wp_global_styles',
			'wp_font_family',
			'wp_font_face',
			'headless_template',
			'headless_snippet',
			'elementor_library',
			'elementor_snippet',
			'e-landing-page',
			'custom_css',
			'customize_changeset',
			'oembed_cache',
			'user_request',
			'nav_menu_item',
		);

		$types = array();
		foreach ( $objects as $name => $object ) {
			if ( in_array( $name, $skip, true ) ) {
				continue;
			}
			if ( 0 === strpos( $name, 'wp_' ) || 0 === strpos( $name, 'e-' ) ) {
				continue;
			}
			$types[ $name ] = isset( $object->labels->singular_name ) && $object->labels->singular_name
				? $object->labels->singular_name
				: $name;
		}

		ksort( $types );

		/**
		 * Filter the post types offered in the admin and available for indexing.
		 *
		 * @param array<string,string> $types name => label.
		 */
		return apply_filters( 'onx_ask_indexable_post_types', $types );
	}

	/**
	 * @return string[]
	 */
	public function suggested_questions() {
		$raw = (string) $this->get( 'suggested_questions', '' );
		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		$out = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_slice( $out, 0, 8 );
	}

	/**
	 * @return int[]
	 */
	public function excluded_ids() {
		$raw = (string) $this->get( 'exclude_ids', '' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$ids = preg_split( '/[^0-9]+/', $raw );
		$ids = array_filter( array_map( 'absint', (array) $ids ) );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Allowed browser origins. `*` disables the origin check.
	 *
	 * @return string[]
	 */
	public function allowed_origins() {
		$raw = (string) $this->get( 'allowed_origins', '*' );
		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		$out = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( '*' === $line ) {
				return array( '*' );
			}
			$out[] = untrailingslashit( $line );
		}
		return $out;
	}

	/**
	 * Persist settings, bypassing the sanitiser (already-sanitised values).
	 *
	 * @param array<string,mixed> $values Values.
	 */
	public function update( array $values ) {
		self::$cache = null;
		update_option( self::OPTION, $values, false );
	}

	public function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Settings API sanitiser.
	 *
	 * @param mixed $input Raw form values.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ) {
		$current = $this->all();
		if ( ! is_array( $input ) ) {
			return $current;
		}

		$out = $current;
		foreach ( array( 'ad_code', 'leaderboard_ad_code' ) as $ad_key ) {
			if ( isset( $input[ $ad_key ] ) && is_string( $input[ $ad_key ] ) && $input[ $ad_key ] !== (string) $current[ $ad_key ] ) {
				if ( current_user_can( 'unfiltered_html' ) ) {
					// Preserve the complete ad snippet, including scripts.
					$out[ $ad_key ] = trim( $input[ $ad_key ] );
				} else {
					add_settings_error( ONX_ASK_OPTION, 'onx_ask_ad_permission', __( 'Your account cannot change advertising scripts. The previous ad code was kept.', 'onx-ask' ) );
				}
			}
		}

		$booleans = array( 'enabled', 'trends_enabled', 'enable_answer_cache', 'enable_logging', 'delete_data' );
		foreach ( $booleans as $key ) {
			$out[ $key ] = ! empty( $input[ $key ] );
		}
		$out['web_search_enabled'] = isset( $input['web_search_enabled'] ) ? ! empty( $input['web_search_enabled'] ) : $current['web_search_enabled'];
		if ( isset( $input['web_search_blocklist'] ) && is_string( $input['web_search_blocklist'] ) ) {
			$out['web_search_blocklist'] = implode( "\n", OncologyNexus_Ask_External::normalize_domains( $input['web_search_blocklist'] ) );
		}

		$text_fields = array(
			'brand_name',
			'chat_provider',
			'chat_model',
			'embedding_provider',
			'embedding_model',
			'openai_base_url',
			'anthropic_base_url',
			'gemini_base_url',
			'grok_trends_model',
		);
		foreach ( $text_fields as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( (string) $input[ $key ] );
			}
		}

		$out['chat_provider']      = in_array( $out['chat_provider'], array( 'openai', 'anthropic', 'gemini' ), true ) ? $out['chat_provider'] : 'openai';
		$out['embedding_provider'] = in_array( $out['embedding_provider'], array( 'openai', 'gemini', 'local' ), true ) ? $out['embedding_provider'] : 'local';

		$out['openai_base_url']    = esc_url_raw( $out['openai_base_url'] );
		$out['anthropic_base_url'] = esc_url_raw( $out['anthropic_base_url'] );
		$out['gemini_base_url']    = esc_url_raw( $out['gemini_base_url'] );

		// Secrets: blank means "keep the existing key".
		foreach ( array( 'openai_api_key', 'anthropic_api_key', 'gemini_api_key', 'grok_api_key' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) && '' !== trim( $input[ $key ] ) ) {
				$value = 'grok_api_key' === $key ? self::normalize_grok_key( $input[ $key ] ) : trim( sanitize_text_field( (string) $input[ $key ] ) );
				if ( 'grok_api_key' === $key && preg_match( '/[^\x21-\x7E]/', $value ) ) {
					add_settings_error( ONX_ASK_OPTION, 'onx_ask_grok_key_format', __( 'The Grok key contains internal whitespace or non-ASCII characters. The previous key was kept. Paste only the complete API token.', 'onx-ask' ) );
				} elseif ( '' !== $value ) {
					$out[ $key ] = $value;
				}
			}
		}

		$out['disclaimer']      = isset( $input['disclaimer'] ) ? wp_kses_post( (string) $input['disclaimer'] ) : $current['disclaimer'];
		$out['suggested_questions'] = isset( $input['suggested_questions'] ) ? sanitize_textarea_field( (string) $input['suggested_questions'] ) : $current['suggested_questions'];

		$numbers = array(
			'trends_refresh_minutes' => array( 15, 1440, 'int' ),
			'temperature'          => array( 0, 2, 'float' ),
			'max_output_tokens'    => array( 1200, 8192, 'int' ),
			'embedding_dimensions' => array( 0, 4096, 'int' ),
			'chunk_size'           => array( 400, 8000, 'int' ),
			'chunk_overlap'        => array( 0, 0.5, 'float' ),
			'max_chunks_per_doc'   => array( 5, 400, 'int' ),
			'top_k'                => array( 5, 200, 'int' ),
			'context_chunks'       => array( 1, 20, 'int' ),
			'max_per_doc'          => array( 1, 10, 'int' ),
			'max_context_chars'    => array( 1000, 60000, 'int' ),
			'max_scan_chunks'      => array( 200, 50000, 'int' ),
			'dense_weight'         => array( 0, 1, 'float' ),
			'lexical_weight'       => array( 0, 1, 'float' ),
			'recency_weight'       => array( 0, 1, 'float' ),
			'mmr_lambda'           => array( 0, 1, 'float' ),
			'cache_ttl'            => array( 0, 86400, 'int' ),
			'rate_limit_requests'  => array( 0, 1000, 'int' ),
			'rate_limit_window'    => array( 60, 86400, 'int' ),
			'daily_request_limit'  => array( 0, 100000, 'int' ),
			'max_question_chars'   => array( 50, 2000, 'int' ),
		);
		foreach ( $numbers as $key => $rule ) {
			if ( ! isset( $input[ $key ] ) || '' === $input[ $key ] ) {
				continue;
			}
			$value = 'float' === $rule[2] ? (float) $input[ $key ] : (int) $input[ $key ];
			$value = max( $rule[0], min( $rule[1], $value ) );
			$out[ $key ] = $value;
		}

		$available = array_keys( $this->available_post_types() );
		$types     = isset( $input['post_types'] ) && is_array( $input['post_types'] ) ? $input['post_types'] : array();
		$types     = array_map( 'sanitize_key', $types );
		$out['post_types'] = array_values( array_intersect( $types, $available ) );

		$out['exclude_ids'] = $this->sanitize_id_list( isset( $input['exclude_ids'] ) ? (string) $input['exclude_ids'] : '' );

		$origins = isset( $input['allowed_origins'] ) ? (string) $input['allowed_origins'] : '*';
		$out['allowed_origins'] = $this->sanitize_origins( $origins );

		// Avoid an all-zero retrieval score.
		if ( 0.0 === (float) $out['dense_weight'] && 0.0 === (float) $out['lexical_weight'] ) {
			$out['dense_weight']   = 0.65;
			$out['lexical_weight'] = 0.35;
		}

		return $out;
	}

	/**
	 * @param string $value Raw comma-separated list.
	 * @return string
	 */
	private function sanitize_id_list( $value ) {
		$ids = preg_split( '/[^0-9]+/', $value );
		$ids = array_filter( array_map( 'absint', (array) $ids ) );
		return implode( ',', array_values( array_unique( $ids ) ) );
	}

	/**
	 * @param string $value Newline separated origins.
	 * @return string
	 */
	private function sanitize_origins( $value ) {
		$lines = preg_split( '/\r\n|\r|\n/', $value );
		$out = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( '*' === $line ) {
				return '*';
			}
			$url = esc_url_raw( $line, array( 'http', 'https' ) );
			if ( $url ) {
				$out[] = untrailingslashit( $url );
			}
		}
		return implode( "\n", array_values( array_unique( $out ) ) );
	}
}
