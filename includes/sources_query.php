<?php
/**
 * 后台"来源与广告参数"栏目的查询。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 stats_query.php、stats_tidy.php、stats_visit.php（读访问小结、时间范围和"访客"的条件）、channel.php、channel_store.php、links.php（这个文件自己引）。
 * 由 stats_api.php 引进来；调用这里的函数时上面几个文件都已经加载。
 *
 * 一次访问的来源是它第一条带渠道的事件上的那一组（渠道、来源网站、来源、媒介、广告系列），和概览的算法一样。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/links.php'; // 链接台账："登记过没有"要查它

const HUDAN_SOURCES_LIMIT = 200; // 一个标签最多给几行

/**
 * 把一批事件（$where 是事件表上的条件）按访问归好，一次访问交给 $fn 一回。事件按收到时间、编号的顺序读，一页一页读。
 * 交出去的是 array( 'anon' => 是不是没有访问编号的事件, 'ch'、'ref'、'source'、'medium'、'campaign'、'term'、'content'、'click' => 第一条带渠道的事件上的
 * 渠道、来源网站、UTM 五个参数、点击编号的类型（没有是 null）, 'leads' => 询盘条数 )。
 */
function hudan_sources_fold( array $db, string $where, callable $fn ): void {
	$sql = 'SELECT id, event_id, created_at, name, session_id, ch, ch_ref, ch_source, ch_medium, ch_campaign, ch_term, ch_content, click_id FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE ' . $where;
	$S   = array();
	$c   = -1;
	$i   = 0;
	do {
		$rows = call_user_func( $db['rows'], $sql . ' AND (created_at > ' . $c . ' OR (created_at = ' . $c . ' AND id > ' . $i . ')) ORDER BY created_at, id LIMIT ' . HUDAN_Q_PAGE );
		foreach ( $rows as $x ) {
			$k = hudan_q_session_key( $x );
			if ( ! isset( $S[ $k ] ) ) {
				$S[ $k ] = array( 'anon' => null === $x['session_id'], 'ch' => null, 'ref' => null, 'source' => null, 'medium' => null, 'campaign' => null, 'term' => null, 'content' => null, 'click' => null, 'leads' => 0 );
			}
			if ( null === $S[ $k ]['ch'] && null !== $x['ch'] ) {
				$S[ $k ] = array( 'ch' => $x['ch'], 'ref' => $x['ch_ref'], 'source' => $x['ch_source'], 'medium' => $x['ch_medium'], 'campaign' => $x['ch_campaign'], 'term' => $x['ch_term'], 'content' => $x['ch_content'], 'click' => $x['click_id'] ) + $S[ $k ];
			}
			if ( 'generate_lead' === $x['name'] ) {
				$S[ $k ]['leads']++;
			}
			$c = (int) $x['created_at'];
			$i = (int) $x['id'];
		}
	} while ( count( $rows ) === HUDAN_Q_PAGE );
	foreach ( $S as $v ) {
		call_user_func( $fn, $v );
	}
}

/**
 * 把这次查询范围里的访问一次一次交给 $fn（交出去的东西见 hudan_sources_fold）。返回实际生效的时间范围（hudan_q_range 的结果）。
 * $in 的 who、range、from、to 和概览的含义一样：时间范围和"访客"是按每一条事件切的。
 * 访问小结能用时读小结（一次访问一行，快）；拆不干净的访问、还没整理到的访问照旧从事件现算，和概览读小结的那条路是同一个办法（hudan_q_visit_plan）。
 * 小结用不了时全部从事件现算，结果一样，只是慢。
 */
