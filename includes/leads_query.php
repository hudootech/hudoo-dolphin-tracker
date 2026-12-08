<?php
/**
 * 共用核心：询盘页的查询。询盘就是事件表里的 generate_lead 事件，分级在 hd_lead_mark（见 lead_mark.php）。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 stats_query.php（时间范围、"看谁"）、stats_store.php（hudan_stats_obj）、channel.php / channel_store.php（三个来源、由谁判）、lead_mark.php（分级）。
 *
 * 应答里不给：联系人（连密文也不给）、点击编号的值、询盘编号（lead_id）、表单记录编号。只从 props 里取 form_id，attr 只交给 channel.php 算来源。
 * 联系方式在网站自己的询盘记录里看：对接层给一个函数 $record_url( 表单编号, 表单记录编号 ): ?string，这里只把它算出来的网址交出去。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_LEADS_MAX       = 200; // 询盘列表一次最多几行
const HUDAN_LEAD_PAGES_MAX  = 100; // 询盘详情里"看过的页面"最多几条（取询盘前最近的这么多条）

/** 这个站现在怎么判渠道：服务器判时是自己加的规则，浏览器判时是 null（见 hudan_channel_lead_sources）。 */
function hudan_leads_rules( array $db ): ?array {
	$ctx = hudan_channel_ctx( $db );
	return null === $ctx ? null : $ctx['rules'];
}

/**
 * 把查出来的询盘事件行变成应答的样子。$rows 每行要有 event_id、created_at、visitor_id、country、props、attr，以及 hd_lead_mark 的 grade、mby、note、mwho、mat（没标过是 NULL）。
 * 来访次数、隔了几天、去后台的链接各用一条查询批量取（不是每行一条）。
 */
function hudan_leads_shape( array $db, array $rows, ?array $rules, ?callable $record_url, bool $with_path ): array {
	if ( ! $rows ) {
		return array();
	}
	$event = call_user_func( $db['table'], 'hd_event' );
	$nb    = hudan_q_not_backoffice( $db );
	// 每位访客的访问：访问编号 => 最早一条事件的时间；另外记这位访客最早一条事件的时间
	$vids  = array_values( array_unique( array_filter( array_column( $rows, 'visitor_id' ), 'is_string' ) ) );
	$visit = array();
	$first = array();
	if ( $vids ) {
		foreach ( call_user_func( $db['rows'], 'SELECT visitor_id, session_id, MIN(created_at) AS start FROM ' . $event . ' WHERE visitor_id IN ' . hudan_stats_in( $db, $vids ) . ' AND ' . $nb . ' GROUP BY visitor_id, session_id' ) as $r ) {
			$v           = (string) $r['visitor_id'];
			$first[ $v ] = min( $first[ $v ] ?? PHP_INT_MAX, (int) $r['start'] );
			if ( null !== $r['session_id'] ) {
				$visit[ $v ][] = (int) $r['start'];
			}
		}
	}
	// 表单记录编号：只在要算链接时才查；表单记录表不在（不该发生）时当作都没有
	$sub = array();
	if ( null !== $record_url ) {
		try {
			foreach ( call_user_func( $db['rows'], 'SELECT event_id, form_id, source_submission_id FROM ' . call_user_func( $db['table'], 'hd_lead_submission' ) . ' WHERE event_id IN ' . hudan_stats_in( $db, array_column( $rows, 'event_id' ) ) ) as $r ) {
				$sub[ (string) $r['event_id'] ] = array( (string) $r['form_id'], (string) $r['source_submission_id'] );
			}
		} catch ( \RuntimeException $e ) {
			$sub = array();
		}
	}
	$out = array();
	foreach ( $rows as $r ) {
		$t     = (int) $r['created_at'];
		$vid   = is_string( $r['visitor_id'] ) ? $r['visitor_id'] : null;
		$props = json_decode( (string) $r['props'], true );
		$attr  = hudan_stats_obj( json_decode( (string) $r['attr'], true ) );
		$path  = hudan_channel_lead_path( array( 'attribution' => $attr ), $rules );
		$three = hudan_channel_lead_sources( array( 'attribution' => $attr ), $rules );
		// 来访次数：这位访客开始时间不晚于询盘的访问；没有访客编号时算 1（就是这一次）
		$visits = 1;
		if ( null !== $vid && isset( $visit[ $vid ] ) ) {
			$visits = max( 1, count( array_filter( $visit[ $vid ], function ( $s ) use ( $t ) {
				return $s <= $t;
			} ) ) );
		}
		// 隔了几天：询盘自带的（从访客的首次来源算起，Cookie 里记着，最长 90 天）；没有时按这位访客在本站最早一条事件算
		$days = $attr['days_to_lead'] ?? null;
		if ( ! is_int( $days ) || $days < 0 ) {
			$days = null !== $vid && isset( $first[ $vid ] ) ? max( 0, intdiv( $t - $first[ $vid ], 86400 ) ) : 0;
		}
		$url = null;
		if ( null !== $record_url && isset( $sub[ $r['event_id'] ] ) ) {
			$u   = call_user_func( $record_url, $sub[ $r['event_id'] ][0], $sub[ $r['event_id'] ][1] );
			$url = is_string( $u ) && '' !== $u ? $u : null;
		}
		$row = array(
			'id'         => (string) $r['event_id'],
			't'          => $t,
			'country'    => null === $r['country'] ? null : (string) $r['country'],
			'form'       => is_array( $props ) && is_string( $props['form_id'] ?? null ) ? $props['form_id'] : null,
			'first'      => $three['first'],
			'last'       => $three['last'],
			'last_nd'    => $three['last_non_direct'],
			'visits'     => $visits,
			'days'       => $days,
			'grade'      => null === $r['grade'] ? 'pending' : (string) $r['grade'],
			'by'         => null === $r['mby'] ? null : (string) $r['mby'],
			'note'       => null === $r['note'] ? '' : (string) $r['note'],
			'who'        => null === $r['mwho'] ? null : (string) $r['mwho'],
			'at'         => null === $r['mat'] ? null : (int) $r['mat'],
			'record_url' => $url,
		);
		if ( $with_path ) {
			$row['path'] = $path;
		}
		$out[] = $row;
	}
	return $out;
}

