<?php
/**
 * Bootstrap, access control and settings.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Plugin {

	const DB_VERSION = '1';

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'pmalite_purge', array( 'PMALite_Logger', 'purge' ) );
		add_action( 'shutdown', array( 'PMALite_Logger', 'flush' ), 9999 );
		PMALite_Signon::init();
		PMALite_Admin::init();
	}

	/**
	 * Who may use phpMyAdmin / read the SQL log.
	 * Multisite: super admins only. Single site: manage_options (filterable).
	 */
	public static function can_access() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( is_multisite() ) {
			return is_super_admin();
		}
		return current_user_can( apply_filters( 'pmalite_capability', 'manage_options' ) );
	}

	public static function defaults() {
		return array(
			'log_enabled'    => false,
			'retention_days' => 7,
			'max_rows'       => 50000,
			'min_ms'         => 0,
			'skip_select'    => false,
		);
	}

	public static function settings() {
		$saved = get_option( 'pmalite_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function activate() {
		PMALite_Logger::create_table();
		update_option( 'pmalite_db_version', self::DB_VERSION, false );
		if ( false === get_option( 'pmalite_settings', false ) ) {
			add_option( 'pmalite_settings', self::defaults(), '', false );
		}
		if ( ! wp_next_scheduled( 'pmalite_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'pmalite_purge' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'pmalite_purge' );
		PMALite_Logger::remove_dropin();
	}

	public static function maybe_upgrade() {
		if ( get_option( 'pmalite_db_version' ) !== self::DB_VERSION ) {
			PMALite_Logger::create_table();
			update_option( 'pmalite_db_version', self::DB_VERSION, false );
		}
		if ( ! wp_next_scheduled( 'pmalite_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'pmalite_purge' );
		}
	}
}
