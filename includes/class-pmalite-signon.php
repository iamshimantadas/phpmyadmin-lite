<?php
/**
 * Single sign-on bridge: logged-in WordPress admin -> phpMyAdmin, using the
 * credentials from wp-config.php, or custom ones saved under Settings. No second
 * login screen.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Signon {

	public static function init() {
		add_action( 'admin_post_pmalite_open', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_nopriv_pmalite_open', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Signed link into phpMyAdmin.
	 *
	 * @param string $view  home|db|browse|structure|sql
	 * @param string $table Optional table name.
	 */
	public static function link( $view = 'home', $table = '' ) {
		$args = array(
			'action'   => 'pmalite_open',
			'view'     => $view,
			'_wpnonce' => wp_create_nonce( 'pmalite_open' ),
		);
		if ( '' !== $table ) {
			$args['table'] = $table;
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	public static function handle() {
		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}
		if ( ! PMALite_Plugin::can_access() ) {
			wp_die( 'You are not allowed to open phpMyAdmin.', 'Forbidden', array( 'response' => 403 ) );
		}

		$home = admin_url( 'admin.php?page=phpmyadmin-lite' );

		// Without a valid nonce (e.g. phpMyAdmin bounced an expired session here)
		// send the user to the plugin page, where a fresh signed link is one click away.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'pmalite_open' ) || ! PMALite_Installer::is_installed() ) {
			wp_safe_redirect( $home );
			exit;
		}

		// Check the login first, so a bad one shows a readable message on the plugin page.
		$creds = PMALite_Credentials::get();
		$test  = is_wp_error( $creds ) ? $creds : PMALite_Credentials::db();
		if ( is_wp_error( $test ) ) {
			wp_safe_redirect( $home );
			exit;
		}

		list( $host, $port, $socket ) = self::parse_host( $creds['host'] );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}
		session_name( PMALite_Installer::SESSION_NAME );
		session_set_cookie_params( 0, '/', '', is_ssl(), true );
		session_start();
		$_SESSION                             = array();
		$_SESSION['PMA_single_signon_user']     = $creds['user'];
		$_SESSION['PMA_single_signon_password'] = $creds['password'];
		$_SESSION['PMA_single_signon_host']     = $host;
		if ( $port ) {
			$_SESSION['PMA_single_signon_port'] = $port;
		}
		if ( $socket ) {
			$_SESSION['PMA_single_signon_cfgupdate'] = array( 'socket' => $socket );
		}
		session_write_close();

		wp_redirect( self::target_url( $creds['name'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- target is our own uploads URL.
		exit;
	}

	/**
	 * Deep link inside phpMyAdmin, built from whitelisted values only.
	 */
	private static function target_url( $db ) {
		$base  = PMALite_Installer::pma_url() . 'index.php';
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'home'; // phpcs:ignore WordPress.Security.NonceVerification -- verified in handle().
		$table = isset( $_GET['table'] ) ? sanitize_text_field( wp_unslash( $_GET['table'] ) ) : ''; // phpcs:ignore
		if ( '' !== $table && ! preg_match( '/^[A-Za-z0-9_\$\-]{1,64}$/', $table ) ) {
			$table = '';
		}
		switch ( $view ) {
			case 'db':
				return add_query_arg( array( 'route' => '/database/structure', 'db' => $db ), $base );
			case 'sql':
				return add_query_arg( array( 'route' => '/database/sql', 'db' => $db ), $base );
			case 'browse':
				if ( $table ) {
					return add_query_arg( array( 'route' => '/sql', 'db' => $db, 'table' => $table, 'pos' => 0 ), $base );
				}
				break;
			case 'structure':
				if ( $table ) {
					return add_query_arg( array( 'route' => '/table/structure', 'db' => $db, 'table' => $table ), $base );
				}
				break;
		}
		return $base;
	}

	/**
	 * Splits DB_HOST ("host", "host:3306", "host:/path/to.sock", "[::1]:3306").
	 *
	 * @return array{0:string,1:?string,2:?string} host, port, socket
	 */
	public static function parse_host( $db_host ) {
		$host   = (string) $db_host;
		$port   = null;
		$socket = null;

		if ( preg_match( '/^\[(.+)\]:(\d+)$/', $host, $m ) ) {
			return array( $m[1], $m[2], null );
		}
		if ( preg_match( '/^(.*):(\/.*)$/', $host, $m ) ) {
			return array( '' !== $m[1] ? $m[1] : 'localhost', null, $m[2] );
		}
		// Only treat "host:port" when there is a single colon (a bare IPv6 address has several).
		if ( 1 === substr_count( $host, ':' ) && preg_match( '/^(.*):(\d+)$/', $host, $m ) ) {
			$host = '' !== $m[1] ? $m[1] : 'localhost';
			$port = $m[2];
		}
		return array( $host, $port, $socket );
	}
}