/** 询盘事件连着它的分级一起读：要取的列，和两张表连起来的 FROM 部分（不带 WHERE）。 */
const HUDAN_LEADS_COLS = 'SELECT e.event_id, e.created_at, e.visitor_id, e.country, e.props, e.attr, m.grade, m.`by` AS mby, m.note, m.who AS mwho, m.at AS mat';
function hudan_leads_from( array $db ): string {
	return ' FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' e LEFT JOIN ' . call_user_func( $db['table'], 'hd_lead_mark' ) . ' m ON m.event_id = e.event_id';
}

/**
 * 询盘列表。$in：range、from、to（同概览）、who（不给是外部真人）、grade（六级之一时只列这一级；别的值当没给）。
 * 返回 total（符合条件的条数）、grades（六级各几条，服从时间和访客，不服从 grade）、rows（按时间从新到旧，最多 $limit 行，跳过 $offset 行）。
 */
function hudan_q_leads( array $db, array $in, int $limit, int $offset, ?callable $record_url = null ): array {
	$grades = array_fill_keys( HUDAN_LEAD_GRADES, 0 );
	$range  = hudan_q_range( hudan_q_meta( $db ), $in );
	$where  = hudan_q_range_where( $db, $range );
	if ( null === $where ) {
		return array( 'total' => 0, 'grades' => $grades, 'rows' => array() );
	}
	// 时间、看谁的条件里的列名不带表名：只有事件表有这些列（分级表没有同名的列）
	$where .= " AND name = 'generate_lead'" . hudan_q_who_where( hudan_q_who( $in['who'] ?? null ) );
	$from   = hudan_leads_from( $db ) . ' WHERE ' . $where;
	foreach ( call_user_func( $db['rows'], "SELECT IFNULL(m.grade, 'pending') AS g, COUNT(*) AS n" . $from . ' GROUP BY g' ) as $r ) {
		if ( isset( $grades[ $r['g'] ] ) ) {
			$grades[ $r['g'] ] = (int) $r['n'];
		}
	}
	$g = $in['grade'] ?? null;
	if ( is_string( $g ) && in_array( $g, HUDAN_LEAD_GRADES, true ) ) {
		$from .= " AND IFNULL(m.grade, 'pending') = " . call_user_func( $db['esc'], $g );
	}
	$total = (int) call_user_func( $db['rows'], 'SELECT COUNT(*) AS n' . $from )[0]['n'];
	$limit = max( 1, min( HUDAN_LEADS_MAX, $limit ) );
	$rows  = call_user_func( $db['rows'], HUDAN_LEADS_COLS . $from . ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . $limit . ' OFFSET ' . max( 0, $offset ) );
	return array( 'total' => $total, 'grades' => $grades, 'rows' => hudan_leads_shape( $db, $rows, hudan_leads_rules( $db ), $record_url, false ) );
}

/**
 * 一条询盘的详情：列表那一行的全部内容，加 path（来源路径，每个触点一项）、pages（这位访客在询盘前看过的页面，按先后，最多 100 条，每条 t、path）。
 * 找不到、或者这条事件不是询盘：null。不按"看谁"筛（知道编号就能看，和访问详情一样）。
 */
