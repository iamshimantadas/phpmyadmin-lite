<?php
/**
 * Downloads, verifies and configures phpMyAdmin inside wp-content/uploads.
 *
 * phpMyAdmin lives outside the plugin folder so plugin updates never wipe it,
 * in a folder with a random per-site name.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Installer {

	const SESSION_NAME = 'PMALITE_signon';

	public static function slug() {
		$slug = get_option( 'pmalite_slug' );
		if ( ! $slug ) {
			$slug = strtolower( wp_generate_password( 12, false, false ) );
			update_option( 'pmalite_slug', $slug, false );
		}
		return $slug;
	}

	public static function base_dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . 'phpmyadmin-lite-' . self::slug();
	}

	public static function pma_dir() {
		return self::base_dir() . '/pma/';
	}

	public static function pma_url() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['baseurl'] ) . 'phpmyadmin-lite-' . self::slug() . '/pma/';
	}

	public static function is_installed() {
		return file_exists( self::pma_dir() . 'index.php' ) && file_exists( self::pma_dir() . 'config.inc.php' );
	}

	public static function installed_version() {
		return (string) get_option( 'pmalite_pma_version', '' );
	}

	public static function target_version() {
		return (string) apply_filters( 'pmalite_pma_version', PMALITE_PMA_VERSION );
	}

	/**
	 * Download, verify (SHA-256), unpack and configure phpMyAdmin.
	 *
	 * @return true|WP_Error
	 */
	public static function install() {
		if ( version_compare( PHP_VERSION, '7.2', '<' ) ) {
			return new WP_Error( 'pmalite_php', 'phpMyAdmin 5.2 needs PHP 7.2 or newer.' );
		}
		$version = self::target_version();
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return new WP_Error( 'pmalite_ver', 'Invalid phpMyAdmin version string.' );
		}

		// phpMyAdmin is large; allow time on slow hosts.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$name = 'phpMyAdmin-' . $version . '-english';
		$url  = 'https://files.phpmyadmin.net/phpMyAdmin/' . $version . '/' . $name . '.zip';

		$tmp = download_url( $url, 600 );
		if ( is_wp_error( $tmp ) ) {
			return new WP_Error( 'pmalite_download', 'Download failed: ' . $tmp->get_error_message() );
		}

		// Integrity check against the checksum published next to the file.
		$res = wp_remote_get( $url . '.sha256', array( 'timeout' => 30 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'pmalite_sum', 'Could not fetch the SHA-256 checksum, so the download was not used.' );
		}
		$expected = strtolower( (string) strtok( trim( wp_remote_retrieve_body( $res ) ), " \t\r\n" ) );
		$actual   = strtolower( (string) hash_file( 'sha256', $tmp ) );
		if ( '' === $expected || ! hash_equals( $expected, $actual ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'pmalite_sum', 'Checksum mismatch, so the download was rejected.' );
		}

		if ( ! WP_Filesystem() ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'pmalite_fs', 'WordPress cannot write files directly on this host (filesystem credentials needed).' );
		}
		global $wp_filesystem;

		$base = self::base_dir();
		$work = $base . '/_work';
		wp_mkdir_p( $base );
		if ( $wp_filesystem->is_dir( $work ) ) {
			$wp_filesystem->delete( $work, true );
		}
		wp_mkdir_p( $work );

		$unzipped = unzip_file( $tmp, $work );
		@unlink( $tmp ); // phpcs:ignore
		if ( is_wp_error( $unzipped ) ) {
			return new WP_Error( 'pmalite_unzip', 'Unzip failed: ' . $unzipped->get_error_message() );
		}

		$src = $work . '/' . $name;
		if ( ! is_dir( $src ) || ! file_exists( $src . '/index.php' ) ) {
			$wp_filesystem->delete( $work, true );
			return new WP_Error( 'pmalite_layout', 'Unexpected package layout.' );
		}

		$dest = rtrim( self::pma_dir(), '/' );
		if ( is_dir( $dest ) ) {
			$wp_filesystem->delete( $dest, true );
		}
		if ( ! @rename( $src, $dest ) ) { // phpcs:ignore
			$wp_filesystem->delete( $work, true );
			return new WP_Error( 'pmalite_move', 'Could not move phpMyAdmin into place.' );
		}
		$wp_filesystem->delete( $work, true );

		// The web-based setup wizard is not needed and is a common attack target.
		if ( is_dir( $dest . '/setup' ) ) {
			$wp_filesystem->delete( $dest . '/setup', true );
		}

		// Private temp dir (template cache, uploads).
		wp_mkdir_p( $dest . '/tmp' );
		file_put_contents( $dest . '/tmp/.htaccess', self::deny_htaccess() ); // phpcs:ignore
		file_put_contents( $dest . '/tmp/index.html', '' ); // phpcs:ignore

		$written = self::write_config();
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		update_option( 'pmalite_pma_version', $version, false );
		return true;
	}

	public static function deny_htaccess() {
		return "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
	}

	/**
	 * Generates config.inc.php (signon auth; no database password is stored in it).
	 *
	 * @return true|WP_Error
	 */
	public static function write_config() {
		$creds    = PMALite_Credentials::get();
		$no_pass = ! is_wp_error( $creds ) && '' === (string) $creds['password'];

		$secret = get_option( 'pmalite_blowfish' );
		if ( ! $secret || strlen( $secret ) < 32 ) {
			$secret = bin2hex( random_bytes( 16 ) );
			update_option( 'pmalite_blowfish', $secret, false );
		}

		$signon_url = admin_url( 'admin-post.php?action=pmalite_open' );
		$logout_url = admin_url( 'admin.php?page=phpmyadmin-lite' );
		$tmp_dir    = self::pma_dir() . 'tmp';

		$lines   = array();
		$lines[] = '<?php';
		$lines[] = '// Generated by phpMyAdmin Lite. Regenerated on every (re)install; do not edit.';
		$lines[] = '$cfg[\'blowfish_secret\'] = ' . var_export( $secret, true ) . ';';
		$lines[] = '$i = 0;';
		$lines[] = '$i++;';
		$lines[] = '$cfg[\'Servers\'][$i][\'auth_type\'] = \'signon\';';
		$lines[] = '$cfg[\'Servers\'][$i][\'SignonSession\'] = ' . var_export( self::SESSION_NAME, true ) . ';';
		$lines[] = '$cfg[\'Servers\'][$i][\'SignonURL\'] = ' . var_export( $signon_url, true ) . ';';
		$lines[] = '$cfg[\'Servers\'][$i][\'LogoutURL\'] = ' . var_export( $logout_url, true ) . ';';
		$lines[] = '$cfg[\'Servers\'][$i][\'SignonCookieParams\'] = [\'lifetime\' => 0, \'path\' => \'/\', \'domain\' => \'\', \'secure\' => !empty($_SERVER[\'HTTPS\']) && $_SERVER[\'HTTPS\'] !== \'off\', \'httponly\' => true];';
		$lines[] = '$cfg[\'Servers\'][$i][\'AllowNoPassword\'] = ' . var_export( $no_pass, true ) . ';';
		$lines[] = '$cfg[\'Servers\'][$i][\'compress\'] = false;';
		$lines[] = '$cfg[\'AllowArbitraryServer\'] = false;';
		$lines[] = '$cfg[\'LoginCookieValidity\'] = 1800;';
		$lines[] = '$cfg[\'TempDir\'] = ' . var_export( $tmp_dir, true ) . ';';
		$lines[] = '$cfg[\'UploadDir\'] = \'\';';
		$lines[] = '$cfg[\'SaveDir\'] = \'\';';
		$lines[] = '$cfg[\'ExecTimeLimit\'] = 300;';
		$lines[] = '$cfg[\'VersionCheck\'] = false;';
		$lines[] = '$cfg[\'SendErrorReports\'] = \'never\';';
		$lines[] = '$cfg[\'CheckConfigurationPermissions\'] = false;';
		$lines[] = '';

		$ok = file_put_contents( self::pma_dir() . 'config.inc.php', implode( "\n", $lines ) ); // phpcs:ignore
		if ( false === $ok ) {
			return new WP_Error( 'pmalite_config', 'Could not write config.inc.php.' );
		}
		return true;
	}

	public static function uninstall_files() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$dir = self::base_dir();
			if ( $wp_filesystem->is_dir( $dir ) ) {
				$wp_filesystem->delete( $dir, true );
			}
		}
	}
}
