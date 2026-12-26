<?php
/**
 * Plugin Name:       phpMyAdmin Lite for WordPress
 * Description:       Runs the real phpMyAdmin from wp-admin with single sign-on, lists every table linked to your WordPress project, and keeps an SQL log in the phpmyadmin_lite_db table.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Shimanta Das
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       phpmyadmin-lite
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PMALITE_VERSION', '1.0.0' );
define( 'PMALITE_FILE', __FILE__ );
define( 'PMALITE_DIR', plugin_dir_path( __FILE__ ) );
define( 'PMALITE_URL', plugin_dir_url( __FILE__ ) );
// phpMyAdmin release that the one-click installer downloads (filterable: pmalite_pma_version).
define( 'PMALITE_PMA_VERSION', '5.2.3' );

// Emergency kill switch: add define( 'PMALITE_DISABLE', true ); to wp-config.php.
if ( defined( 'PMALITE_DISABLE' ) && PMALITE_DISABLE ) {
	return;
}

require_once PMALITE_DIR . 'includes/class-pmalite-plugin.php';
require_once PMALITE_DIR . 'includes/class-pmalite-credentials.php';
require_once PMALITE_DIR . 'includes/class-pmalite-installer.php';
require_once PMALITE_DIR . 'includes/class-pmalite-signon.php';
require_once PMALITE_DIR . 'includes/class-pmalite-tables.php';
require_once PMALITE_DIR . 'includes/class-pmalite-logger.php';
require_once PMALITE_DIR . 'includes/class-pmalite-admin.php';

register_activation_hook( __FILE__, array( 'PMALite_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PMALite_Plugin', 'deactivate' ) );

PMALite_Plugin::init();
