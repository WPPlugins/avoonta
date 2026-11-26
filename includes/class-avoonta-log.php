<?php
/**
 * The activity log: one row per lead, the last 200 kept. Phones are stored
 * masked. The lead payload waits in the row only until it is sent or fails
 * for good, then it is deleted.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activity log table.
 */
final class Avoonta_Log {

	const DB_VERSION     = '1';
	const OPT_DB_VERSION = 'avoonta_db_version';

	/**
	 * Table name with the site prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'avoonta_log';
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  source varchar(32) NOT NULL DEFAULT '',
  form_id varchar(64) NOT NULL DEFAULT '',
  form_title varchar(191) NOT NULL DEFAULT '',
  phone_masked varchar(32) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  order_id varchar(64) NOT NULL DEFAULT '',
  is_test tinyint(1) NOT NULL DEFAULT 0,
  http_code smallint(5) unsigned NOT NULL DEFAULT 0,
  error varchar(255) NOT NULL DEFAULT '',
  idem_key varchar(80) NOT NULL DEFAULT '',
  payload longtext NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset};"
		);
		update_option( self::OPT_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Installs the table when missing or outdated (also covers multisite
	 * sites created after activation).
	 */
	public static function maybe_install() {
		if ( get_option( self::OPT_DB_VERSION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Adds a row and keeps only the newest LOG_LIMIT rows.
	 *
	 * @param array $row Column values.
	 * @return int Row id (0 on failure).
	 */
	public static function insert( array $row ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array_merge(
			array(
				'created_at' => $now,
				'updated_at' => $now,
			),
			$row
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table.
		$ok = $wpdb->insert( self::table(), $row );
		$id = $ok ? (int) $wpdb->insert_id : 0;
		self::prune();
		return $id;
	}

	/**
	 * Updates a row.
	 *
	 * @param int   $id     Row id.
	 * @param array $fields Column values.
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Moves a row from $from statuses to "sending", atomically. Returns false
	 * when another process took it first.
	 *
	 * @param int   $id   Row id.
	 * @param array $from Allowed current statuses.
	 * @return bool
	 */
	public static function claim( $id, array $from ) {
		global $wpdb;
		$table        = self::table();
		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
		$args         = array_merge( array( current_time( 'mysql', true ), (int) $id ), $from );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table, placeholders built above.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'sending', updated_at = %s WHERE id = %d AND status IN ({$placeholders})", $args ) );
		return 1 === (int) $changed;
	}

	/**
	 * One row as an array, or null.
	 *
	 * @param int $id Row id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The newest rows, without payloads.
	 *
	 * @param int $limit Rows.
	 * @return array
	 */
	public static function recent( $limit = Avoonta_Core::LOG_LIMIT ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, updated_at, source, form_id, form_title, phone_masked, status, attempts, order_id, is_test, http_code, error FROM {$table} ORDER BY id DESC LIMIT %d", (int) $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Deletes rows older than the newest LOG_LIMIT.
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table.
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", Avoonta_Core::LOG_LIMIT - 1 ) );
		if ( $cutoff ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id < %d", (int) $cutoff ) );
		}
	}

	/**
	 * Drops the table (uninstall).
	 */
	public static function drop() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- removing our own table.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}
