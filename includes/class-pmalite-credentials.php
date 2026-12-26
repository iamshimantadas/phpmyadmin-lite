<?php
/**
 * The one place that decides which database credentials the plugin uses:
 * wp-config.php (default) or custom ones saved under Settings.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Credentials {

	const OPTION = 'pmalite_credentials';

	/** @var mysqli[] Connections reused during one request, keyed by the login that opened them. */
	private static $db = array();

	public static function saved() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge(
			array(
				'source'   => 'wpconfig',
				'host'     => '',
				'name'     => '',
				'user'     => '',
				'password' => '', // Always encrypted.
			),
			$saved
		);
	}

	public static function is_custom() {
		return 'custom' === self::saved()['source'];
	}

	/**
	 * Credentials in effect. If custom ones are selected but unusable this
	 * returns an error: it never silently falls back to wp-config.php.
	 *
	 * @return array{host:string,name:string,user:string,password:string}|WP_Error
	 */
	public static function get() {
		$saved = self::saved();

		if ( 'custom' === $saved['source'] ) {
			$password = self::decrypt( $saved['password'] );
			if ( null === $password ) {
				return new WP_Error( 'pmalite_decrypt', 'The saved database password cannot be decrypted (the WordPress security keys probably changed). Enter it again under Settings.' );
			}
			$creds = array(
				'host'     => $saved['host'],
				'name'     => $saved['name'],
				'user'     => $saved['user'],
				'password' => $password,
			);
		} else {
			$creds = array(
				'host'     => DB_HOST,
				'name'     => DB_NAME,
				'user'     => DB_USER,
				'password' => DB_PASSWORD,
			);
		}

		/**
		 * Lets code supply credentials from elsewhere (secrets manager, env, another file).
		 *
		 * @param array  $creds  host, name, user, password.
		 * @param string $source wpconfig|custom
		 */
		return apply_filters( 'pmalite_credentials', $creds, $saved['source'] );
	}

	/**
	 * Opens a mysqli connection with the given credentials.
	 *
	 * @return mysqli|WP_Error
	 */
	public static function connect( array $creds ) {
		if ( ! function_exists( 'mysqli_init' ) ) {
			return new WP_Error( 'pmalite_mysqli', 'The PHP mysqli extension is not available.' );
		}
		list( $host, $port, $socket ) = PMALite_Signon::parse_host( $creds['host'] );

		// PHP 8.1+ throws by default; report failures through return values instead.
		$driver = new mysqli_driver();
		$mode   = $driver->report_mode;
		mysqli_report( MYSQLI_REPORT_OFF );

		$db = mysqli_init();
		$db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 5 );
		$ok = @$db->real_connect( $host, $creds['user'], $creds['password'], $creds['name'], $port ? (int) $port : null, $socket, defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ); // phpcs:ignore

		mysqli_report( $mode );

		if ( ! $ok ) {
			return new WP_Error( 'pmalite_connect', 'Database connection failed: ' . mysqli_connect_error() );
		}
		$db->set_charset( 'utf8mb4' );
		return $db;
	}

	/**
	 * Connection using the credentials in effect.
	 *
	 * @return mysqli|WP_Error
	 */
	public static function db() {
		$creds = self::get();
		if ( is_wp_error( $creds ) ) {
			return $creds;
		}
		$key = md5( wp_json_encode( $creds ) );
		if ( ! isset( self::$db[ $key ] ) ) {
			$db = self::connect( $creds );
			if ( is_wp_error( $db ) ) {
				return $db;
			}
			self::$db[ $key ] = $db;
		}
		return self::$db[ $key ];
	}

	/**
	 * Runs a read query on the connection in effect.
	 *
	 * @return array[]|WP_Error
	 */
	public static function query( $sql ) {
		$db = self::db();
		if ( is_wp_error( $db ) ) {
			return $db;
		}
		$driver = new mysqli_driver();
		$mode   = $driver->report_mode;
		mysqli_report( MYSQLI_REPORT_OFF );

		$result = $db->query( $sql );
		$error  = $db->error;

		mysqli_report( $mode );

		if ( ! $result instanceof mysqli_result ) {
			return new WP_Error( 'pmalite_query', $error );
		}
		$rows = array();
		while ( $row = $result->fetch_assoc() ) { // phpcs:ignore
			$rows[] = $row;
		}
		$result->free();
		return $rows;
	}

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . 'pmalite_credentials', true );
	}

	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, self::key() ) ); // phpcs:ignore
	}

	/**
	 * @return string|null Null when the value cannot be decrypted.
	 */
	public static function decrypt( $stored ) {
		$raw = base64_decode( (string) $stored, true ); // phpcs:ignore
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $plain ? null : $plain;
	}
}
