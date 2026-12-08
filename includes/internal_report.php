<?php
/**
 * 自己人对照表："登录着后台的浏览器自动算自己人"这条规矩，让"外部真人"少算了哪些访问。上线核对用，只读事件表。
 * 不依赖任何 CMS。兼容 PHP 7.4。依赖 stats_schema.php（$db 的约定）、stats_tidy.php（hudan_stats_in）、
 * stats_query.php（"是不是机器""是不是后台阶段事件"两个条件，只用不改）。
 *
 * 服务器把一条事件改成自己人时，会在事件表的 props 里留一个标记 _internal_by = admin（见 collect_core.php、stats_store.php）。
 * 访客自己起的参数名必须以字母开头，写不出这个键；参数的值存进去时引号是转义过的，也凑不出这段字。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_INTERNAL_REPORT_ROWS = 200;

/**
 * 最近 $days 天（限在 1 到 90，按事件入库的时刻往回数）里，带访问编号、不是机器的事件：
 *   after   现在的口径：至少有一条"不是自己人"的事件的访问有几次、访客有几个
 *   before  不这样算的话：把带标记的事件也当成不是自己人
 *   diff    只在 before 里的那些访问（整次访问没有一条外部事件，又至少有一条带标记的）：
 *           session_id、start 这段时间里最早一条事件的时刻、entry 最早入库的那条事件的页面、events 事件条数。
 *           按 start 倒序，最多 200 行；还有更多时 more 为真
 * 数据库出错抛 RuntimeException（来自 $db 回调）。
 */
function hudan_internal_report( array $db, int $now, int $days ): array {
	$days  = max( 1, min( 90, $days ) );
	$event = call_user_func( $db['table'], 'hd_event' );
	// 下划线在 LIKE 里是"任意一个字符"，这里要它只当下划线
	$mark  = "(is_internal = 1 AND props LIKE '%\"!_internal!_by\":\"admin\"%' ESCAPE '!')";
	$base  = 'created_at > ' . ( $now - $days * 86400 ) . ' AND created_at <= ' . $now . ' AND session_id IS NOT NULL AND '
		. hudan_q_not_backoffice( $db ) . ' AND NOT ' . HUDAN_Q_IS_BOT;
	$count = function ( string $who ) use ( $db, $event, $base ): array {
		$r = call_user_func( $db['rows'], 'SELECT COUNT(DISTINCT session_id) AS s, COUNT(DISTINCT visitor_id) AS v FROM ' . $event . ' WHERE ' . $base . ' AND ' . $who );
		return array( 'sessions' => (int) ( $r[0]['s'] ?? 0 ), 'visitors' => (int) ( $r[0]['v'] ?? 0 ) );
	};
	$after  = $count( 'is_internal = 0' );
	$before = $count( '(is_internal = 0 OR ' . $mark . ')' );
	$rows   = call_user_func(
		$db['rows'],
		'SELECT session_id, MIN(created_at) AS t0, COUNT(*) AS n FROM ' . $event . ' WHERE ' . $base
		. ' GROUP BY session_id HAVING SUM(is_internal = 0) = 0 AND SUM(' . $mark . ') > 0 ORDER BY t0 DESC, session_id DESC LIMIT ' . ( HUDAN_INTERNAL_REPORT_ROWS + 1 )
	);
	$more   = count( $rows ) > HUDAN_INTERNAL_REPORT_ROWS;
	$rows   = array_slice( $rows, 0, HUDAN_INTERNAL_REPORT_ROWS );
	$entry  = array();
	if ( $rows ) {
		$first = call_user_func(
			$db['rows'],
			'SELECT e.session_id, e.path FROM ' . $event . ' e JOIN (SELECT MIN(id) AS mid FROM ' . $event . ' WHERE session_id IN '
			. hudan_stats_in( $db, array_column( $rows, 'session_id' ) ) . ' AND ' . $base . ' AND path IS NOT NULL GROUP BY session_id) x ON e.id = x.mid'
		);
		foreach ( $first as $r ) {
			$entry[ (string) $r['session_id'] ] = (string) $r['path'];
		}
	}
	$diff = array();
	foreach ( $rows as $r ) {
		$sid    = (string) $r['session_id'];
		$diff[] = array( 'session_id' => $sid, 'start' => (int) $r['t0'], 'entry' => $entry[ $sid ] ?? null, 'events' => (int) $r['n'] );
	}
	return array( 'days' => $days, 'before' => $before, 'after' => $after, 'diff' => $diff, 'more' => $more );
}