function hudan_sources_walk( array $db, array $in, callable $fn ): array {
	$plan = null;
	try {
		$plan = hudan_q_visit_plan( $db, $in );
	} catch ( \RuntimeException $e ) {
		hudan_q_visit_failed( $db, $e ); // 小结过时了、表坏了：记下来，这一次从事件现算
	}
	$who   = null === $plan ? hudan_q_who( $in['who'] ?? null ) : $plan['who'];
	$range = null === $plan ? hudan_q_range( hudan_q_meta( $db ), $in ) : $plan['range'];
	$where = hudan_q_range_where( $db, $range );
	if ( null === $where ) {
		return $range; // 库里没有事件
	}
	$where .= hudan_q_who_where( $who );
	if ( null === $plan ) {
		hudan_sources_fold( $db, $where, $fn );
		return $range;
	}
	// 1. 拆得干净的访问：读小结
	$cls   = array( 'all' => null, 'bot' => '1, 3', 'real' => '0, 2', 'ext' => '0' );
	$clean = hudan_q_visit_clean( $db, $range, $cls[ $who ] );
	$skip  = $plan['side'] + $plan['anon'];
	$sql   = 'SELECT visitor_id, skey, ch, ch_ref, ch_source, ch_medium, ch_campaign, ch_term, ch_content, click_id, leads FROM ' . call_user_func( $db['table'], 'hd_visit' ) . ' WHERE ' . $clean;
	$v     = '';
	$k     = '';
	do {
		$ev   = call_user_func( $db['esc'], $v );
		$rows = call_user_func( $db['rows'], $sql . ' AND visitor_id >= ' . $ev . ' AND (visitor_id > ' . $ev . ' OR skey > ' . call_user_func( $db['esc'], $k ) . ') ORDER BY visitor_id, skey LIMIT ' . HUDAN_Q_VISIT_PAGE );
		foreach ( $rows as $r ) {
			$v = (string) $r['visitor_id'];
			$k = (string) $r['skey'];
			if ( ! isset( $skip[ $k ] ) ) {
				call_user_func( $fn, array( 'anon' => hudan_q_is_anon( $k ), 'ch' => $r['ch'], 'ref' => $r['ch_ref'], 'source' => $r['ch_source'], 'medium' => $r['ch_medium'], 'campaign' => $r['ch_campaign'], 'term' => $r['ch_term'], 'content' => $r['ch_content'], 'click' => $r['click_id'], 'leads' => (int) $r['leads'] ) );
			}
		}
	} while ( count( $rows ) === HUDAN_Q_VISIT_PAGE );
	// 2. 其余的（旁路）：从事件现算
	foreach ( array_chunk( array_keys( $plan['side'] ), HUDAN_Q_SIDE_CHUNK ) as $sids ) {
		hudan_sources_fold( $db, $where . ' AND session_id IN ' . hudan_stats_in( $db, array_map( 'strval', $sids ) ), $fn );
	}
	if ( $plan['anon'] ) {
		hudan_sources_fold( $db, $where . ' AND session_id IS NULL AND id > ' . $plan['after'], $fn );
	}
	return $range;
}

/** 一个标签有哪几列是"键"（分组用的那几项）。 */
const HUDAN_SOURCES_COLS = array(
	'channel'  => array( 'ch' ),
	'source'   => array( 'source', 'ch' ),
	'campaign' => array( 'campaign', 'source', 'medium', 'ch' ),
	'utm'      => array( 'source', 'medium', 'campaign', 'content', 'term', 'ch' ),
	'click'    => array( 'click', 'ch' ),
	'pending'  => array( 'source', 'medium', 'campaign' ),
);

/** 几段文字拼成一个分组的键（用 "\x1f" 连；文字里万一有这个字符，换成空格）。 */
function hudan_sources_key( array $parts ): string {
	return implode( "\x1f", array_map( function ( $p ): string {
		return str_replace( "\x1f", ' ', (string) $p );
	}, $parts ) );
}

/**
 * "来源与广告参数"栏目的一个标签。$in['tab'] 是哪个标签；who、range、from、to 同概览（时间范围和"访客"筛选）。
 * 来源、媒介、广告系列这些值一律按小写、去掉首尾空格分组。一次访问的渠道没有时记成 unassigned（和后台别处显示的一样）。
 *   channel   渠道：每个渠道的访问。行：ch（没有访问编号、又没有渠道的询盘记成 unknown）
 *   source    来源：有来源的访问（没有 utm_source 时来源就是来源网站）。行：source、ch
 *   campaign  广告系列：带了广告系列的访问。行：campaign、source、medium、ch、registered
 *   utm       UTM 明细：带了 UTM 的访问，五个参数分开。行：source、medium、campaign、content、term、ch、registered
 *   click     点击编号：带着广告点击编号的访问。行：click（编号的类型）、ch。编号是访客最近 90 天里点广告留下的，不一定是这一次访问点的
 *   pending   待归类：带了 UTM、但对不上任何规则的访问（渠道是 unassigned）。完全没有来源信息的不在里面。行：source、medium、campaign、registered
 * 每行另有 sessions 访问数、leads 询盘数（连没有访问编号的询盘也算）。registered = 链接台账里有没有登记过这一组来源、媒介、广告系列。
 * 行按访问数从多到少排，最多 HUDAN_SOURCES_LIMIT 行。
 * 返回 tab、mode（这个站的渠道现在由谁判）、range（实际生效的时间范围）、rows、more（没给全）、pending（待归类一共几组，给标签上的数字用）。
 * 渠道由浏览器判的站没有"对不上规则"这回事：pending 是 0；待归类标签 rows 是空的，多一项 needs_server_mode: true。
 */
