<?php
/**
 * 待发箱。本期 hold 模式：只存不发。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

/**
 * 写入待发箱；同一 event_id 重复写入不报错也不重复（浏览器可能重试同一 ID）。
 * 返回 true = 新写入，false = 已存在。
 */
function hudan_outbox_put( array $event, string $lane ): bool {
	global $wpdb;
	$now = time();
	$n   = $wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . hudan_table( 'hd_outbox' ) . ' (event_id, lane, payload, status, attempts, next_attempt_at, created_at) VALUES (%s, %s, %s, %s, 0, %d, %d)', // phpcs:ignore
			$event['event_id'],
			$lane,
			hudan_json( $event ),
			'pending',
			$now,
			$now
		)
	);
	if ( false === $n ) {
		throw new RuntimeException( 'outbox_write_failed' );
	}
	$new = 1 === (int) $n;
	if ( $new ) {
		hudan_wp_stats_offer( $event, $now ); // 新写入的事件同时交给站内统计多写一份；那一份写不成不影响这里（wp_stats.php）
	}
	return $new;
}

function hudan_outbox_stats(): array {
	global $wpdb;
	$t    = hudan_table( 'hd_outbox' );
	$rows = $wpdb->get_results( "SELECT lane, status, COUNT(*) n, MIN(created_at) oldest FROM {$t} GROUP BY lane, status", ARRAY_A ); // phpcs:ignore
	$l    = hudan_table( 'hd_lead_submission' );
	return array(
		'outbox' => $rows ?: array(),
		'leads'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l}" ), // phpcs:ignore
		'leads_unqueued' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l} WHERE queued_at IS NULL" ), // phpcs:ignore
	);
}

/** 定时任务入口。hold 模式不外发，只记一次最近检查时间。 */
function hudan_outbox_flush(): array {
	$c = hudan_config();
	update_option( 'hudan_last_flush_check', time(), false );
	if ( 'send' !== $c['mode'] ) {
		return array( 'mode' => 'hold', 'sent' => 0 );
	}
	// 以后实现：签名上报、租约、退避重试。未实现前不外发任何数据。
	return array( 'mode' => 'send', 'sent' => 0, 'note' => 'sender_not_implemented' );
}
