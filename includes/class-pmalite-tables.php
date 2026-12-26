<?php
/**
 * Lists every table in the WordPress database and works out how it is linked
 * to the project: WordPress core, a plugin/theme (WP prefix), or unrelated.
 *
 * @package PMALite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PMALite_Tables {

	/**
	 * Known table-name prefixes (after the WP prefix) -> owner label.
	 * Longest match wins. Unknown prefixed tables are still shown as "Plugin / theme".
	 */
	private static function owners() {
		return apply_filters(
			'pmalite_table_owners',
			array(
				'woocommerce_'    => 'WooCommerce',
				'wc_'             => 'WooCommerce',
				'actionscheduler_' => 'Action Scheduler',
				'learnpress_'     => 'LearnPress',
				'yoast_'          => 'Yoast SEO',
				'rank_math_'      => 'Rank Math SEO',
				'aioseo_'         => 'All in One SEO',
				'e_'              => 'Elementor',
				'icl_'            => 'WPML',
				'wpforms_'        => 'WPForms',
				'frm_'            => 'Formidable Forms',
				'gf_'             => 'Gravity Forms',
				'um_'             => 'Ultimate Member',
				'bp_'             => 'BuddyPress',
				'litespeed_'      => 'LiteSpeed Cache',
				'redirection_'    => 'Redirection',
				'jetpack_'        => 'Jetpack',
				'wpmailsmtp_'     => 'WP Mail SMTP',
				'snippets'        => 'Code Snippets',
				'phpmyadmin_lite' => 'phpMyAdmin Lite',
			)
		);
	}

	/**
	 * Pure classifier (unit-testable).
	 *
	 * @param string   $name          Full table name.
	 * @param string   $base_prefix   $wpdb->base_prefix.
	 * @param string[] $blog_suffixes Per-site core table suffixes (posts, options ...).
	 * @param string[] $global_suffix Global core table suffixes (users, usermeta, blogs ...).
	 * @param bool     $multisite     Is multisite.
	 * @param array    $owners        prefix => label.
	 * @return array{group:string,owner:string,blog_id:int}
	 */
	public static function classify( $name, $base_prefix, array $blog_suffixes, array $global_suffix, $multisite, array $owners = array() ) {
		$out = array( 'group' => 'other', 'owner' => '', 'blog_id' => 0 );
		if ( '' === $base_prefix || 0 !== strpos( $name, $base_prefix ) ) {
			return $out;
		}
		$rest = substr( $name, strlen( $base_prefix ) );

		if ( in_array( $rest, $global_suffix, true ) ) {
			$out['group'] = 'core';
			return $out;
		}

		$suffix = $rest;
		if ( $multisite && preg_match( '/^(\d+)_(.+)$/', $rest, $m ) ) {
			$out['blog_id'] = (int) $m[1];
			$suffix         = $m[2];
		}
		if ( in_array( $suffix, $blog_suffixes, true ) ) {
			$out['group'] = 'core';
			return $out;
		}

		$out['group'] = 'plugin';
		$best         = '';
		foreach ( $owners as $prefix => $label ) {
			if ( 0 === strpos( $suffix, $prefix ) && strlen( $prefix ) > strlen( $best ) ) {
				$best         = $prefix;
				$out['owner'] = $label;
			}
		}
		return $out;
	}

	/**
	 * All tables in the selected database with size and classification.
	 *
	 * @return array[]
	 */
	public static function all() {
		global $wpdb;

		$rows = PMALite_Credentials::query( 'SHOW TABLE STATUS' );
		if ( is_wp_error( $rows ) ) {
			return array();
		}

		$blog_suffixes  = array_merge( array_values( $wpdb->tables ), array_values( $wpdb->old_tables ) );
		$global_suffix  = array_merge( array_values( $wpdb->global_tables ), array_values( $wpdb->ms_global_tables ) );
		$owners         = self::owners();
		$multisite      = is_multisite();
		$out            = array();

		foreach ( $rows as $r ) {
			$name = $r['Name'];
			$c    = self::classify( $name, $wpdb->base_prefix, $blog_suffixes, $global_suffix, $multisite, $owners );
			$data = (int) $r['Data_length'];
			$idx  = (int) $r['Index_length'];

			$out[] = array(
				'name'      => $name,
				'group'     => $c['group'],
				'owner'     => $c['owner'],
				'blog_id'   => $c['blog_id'],
				'is_view'   => ( 'VIEW' === $r['Comment'] ),
				'engine'    => (string) $r['Engine'],
				'rows'      => (int) $r['Rows'],
				'data'      => $data,
				'index'     => $idx,
				'total'     => $data + $idx,
				'collation' => (string) $r['Collation'],
				'updated'   => (string) $r['Update_time'],
			);
		}
		return $out;
	}

	/**
	 * @param array[] $tables Result of all().
	 */
	public static function summary( array $tables ) {
		$sum = array(
			'count'  => count( $tables ),
			'size'   => 0,
			'core'   => 0,
			'plugin' => 0,
			'other'  => 0,
		);
		foreach ( $tables as $t ) {
			$sum['size'] += $t['total'];
			++$sum[ $t['group'] ];
		}
		return $sum;
	}
}
