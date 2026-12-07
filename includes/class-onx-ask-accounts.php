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
		register_rest_route( 'oncologynexus/v1', '/ask/account/verify', array( 'methods' => 'POST', 'callback' => array( $this, 'verify' ), 'permission_callback' => '__return_true' ) );
	}
	private function token_key( $prefix, $token ) { return $prefix . hash( 'sha256', $token ); }
	private function account_key( $email ) { return 'onx_ask_account_' . hash_hmac( 'sha256', $email, wp_salt( 'auth' ) ); }
	public function authenticated( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) { return false; }
		return (bool) get_transient( $this->token_key( 'onx_ask_auth_', $token ) );
	}
	public function send_link( WP_REST_Request $request ) {
		$origin = $this->security->check_origin( $request );
		if ( is_wp_error( $origin ) ) { return $origin; }
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		$email = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
		$mode = $request->get_param( 'mode' );
		$mode = null === $mode ? 'register' : $mode;
		if ( ! in_array( $mode, array( 'register', 'signin' ), true ) || ( 'register' === $mode && ( '' === $name || strlen( $name ) > 160 ) ) || ! is_email( $email ) || strlen( $email ) > 254 ) {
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
		add_option( $key, array( 'email' => $email, 'name' => $name, 'expires' => time() + 15 * MINUTE_IN_SECONDS ), '', false );
		wp_schedule_single_event( time() + 16 * MINUTE_IN_SECONDS, 'onx_ask_expire_login', array( $key ) );
		// Use a fixed trusted frontend destination; never redirect to request-supplied URLs.
		$url = 'https://oncologynexus.com/#onx-ask-login=' . $token;
		$sent = wp_mail( $email, 'Your OncoNexus sign-in link', "Hello {$name},\n\nUse this link within 15 minutes to sign in to Ask OncoNexus:\n\n{$url}\n\nIf you did not request this link, you can ignore this email." );
		if ( ! $sent ) {
			delete_option( $key );
			if ( 'register' === $mode ) { return new WP_Error( 'onx_account_mail', 'Unable to send the sign-in link. Please try again later.', array( 'status' => 503 ) ); }
		}
		return rest_ensure_response( array( 'sent' => true ) );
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
		add_option( $account_key, array( 'name' => $account['name'], 'email' => $account['email'], 'created' => time() ), '', false );
		$session = bin2hex( random_bytes( 32 ) );
		set_transient( $this->token_key( 'onx_ask_auth_', $session ), $account_key, 30 * DAY_IN_SECONDS );
		$response = rest_ensure_response( array( 'token' => $session ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
