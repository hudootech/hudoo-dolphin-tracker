<?php
/**
 * 共用核心："事件与转化"栏目的查询。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 stats_query.php（时间范围、"看谁"）、stats_tidy.php（hudan_stats_in）。
 *
 * 口径：
 *   - 各事件：次数、人数。和概览里"事件"面板同一个算法：按事件筛时间和"看谁"，后台阶段的事件不算，没有访客编号的事件算次数不算人。
 *   - 漏斗按人，每一格是"做到这一步或更后面的人"：来访 → 联系动作 → 开始填表 → 询盘。所以一定从大到小，最后一格是提交过询盘的人数。
 *     没有访客编号的询盘（访客没同意追踪）不算人，另外数（anon_leads），页面上写明。
 *   - 询盘前看过的页面：范围内（服从"看谁"）提交过询盘的访客，取他在范围内最后一次询盘的时间，数他在这之前看过的页面，按人数排，前 20。
 *     "之前"不限时间范围、也不按"看谁"筛：B2B 的访客常常隔几天才询盘；他前几次没有动作的访问会被判成机器，那些页面也是他看的。
 *
 * 两条路，结果逐项相同（测试 7.7 管着）：
 *   hudan_q_events_visit  读访问小结表（每次访问一行，事件名和条数已经记好），和概览用的是同一套读法。50 万条事件的库上不到 1 秒。
 *   hudan_q_events_scan   从事件表现算。小结用不了的时候（刚升级还在补、有人直接动过事件表）走这条，慢（50 万条事件要 4 秒多）但数字一样。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_EV_CONTACT   = array( 'cta_click', 'email_click', 'phone_click', 'whatsapp_click', 'wechat_qr_view', 'contact_copy', 'chat_start', 'inquiry_open' ); // 算"联系动作"的事件
const HUDAN_EV_PAGES_MAX = 20; // "询盘前看过的页面"最多几行

/**
 * $in：range、from、to（同概览）、who（不给是外部真人）。概览里点出来的那些筛选不管。
 * 返回 events（[{name, count, visitors}]，按次数从多到少）、funnel（[{step: visit|contact|form|lead, visitors}]）、anon_leads、lead_pages（[{path, visitors}]）。
 * 先读小结；读不了、读出错（记下来，见 hudan_q_visit_failed）就从事件表现算。
 */
function hudan_q_events( array $db, array $in ): array {
	try {
		$out = hudan_q_events_visit( $db, $in );
	} catch ( \RuntimeException $e ) {
		$out = null;
		hudan_q_visit_failed( $db, $e );
	}
	return null === $out ? hudan_q_events_scan( $db, $in ) : $out;
}

/** 把"事件名 => array( 次数, 人数 )"排成应答的样子：按次数从多到少，同样次数按名字。 */
function hudan_events_rows( array $ev ): array {
	$out = array();
	foreach ( $ev as $name => $x ) {
		$out[] = array( 'name' => (string) $name, 'count' => $x[0], 'visitors' => $x[1] );
	}
	usort(
		$out,
		function ( array $a, array $b ): int {
			return $b['count'] <=> $a['count'] ?: strcmp( $a['name'], $b['name'] );
		}
	);
	return $out;
}

/**
 * 读小结的那条路。小结用不了时返回 null；数据库出错抛 RuntimeException。
 * 用概览同一套读法（hudan_q_visit_plan、hudan_q_visit_walk）：它按访客编号的顺序，把每位访客在范围里的"事件名 => 条数"一段一段交出来。
 * 询盘前看过的页面：只有询盘的人才要查，按访客编号从事件表取（走 ix_visitor 索引），不扫全表。
 */
