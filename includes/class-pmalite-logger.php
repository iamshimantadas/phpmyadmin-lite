<?php
/**
 * SQL log: table creation, buffered writes, retention and the db.php drop-in.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Logger {

	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'phpmyadmin_lite_db';
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  logged_at datetime NOT NULL,
  query_type varchar(16) NOT NULL DEFAULT '',
  query_text longtext NOT NULL,
  duration_ms decimal(12,3) NOT NULL DEFAULT 0,
  result bigint(20) NOT NULL DEFAULT 0,
  is_error tinyint(1) NOT NULL DEFAULT 0,
  error_text text,
  caller text,
  request_uri varchar(255) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY logged_at (logged_at),
  KEY query_type (query_type),
  KEY duration_ms (duration_ms)
) {$charset};";

		dbDelta( $sql );
	}

	/* ---------------------------------------------------------------------
	 * db.php drop-in
	 * ------------------------------------------------------------------- */

	public static function dropin_path() {
		return WP_CONTENT_DIR . '/db.php';
	}

	public static function dropin_exists() {
		return file_exists( self::dropin_path() );
	}

	public static function dropin_is_ours() {
		$p = self::dropin_path();
		if ( ! is_readable( $p ) ) {
			return false;
		}
		$head = file_get_contents( $p, false, null, 0, 600 ); // phpcs:ignore
		return false !== $head && false !== strpos( $head, 'PMALITE-DROPIN' );
	}

	/**
	 * @return true|WP_Error
	 */
	public static function install_dropin() {
		if ( self::dropin_exists() && ! self::dropin_is_ours() ) {
			return new WP_Error( 'pmalite_dropin', 'wp-content/db.php already exists (another plugin, e.g. Query Monitor or a cache). It was left untouched, so WordPress query logging is not available.' );
		}
		if ( ! @copy( PMALITE_DIR . 'includes/dropin-db.php', self::dropin_path() ) ) { // phpcs:ignore
			return new WP_Error( 'pmalite_dropin', 'Could not write wp-content/db.php (folder not writable).' );
		}
		return true;
	}

	public static function remove_dropin() {
		if ( self::dropin_is_ours() ) {
			@unlink( self::dropin_path() ); // phpcs:ignore
		}
	}

	public static function dropin_active() {
		global $wpdb;
		return is_object( $wpdb ) && property_exists( $wpdb, 'pmalite_buffer' );
	}

	/* ---------------------------------------------------------------------
	 * Writing
	 * ------------------------------------------------------------------- */

	/**
	 * Hides secrets (best effort): password-like assignments, and every string
	 * literal in writes to the users / usermeta tables.
	 *
	 * @param string $sql
	 * @param string $users_table
	 * @param string $usermeta_table
	 */
	public static function redact( $sql, $users_table = '', $usermeta_table = '' ) {
		if ( '' !== $users_table && preg_match( '/^\s*\(?\s*(INSERT|UPDATE|REPLACE)\b/i', $sql ) ) {
			$pattern = '/\b(' . preg_quote( $users_table, '/' ) . ( '' !== $usermeta_table ? '|' . preg_quote( $usermeta_table, '/' ) : '' ) . ')\b/';
			if ( preg_match( $pattern, $sql ) ) {
				$sql = preg_replace( '~\'(?:[^\'\\\\]|\\\\.)*\'~s', '\'***\'', $sql );
			}
		}
		$sql = preg_replace(
			'~(user_pass|user_activation_key|password|passwd|pwd|secret|token|api_?key)(`?\s*(?:=|,)\s*)\'(?:[^\'\\\\]|\\\\.)*\'~i',
			'$1$2\'***\'',
			$sql
		);
		if ( strlen( $sql ) > 20000 ) {
			$sql = substr( $sql, 0, 20000 ) . ' ...[truncated]';
		}
		return $sql;
	}

	private static function query_type( $sql ) {
		$word = strtok( ltrim( $sql, "( \t\r\n" ), " \t\r\n(" );
		$word = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $word ) );
		return substr( $word, 0, 16 );
	}

	/**
	 * Shutdown hook: writes the drop-in's in-memory buffer to the log table.
	 */
	public static function flush() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! property_exists( $wpdb, 'pmalite_buffer' ) || empty( $wpdb->pmalite_buffer ) ) {
			return;
		}

		$buffer                 = $wpdb->pmalite_buffer;
		$wpdb->pmalite_buffer   = array();
		$wpdb->pmalite_paused   = true;

		try {
			$settings = PMALite_Plugin::settings();
			if ( empty( $settings['log_enabled'] ) ) {
				return;
			}

			$table   = self::table();
			$min_ms  = (float) $settings['min_ms'];
			$skip_s  = ! empty( $settings['skip_select'] );
			$uri     = ( 'cli' === PHP_SAPI ) ? 'wp-cli' : ( isset( $_SERVER['REQUEST_URI'] ) ? substr( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), 0, 255 ) : '' ); // phpcs:ignore
			$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			$tuples  = array();

			foreach ( $buffer as $entry ) {
				list( $sql, $ms, $result, $error, $ts, $caller ) = $entry;

				if ( false !== strpos( $sql, $table ) ) {
					continue; // Never log queries on the log table itself.
				}
				$type = self::query_type( $sql );
				if ( $skip_s && 'SELECT' === $type ) {
					continue;
				}
				if ( $ms < $min_ms ) {
					continue;
				}

				$clean = self::redact( $sql, $wpdb->users, $wpdb->usermeta );

				$tuples[] = $wpdb->prepare(
					'(%s,%s,%s,%f,%d,%d,%s,%s,%s,%d)',
					gmdate( 'Y-m-d H:i:s', (int) $ts ),
					$type,
					$clean,
					$ms,
					is_numeric( $result ) ? (int) $result : 0,
					'' !== $error ? 1 : 0,
					$error,
					$caller,
					$uri,
					$user_id
				);
			}

			foreach ( array_chunk( $tuples, 200 ) as $chunk ) {
				$wpdb->query(
					"INSERT INTO `{$table}` (logged_at, query_type, query_text, duration_ms, result, is_error, error_text, caller, request_uri, user_id) VALUES " . implode( ',', $chunk ) // phpcs:ignore
				);
			}
		} finally {
			$wpdb->pmalite_paused = false;
		}
	}

	/**
	 * Daily retention: age limit, then row cap.
	 */
	public static function purge() {
		global $wpdb;
		$s     = PMALite_Plugin::settings();
		$table = self::table();

		$days = max( 1, (int) $s['retention_days'] );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE logged_at < %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days ) ) ); // phpcs:ignore

		$max   = max( 1000, (int) $s['max_rows'] );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore
		if ( $count > $max ) {
			$cut = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` ORDER BY id DESC LIMIT 1 OFFSET %d", $max ) ); // phpcs:ignore
			if ( $cut ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE id <= %d", (int) $cut ) ); // phpcs:ignore
			}
		}
	}

	public static function clear() {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE `' . self::table() . '`' ); // phpcs:ignore
	}
}
