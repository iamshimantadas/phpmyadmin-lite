<?php
/* PMALITE-DROPIN v1 -- installed by "phpMyAdmin Lite for WordPress".
 *
 * Extends wpdb so every query WordPress runs is timed and buffered in memory;
 * the plugin writes the buffer to the phpmyadmin_lite_db table at shutdown.
 * Safe to delete: the plugin removes this file when it is deactivated.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PMALite_DB', false ) ) {
	class PMALite_DB extends wpdb {

		/** @var array[] [ sql, ms, result, error, unix time, caller ] */
		public $pmalite_buffer = array();

		/** @var bool True while the plugin flushes, so its own inserts are not logged. */
		public $pmalite_paused = false;

		public function query( $query ) {
			if ( $this->pmalite_paused || ! is_string( $query ) || count( $this->pmalite_buffer ) >= 2000 ) {
				return parent::query( $query );
			}

			$start  = microtime( true );
			$result = parent::query( $query );
			$ms     = ( microtime( true ) - $start ) * 1000;

			$caller = '';
			if ( $ms >= 100 && function_exists( 'wp_debug_backtrace_summary' ) ) {
				$caller = (string) wp_debug_backtrace_summary( __CLASS__ );
			}

			$this->pmalite_buffer[] = array( $query, $ms, $result, (string) $this->last_error, time(), $caller );
			return $result;
		}
	}
}

$wpdb = new PMALite_DB( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