function hudan_q_events_visit( array $db, array $in ): ?array {
	foreach ( array_keys( $in ) as $k ) {
		if ( 0 === strpos( (string) $k, 'f_' ) ) {
			unset( $in[ $k ] ); // 概览里点出来的筛选不管
		}
	}
	$plan = hudan_q_visit_plan( $db, $in );
	if ( null === $plan ) {
		return null;
	}
	$ev      = array();                                                    // 事件名 => array( 次数, 人数 )
	$steps   = array( 'visit' => 0, 'contact' => 0, 'form' => 0, 'lead' => 0 );
	$anon    = 0;
	$leaders = array();                                                    // 提交过询盘的访客编号
	$cur     = null;                                                       // 正在数的这位访客
	$did     = array();                                                    // 他做过的事件名
	$contact = array_fill_keys( HUDAN_EV_CONTACT, true );
	$close   = function () use ( &$ev, &$steps, &$leaders, &$cur, &$did, $contact ): void {
		if ( null === $cur || '' === $cur || ! $did ) {
			return;
		}
		foreach ( $did as $name => $x ) {
			$ev[ $name ][1]++;
		}
		$l = isset( $did['generate_lead'] );
		$f = $l || isset( $did['form_start'] );
		$c = $f || array_intersect_key( $did, $contact );
		$steps['visit']++;
		$steps['contact'] += $c ? 1 : 0;
		$steps['form']    += $f ? 1 : 0;
		$steps['lead']    += $l ? 1 : 0;
		if ( $l ) {
			$leaders[] = $cur;
		}
	};
	hudan_q_visit_walk(
		$db,
		$plan,
		function (): void {
		},
		function ( string $v, bool $is_anon, array $days, array $pages, array $names ) use ( &$ev, &$anon, &$cur, &$did, $close ): void {
			if ( $v !== $cur ) {
				$close();
				$cur = $v;
				$did = array();
			}
			foreach ( $names as $name => $n ) {
				if ( ! isset( $ev[ $name ] ) ) {
					$ev[ $name ] = array( 0, 0 );
				}
				$ev[ $name ][0] += (int) $n;
				$did[ $name ]    = true;
			}
			if ( '' === $v ) {
				$anon += (int) ( $names['generate_lead'] ?? 0 );
			}
		}
	);
	$close();
	$funnel = array();
	foreach ( $steps as $k => $n ) {
		$funnel[] = array( 'step' => $k, 'visitors' => $n );
	}
	// 询盘前看过的页面：先取每位询盘的人在范围里最后一次询盘的时间，再取他们的浏览，在 PHP 里按路径逐字数人数
	$event = call_user_func( $db['table'], 'hd_event' );
	$where = hudan_q_range_where( $db, $plan['range'] );
	$seen  = array(); // 路径 => 访客编号的集合
	foreach ( null === $where ? array() : array_chunk( $leaders, HUDAN_Q_SIDE_CHUNK ) as $chunk ) {
		$in_v = hudan_stats_in( $db, $chunk );
		$last = array();
		foreach ( call_user_func( $db['rows'], 'SELECT visitor_id, MAX(created_at) AS t FROM ' . $event . ' WHERE visitor_id IN ' . $in_v . ' AND ' . $where . hudan_q_who_where( $plan['who'] ) . " AND name = 'generate_lead' GROUP BY visitor_id" ) as $r ) {
			$last[ (string) $r['visitor_id'] ] = (int) $r['t'];
		}
		foreach ( call_user_func( $db['rows'], 'SELECT visitor_id, path, created_at FROM ' . $event . ' WHERE visitor_id IN ' . $in_v . " AND name = 'page_view'" ) as $r ) {
			$v = (string) $r['visitor_id'];
			if ( isset( $last[ $v ] ) && (int) $r['created_at'] <= $last[ $v ] ) {
				$seen[ null === $r['path'] ? '/' : (string) $r['path'] ][ $v ] = true;
			}
		}
	}
	$pages = array();
	foreach ( $seen as $path => $set ) {
		$pages[] = array( 'path' => (string) $path, 'visitors' => count( $set ) );
	}
	usort(
		$pages,
		function ( array $a, array $b ): int {
			return $b['visitors'] <=> $a['visitors'] ?: strcmp( $a['path'], $b['path'] );
		}
	);
	return array( 'events' => hudan_events_rows( $ev ), 'funnel' => $funnel, 'anon_leads' => $anon, 'lead_pages' => array_slice( $pages, 0, HUDAN_EV_PAGES_MAX ) );
}

