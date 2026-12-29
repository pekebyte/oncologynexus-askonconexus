<?php
/** Standalone transport diagnostics check: php tests/http.php */
define( 'ABSPATH', __DIR__ );

function apply_filters( $name, $value, ...$args ) { return $value; }
function __( $message, $domain ) { return $message; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_get( $url, $args ) { return $GLOBALS['onx_test_http_response']; }

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code, $message, array $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

require __DIR__ . '/../includes/class-onx-ask-http.php';

$GLOBALS['onx_test_http_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 7000 milliseconds.' );
$result = OncologyNexus_Ask_HTTP::get_json( 'https://example.test/', array(), 7, 0 );
$data = $result->get_error_data();
if ( 'onx_ask_http_error' !== $result->get_error_code() || 'http_request_failed' !== $data['transport_code'] || 28 !== $data['curl_errno'] || 7 !== $data['timeout_s'] || ! is_int( $data['elapsed_ms'] ) ) {
	throw new RuntimeException( 'The HTTP wrapper did not preserve the timeout diagnostics.' );
}
if ( false !== strpos( json_encode( $data ), 'timed out' ) ) {
	throw new RuntimeException( 'The transport diagnostics exposed raw error text.' );
}
echo 'PASS: WordPress transport code, cURL number and timing are preserved without raw error text.' . PHP_EOL;