function hudan_sources_tab( array $db, array $in ): array {
	$tab    = isset( $in['tab'] ) && isset( HUDAN_SOURCES_COLS[ $in['tab'] ] ) ? (string) $in['tab'] : 'channel';
	$mode   = hudan_channel_mode( $db );
	$server = 'server' === $mode;
	$out    = array( 'tab' => $tab, 'mode' => $mode, 'range' => null, 'rows' => array(), 'more' => false, 'pending' => 0 );
	if ( 'pending' === $tab && ! $server ) {
		$out['range']             = hudan_q_range( hudan_q_meta( $db ), $in );
		$out['needs_server_mode'] = true;
		return $out;
	}
	$G            = array(); // 这个标签的组：键 => array( 访问数, 询盘数 )
	$P            = array(); // 待归类的组（只记有哪些）
	$out['range'] = hudan_sources_walk(
		$db,
		$in,
		function ( array $v ) use ( &$G, &$P, $tab, $server ): void {
			$s    = hudan_channel_norm( $v['source'] );
			$m    = hudan_channel_norm( $v['medium'] );
			$c    = hudan_channel_norm( $v['campaign'] );
			$ch   = null === $v['ch'] ? 'unassigned' : (string) $v['ch'];
			$utm  = hudan_channel_has_utm( $v );
			$wait = $server && 'unassigned' === $v['ch'] && $utm;
			if ( $wait ) {
				$P[ hudan_sources_key( array( $s, $m, $c ) ) ] = true;
			}
			$key = null;
			if ( 'channel' === $tab ) {
				$key = null === $v['ch'] && $v['anon'] ? HUDAN_Q_UNKNOWN : $ch;
			} elseif ( 'source' === $tab ) {
				$key = '' === $s ? null : hudan_sources_key( array( $s, $ch ) );
			} elseif ( 'campaign' === $tab ) {
				$key = '' === $c ? null : hudan_sources_key( array( $c, $s, $m, $ch ) );
			} elseif ( 'utm' === $tab ) {
				$key = $utm ? hudan_sources_key( array( $s, $m, $c, hudan_channel_norm( $v['content'] ), hudan_channel_norm( $v['term'] ), $ch ) ) : null;
			} elseif ( 'click' === $tab ) {
				$key = null === $v['click'] || '' === $v['click'] ? null : hudan_sources_key( array( $v['click'], $ch ) );
			} elseif ( $wait ) {
				$key = hudan_sources_key( array( $s, $m, $c ) );
			}
			if ( null === $key ) {
				return;
			}
			if ( ! isset( $G[ $key ] ) ) {
				$G[ $key ] = array( 0, 0 );
			}
			$G[ $key ][0] += $v['anon'] ? 0 : 1;
			$G[ $key ][1] += $v['leads'];
		}
	);
	$out['pending'] = count( $P );
	uksort(
		$G,
		function ( $a, $b ) use ( $G ): int {
			return ( $G[ $b ][0] <=> $G[ $a ][0] ) ?: ( $G[ $b ][1] <=> $G[ $a ][1] ) ?: strcmp( (string) $a, (string) $b );
		}
	);
	$cols  = HUDAN_SOURCES_COLS[ $tab ];
	$known = in_array( $tab, array( 'campaign', 'utm', 'pending' ), true ) ? hudan_link_registered( $db ) : null;
	foreach ( array_slice( $G, 0, HUDAN_SOURCES_LIMIT, true ) as $key => $g ) {
		$row = array_combine( $cols, explode( "\x1f", (string) $key ) ) + array( 'sessions' => $g[0], 'leads' => $g[1] );
		if ( null !== $known ) {
			$row['registered'] = isset( $known[ hudan_link_key( $row['source'], $row['medium'], $row['campaign'] ) ] );
		}
		$out['rows'][] = $row;
	}
	$out['more'] = count( $G ) > HUDAN_SOURCES_LIMIT;
	return $out;
}

/** "待归类"标签（见 hudan_sources_tab）。 */
function hudan_sources_pending( array $db, array $in ): array {
	return hudan_sources_tab( $db, array( 'tab' => 'pending' ) + $in );
}

/** "广告系列"标签（见 hudan_sources_tab）。 */
function hudan_sources_campaign( array $db, array $in ): array {
	return hudan_sources_tab( $db, array( 'tab' => 'campaign' ) + $in );
}
