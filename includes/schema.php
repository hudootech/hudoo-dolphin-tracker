<?php
/**
 * 建表：表前缀跟着网站走。
 * 不用 dbDelta：已有的表它会拿列的写法逐项比，比不上就改表（varbinary、按列指定的字符集它比不准）。这里用 CREATE TABLE IF NOT EXISTS，表已存在则不动，建完逐张查在不在。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function hudan_table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'hudan_' . substr( $name, 3 ); // hd_event → hudan_event
}

function hudan_schema_sql(): array {
	$outbox = hudan_table( 'hd_outbox' );
	$lead   = hudan_table( 'hd_lead_submission' );
	return array(
		"CREATE TABLE IF NOT EXISTS {$outbox} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  event_id char(36) NOT NULL,
  lane varchar(8) NOT NULL,
  payload longtext NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  attempts int unsigned NOT NULL DEFAULT 0,
  next_attempt_at bigint unsigned NOT NULL,
  lease_token char(36) DEFAULT NULL,
  lease_until bigint unsigned DEFAULT NULL,
  created_at bigint unsigned NOT NULL,
  sent_at bigint unsigned DEFAULT NULL,
  last_error_code varchar(64) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_event (event_id),
  KEY ix_pending (lane, status, next_attempt_at, id),
  KEY ix_lease (status, lease_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS {$lead} (
  project_id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  form_id varbinary(512) NOT NULL,
  source_submission_id varbinary(255) NOT NULL,
  lead_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_payload longtext NOT NULL,
  submitted_at bigint unsigned NOT NULL,
  created_at bigint unsigned NOT NULL,
  queued_at bigint unsigned DEFAULT NULL,
  PRIMARY KEY (project_id, form_id, source_submission_id),
  UNIQUE KEY uq_hd_lead_id (lead_id),
  UNIQUE KEY uq_hd_lead_event (event_id),
  KEY ix_hd_submission_cleanup (submitted_at, queued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
	);
}

/**
 * 建表、补表。启用插件时、插件版本变化时调用。不往页面上输出任何东西（启用插件时的输出会让 WordPress 报"意外的输出"）。
 * 每张表建完都查一遍在不在；有一张不在，就不记成"已升级"：版本号后面带上"几点以后再试"，到时间由 hudan_maybe_upgrade() 再试一次，
 * 数据库给的出错说明存进 hudan_install_error，后台顶部的提示（hudan_install_notice）里给管理员看，并给一个"重试"按钮。
 */
function hudan_install(): void {
	global $wpdb;
	$err  = '';
	$prev = $wpdb->suppress_errors( true );
	foreach ( array( 'hd_outbox', 'hd_lead_submission' ) as $i => $name ) {
		$table = hudan_table( $name );
		$sql   = str_replace( "CREATE TABLE IF NOT EXISTS {$table} (", 'CREATE TABLE IF NOT EXISTS %i (', hudan_schema_sql()[ $i ] );
		// 网站本身用 utf8mb4 时，排序规则跟网站走；不是时照旧用 utf8mb4（询盘内容里可能有表情符号）
		if ( 'utf8mb4' === $wpdb->charset ) {
			$sql = str_replace( 'DEFAULT CHARSET=utf8mb4', $wpdb->get_charset_collate(), $sql );
		}
		$wpdb->query( $wpdb->prepare( $sql, $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- 插件自带的固定建表语句，表名是占位符
		$said = (string) $wpdb->last_error; // 下一条语句会把它清掉，先记下
		if ( '' === $err && ! hudan_table_exists( $table ) ) {
			$err = '' !== $said ? $said : 'table ' . $table . ' was not created';
		}
	}
	$wpdb->suppress_errors( $prev );
	// 站内统计的表和站点编号（wp_stats.php）
	$stats = hudan_wp_stats_install();
	$err   = '' !== $err ? $err : $stats;
	update_option( 'hudan_db_version', '' === $err ? HUDAN_DB_VERSION : HUDAN_DB_VERSION . ':retry:' . ( time() + HUDAN_INSTALL_RETRY_S ), false );
	if ( '' === $err ) {
		delete_option( 'hudan_install_error' );
	} else {
		update_option( 'hudan_install_error', substr( $err, 0, 300 ), false );
	}
}

/** 这张表在不在（$table 是带前缀的全名）。 */
function hudan_table_exists( string $table ): bool {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 查表在不在，不能走缓存
}

/** 统计表建不成时，隔多久再试一次。每次页面加载都试的话，一个建不了表的站每个请求都要多跑几条失败的语句。 */
const HUDAN_INSTALL_RETRY_S = 600;

function hudan_maybe_upgrade(): void {
	$v = (string) get_option( 'hudan_db_version' );
	if ( HUDAN_DB_VERSION === $v ) {
		return;
	}
	if ( 0 === strpos( $v, HUDAN_DB_VERSION . ':retry:' ) && time() < (int) substr( $v, strlen( HUDAN_DB_VERSION . ':retry:' ) ) ) {
		return; // 上次没建成，还没到再试的时间
	}
	hudan_install();
}
