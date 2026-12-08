<?php
/**
 * 建表：表前缀跟着网站走。
 * 不用 dbDelta：它会改写 varbinary/字符集等细节。表已存在则不动。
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

function hudan_install(): void {
	global $wpdb;
	foreach ( hudan_schema_sql() as $sql ) {
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- 固定语句
	}
	// 站内统计的三张表和站点编号（wp_stats.php）。建不成时不记成"已升级"：版本号后面带上"几点以后再试"，到时间由 hudan_maybe_upgrade() 再试一次
	$ok = hudan_wp_stats_install();
	update_option( 'hudan_db_version', $ok ? HUDAN_DB_VERSION : HUDAN_DB_VERSION . ':retry:' . ( time() + HUDAN_INSTALL_RETRY_S ), false );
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
