<?php
/**
 * 询盘建档：成功钩子与补扫共用。这里是依赖 WordPress 的部分；
 * 纯函数（解析快照、组装事件、建档流程）在 lead_core.php，与迅睿对接层共用。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/lead_core.php';

/**
 * 建档并入待发箱。并发或重复调用只产生一条档案、一条 generate_lead。
 * 流程在 lead_core.php 的 hudan_record_lead_with()，这里只提供 WordPress 的数据库读写。
 * 返回 ['lead_id'=>..., 'event_id'=>..., 'created'=>bool]
 */
function hudan_record_lead( array $a ): array {
	global $wpdb;
	$t = hudan_table( 'hd_lead_submission' );
	return hudan_record_lead_with(
		hudan_config(),
		$a,
		array(
			// 站内统计那一份不在事务里写：事务期间先攒着，提交成功以后再写，退回就丢掉（wp_stats.php）
			'begin'      => function () use ( $wpdb ) {
				$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 事务，只能直接发
				hudan_wp_stats_hold();
			},
			'commit'     => function () use ( $wpdb ) {
				$ok = $wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 事务，只能直接发
				hudan_wp_stats_release( false !== $ok );
			},
			'rollback'   => function () use ( $wpdb ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 事务，只能直接发
				hudan_wp_stats_release( false );
			},
			'find'       => function ( $project_id, $form_id, $source_submission_id ) use ( $wpdb, $t ) {
				return $wpdb->get_row( $wpdb->prepare( 'SELECT lead_id, event_id, event_payload FROM %i WHERE project_id=%s AND form_id=%s AND source_submission_id=%s FOR UPDATE', $t, $project_id, $form_id, $source_submission_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 插件自己的表，事务里加锁读，不能走缓存
			},
			'insert'     => function ( array $r ) use ( $wpdb, $t ) {
				$n = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 插件自己的表
					$wpdb->prepare(
						'INSERT IGNORE INTO %i (project_id, form_id, source_submission_id, lead_id, event_id, event_payload, submitted_at, created_at) VALUES (%s,%s,%s,%s,%s,%s,%d,%d)',
						$t,
						$r['project_id'],
						$r['form_id'],
						$r['source_submission_id'],
						$r['lead_id'],
						$r['event_id'],
						$r['event_payload'],
						$r['submitted_at'],
						$r['created_at']
					)
				);
				return 1 === (int) $n;
			},
			'outbox_put' => 'hudan_outbox_put',
		)
	);
}

/** 某个文章 / 页面的页面分类。 */
function hudan_page_for_url( string $url ): array {
	$c       = hudan_config();
	$post_id = url_to_postid( $url );
	$type    = 'list';
	if ( untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
		$type = 'home';
	} elseif ( $post_id ) {
		$pt = get_post_type( $post_id );
		if ( 'post' === $pt ) {
			$type = 'blog';
		} elseif ( 'page' === $pt ) {
			$slug = (string) get_post_field( 'post_name', $post_id );
			$type = preg_match( '/contact|lianxi|联系/i', $slug ) ? 'contact' : ( preg_match( '/privacy|terms|cookie|legal|隐私/i', $slug ) ? 'legal' : 'about' );
		}
	}
	return array(
		'page_path'     => hudan_clean_path( $url ),
		'page_type'     => $type,
		'content_group' => $c['content_group'],
		'page_language' => hudan_page_language(),
	);
}
