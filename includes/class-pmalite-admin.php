<?php
/**
 * wp-admin screens: Tables, SQL Log, Server Log, Settings.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Admin {

	const SLUG = 'phpmyadmin-lite';

	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_pmalite_install', array( __CLASS__, 'do_install' ) );
		add_action( 'admin_post_pmalite_save_settings', array( __CLASS__, 'do_save_settings' ) );
		add_action( 'admin_post_pmalite_clear_log', array( __CLASS__, 'do_clear_log' ) );
	}

	public static function menu() {
		if ( is_multisite() && ! is_super_admin() ) {
			return;
		}
		self::$hook = add_menu_page(
			'phpMyAdmin Lite',
			'phpMyAdmin Lite',
			apply_filters( 'pmalite_capability', 'manage_options' ),
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-database',
			81
		);
	}

	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'pmalite-admin', PMALITE_URL . 'assets/admin.css', array(), PMALITE_VERSION );
		wp_enqueue_script( 'pmalite-admin', PMALITE_URL . 'assets/admin.js', array(), PMALITE_VERSION, true );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	private static function tab_url( $tab, $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private static function flash( $type, $message ) {
		set_transient( 'pmalite_flash_' . get_current_user_id(), array( $type, $message ), 60 );
	}

	private static function guard( $action ) {
		if ( ! PMALite_Plugin::can_access() ) {
			wp_die( 'Not allowed.', 'Forbidden', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function fmt_bytes( $n ) {
		return $n > 0 ? size_format( $n, 1 ) : '0 B';
	}

	/* ---------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------- */

	public static function do_install() {
		self::guard( 'pmalite_install' );
		$res = PMALite_Installer::install();
		if ( is_wp_error( $res ) ) {
			self::flash( 'error', $res->get_error_message() );
		} else {
			self::flash( 'success', 'phpMyAdmin ' . PMALite_Installer::installed_version() . ' installed. Use "Open phpMyAdmin" to sign in automatically.' );
		}
		wp_safe_redirect( self::tab_url( 'tables' ) );
		exit;
	}

	public static function do_save_settings() {
		self::guard( 'pmalite_save_settings' );

		$new = array(
			'log_enabled'    => ! empty( $_POST['log_enabled'] ),
			'retention_days' => max( 1, min( 365, (int) ( $_POST['retention_days'] ?? 7 ) ) ),
			'max_rows'       => max( 1000, min( 5000000, (int) ( $_POST['max_rows'] ?? 50000 ) ) ),
			'min_ms'         => max( 0, min( 60000, (float) ( $_POST['min_ms'] ?? 0 ) ) ),
			'skip_select'    => ! empty( $_POST['skip_select'] ),
		);

		$msg  = 'Settings saved.';
		$type = 'success';
		if ( $new['log_enabled'] ) {
			$res = PMALite_Logger::install_dropin();
			if ( is_wp_error( $res ) ) {
				$new['log_enabled'] = false;
				$type               = 'error';
				$msg                = $res->get_error_message();
			} else {
				$msg = 'Settings saved. WordPress query logging starts with the next page load.';
			}
		} else {
			PMALite_Logger::remove_dropin();
		}

		update_option( 'pmalite_settings', $new, false );
		self::flash( $type, $msg );
		wp_safe_redirect( self::tab_url( 'settings' ) );
		exit;
	}

	public static function do_clear_log() {
		self::guard( 'pmalite_clear_log' );
		PMALite_Logger::clear();
		self::flash( 'success', 'SQL log cleared.' );
		wp_safe_redirect( self::tab_url( 'log' ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Page shell
	 * ------------------------------------------------------------------- */

	public static function render() {
		if ( ! PMALite_Plugin::can_access() ) {
			wp_die( 'Not allowed.', 'Forbidden', array( 'response' => 403 ) );
		}

		$tabs = array(
			'tables'   => 'Tables',
			'log'      => 'SQL Log',
			'server'   => 'Server Log',
			'settings' => 'Settings',
		);
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'tables'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'tables';
		}

		echo '<div class="wrap pmalite"><h1>phpMyAdmin Lite</h1>';

		$flash = get_transient( 'pmalite_flash_' . get_current_user_id() );
		if ( $flash ) {
			delete_transient( 'pmalite_flash_' . get_current_user_id() );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				'error' === $flash[0] ? 'error' : 'success',
				esc_html( $flash[1] )
			);
		}

		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::tab_url( $slug ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</h2>';

		switch ( $tab ) {
			case 'log':
				self::tab_log();
				break;
			case 'server':
				self::tab_server();
				break;
			case 'settings':
				self::tab_settings();
				break;
			default:
				self::tab_tables();
		}
		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Tab: Tables
	 * ------------------------------------------------------------------- */

	private static function tab_tables() {
		global $wpdb;
		$installed = PMALite_Installer::is_installed();
		$tables    = PMALite_Tables::all();
		$sum       = PMALite_Tables::summary( $tables );

		echo '<div class="pmalite-bar">';
		if ( $installed ) {
			printf( '<a class="button button-primary" href="%s" target="_blank" rel="noopener">Open phpMyAdmin</a> ', esc_url( PMALite_Signon::link( 'db' ) ) );
			printf( '<a class="button" href="%s" target="_blank" rel="noopener">SQL console</a> ', esc_url( PMALite_Signon::link( 'sql' ) ) );
		} else {
			echo '<span class="pmalite-warn">phpMyAdmin is not installed yet.</span> ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="pmalite_install">';
			wp_nonce_field( 'pmalite_install' );
			printf( '<button class="button button-primary" type="submit">Install phpMyAdmin %s</button>', esc_html( PMALite_Installer::target_version() ) );
			echo '</form> <span class="description">Downloads from files.phpmyadmin.net and verifies the SHA-256 checksum.</span>';
		}
		echo '</div>';

		printf(
			'<p class="pmalite-meta">Database <code>%s</code> on <code>%s</code> &middot; WordPress prefix <code>%s</code> &middot; MySQL/MariaDB <code>%s</code></p>',
			esc_html( DB_NAME ),
			esc_html( DB_HOST ),
			esc_html( $wpdb->base_prefix ),
			esc_html( $wpdb->db_version() )
		);

		echo '<div class="pmalite-cards">';
		printf( '<div class="pmalite-card"><b>%d</b><span>tables total</span></div>', (int) $sum['count'] );
		printf( '<div class="pmalite-card"><b>%d</b><span>WordPress core</span></div>', (int) $sum['core'] );
		printf( '<div class="pmalite-card"><b>%d</b><span>plugin / theme</span></div>', (int) $sum['plugin'] );
		printf( '<div class="pmalite-card"><b>%d</b><span>not linked (other prefix)</span></div>', (int) $sum['other'] );
		printf( '<div class="pmalite-card"><b>%s</b><span>total size</span></div>', esc_html( self::fmt_bytes( $sum['size'] ) ) );
		echo '</div>';

		echo '<div class="pmalite-filters">';
		echo '<input type="search" id="pmalite-filter" placeholder="Filter tables..." autocomplete="off"> ';
		echo '<button type="button" class="button pmalite-chip is-active" data-group="all">All</button> ';
		echo '<button type="button" class="button pmalite-chip" data-group="linked">Linked to WordPress</button> ';
		echo '<button type="button" class="button pmalite-chip" data-group="core">Core</button> ';
		echo '<button type="button" class="button pmalite-chip" data-group="plugin">Plugin / theme</button> ';
		echo '<button type="button" class="button pmalite-chip" data-group="other">Not linked</button>';
		echo '</div>';

		echo '<table class="widefat striped pmalite-table"><thead><tr>';
		foreach ( array( 'Table', 'Linked as', 'Engine', '~Rows', 'Data', 'Index', 'Total', 'Collation', 'Updated', '' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$group_label = array( 'core' => 'WordPress core', 'plugin' => 'Plugin / theme', 'other' => 'Not linked' );
		foreach ( $tables as $t ) {
			$label = $group_label[ $t['group'] ];
			if ( 'plugin' === $t['group'] && '' !== $t['owner'] ) {
				$label = $t['owner'];
			}
			if ( $t['blog_id'] ) {
				$label .= ' (site ' . $t['blog_id'] . ')';
			}
			printf(
				'<tr data-group="%1$s" data-name="%2$s"><td><code>%3$s</code>%4$s</td><td><span class="pmalite-badge pmalite-g-%1$s">%5$s</span></td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td><b>%10$s</b></td><td>%11$s</td><td>%12$s</td><td class="pmalite-actions">',
				esc_attr( $t['group'] ),
				esc_attr( strtolower( $t['name'] ) ),
				esc_html( $t['name'] ),
				$t['is_view'] ? ' <em>(view)</em>' : '',
				esc_html( $label ),
				esc_html( $t['engine'] ),
				esc_html( number_format_i18n( $t['rows'] ) ),
				esc_html( self::fmt_bytes( $t['data'] ) ),
				esc_html( self::fmt_bytes( $t['index'] ) ),
				esc_html( self::fmt_bytes( $t['total'] ) ),
				esc_html( $t['collation'] ),
				esc_html( $t['updated'] )
			);
			if ( $installed ) {
				printf( '<a href="%s" target="_blank" rel="noopener">Browse</a> | ', esc_url( PMALite_Signon::link( 'browse', $t['name'] ) ) );
				printf( '<a href="%s" target="_blank" rel="noopener">Structure</a>', esc_url( PMALite_Signon::link( 'structure', $t['name'] ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">"Linked to WordPress" = core tables plus every table that starts with your WordPress prefix. Row counts for InnoDB are estimates.</p>';
	}

	/* ---------------------------------------------------------------------
	 * Tab: SQL Log (phpmyadmin_lite_db)
	 * ------------------------------------------------------------------- */

	private static function tab_log() {
		global $wpdb;
		$table    = PMALite_Logger::table();
		$settings = PMALite_Plugin::settings();

		if ( empty( $settings['log_enabled'] ) || ! PMALite_Logger::dropin_active() ) {
			echo '<div class="notice notice-warning inline"><p>WordPress query logging is off. Turn it on under <a href="' . esc_url( self::tab_url( 'settings' ) ) . '">Settings</a>; it records every query WordPress runs into <code>' . esc_html( $table ) . '</code>.</p></div>';
		}

		// Filters (GET, read-only).
		$q    = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type = isset( $_GET['qtype'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', wp_unslash( $_GET['qtype'] ) ) ) : ''; // phpcs:ignore
		$min  = isset( $_GET['min_ms'] ) ? max( 0, (float) $_GET['min_ms'] ) : 0; // phpcs:ignore
		$page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore
		$per  = 50;

		$where = array( '1=1' );
		$args  = array();
		if ( '' !== $q ) {
			$where[] = 'query_text LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
		}
		if ( '' !== $type ) {
			$where[] = 'query_type = %s';
			$args[]  = $type;
		}
		if ( $min > 0 ) {
			$where[] = 'duration_ms >= %f';
			$args[]  = $min;
		}
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where_sql}"; // phpcs:ignore
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore

		$row_sql  = "SELECT * FROM `{$table}` WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore
		$rows     = $wpdb->get_results( $wpdb->prepare( $row_sql, array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore

		echo '<form method="get" class="pmalite-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="log">';
		printf( '<input type="search" name="q" value="%s" placeholder="Search SQL..."> ', esc_attr( $q ) );
		echo '<select name="qtype"><option value="">Any type</option>';
		foreach ( array( 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'SHOW', 'ALTER', 'CREATE', 'DROP', 'TRUNCATE' ) as $tp ) {
			printf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $tp ), selected( $type, $tp, false ) );
		}
		echo '</select> ';
		printf( '<input type="number" step="any" min="0" name="min_ms" value="%s" placeholder="min ms" style="width:100px"> ', esc_attr( $min ? $min : '' ) );
		echo '<button class="button">Filter</button> ';
		printf( '<span class="description">%s entries</span>', esc_html( number_format_i18n( $total ) ) );
		echo '</form>';

		echo '<table class="widefat striped pmalite-table"><thead><tr><th>Time</th><th>Type</th><th>ms</th><th>Rows</th><th>Query</th><th>Request</th><th>User</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">No entries yet.</td></tr>';
		}
		foreach ( (array) $rows as $r ) {
			$when = wp_date( 'Y-m-d H:i:s', strtotime( $r['logged_at'] . ' UTC' ) );
			$cls  = $r['is_error'] ? ' class="pmalite-err"' : '';
			$sql  = $r['query_text'];
			$more = '';
			if ( $r['caller'] ) {
				$more .= "\n\n-- caller: " . $r['caller'];
			}
			if ( $r['error_text'] ) {
				$more .= "\n\n-- error: " . $r['error_text'];
			}
			printf(
				'<tr%1$s><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td><details><summary><code>%6$s</code></summary><pre>%7$s</pre></details></td><td>%8$s</td><td>%9$s</td></tr>',
				$cls, // phpcs:ignore -- fixed string.
				esc_html( $when ),
				esc_html( $r['query_type'] ),
				esc_html( number_format_i18n( (float) $r['duration_ms'], 2 ) ),
				esc_html( $r['result'] ),
				esc_html( mb_strimwidth( preg_replace( '/\s+/', ' ', $sql ), 0, 160, '...' ) ),
				esc_html( $sql . $more ),
				esc_html( $r['request_uri'] ),
				$r['user_id'] ? esc_html( (string) $r['user_id'] ) : '-'
			);
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Delete all log entries?\');" style="margin-top:12px">';
		echo '<input type="hidden" name="action" value="pmalite_clear_log">';
		wp_nonce_field( 'pmalite_clear_log' );
		echo '<button class="button">Clear log</button></form>';
	}

	/* ---------------------------------------------------------------------
	 * Tab: Server Log (performance_schema)
	 * ------------------------------------------------------------------- */

	private static function tab_server() {
		global $wpdb;
		$all = isset( $_GET['scope'] ) && 'all' === $_GET['scope']; // phpcs:ignore WordPress.Security.NonceVerification

		echo '<p>Recent statements as the <b>database server</b> saw them, from <code>performance_schema.events_statements_history_long</code>. This includes queries from phpMyAdmin and any other client, not only WordPress.</p>';
		printf(
			'<p><a class="button%s" href="%s">This database</a> <a class="button%s" href="%s">All databases</a></p>',
			$all ? '' : ' button-primary',
			esc_url( self::tab_url( 'server' ) ),
			$all ? ' button-primary' : '',
			esc_url( self::tab_url( 'server', array( 'scope' => 'all' ) ) )
		);

		$sql = 'SELECT EVENT_ID, CURRENT_SCHEMA, SQL_TEXT, TIMER_WAIT/1000000000 AS ms, ROWS_AFFECTED, ROWS_SENT, ROWS_EXAMINED, ERRORS FROM performance_schema.events_statements_history_long WHERE SQL_TEXT IS NOT NULL';
		if ( ! $all ) {
			$sql = $wpdb->prepare( $sql . ' AND CURRENT_SCHEMA = %s', DB_NAME ); // phpcs:ignore
		}
		$sql .= ' ORDER BY EVENT_ID DESC LIMIT 200';

		$prev = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore
		$err  = $wpdb->last_error;
		$wpdb->suppress_errors( $prev );

		if ( $err ) {
			echo '<div class="notice notice-error inline"><p>Could not read performance_schema: <code>' . esc_html( $err ) . '</code><br>Your database user needs SELECT on <code>performance_schema</code>, and the server must have it enabled.</p></div>';
			return;
		}
		if ( empty( $rows ) ) {
			echo '<div class="notice notice-warning inline"><p>No statements recorded. The history consumer is probably disabled. A MySQL admin can enable it with:<br><code>UPDATE performance_schema.setup_consumers SET ENABLED = \'YES\' WHERE NAME = \'events_statements_history_long\';</code></p></div>';
			return;
		}

		echo '<table class="widefat striped pmalite-table"><thead><tr><th>#</th><th>Schema</th><th>ms</th><th>Affected</th><th>Sent</th><th>Examined</th><th>Err</th><th>Query</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><details><summary><code>%s</code></summary><pre>%s</pre></details></td></tr>',
				esc_html( $r['EVENT_ID'] ),
				esc_html( (string) $r['CURRENT_SCHEMA'] ),
				esc_html( number_format_i18n( (float) $r['ms'], 2 ) ),
				esc_html( $r['ROWS_AFFECTED'] ),
				esc_html( $r['ROWS_SENT'] ),
				esc_html( $r['ROWS_EXAMINED'] ),
				esc_html( $r['ERRORS'] ),
				esc_html( mb_strimwidth( preg_replace( '/\s+/', ' ', (string) $r['SQL_TEXT'] ), 0, 160, '...' ) ),
				esc_html( (string) $r['SQL_TEXT'] )
			);
		}
		echo '</tbody></table>';
		echo '<p class="description">The server keeps only a rolling window of recent statements and shortens long ones (performance_schema_max_sql_text_length). Other users\' statements appear only if your database user has the privileges to see them.</p>';
	}

	/* ---------------------------------------------------------------------
	 * Tab: Settings
	 * ------------------------------------------------------------------- */

	private static function tab_settings() {
		$s = PMALite_Plugin::settings();

		echo '<h2>phpMyAdmin</h2><table class="form-table"><tbody>';
		printf( '<tr><th>Installed version</th><td>%s</td></tr>', esc_html( PMALite_Installer::is_installed() ? PMALite_Installer::installed_version() : 'not installed' ) );
		printf( '<tr><th>PHP</th><td>%s</td></tr>', esc_html( PHP_VERSION ) );
		echo '<tr><th>Install / update</th><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="pmalite_install">';
		wp_nonce_field( 'pmalite_install' );
		printf( '<button class="button" type="submit">%s phpMyAdmin %s</button>', PMALite_Installer::is_installed() ? 'Reinstall' : 'Install', esc_html( PMALite_Installer::target_version() ) );
		echo '<p class="description">Official package from files.phpmyadmin.net, checked against its published SHA-256. Installed outside the plugin folder so plugin updates do not remove it.</p></form></td></tr>';
		echo '</tbody></table>';

		echo '<h2>SQL logging</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="pmalite_save_settings">';
		wp_nonce_field( 'pmalite_save_settings' );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th>Log WordPress queries</th><td><label><input type="checkbox" name="log_enabled" value="1"%s> Record every query to <code>%s</code></label><p class="description">Installs a small <code>wp-content/db.php</code> drop-in (removed again when you switch this off or deactivate the plugin). Passwords and tokens are masked on a best-effort basis.</p></td></tr>', checked( ! empty( $s['log_enabled'] ), true, false ), esc_html( PMALite_Logger::table() ) );
		printf( '<tr><th>Keep entries for</th><td><input type="number" min="1" max="365" name="retention_days" value="%d"> days</td></tr>', (int) $s['retention_days'] );
		printf( '<tr><th>Maximum rows</th><td><input type="number" min="1000" name="max_rows" value="%d"></td></tr>', (int) $s['max_rows'] );
		printf( '<tr><th>Only log queries slower than</th><td><input type="number" step="any" min="0" name="min_ms" value="%s"> ms <span class="description">(0 = everything)</span></td></tr>', esc_attr( $s['min_ms'] ) );
		printf( '<tr><th>Skip SELECT queries</th><td><label><input type="checkbox" name="skip_select" value="1"%s> Log only writes and schema changes</label></td></tr>', checked( ! empty( $s['skip_select'] ), true, false ) );
		echo '</tbody></table>';
		submit_button( 'Save settings' );
		echo '</form>';

		echo '<h2>Security</h2><ul class="ul-disc"><li>Only administrators can open phpMyAdmin (super admins on multisite).</li><li>Sign-in uses your wp-config.php credentials; no password is stored by this plugin.</li><li>This tool gives full control of the database. Keep it switched off on production when you do not need it: add <code>define( \'PMALITE_DISABLE\', true );</code> to wp-config.php to disable the plugin instantly.</li></ul>';
	}
}
