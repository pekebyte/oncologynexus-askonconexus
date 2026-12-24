<?php
/** Persistent transcripts for verified Ask accounts. */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class OncologyNexus_Ask_Conversations {
	private const PAGE_SIZE = 20;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'onx_ask_conversations';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			account_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			session_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			post_id bigint(20) unsigned NOT NULL,
			title text NOT NULL,
			turns longtext NOT NULL,
			updated_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (account_key,session_id),
			KEY recent (account_key,updated_at,session_id)
		) {$charset};" );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	public static function lock_name( $account ) {
		return 'onx_ask_a_' . substr( hash( 'sha256', self::table() . '|' . $account ), 0, 48 );
	}

	public static function list_for( $account, $page ) {
		global $wpdb;
		$table = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT session_id, title, updated_at FROM {$table}
			WHERE account_key = %s ORDER BY updated_at DESC, session_id DESC LIMIT %d OFFSET %d",
			substr( $account, -64 ), self::PAGE_SIZE + 1, ( $page - 1 ) * self::PAGE_SIZE
		), ARRAY_A );

		if ( $wpdb->last_error ) { return self::storage_error(); }
		return array(
			'conversations' => array_slice( $rows, 0, self::PAGE_SIZE ),
			'has_more'      => count( $rows ) > self::PAGE_SIZE,
		);
	}

	public static function find( $account, $session_id ) {
		global $wpdb;
		$table = self::table();
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT session_id, post_id, turns FROM {$table} WHERE account_key = %s AND session_id = %s",
			substr( $account, -64 ), $session_id
		), ARRAY_A );
		if ( $wpdb->last_error ) { return self::storage_error(); }
		if ( ! $row ) { return null; }

		$row['turns'] = json_decode( $row['turns'], true );
		$row['post_id'] = (int) $row['post_id'];
		return is_array( $row['turns'] ) && $row['turns'] ? $row : self::storage_error();
	}

	/** Caller holds the account lock shared with account deletion. */
	public static function save( $account, $session_id, $post_id, array $turns ) {
		global $wpdb;
		$json = wp_json_encode( $turns );
		return false !== $json && false !== $wpdb->replace( self::table(), array(
			'account_key' => substr( $account, -64 ),
			'session_id'  => $session_id,
			'post_id'     => $post_id,
			'title'       => $turns[0]['question'],
			'turns'       => $json,
			'updated_at'  => time(),
		), array( '%s', '%s', '%d', '%s', '%s', '%d' ) );
	}

	public static function delete_for( $account ) {
		global $wpdb;
		return false !== $wpdb->delete( self::table(), array( 'account_key' => substr( $account, -64 ) ), array( '%s' ) );
	}

	public static function storage_error() {
		return new WP_Error( 'onx_ask_history_unavailable', 'Conversation history is temporarily unavailable. Please try again.', array( 'status' => 503 ) );
	}
}
