<?php
/** Passwordless Ask accounts are separate from WordPress users. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class OncologyNexus_Ask_Accounts {
	private $security;
	public function __construct( $security ) {
		$this->security = $security;
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'onx_ask_expire_login', array( $this, 'expire_login' ) );
	}
	public function expire_login( $key ) {
		if ( is_string( $key ) && preg_match( '/^onx_ask_login_[a-f0-9]{64}$/', $key ) ) { delete_option( $key ); }
	}
	public function routes() {
		register_rest_route( 'oncologynexus/v1', '/ask/account/link', array( 'methods' => 'POST', 'callback' => array( $this, 'send_link' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( 'oncologynexus/v1', '/ask/account/profile', array( 'methods' => 'POST', 'callback' => array( $this, 'profile' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( 'oncologynexus/v1', '/ask/account/verify', array( 'methods' => 'POST', 'callback' => array( $this, 'verify' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( 'oncologynexus/v1', '/ask/account/conversations', array(
			'methods' => 'POST',
			'callback' => array( $this, 'conversations' ),
			'permission_callback' => '__return_true',
			'args' => array(
				'ask_session_id' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{16,128}$' ),
				'page' => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
			),
		) );
	}
	private function token_key( $prefix, $token ) { return $prefix . hash( 'sha256', $token ); }
	private function account_key( $email ) { return 'onx_ask_account_' . hash_hmac( 'sha256', $email, wp_salt( 'auth' ) ); }
	public function session_account( $token, $fresh = false ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) { return false; }
		$session = get_transient( $this->token_key( 'onx_ask_auth_', $token ) );
		$key = is_array( $session ) ? ( $session['key'] ?? '' ) : $session;
		if ( ! is_string( $key ) || ! preg_match( '/^onx_ask_account_[a-f0-9]{64}$/', $key ) ) { return false; }
		if ( $fresh ) {
			// A request waiting for the account lock may have cached the deleted account.
			global $wpdb;
			$account = maybe_unserialize( $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$key
			) ) );
		} else {
			$account = get_option( $key );
		}
		if ( ! is_array( $account ) ) { return false; }
		if ( is_array( $session ) ) {
			if ( ! isset( $session['version'], $account['version'] ) || ! hash_equals( $account['version'], $session['version'] ) ) { return false; }
		} elseif ( isset( $account['version'] ) ) { return false; }
		return $key;
	}
	public function authenticated( $token ) {
		return (bool) $this->session_account( $token );
	}
	/** Read conversation summaries or one transcript for the verified account. */
	public function conversations( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		$account = is_wp_error( $origin ) ? false : $this->session_account( $request->get_param( 'token' ) );

		if ( is_wp_error( $origin ) ) {
			$data = $origin;
		} elseif ( ! $account ) {
			$data = new WP_Error( 'onx_account_auth', 'Please sign in again.', array( 'status' => 401 ) );
		} elseif ( $request->get_param( 'ask_session_id' ) ) {
			$data = OncologyNexus_Ask_Conversations::find( $account, $request->get_param( 'ask_session_id' ) );
			if ( null === $data ) {
				$data = new WP_Error( 'onx_ask_conversation_missing', 'Conversation not found.', array( 'status' => 404 ) );
			} elseif ( ! is_wp_error( $data ) ) {
				foreach ( $data['turns'] as &$turn ) {
					unset( $turn['turn_id'] );
				}
				unset( $turn );
			}
		} else {
			$data = OncologyNexus_Ask_Conversations::list_for( $account, max( 1, (int) $request->get_param( 'page' ) ) );
		}

		$response = is_wp_error( $data ) ? rest_convert_error_to_response( $data ) : rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}
	public function send_link( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		if ( is_wp_error( $origin ) ) { return $origin; }
		$first_name = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		$last_name = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		$npi = sanitize_text_field( (string) $request->get_param( 'npi' ) );
		// Continue accepting the old frontend while deployments are rolled out.
		$legacy_name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		$name = $first_name || $last_name ? trim( $first_name . ' ' . $last_name ) : $legacy_name;
		$email = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
		$mode = $request->get_param( 'mode' );
		$mode = null === $mode ? 'register' : $mode;
		if ( ! in_array( $mode, array( 'register', 'signin' ), true ) || ( 'register' === $mode && ( '' === $name || strlen( $name ) > 160 || ( ( '' !== $first_name || '' !== $last_name ) && ( '' === $first_name || '' === $last_name || strlen( $first_name ) > 80 || strlen( $last_name ) > 80 ) ) || ( '' !== $npi && ! preg_match( '/^[0-9]{10}$/', $npi ) ) ) ) || ! is_email( $email ) || strlen( $email ) > 254 ) {
			return new WP_Error( 'onx_account_invalid', 'Enter a valid name and email address.', array( 'status' => 400 ) );
		}
		$rate_key = 'onx_ask_mail_' . $this->security->ip_hash();
		if ( get_transient( $rate_key ) ) { return new WP_Error( 'onx_account_rate', 'Please wait before requesting another link.', array( 'status' => 429 ) ); }
		set_transient( $rate_key, 1, MINUTE_IN_SECONDS );
		if ( 'signin' === $mode ) {
			$existing = get_option( $this->account_key( $email ) );
			if ( ! is_array( $existing ) || empty( $existing['name'] ) ) { return rest_ensure_response( array( 'sent' => true ) ); }
			$name = $existing['name'];
		}
		$token = bin2hex( random_bytes( 32 ) );
		$key = $this->token_key( 'onx_ask_login_', $token );
		$generation = get_option( 'onx_ask_generation_' . substr( $this->account_key( $email ), strlen( 'onx_ask_account_' ) ), '' );
		add_option( $key, array( 'email' => $email, 'name' => $name, 'first_name' => $first_name, 'last_name' => $last_name, 'npi' => $npi, 'generation' => $generation, 'expires' => time() + 15 * MINUTE_IN_SECONDS ), '', false );
		wp_schedule_single_event( time() + 16 * MINUTE_IN_SECONDS, 'onx_ask_expire_login', array( $key ) );
		// Only these frontend origins may receive a login token, regardless of CORS settings.
		$origin = rtrim( (string) $request->get_header( 'origin' ), '/' );
		$origins = array( 'https://oncologynexus.com', 'https://develop.oncologynexus.com' );
		if ( ! in_array( $origin, $origins, true ) ) { $origin = 'https://oncologynexus.com'; }
		$url = $origin . '/ask/profile/#onx-ask-login=' . $token;
		$safe_name = esc_html( $name );
		$safe_url = esc_url( $url );
		$logo_url = esc_url( ONX_ASK_URL . 'assets/email-logo.png' );
		$body = '<!doctype html><html><body style="margin:0;padding:0;background:#f2f6f5;font-family:Arial,Helvetica,sans-serif;color:#172d2b">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f2f6f5"><tr><td align="center" style="padding:40px 16px">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #dce8e5;border-radius:12px"><tr><td style="padding:36px 32px">'
			. '<img src="' . $logo_url . '" width="187" height="80" alt="OncoNexus" style="display:block;border:0;width:187px;height:80px;max-width:100%">'
			. '<p style="margin:16px 0 0;color:#356a65;font-size:12px;font-weight:bold;letter-spacing:2px;text-transform:uppercase">OncoIntelligence AI</p>'
			. '<h1 style="margin:24px 0 16px;font-family:Georgia,serif;font-size:30px;line-height:1.2;color:#123e3a">Your sign-in link</h1>'
			. '<p style="font-size:16px;line-height:1.6">Hello ' . $safe_name . ',</p><p style="font-size:16px;line-height:1.6">Use the secure link below to access your account and continue exploring OncoIntelligence AI.</p>'
			. '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#0f4a46" style="border-radius:8px"><a href="' . $safe_url . '" style="display:inline-block;padding:15px 24px;color:#ffffff;text-decoration:none;font-weight:bold">Sign in to your account</a></td></tr></table>'
			. '<p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#536663">This link expires in 15 minutes and can be used once. If you did not request it, you can ignore this email.</p>'
			. '<p style="margin:20px 0 0;font-size:13px;line-height:1.6;color:#536663;word-break:break-all">If the button does not work, copy this link into your browser:<br><a href="' . $safe_url . '" style="color:#0f4a46">' . $safe_url . '</a></p>'
			. '</td></tr></table><p style="font-size:12px;color:#71817e">OncoNexus</p></td></tr></table></body></html>';
		$sent = wp_mail( $email, 'Your OncoNexus sign-in link', $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		if ( ! $sent ) {
			delete_option( $key );
			if ( 'register' === $mode ) { return new WP_Error( 'onx_account_mail', 'Unable to send the sign-in link. Please try again later.', array( 'status' => 503 ) ); }
		}
		return rest_ensure_response( array( 'sent' => true ) );
	}
	public function profile( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		if ( is_wp_error( $origin ) ) { return $origin; }
		$token = $request->get_param( 'token' );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) { return new WP_Error( 'onx_account_auth', 'Please sign in again.', array( 'status' => 401 ) ); }
		$key = $this->session_account( $token );
		$account = $key ? get_option( $key ) : false;
		if ( ! is_array( $account ) ) { return new WP_Error( 'onx_account_auth', 'Please sign in again.', array( 'status' => 401 ) ); }
		if ( null !== $request->get_param( 'first_name' ) || null !== $request->get_param( 'last_name' ) || null !== $request->get_param( 'npi' ) ) {
			$first_name = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
			$last_name = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
			$npi = sanitize_text_field( (string) $request->get_param( 'npi' ) );
			if ( '' === $first_name || '' === $last_name || strlen( $first_name ) > 80 || strlen( $last_name ) > 80 || ( '' !== $npi && ! preg_match( '/^[0-9]{10}$/', $npi ) ) ) {
				return new WP_Error( 'onx_account_invalid', 'Enter a valid first name, last name and optional NPI.', array( 'status' => 400 ) );
			}
			$account['first_name'] = $first_name;
			$account['last_name'] = $last_name;
			$account['name'] = $first_name . ' ' . $last_name;
			$account['npi'] = $npi;
			update_option( $key, $account, false );
		} elseif ( null !== $request->get_param( 'name' ) ) {
			$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
			if ( '' === $name || strlen( $name ) > 160 ) { return new WP_Error( 'onx_account_invalid', 'Enter a valid name.', array( 'status' => 400 ) ); }
			if ( $name !== $account['name'] ) {
				// Older profile clients edit a single name; avoid retaining stale parts.
				$account['first_name'] = '';
				$account['last_name'] = '';
			}
			$account['name'] = $name;
			update_option( $key, $account, false );
		}
		$response = rest_ensure_response( array( 'name' => $account['name'], 'first_name' => $account['first_name'] ?? '', 'last_name' => $account['last_name'] ?? '', 'npi' => $account['npi'] ?? '', 'email' => $account['email'] ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function verify( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		if ( is_wp_error( $origin ) ) { return $origin; }
		$token = $request->get_param( 'token' );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) { return new WP_Error( 'onx_account_link', 'This link is invalid or expired.', array( 'status' => 400 ) ); }
		$key = $this->token_key( 'onx_ask_login_', $token );
		$account = get_option( $key );
		if ( ! is_array( $account ) || ! delete_option( $key ) || (int) $account['expires'] < time() ) { return new WP_Error( 'onx_account_link', 'This link is invalid or expired.', array( 'status' => 400 ) ); }
		$account_key = $this->account_key( $account['email'] );
		$generation_key = 'onx_ask_generation_' . substr( $account_key, strlen( 'onx_ask_account_' ) );
		if ( ( $account['generation'] ?? '' ) !== get_option( $generation_key, '' ) ) { return new WP_Error( 'onx_account_link', 'This link is invalid or expired.', array( 'status' => 400 ) ); }
		add_option( $account_key, array( 'name' => $account['name'], 'first_name' => $account['first_name'] ?? '', 'last_name' => $account['last_name'] ?? '', 'npi' => $account['npi'] ?? '', 'email' => $account['email'], 'created' => time(), 'version' => bin2hex( random_bytes( 16 ) ) ), '', false );
		$stored = get_option( $account_key );
		if ( empty( $stored['version'] ) ) { $stored['version'] = bin2hex( random_bytes( 16 ) ); update_option( $account_key, $stored, false ); }
		$session = bin2hex( random_bytes( 32 ) );
		set_transient( $this->token_key( 'onx_ask_auth_', $session ), array( 'key' => $account_key, 'version' => $stored['version'] ), 30 * DAY_IN_SECONDS );
		$response = rest_ensure_response( array( 'token' => $session ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
