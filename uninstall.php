<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * @package PMALite
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Remove our db.php drop-in if it is ours.
$dropin = WP_CONTENT_DIR . '/db.php';
if ( is_readable( $dropin ) ) {
	$head = file_get_contents( $dropin, false, null, 0, 600 ); // phpcs:ignore
	if ( false !== $head && false !== strpos( $head, 'PMALITE-DROPIN' ) ) {
		@unlink( $dropin ); // phpcs:ignore
	}
}

// phpMyAdmin files (outside the plugin folder).
$slug = get_option( 'pmalite_slug' );
if ( $slug ) {
	$u   = wp_upload_dir( null, false );
	$dir = trailingslashit( $u['basedir'] ) . 'phpmyadmin-lite-' . $slug;
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		if ( $wp_filesystem->is_dir( $dir ) ) {
			$wp_filesystem->delete( $dir, true );
		}
	}
}

$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->base_prefix . 'phpmyadmin_lite_db`' ); // phpcs:ignore

foreach ( array( 'pmalite_settings', 'pmalite_slug', 'pmalite_blowfish', 'pmalite_pma_version', 'pmalite_db_version', 'pmalite_credentials' ) as $opt ) {
	delete_option( $opt );
}
wp_clear_scheduled_hook( 'pmalite_purge' );