/** 从事件表现算的那条路（入参和返回同 hudan_q_events）。 */
function hudan_q_events_scan( array $db, array $in ): array {
	$out   = array( 'events' => array(), 'funnel' => array(), 'anon_leads' => 0, 'lead_pages' => array() );
	$where = hudan_q_range_where( $db, hudan_q_range( hudan_q_meta( $db ), $in ) );
	$steps = array( 'visit' => 0, 'contact' => 0, 'form' => 0, 'lead' => 0 );
	if ( null === $where ) {
		foreach ( $steps as $k => $n ) {
			$out['funnel'][] = array( 'step' => $k, 'visitors' => 0 );
		}
		return $out;
	}
	$where .= hudan_q_who_where( hudan_q_who( $in['who'] ?? null ) );
	$event  = call_user_func( $db['table'], 'hd_event' );
	foreach ( call_user_func( $db['rows'], 'SELECT name, COUNT(*) AS n, COUNT(DISTINCT visitor_id) AS v FROM ' . $event . ' WHERE ' . $where . ' GROUP BY name ORDER BY n DESC, name' ) as $r ) {
		$out['events'][] = array( 'name' => (string) $r['name'], 'count' => (int) $r['n'], 'visitors' => (int) $r['v'] );
	}
	// 漏斗：每位访客做到了哪一步（做到后面的，前面的都算做到了）
	$contact = hudan_stats_in( $db, array_merge( HUDAN_EV_CONTACT, array( 'form_start', 'generate_lead' ) ) );
	$form    = hudan_stats_in( $db, array( 'form_start', 'generate_lead' ) );
	$f       = call_user_func(
		$db['rows'],
		'SELECT COUNT(*) AS visit, IFNULL(SUM(c), 0) AS contact, IFNULL(SUM(f), 0) AS form, IFNULL(SUM(l), 0) AS lead FROM (SELECT visitor_id, MAX(name IN ' . $contact . ') AS c, MAX(name IN ' . $form . ') AS f, '
		. "MAX(name = 'generate_lead') AS l FROM " . $event . ' WHERE ' . $where . ' AND visitor_id IS NOT NULL GROUP BY visitor_id) AS per'
	)[0];
	foreach ( $steps as $k => $n ) {
		$out['funnel'][] = array( 'step' => $k, 'visitors' => (int) $f[ $k ] );
	}
	$out['anon_leads'] = (int) call_user_func( $db['rows'], 'SELECT COUNT(*) AS n FROM ' . $event . ' WHERE ' . $where . " AND name = 'generate_lead' AND visitor_id IS NULL" )[0]['n'];
	// 询盘前看过的页面。时间范围、看谁的条件只用在里面那一层（挑出询盘的人），列名不带表名，外面那一层用 e. 区分。
	// 路径按字节逐字比（CAST … AS BINARY）：数据库默认不分大小写、不管结尾空格，会把 /Case 和 /case 并成一行，概览的页面面板是分开算的
	foreach ( call_user_func(
		$db['rows'],
		"SELECT CAST(IFNULL(e.path, '/') AS BINARY) AS p, COUNT(DISTINCT e.visitor_id) AS v FROM " . $event . ' e JOIN (SELECT visitor_id, MAX(created_at) AS t FROM ' . $event . ' WHERE ' . $where
		. " AND name = 'generate_lead' AND visitor_id IS NOT NULL GROUP BY visitor_id) AS l ON e.visitor_id = l.visitor_id WHERE e.name = 'page_view' AND e.created_at <= l.t GROUP BY p ORDER BY v DESC, p LIMIT " . HUDAN_EV_PAGES_MAX
	) as $r ) {
		$out['lead_pages'][] = array( 'path' => (string) $r['p'], 'visitors' => (int) $r['v'] );
	}
	return $out;
}