function hudan_q_lead( array $db, string $id, ?callable $record_url = null ): ?array {
	if ( ! hudan_is_uuid( $id ) ) {
		return null;
	}
	$rows = call_user_func( $db['rows'], HUDAN_LEADS_COLS . hudan_leads_from( $db ) . ' WHERE e.event_id = ' . call_user_func( $db['esc'], $id ) . " AND e.name = 'generate_lead'" );
	if ( ! $rows ) {
		return null;
	}
	$out   = hudan_leads_shape( $db, $rows, hudan_leads_rules( $db ), $record_url, true )[0];
	$pages = array();
	if ( is_string( $rows[0]['visitor_id'] ) ) {
		$pages = call_user_func(
			$db['rows'],
			'SELECT created_at, path FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE visitor_id = ' . call_user_func( $db['esc'], $rows[0]['visitor_id'] )
			. " AND name = 'page_view' AND created_at <= " . (int) $rows[0]['created_at'] . ' ORDER BY created_at DESC, id DESC LIMIT ' . HUDAN_LEAD_PAGES_MAX
		);
	}
	$out['pages'] = array_map( function ( $r ) {
		return array( 't' => (int) $r['created_at'], 'path' => $r['path'] );
	}, array_reverse( $pages ) );
	return $out;
}

const HUDAN_BOARD_LATE_S = 86400; // 待确认清单：提交以后过了这么多秒还没确认，算超时
const HUDAN_BOARD_ROWS   = 20;    // 待确认清单最多给几行
const HUDAN_BOARD_DAYS   = 400;   // 时间范围比这长就不算上期（要再算一遍同样长的一段，太慢）

/**
 * 概览右栏和"转化漏斗"用的数据（0.9.0）。$in 同概览。只有登录后台的人能要，分享链接不给（share.php 的名单里没有它）。
 *   grades  这段时间六级各几条，和询盘页的一样（服从时间、看谁，不服从 f_* 筛选）
 *   prev    上期：紧挨着的、同样长的一段。d0、d1、stats、days（同概览，服从筛选）、grades。看全部、上期早于有数据的第一天时是 null
 *   todo    待确认 MQL：分级是待判断或 AQL 的外部真人询盘，不分时间。total 几条、late 超时几条、rows 最新的几条（同询盘列表的一行）
 */
function hudan_q_board( array $db, array $in, int $now, ?callable $record_url = null ): array {
	$meta  = hudan_q_meta( $db );
	$range = hudan_q_range( $meta, $in );
	$out   = array( 'grades' => hudan_q_leads( $db, $in, 1, 0 )['grades'], 'prev' => null, 'todo' => array( 'total' => 0, 'late' => 0, 'rows' => array() ) );
	if ( null !== $range['d0'] && null !== $range['d1'] && in_array( $range['mode'], array( '7', '14', '30', 'custom' ), true ) ) {
		$t0 = strtotime( $range['d0'] . ' 00:00:00 UTC' );
		$n  = intdiv( strtotime( $range['d1'] . ' 00:00:00 UTC' ) - $t0, 86400 ) + 1;
		$p0 = gmdate( 'Y-m-d', $t0 - $n * 86400 );
		if ( $n >= 1 && $n <= HUDAN_BOARD_DAYS && $p0 >= $meta['min_day'] ) {
			$pin = array( 'range' => 'custom', 'from' => $p0, 'to' => gmdate( 'Y-m-d', $t0 - 86400 ) ) + $in;
			unset( $pin['gran'] );
			$o           = hudan_q_overview( $db, $pin );
			$out['prev'] = array( 'd0' => $pin['from'], 'd1' => $pin['to'], 'stats' => $o['stats'], 'days' => $o['days'], 'grades' => hudan_q_leads( $db, $pin, 1, 0 )['grades'] );
		}
	}
	$from = hudan_leads_from( $db ) . ' WHERE ' . hudan_q_not_backoffice( $db ) . " AND name = 'generate_lead'" . hudan_q_who_where( 'ext' ) . " AND IFNULL(m.grade, 'pending') IN ('pending', 'aql')";
	$r    = call_user_func( $db['rows'], 'SELECT COUNT(*) AS n, SUM(e.created_at <= ' . ( $now - HUDAN_BOARD_LATE_S ) . ') AS late' . $from )[0];
	if ( (int) $r['n'] > 0 ) {
		$rows        = call_user_func( $db['rows'], HUDAN_LEADS_COLS . $from . ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . HUDAN_BOARD_ROWS );
		$out['todo'] = array( 'total' => (int) $r['n'], 'late' => (int) $r['late'], 'rows' => hudan_leads_shape( $db, $rows, hudan_leads_rules( $db ), $record_url, false ) );
	}
	return $out;
}
