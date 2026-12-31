<?php
/**
 * Small JSON HTTP client used by the LLM and embedding providers.
 *
 * Single provider calls use the WordPress HTTP API. Independent retrieval calls
 * can use the WordPress Requests batch transport.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OncologyNexus_Ask_HTTP {

	/**
	 * POST a JSON body and decode the JSON response.
	 *
	 * @param string               $url     Endpoint.
	 * @param array<string,mixed>  $body    JSON-serialisable body.
	 * @param array<string,string> $headers Request headers.
	 * @param int                  $timeout Timeout in seconds.
	 * @param int                  $retries Number of retries for 429/5xx.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function post_json( $url, array $body, array $headers = array(), $timeout = 45, $retries = 1 ) {
		$headers['Content-Type'] = isset( $headers['Content-Type'] ) ? $headers['Content-Type'] : 'application/json';
		$args = array(
			'timeout'     => max( 5, (int) $timeout ),
			'redirection' => 3,
			'headers'     => $headers,
			'body'        => wp_json_encode( $body ),
			'data_format' => 'body',
		);

		return self::request( 'POST', $url, $args, $retries );
	}

	/**
	 * GET a JSON endpoint.
	 *
	 * @param string               $url     Endpoint.
	 * @param array<string,string> $headers Request headers.
	 * @param int                  $timeout Timeout in seconds.
	 * @param int                  $retries Retries.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get_json( $url, array $headers = array(), $timeout = 20, $retries = 1 ) {
		$args = array(
			'timeout'     => max( 5, (int) $timeout ),
			'redirection' => 3,
			'headers'     => $headers,
		);

		return self::request( 'GET', $url, $args, $retries );
	}

	/** Run independent provider requests together on hosts with the Requests cURL transport. */
	public static function request_many( array $requests, ?callable $on_complete = null ) {
		$responses = array();
		if ( count( $requests ) < 2 || ! function_exists( 'curl_multi_init' ) || ! class_exists( '\WpOrg\Requests\Requests' )
			|| ( new WP_HTTP_Proxy() )->is_enabled() || has_filter( 'http_request_args' ) || has_filter( 'pre_http_request' )
			|| has_filter( 'http_api_curl' ) || has_filter( 'http_response' ) || has_filter( 'https_ssl_verify' ) ) {
			foreach ( $requests as $name => $request ) {
				$is_post = isset( $request['body'] );
				$args = array(
					'timeout' => $request['timeout'], 'redirection' => 0, 'reject_unsafe_urls' => true,
					'limit_response_size' => 2097152, 'headers' => $request['headers'] ?? array(),
				);
				if ( $is_post ) {
					$args['headers']['Content-Type'] = 'application/json';
					$args['body'] = wp_json_encode( $request['body'] );
					$args['data_format'] = 'body';
				}
				$responses[ $name ] = self::request( $is_post ? 'POST' : 'GET', $request['url'], $args, 0 );
				if ( $on_complete ) {
					$on_complete( $name, $responses[ $name ] );
				}
			}
			return $responses;
		}

		$batch = array();
		$http = _wp_http_get_object();
		foreach ( $requests as $name => $request ) {
			$url = $request['url'];
			if ( 0 !== strpos( $url, 'https://' ) || ! wp_http_validate_url( $url ) || $http->block_request( $url ) ) {
				$responses[ $name ] = new WP_Error( 'onx_ask_http_blocked' );
				continue;
			}
			$post = isset( $request['body'] );
			$headers = $request['headers'] ?? array();
			$headers['Accept'] = 'application/json';
			if ( $post ) {
				$headers['Content-Type'] = 'application/json';
			}
			$timeout = max( 5, (int) apply_filters( 'onx_ask_http_timeout', $request['timeout'], $url ) );
			$batch[ $name ] = array(
				'url' => $url, 'type' => $post ? 'POST' : 'GET', 'headers' => $headers,
				'data' => $post ? wp_json_encode( $request['body'] ) : array(),
				'options' => array(
					'timeout' => $timeout, 'connect_timeout' => min( 5, $timeout ),
					'verify' => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
					'follow_redirects' => false, 'redirects' => 0, 'max_bytes' => 2097152,
				),
			);
		}
		if ( empty( $batch ) ) {
			return $responses;
		}

		$started = microtime( true );
		try {
			$options = array();
			if ( $on_complete ) {
				$options['hooks'] = new \WpOrg\Requests\Hooks();
				$options['complete'] = static function ( $response, $name ) use ( $on_complete ) {
					$data = $response instanceof \WpOrg\Requests\Response && $response->success ? json_decode( $response->body, true ) : null;
					$on_complete( $name, $data );
				};
			}
			$results = \WpOrg\Requests\Requests::request_multiple( $batch, $options );
		} catch ( \WpOrg\Requests\Exception $exception ) {
			$results = array_fill_keys( array_keys( $batch ), $exception );
		}
		foreach ( $batch as $name => $request ) {
			$result = $results[ $name ] ?? null;
			if ( ! $result instanceof \WpOrg\Requests\Response ) {
				$diagnostics = array(
					'transport_code' => $result instanceof \WpOrg\Requests\Exception ? sanitize_key( $result->getType() ) : 'missing_response',
					'elapsed_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
					'timeout_s' => $request['options']['timeout'],
				);
				$responses[ $name ] = new WP_Error( 'onx_ask_http_error', '', $diagnostics );
			} elseif ( ! $result->success ) {
				$responses[ $name ] = new WP_Error( 'onx_ask_provider_error', '', array( 'status' => (int) $result->status_code ) );
			} else {
				$data = json_decode( $result->body, true );
				$responses[ $name ] = is_array( $data ) ? $data : new WP_Error( 'onx_ask_bad_json' );
			}
		}
		return $responses;
	}

	/**
	 * @param string              $method  HTTP method.
	 * @param string              $url     Endpoint.
	 * @param array<string,mixed> $args    wp_remote_* args.
	 * @param int                 $retries Retries.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function request( $method, $url, array $args, $retries ) {
		$timeout = isset( $args['timeout'] ) ? (int) $args['timeout'] : 45;
		$timeout = (int) apply_filters( 'onx_ask_http_timeout', $timeout, $url );
		$args['timeout'] = max( 5, $timeout );

		$started = microtime( true );
		$attempt = 0;
		do {
			$response = 'GET' === $method
				? wp_remote_get( $url, $args )
				: wp_remote_post( $url, $args );

			if ( is_wp_error( $response ) ) {
				if ( $attempt < $retries ) {
					$attempt++;
					usleep( 400000 * $attempt );
					continue;
				}
				$message = $response->get_error_message();
				$diagnostics = array(
					'transport_code' => sanitize_key( $response->get_error_code() ),
					'elapsed_ms'     => (int) round( ( microtime( true ) - $started ) * 1000 ),
					'timeout_s'      => $args['timeout'],
				);
				if ( preg_match( '/\bcURL error (\d{1,3}):/i', $message, $match ) ) {
					$diagnostics['curl_errno'] = (int) $match[1];
				}
				return new WP_Error(
					'onx_ask_http_error',
					sprintf(
						/* translators: %s: HTTP error message. */
						__( 'Could not reach the AI provider: %s', 'onx-ask' ),
						$message
					),
					$diagnostics
				);
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$raw    = (string) wp_remote_retrieve_body( $response );
			$data   = json_decode( $raw, true );

			if ( $status >= 200 && $status < 300 ) {
				if ( ! is_array( $data ) ) {
					return new WP_Error( 'onx_ask_bad_json', __( 'The AI provider returned an invalid JSON response.', 'onx-ask' ) );
				}
				return $data;
			}

			// Retry rate limits and transient upstream failures.
			if ( in_array( $status, array( 408, 409, 425, 429, 500, 502, 503, 504 ), true ) && $attempt < $retries ) {
				$attempt++;
				$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
				$delay       = is_numeric( $retry_after ) ? min( 5, max( 1, (int) $retry_after ) ) : $attempt;
				usleep( (int) ( $delay * 1000000 ) );
				continue;
			}

			$message = self::extract_error_message( $data, $raw );
			return new WP_Error(
				'onx_ask_provider_error',
				sprintf(
					/* translators: 1: HTTP status, 2: provider error message. */
					__( 'The AI provider returned HTTP %1$d: %2$s', 'onx-ask' ),
					$status,
					$message
				),
				array( 'status' => $status )
			);
		} while ( $attempt <= $retries );

		return new WP_Error( 'onx_ask_http_error', __( 'The AI provider request failed.', 'onx-ask' ) );
	}

	/**
	 * Best-effort extraction of a readable error from an OpenAI / Anthropic /
	 * Gemini error envelope. Keeps the message short and never echoes headers.
	 *
	 * @param mixed  $data Decoded body.
	 * @param string $raw  Raw body.
	 * @return string
	 */
	public static function extract_error_message( $data, $raw = '' ) {
		$message = '';

		if ( is_array( $data ) ) {
			if ( isset( $data['error']['message'] ) ) {
				$message = (string) $data['error']['message'];
			} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
				$message = $data['error'];
			} elseif ( isset( $data['message'] ) ) {
				$message = (string) $data['message'];
			} elseif ( isset( $data[0]['error']['message'] ) ) {
				$message = (string) $data[0]['error']['message'];
			}
		}

		if ( '' === $message && '' !== $raw ) {
			$message = wp_strip_all_tags( substr( $raw, 0, 300 ) );
		}

		$message = trim( preg_replace( '/\s+/', ' ', $message ) );
		return '' !== $message ? $message : __( 'Unknown provider error.', 'onx-ask' );
	}
}
