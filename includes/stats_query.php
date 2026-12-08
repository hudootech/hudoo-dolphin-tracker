<?php
/**
 * 站内统计的查询：时间范围、概览。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 stats_schema.php（$db 的约定）和 stats_tidy.php（后台阶段事件的名单、hudan_stats_in）。
 *
 * 算法照搬本机看板（dashboard/board.html 的 rangeDays()、build()、compute()）；
 *
 * 做法：从事件表按时间顺序把范围内的事件读出来（一次 5000 行），在 PHP 里归成访问、再汇总。
 * 用之前要先整理过（hudan_stats_tidy）：谁是机器（bot_score >= 60 或 idle = 1）要靠整理任务写的 idle 标记。
 *
 * "看谁"（who）：all 全部；bot 机器；real 真人（不是机器）；ext 外部真人（不是机器，也不是自己人）。按事件筛，不是按访问筛。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_Q_PAGE        = 2000; // 一次从事件表读几行（读多了占内存：PHP 7.4 下一行要 2KB 左右）
const HUDAN_Q_PANEL_LIMIT = 100;  // 每个面板最多几行
const HUDAN_Q_PANEL_LIMIT_ENV = 300; // 国家、设备、浏览器、系统这四个面板最多几行：它们本来就没多少种，实际上等于全给（页面按访客数排，被截掉就排不对了）
const HUDAN_Q_NONE        = '(none)';
const HUDAN_Q_UNKNOWN     = 'unknown'; // 没有访问编号的询盘、又没有来源快照时的渠道
const HUDAN_Q_FILTERS     = array( 'channel', 'ref', 'campaign', 'country', 'device', 'browser', 'os', 'entry', 'exit', 'page', 'event', 'vid' );

/** "不是后台阶段事件"这个条件。 */
function hudan_q_not_backoffice( array $db ): string {
	return 'name NOT IN ' . hudan_stats_in( $db, HUDAN_STATS_BACKOFFICE );
}

/** Unix 秒 → 上海时间的日期。 */
function hudan_q_day( int $t ): string {
	return gmdate( 'Y-m-d', $t + 28800 );
}

/** 是不是一个真实存在的 YYYY-MM-DD 日期。 */
function hudan_q_is_day( $v ): bool {
	return is_string( $v ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
}

/**
 * 数据的概况：最早一天、最后一天、带真人信号的事件最早什么时候出现（"升级以来"的起点）、一共多少条事件。后台阶段事件不算。
 */
function hudan_q_meta( array $db ): array {
	$r = call_user_func(
		$db['rows'],
		'SELECT MIN(day_sh) AS d0, MAX(day_sh) AS d1, COUNT(*) AS n, MIN(CASE WHEN sig IS NOT NULL AND session_id IS NOT NULL THEN created_at END) AS s FROM '
		. call_user_func( $db['table'], 'hd_event' ) . ' WHERE ' . hudan_q_not_backoffice( $db )
	);
	$r = $r ? $r[0] : array();
	return array(
		'min_day'       => isset( $r['d0'] ) ? (string) $r['d0'] : null,
		'max_day'       => isset( $r['d1'] ) ? (string) $r['d1'] : null,
		'sig_since'     => isset( $r['s'] ) ? (int) $r['s'] : null,
		'source_events' => (int) ( $r['n'] ?? 0 ),
	);
}

/**
 * 实际生效的时间范围（board.html 的 effRange() 和 rangeDays()）。
 * $in['range']：auto / sig（升级以来，按时刻切）、all、7、14、30（从最后一天往前数，含当天）、custom（$in['from']、$in['to']）。
 * 返回 mode、起始日 d0、结束日 d1、起始时刻 t0（只有 sig 有）。
 */
function hudan_q_range( array $meta, array $in ): array {
	$mode = isset( $in['range'] ) && in_array( (string) $in['range'], array( 'sig', 'all', '7', '14', '30', 'custom' ), true ) ? (string) $in['range'] : 'sig';
	if ( 'sig' === $mode && null === $meta['sig_since'] ) {
		$mode = 'all';
	}
	$d0 = $meta['min_day'];
	$d1 = $meta['max_day'];
	$t0 = null;
	if ( 'sig' === $mode ) {
		$t0 = (int) $meta['sig_since'];
		$d0 = hudan_q_day( $t0 );
	} elseif ( 'custom' === $mode ) {
		$d0 = hudan_q_is_day( $in['from'] ?? null ) ? $in['from'] : $d0;
		$d1 = hudan_q_is_day( $in['to'] ?? null ) ? $in['to'] : $d1;
	} elseif ( 'all' !== $mode && null !== $d1 ) {
		$d0 = gmdate( 'Y-m-d', strtotime( $d1 . ' 00:00:00 UTC' ) - ( (int) $mode - 1 ) * 86400 );
	}
	return array( 'mode' => $mode, 'd0' => $d0, 'd1' => $d1, 't0' => $t0 );
}

/**
 * 时间范围的条件。范围是空的（库里没有事件）时返回 null。
 * 写成收到时间的上下界：事件的上海日期就是从收到时间算出来的，两种写法筛出来的事件完全一样，但这样能用上 (created_at, id) 这个索引，
 * 看"最近 7 天"时不用从最早的一条事件扫起。
 */
function hudan_q_range_where( array $db, array $range ): ?string {
	if ( null === $range['d0'] || null === $range['d1'] ) {
		return null;
	}
	$from = strtotime( $range['d0'] . ' 00:00:00 UTC' ) - 28800;        // 上海时间这一天的 0 点
	$to   = strtotime( $range['d1'] . ' 00:00:00 UTC' ) - 28800 + 86400; // 结束日第二天的 0 点
	if ( null !== $range['t0'] ) {
		$from = max( $from, (int) $range['t0'] );
	}
	return hudan_q_not_backoffice( $db ) . ' AND created_at >= ' . max( 0, $from ) . ' AND created_at < ' . max( 0, $to );
}

/**
 * "是机器"这个条件：服务器打的机器分数 60 及以上，或者整理任务判成"整次访问没有动作"。
 * 分数为空要当 0：不然前面加 NOT 时整个条件会变成"不知道"，没打分的真人事件就被漏掉了。
 */
const HUDAN_Q_IS_BOT = '(IFNULL(bot_score, 0) >= 60 OR idle = 1)';

/** "看谁"的条件（前面带 AND；all 时是空串）。 */
function hudan_q_who_where( string $who ): string {
	if ( 'bot' === $who ) {
		return ' AND ' . HUDAN_Q_IS_BOT;
	}
	if ( 'real' === $who ) {
		return ' AND NOT ' . HUDAN_Q_IS_BOT;
	}
	if ( 'ext' === $who ) {
		return ' AND NOT ' . HUDAN_Q_IS_BOT . ' AND is_internal = 0';
	}
	return '';
}

/** 把"看谁"规范成 all / bot / real / ext 之一；不认识的当 ext（外部真人）。 */
function hudan_q_who( $who ): string {
	return is_string( $who ) && in_array( $who, array( 'all', 'bot', 'real', 'ext' ), true ) ? $who : 'ext';
}

/** 归成访问、做汇总要用的事件字段。 */
const HUDAN_Q_EVENT_COLS = 'id, event_id, created_at, day_sh, name, visitor_id, session_id, path, country, device, browser, os, ch, ch_ref, ch_source, ch_campaign, ft_ne_lt, top_s';

/**
 * 按 created_at、id 的顺序，把范围内、符合 $who 的事件逐行交给 $fn。
 * 一次读 HUDAN_Q_PAGE 行，用上一批最后一行的（created_at, id）接着读，不用 OFFSET。
 */
function hudan_q_scan( array $db, array $range, string $who, callable $fn ): void {
	$where = hudan_q_range_where( $db, $range );
	if ( null === $where ) {
		return;
	}
	$where .= hudan_q_who_where( $who );
	$sql = 'SELECT ' . HUDAN_Q_EVENT_COLS . ' FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE ' . $where;
	$c = -1;
	$i = 0;
	do {
		$rows = call_user_func( $db['rows'], $sql . ' AND (created_at > ' . $c . ' OR (created_at = ' . $c . ' AND id > ' . $i . ')) ORDER BY created_at, id LIMIT ' . HUDAN_Q_PAGE );
		foreach ( $rows as $r ) {
			call_user_func( $fn, $r );
		}
		if ( $rows ) {
			$last = $rows[ count( $rows ) - 1 ];
			$c    = (int) $last['created_at'];
			$i    = (int) $last['id'];
		}
	} while ( count( $rows ) === HUDAN_Q_PAGE );
}

/** 往一个"键 => array( 条数, 访客集合 )"的表里记一条。访客用序号表示（见 hudan_q_count_event）。 */
function hudan_q_bump( array &$map, string $k, ?int $visitor_no ): void {
	if ( ! isset( $map[ $k ] ) ) {
		$map[ $k ] = array( 0, array() );
	}
	$map[ $k ][0]++;
	if ( null !== $visitor_no ) {
		$map[ $k ][1][ $visitor_no ] = true;
	}
}

/** 面板排序：主数字从大到小，并列按键的字符顺序；最多 $limit 行。 */
function hudan_q_top( array $rows, string $by, int $limit = HUDAN_Q_PANEL_LIMIT ): array {
	usort(
		$rows,
		function ( array $a, array $b ) use ( $by ): int {
			return $b[ $by ] <=> $a[ $by ] ?: strcmp( (string) $a['k'], (string) $b['k'] );
		}
	);
	return array_slice( $rows, 0, $limit );
}

// ---- 每次访问的小计 ----
// 一次访问存成一个只用下标、正好 16 个元素的小数组，不用键名：范围内的访问可能有十几万次，
// 带键名的数组、或者超过 16 个元素的数组（PHP 会按 32 个的容量分配），每个都要多占一倍以上的内存。有的网站 PHP 的内存上限是 128MB。
// 少数访问才有的东西（询盘数、筛选时要用的"看过哪些页面""做过哪些事件"）另放在旁边的小表里。下标的含义：
const HUDAN_S_VID      = 0;  // 访客：取第一条事件上的，和看板一样
const HUDAN_S_START    = 1;  // 第一条事件的收到时间
const HUDAN_S_N        = 2;  // 事件数
const HUDAN_S_PV       = 3;  // 页面浏览数
const HUDAN_S_ENTRY    = 4;  // 入口页：第一条 page_view 的路径
const HUDAN_S_EXIT     = 5;  // 退出页：最后一条 page_view 的路径
const HUDAN_S_LEAVE    = 6;  // 离开事件的停留秒数之和
const HUDAN_S_FLAGS    = 7;  // 几个"是不是"，按位记：见 HUDAN_SF_*
const HUDAN_S_CHANNEL  = 8;  // 渠道、来源域名、来源、广告系列：取第一条带渠道的事件
const HUDAN_S_REF      = 9;
const HUDAN_S_SOURCE   = 10;
const HUDAN_S_CAMPAIGN = 11;
const HUDAN_S_COUNTRY  = 12; // 国家、设备、浏览器、系统：各取第一个不为空的值
const HUDAN_S_DEVICE   = 13;
const HUDAN_S_BROWSER  = 14;
const HUDAN_S_OS       = 15;
const HUDAN_SF_HAS_LEAVE = 1; // 有离开事件
const HUDAN_SF_INTERACT  = 2; // 除了浏览和离开，还有别的事件
const HUDAN_SF_FT_NE_LT  = 4; // 取到渠道的那条事件上"首次来源和这次来源的时间不同"
// 筛选和面板用的维度 → 下标
const HUDAN_S_DIM = array(
	'channel' => HUDAN_S_CHANNEL, 'ref' => HUDAN_S_REF, 'campaign' => HUDAN_S_CAMPAIGN, 'country' => HUDAN_S_COUNTRY, 'device' => HUDAN_S_DEVICE,
	'browser' => HUDAN_S_BROWSER, 'os' => HUDAN_S_OS, 'entry' => HUDAN_S_ENTRY, 'exit' => HUDAN_S_EXIT, 'vid' => HUDAN_S_VID,
);
const HUDAN_S_ENV = array( 'country', 'device', 'browser', 'os' ); // 这几项为空时记成 (none)

/** 访问的键是不是"没有访问编号的事件自成的那一个"。 */
function hudan_q_is_anon( string $k ): bool {
	return 0 === strncmp( $k, 'anon:', 5 );
}

/** 走势图按什么分段：week 按周、month 按月；别的一律按天（返回空串，结果里不多给东西）。 */
function hudan_q_gran( $v ): string {
	return 'week' === $v || 'month' === $v ? $v : '';
}

/** 这一天落在哪一段：按周是这一周的周一，按月是这个月的 1 号。 */
function hudan_q_seg( string $day, string $gran ): string {
	if ( 'month' === $gran ) {
		return substr( $day, 0, 8 ) . '01';
	}
	$t = strtotime( $day . ' 00:00:00 UTC' );
	return gmdate( 'Y-m-d', $t - ( (int) gmdate( 'N', $t ) - 1 ) * 86400 );
}

/**
 * 按周、按月的走势。$B 是"段的第一天 => array( 浏览量, 询盘, 访客数 )"，访客数是这一段里不重复的访客（不是各天相加）。
 * 只给时间范围以内的：头尾两段按范围截短，from、to 是截短以后的起止日期。和按天的那一列一样最多 800 天。
 */
function hudan_q_trend( array $range, string $gran, array $B ): array {
	$out = array();
	if ( null === $range['d0'] || null === $range['d1'] ) {
		return $out;
	}
	$cur = null;
	$t   = strtotime( $range['d0'] . ' 00:00:00 UTC' );
	for ( $n = 0; $n < 800; $n++, $t += 86400 ) {
		$day = gmdate( 'Y-m-d', $t );
		if ( $day > $range['d1'] ) {
			break;
		}
		$k = hudan_q_seg( $day, $gran );
		if ( $k !== $cur ) {
			$b     = $B[ $k ] ?? array( 0, 0, 0 );
			$out[] = array( 'from' => $day, 'to' => $day, 'visitors' => $b[2], 'pv' => $b[0], 'leads' => $b[1] );
			$cur   = $k;
		} else {
			$out[ count( $out ) - 1 ]['to'] = $day;
		}
	}
	return $out;
}

/**
 * 把一条事件计进"按天、按页面、按事件名"的统计 $E。
 * $E：v 是"访客编号 => 序号"（集合里只放序号，省内存）；days 是"日期 => array( 浏览量, 询盘, 访客序号集合 )"；
 * pages、events 是"键 => array( 条数, 访客序号集合 )"。
 */
function hudan_q_count_event( array &$E, array $x ): void {
	$no  = null;
	$vid = $x['visitor_id'];
	if ( null !== $vid ) {
		if ( ! isset( $E['v'][ $vid ] ) ) {
			$E['v'][ $vid ] = count( $E['v'] );
		}
		$no = $E['v'][ $vid ];
	}
	$day  = (string) $x['day_sh'];
	$name = (string) $x['name'];
	if ( ! isset( $E['days'][ $day ] ) ) {
		$E['days'][ $day ] = array( 0, 0, array() );
	}
	if ( null !== $no ) {
		$E['days'][ $day ][2][ $no ] = true;
	}
	hudan_q_bump( $E['events'], $name, $no );
	if ( 'page_view' === $name ) {
		$E['days'][ $day ][0]++;
		if ( null !== $x['session_id'] ) {
			hudan_q_bump( $E['pages'], null === $x['path'] ? '/' : (string) $x['path'], $no );
		}
	} elseif ( 'generate_lead' === $name ) {
		$E['days'][ $day ][1]++;
	}
}

/** 一条事件属于哪个访问：有访问编号用它；没有的每条自成一个（不计入访客和访问）。 */
function hudan_q_session_key( array $x ): string {
	return null === $x['session_id'] ? 'anon:' . $x['event_id'] : (string) $x['session_id'];
}

/**
 * 一次访问的 16 项小计的初值（下标见 HUDAN_S_*）。$x 是这次访问的第一条事件。
 * $I 是"重复出现的文字只留一份"的表（访客编号、渠道、国家、路径……）：同一段文字在十几万次访问里只占一份内存。
 */
function hudan_q_new_session( array $x, array &$I ): array {
	$vid = $x['visitor_id'];
	if ( null !== $vid ) {
		$vid = $I[ $vid ] ?? ( $I[ $vid ] = $vid );
	}
	return array( $vid, (int) $x['created_at'], 0, 0, null, null, 0, 0, null, null, null, null, null, null, null, null );
}

/**
 * 把一条事件计进一次访问的 16 项小计 $ss。事件要按收到时间、编号的顺序一条条交进来。
 * 概览、访问列表（hudan_q_sessions）和访问小结（stats_visit.php 的 hudan_visit_row）用的是这同一段，所以两边的数不会算出两样。
 */
function hudan_q_fold( array &$ss, array $x, array &$I ): void {
	$name = (string) $x['name'];
	$ss[ HUDAN_S_N ]++;
	if ( 'page_view' === $name ) {
		$path = null === $x['path'] ? '/' : (string) $x['path'];
		$path = $I[ $path ] ?? ( $I[ $path ] = $path );
		if ( 0 === $ss[ HUDAN_S_PV ] ) {
			$ss[ HUDAN_S_ENTRY ] = $path;
		}
		$ss[ HUDAN_S_EXIT ] = $path;
		$ss[ HUDAN_S_PV ]++;
	} elseif ( 'page_leave' === $name ) {
		$ss[ HUDAN_S_FLAGS ] |= HUDAN_SF_HAS_LEAVE;
		$ss[ HUDAN_S_LEAVE ] += (int) $x['top_s'];
	} else {
		$ss[ HUDAN_S_FLAGS ] |= HUDAN_SF_INTERACT;
	}
	if ( null === $ss[ HUDAN_S_CHANNEL ] && null !== $x['ch'] ) { // 来源取这次访问里第一条带渠道的事件
		foreach ( array( HUDAN_S_CHANNEL => 'ch', HUDAN_S_REF => 'ch_ref', HUDAN_S_SOURCE => 'ch_source', HUDAN_S_CAMPAIGN => 'ch_campaign' ) as $i => $col ) {
			$v = $x[ $col ];
			if ( null !== $v ) {
				$v = (string) $v;
				$v = $I[ $v ] ?? ( $I[ $v ] = $v );
			}
			$ss[ $i ] = $v;
		}
		if ( 1 === (int) $x['ft_ne_lt'] ) {
			$ss[ HUDAN_S_FLAGS ] |= HUDAN_SF_FT_NE_LT;
		}
	}
	foreach ( array( HUDAN_S_COUNTRY => 'country', HUDAN_S_DEVICE => 'device', HUDAN_S_BROWSER => 'browser', HUDAN_S_OS => 'os' ) as $i => $col ) {
		if ( null === $ss[ $i ] && null !== $x[ $col ] ) {
			$v        = (string) $x[ $col ];
			$ss[ $i ] = $I[ $v ] ?? ( $I[ $v ] = $v );
		}
	}
}

/**
 * 把范围内、符合 $who 的事件归成访问（board.html 的 build()），再按 $in 里的筛选条件筛一遍。
 * 返回 array( 访问, 事件统计, 询盘 )：
 *   访问      "访问的键 => 小计"，小计的下标见上面的 HUDAN_S_*；
 *   事件统计  留下来的访问的全部事件按天、按页面、按事件名的统计（见 hudan_q_count_event）。$with_events 为 false 时不算，是空的；
 *   询盘      "访问的键 => array( 询盘数, 其中没有访客编号的 )"，只有有询盘的访问才在里面。
 * 只留汇总要用的东西，不留事件本身。有筛选条件、又要事件统计时，事件表要读两遍：第一遍定下哪些访问留下，第二遍只数它们的事件。
 */
function hudan_q_sessions( array $db, array $range, string $who, array $in, bool $with_events ): array {
	$f = array();
	foreach ( HUDAN_Q_FILTERS as $d ) {
		if ( isset( $in[ 'f_' . $d ] ) && is_string( $in[ 'f_' . $d ] ) && '' !== $in[ 'f_' . $d ] ) {
			$f[ $d ] = $in[ 'f_' . $d ];
		}
	}
	$want_paths = isset( $f['page'] );
	$want_names = isset( $f['event'] );
	$direct     = $with_events && ! $f; // 没有筛选：所有访问都留下，事件统计一遍读完
	$S          = array();
	$L          = array();
	$E          = array( 'v' => array(), 'days' => array(), 'pages' => array(), 'events' => array() );
	$P          = array(); // 访问的键 => 看过的路径（只在按页面筛选时记）
	$M          = array(); // 访问的键 => 做过的事件（只在按事件筛选时记）
	$I          = array(); // 重复出现的文字（访客编号、渠道、国家、路径……）只留一份
	hudan_q_scan(
		$db,
		$range,
		$who,
		function ( array $x ) use ( &$S, &$L, &$E, &$P, &$M, &$I, $want_paths, $want_names, $direct ) {
			$k = hudan_q_session_key( $x );
			if ( ! isset( $S[ $k ] ) ) {
				$S[ $k ] = hudan_q_new_session( $x, $I );
			}
			hudan_q_fold( $S[ $k ], $x, $I );
			$name = (string) $x['name'];
			if ( $want_names ) {
				$M[ $k ][ $name ] = true;
			}
			if ( $want_paths && 'page_view' === $name ) {
				$path = null === $x['path'] ? '/' : (string) $x['path'];
				$P[ $k ][ $I[ $path ] ] = true; // 用 hudan_q_fold 留着的那一份文字当键，不多占内存
			}
			if ( 'generate_lead' === $name ) {
				if ( ! isset( $L[ $k ] ) ) {
					$L[ $k ] = array( 0, 0 );
				}
				$L[ $k ][0]++;
				if ( null === $x['visitor_id'] ) {
					$L[ $k ][1]++;
				}
			}
			if ( $direct ) {
				hudan_q_count_event( $E, $x );
			}
		}
	);
	unset( $I );

	foreach ( $S as $k => &$ss ) {
		$k = (string) $k;
		if ( null === $ss[ HUDAN_S_CHANNEL ] ) {
			$ss[ HUDAN_S_CHANNEL ] = hudan_q_is_anon( $k ) ? HUDAN_Q_UNKNOWN : 'unassigned';
		}
		foreach ( $f as $d => $v ) {
			if ( 'page' === $d ) {
				$hit = isset( $P[ $k ][ $v ] );
			} elseif ( 'event' === $d ) {
				$hit = isset( $M[ $k ][ $v ] );
			} elseif ( in_array( $d, HUDAN_S_ENV, true ) ) {
				$hit = ( null === $ss[ HUDAN_S_DIM[ $d ] ] ? HUDAN_Q_NONE : $ss[ HUDAN_S_DIM[ $d ] ] ) === $v;
			} else {
				$hit = $ss[ HUDAN_S_DIM[ $d ] ] === $v;
			}
			if ( ! $hit ) {
				unset( $S[ $k ], $L[ $k ] );
				continue 2;
			}
		}
	}
	unset( $ss, $P, $M );

	if ( $with_events && ! $direct ) {
		hudan_q_scan(
			$db,
			$range,
			$who,
			function ( array $x ) use ( &$S, &$E ) {
				if ( isset( $S[ hudan_q_session_key( $x ) ] ) ) {
					hudan_q_count_event( $E, $x );
				}
			}
		);
	}
	unset( $E['v'] );
	return array( $S, $E, $L );
}

/**
 * 概览，现在的算法（把范围内的事件一条条读出来归成访问）。读小结的那条路（hudan_q_overview_visit）用不了时用它，测试里也拿它当对照。
 * $in 的键：who（all / bot / real / ext，默认 ext）、range、from、to，
 * 以及筛选 f_channel、f_ref、f_campaign、f_country、f_device、f_browser、f_os、f_entry、f_exit、f_page、f_event、f_vid（作用在访问上）。
 * 返回 meta、range、stats、bots、days、panels 六项。
 */
function hudan_q_overview_scan( array $db, array $in ): array {
	$who   = hudan_q_who( $in['who'] ?? null );
	$meta  = hudan_q_meta( $db );
	$range = hudan_q_range( $meta, $in );
	list( $S, $E, $L ) = hudan_q_sessions( $db, $range, $who, $in, true );

	$stats    = array( 'events' => 0, 'visitors' => 0, 'sessions' => 0, 'pv' => 0, 'bounce' => 0, 'timed' => 0, 'avg_dur' => null, 'leads' => 0, 'anon_leads' => 0 );
	$visitors = array();
	$leave    = 0;
	foreach ( $S as $k => $ss ) {
		$stats['events'] += $ss[ HUDAN_S_N ];
		if ( isset( $L[ $k ] ) ) {
			$stats['leads']      += $L[ $k ][0];
			$stats['anon_leads'] += $L[ $k ][1];
		}
		if ( hudan_q_is_anon( (string) $k ) ) {
			continue; // 没有访问编号的：只算事件数和询盘数
		}
		$stats['sessions']++;
		$stats['pv'] += $ss[ HUDAN_S_PV ];
		if ( null !== $ss[ HUDAN_S_VID ] ) {
			$visitors[ $ss[ HUDAN_S_VID ] ] = true;
		}
		if ( 1 === $ss[ HUDAN_S_PV ] && ! ( $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_INTERACT ) ) {
			$stats['bounce']++;
		}
		if ( $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_HAS_LEAVE ) {
			$stats['timed']++;
			$leave += $ss[ HUDAN_S_LEAVE ];
		}
	}
	$stats['visitors'] = count( $visitors );
	unset( $visitors );
	if ( $stats['timed'] ) {
		$stats['avg_dur'] = floor( $leave / $stats['timed'] * 10 + 0.5 ) / 10; // 保留一位，逢五进一（和看板的 Math.round 一样）
	}

	// 面板：访问数、访客数只数有访问编号的访问；询盘数连没有访问编号的询盘也算。
	// 一个面板算完再算下一个：每个面板都要记"哪些访客"，九个一起记的话访客多的时候很占内存。
	$panels = array();
	foreach ( array( 'channel', 'ref', 'campaign', 'country', 'device', 'browser', 'os', 'entry', 'exit' ) as $d ) {
		$i    = HUDAN_S_DIM[ $d ];
		$env  = in_array( $d, HUDAN_S_ENV, true );
		$rows = array();
		foreach ( $S as $k => $ss ) {
			$key = $ss[ $i ];
			if ( null === $key ) {
				if ( ! $env ) {
					continue;
				}
				$key = HUDAN_Q_NONE;
			}
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = array( 0, array(), 0 );
			}
			if ( ! hudan_q_is_anon( (string) $k ) ) {
				$rows[ $key ][0]++;
				if ( null !== $ss[ HUDAN_S_VID ] ) {
					$rows[ $key ][1][ $ss[ HUDAN_S_VID ] ] = true;
				}
			}
			if ( isset( $L[ $k ] ) ) {
				$rows[ $key ][2] += $L[ $k ][0];
			}
		}
		$list = array();
		foreach ( $rows as $key => $b ) {
			if ( $b[0] || $b[2] ) {
				$list[] = array( 'k' => (string) $key, 'sessions' => $b[0], 'visitors' => count( $b[1] ), 'leads' => $b[2] );
			}
		}
		unset( $rows );
		$panels[ $d ] = hudan_q_top( $list, 'sessions', $env ? HUDAN_Q_PANEL_LIMIT_ENV : HUDAN_Q_PANEL_LIMIT );
	}
	unset( $S, $L );

	$out_days = array();
	if ( null !== $range['d0'] && null !== $range['d1'] ) {
		$t = strtotime( $range['d0'] . ' 00:00:00 UTC' );
		for ( $n = 0; $n < 800; $n++, $t += 86400 ) {
			$day = gmdate( 'Y-m-d', $t );
			if ( $day > $range['d1'] ) {
				break;
			}
			$b          = $E['days'][ $day ] ?? array( 0, 0, array() );
			$out_days[] = array( 'day' => $day, 'visitors' => count( $b[2] ), 'pv' => $b[0], 'leads' => $b[1] );
		}
	}

	foreach ( array( 'page' => array( $E['pages'], 'pv' ), 'event' => array( $E['events'], 'count' ) ) as $d => $spec ) {
		$list = array();
		foreach ( $spec[0] as $k => $b ) {
			$list[] = array( 'k' => (string) $k, $spec[1] => $b[0], 'visitors' => count( $b[1] ) );
		}
		$panels[ $d ] = hudan_q_top( $list, $spec[1] );
	}

	// ---- 机器的三个数：不随"看谁"和筛选变 ----
	$bots  = array( 'events' => 0, 'idle_sessions' => 0, 'pending_sessions' => 0 );
	$where = hudan_q_range_where( $db, $range );
	if ( null !== $where ) {
		$r              = call_user_func( $db['rows'], 'SELECT COUNT(*) AS n FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE ' . $where . ' AND ' . HUDAN_Q_IS_BOT );
		$bots['events'] = (int) $r[0]['n'];
	}
	foreach ( call_user_func( $db['rows'], 'SELECT verdict, COUNT(*) AS n FROM ' . call_user_func( $db['table'], 'hd_session' ) . " WHERE verdict IN ('idle', 'pending') GROUP BY verdict" ) as $r ) {
		$bots[ $r['verdict'] . '_sessions' ] = (int) $r['n'];
	}

	$out  = array( 'meta' => $meta, 'range' => $range, 'stats' => $stats, 'bots' => $bots, 'days' => $out_days, 'panels' => $panels );
	$gran = hudan_q_gran( $in['gran'] ?? null );
	if ( '' !== $gran ) {
		$B = array(); // 段的第一天 => array( 浏览量, 询盘, 访客序号集合 )
		foreach ( $E['days'] as $day => $b ) {
			$k = hudan_q_seg( (string) $day, $gran );
			if ( ! isset( $B[ $k ] ) ) {
				$B[ $k ] = array( 0, 0, array() );
			}
			$B[ $k ][0] += $b[0];
			$B[ $k ][1] += $b[1];
			$B[ $k ][2] += $b[2];
		}
		foreach ( $B as $k => $b ) {
			$B[ $k ][2] = count( $b[2] );
		}
		$out['trend'] = hudan_q_trend( $range, $gran, $B );
	}
	return $out;
}

// ====================== 读访问小结（hd_visit）的那条路 ======================
// 事件多了以后，把范围内的事件一条条读出来再归成访问太慢、太占内存（50 万条事件要 6 秒、150MB 以上）。
// 整理任务已经把每次访问的小结写进 hd_visit（见 stats_visit.php），这里按访客编号的顺序把小结读一遍：
// 行是按访客排好的，"有多少位不同的访客"只要看访客编号和上一个计进来的是不是一样，不用在内存里记访客集合。
// 少数访问不用小结，照老办法从事件现算（叫"旁路"），再按访客编号并进来：
//   1. 拆不干净的访问（mixed = 1）：时间范围和"看谁"是按每一条事件切的，它可能只有一部分事件落在这次查询里；
//   2. 有事件还没整理到的访问（事件编号大于整理进度 tidy_after）；
//   3. 还没整理到的、没有访问编号的事件。
// 小结还没补完、旁路的太多、起点要挪、读小结出错：一律退回现在的算法（hudan_q_overview_scan）。宁可慢，不能给错的数字。

const HUDAN_Q_SIDE_MAX    = 20000; // 旁路的访问最多这么多次，再多就退回现在的算法
const HUDAN_Q_SIDE_EVENTS = 20000; // 旁路访问的事件最多这么多条（估的：小结里记的条数加上还没整理的条数）
const HUDAN_Q_SIDE_CHUNK  = 200;   // 旁路的访问一批读几次
const HUDAN_Q_VISIT_PAGE  = 5000;  // 一次从小结表读几行

/** $in 里的筛选条件：维度 => 值。 */
function hudan_q_filters( array $in ): array {
	$f = array();
	foreach ( HUDAN_Q_FILTERS as $d ) {
		if ( isset( $in[ 'f_' . $d ] ) && is_string( $in[ 'f_' . $d ] ) && '' !== $in[ 'f_' . $d ] ) {
			$f[ $d ] = $in[ 'f_' . $d ];
		}
	}
	return $f;
}

/** 一次访问过不过得了筛选。$ss 是 16 项小计（渠道已经换成 unassigned / unknown）；$paths、$names 的键是它看过的路径、做过的事件。 */
function hudan_q_visit_keep( array $f, array $ss, array $paths, array $names ): bool {
	foreach ( $f as $d => $v ) {
		if ( 'page' === $d ) {
			$hit = isset( $paths[ $v ] );
		} elseif ( 'event' === $d ) {
			$hit = isset( $names[ $v ] );
		} elseif ( in_array( $d, HUDAN_S_ENV, true ) ) {
			$hit = ( null === $ss[ HUDAN_S_DIM[ $d ] ] ? HUDAN_Q_NONE : $ss[ HUDAN_S_DIM[ $d ] ] ) === $v;
		} else {
			$hit = $ss[ HUDAN_S_DIM[ $d ] ] === $v;
		}
		if ( ! $hit ) {
			return false;
		}
	}
	return true;
}

/**
 * 读小结之前的准备：数据的概况、实际的时间范围、哪些访问走旁路。不能用小结时返回 null；发现小结已经过时抛 RuntimeException( 'stats_visit_stale' )。
 * 返回 who、meta、range（和现在的算法给的一样）、f（筛选）、after（整理进度），以及三张名单（键是访问的键）：
 *   fresh  有事件还没整理到的访问；
 *   anon   还没整理到的、没有访问编号的事件；
 *   side   这次查询要从事件现算的访问（fresh 加上可能有交集的拆不干净的访问）。
 * $in['_side_max']、$in['_side_events'] 是测试用来调上限的，只认整数；数据接口传进来的都是文字，调不了。
 */
function hudan_q_visit_plan( array $db, array $in ): ?array {
	if ( ! hudan_visit_usable( $db ) ) {
		return null;
	}
	$side_max   = is_int( $in['_side_max'] ?? null ) ? $in['_side_max'] : HUDAN_Q_SIDE_MAX;
	$events_max = is_int( $in['_side_events'] ?? null ) ? $in['_side_events'] : HUDAN_Q_SIDE_EVENTS;
	$who        = hudan_q_who( $in['who'] ?? null );
	$visit      = call_user_func( $db['table'], 'hd_visit' );
	$event      = call_user_func( $db['table'], 'hd_event' );
	$not_bo     = hudan_q_not_backoffice( $db );
	$since      = hudan_visit_since( $db );

	// 0. 小结和事件表对不对得上号：整理到的那些事件，行数、收到时间之和还是不是整理时记的那样。
	//    有人直接删过事件、清空过事件表时对不上：小结已经过时，抛出去（hudan_q_overview 会改用现在的算法，并安排全部从头整理）。
	$sync = hudan_visit_sync( $db );
	if ( null === $sync ) {
		return null; // 整理任务还没有记过（刚建表、刚升级）
	}
	$after = $sync[0];
	$c     = call_user_func( $db['rows'], 'SELECT COUNT(*) AS a, SUM(id > ' . $after . ') AS b, SUM(IF(id <= ' . $after . ', created_at, 0)) AS s FROM ' . $event )[0];
	if ( (int) $c['a'] - (int) $c['b'] !== $sync[1] || (int) $c['s'] !== $sync[2] ) {
		throw new \RuntimeException( 'stats_visit_stale' );
	}

	// 1. 还没整理到的事件
	$new = call_user_func( $db['rows'], 'SELECT event_id, session_id, created_at, day_sh, sig FROM ' . $event . ' WHERE id > ' . $after . ' AND ' . $not_bo . ' ORDER BY id LIMIT ' . ( $side_max + 1 ) );
	if ( count( $new ) > $side_max ) {
		return null;
	}
	$fresh = array();
	$anon  = array();
	$d0    = null;
	$d1    = null;
	foreach ( $new as $r ) {
		if ( null !== $r['sig'] && null !== $r['session_id'] && ( null === $since || (int) $r['created_at'] < $since ) ) {
			return null; // "升级以来"的起点要往前挪：小结里记的"在起点之前还是之后"还是按旧起点算的
		}
		if ( null === $r['session_id'] ) {
			$anon[ 'anon:' . $r['event_id'] ] = true;
		} else {
			$fresh[ (string) $r['session_id'] ] = true;
		}
		$day = (string) $r['day_sh'];
		$d0  = null === $d0 || $day < $d0 ? $day : $d0;
		$d1  = null === $d1 || $day > $d1 ? $day : $d1;
	}

	// 2. 概况：小结表里的，换掉 fresh、anon 这些可能已经过时的行
	$a      = call_user_func( $db['rows'], 'SELECT MIN(day_sh) AS d0, MAX(day_max) AS d1, SUM(n) AS n FROM ' . $visit )[0];
	$events = (int) $a['n'] + count( $anon );
	$est    = count( $new );
	foreach ( array_chunk( array_merge( array_keys( $fresh ), array_keys( $anon ) ), HUDAN_Q_SIDE_CHUNK ) as $keys ) {
		$r       = call_user_func( $db['rows'], 'SELECT SUM(n) AS n FROM ' . $visit . ' WHERE skey IN ' . hudan_stats_in( $db, array_map( 'strval', $keys ) ) );
		$events -= (int) $r[0]['n'];
		$est    += (int) $r[0]['n'];
	}
	$days = array( array( $a['d0'], $a['d1'] ) );
	foreach ( array_chunk( array_keys( $fresh ), HUDAN_Q_SIDE_CHUNK ) as $sids ) {
		$r       = call_user_func( $db['rows'], 'SELECT COUNT(*) AS n, MIN(day_sh) AS d0, MAX(day_sh) AS d1 FROM ' . $event . ' WHERE session_id IN ' . hudan_stats_in( $db, array_map( 'strval', $sids ) ) . ' AND ' . $not_bo );
		$events += (int) $r[0]['n'];
		$days[]  = array( $r[0]['d0'], $r[0]['d1'] );
	}
	foreach ( $days as $d ) {
		if ( null !== $d[0] ) {
			$d0 = null === $d0 || (string) $d[0] < $d0 ? (string) $d[0] : $d0;
			$d1 = null === $d1 || (string) $d[1] > $d1 ? (string) $d[1] : $d1;
		}
	}
	$meta  = array( 'min_day' => $d0, 'max_day' => $d1, 'sig_since' => $since, 'source_events' => $events );
	$range = hudan_q_range( $meta, $in );

	// 3. 拆不干净的访问里，可能和这次查询有交集的
	$side = $fresh;
	$bits = array( 'all' => 15, 'bot' => 10, 'real' => 5, 'ext' => 1 ); // "看谁"对应哪几种类别（按位，见 hd_visit.cls_mask）
	$over = hudan_q_visit_overlap( $db, $range );
	if ( null !== $over ) {
		foreach ( call_user_func( $db['rows'], 'SELECT skey, n FROM ' . $visit . ' WHERE ' . $over . ' AND (cls_mask & ' . $bits[ $who ] . ') <> 0 LIMIT ' . ( $side_max + 1 ) ) as $r ) {
			$side[ (string) $r['skey'] ] = true;
			$est                        += (int) $r['n'];
		}
	}
	if ( count( $side ) + count( $anon ) > $side_max || $est > $events_max ) {
		return null;
	}
	return array( 'who' => $who, 'meta' => $meta, 'range' => $range, 'f' => hudan_q_filters( $in ), 'after' => $after, 'fresh' => $fresh, 'anon' => $anon, 'side' => $side, 'side_max' => $side_max );
}

/** 小结表上的条件："拆不干净、而且可能有事件落在这个时间范围里"的行。范围是空的时返回 null。 */
function hudan_q_visit_overlap( array $db, array $range ): ?string {
	if ( null === $range['d0'] || null === $range['d1'] ) {
		return null;
	}
	return 'mixed = 1 AND day_sh <= ' . call_user_func( $db['esc'], $range['d1'] ) . ' AND day_max >= ' . call_user_func( $db['esc'], $range['d0'] )
		. ( null !== $range['t0'] ? ' AND (pre_mask & 2) <> 0' : '' );
}

/**
 * 小结表上的条件："拆得干净、整次访问都落在这个时间范围里、类别在 $cls 里"的行。范围是空的时返回 null。
 * $cls 是类别的列表（如 '1, 3'），null 是不限。拆得干净的访问所有事件同一天、同一类、都在起点的同一侧，所以要么整次算进来、要么整次不算。
 */
function hudan_q_visit_clean( array $db, array $range, ?string $cls ): ?string {
	if ( null === $range['d0'] || null === $range['d1'] ) {
		return null;
	}
	return 'mixed = 0 AND day_sh >= ' . call_user_func( $db['esc'], $range['d0'] ) . ' AND day_sh <= ' . call_user_func( $db['esc'], $range['d1'] )
		. ( null !== $cls ? ' AND cls IN (' . $cls . ')' : '' ) . ( null !== $range['t0'] ? ' AND pre_mask = 2' : '' );
}

/**
 * 旁路的访问：照现在的算法从事件现算（时间范围、"看谁"、筛选都一样），用的是同一段计数代码（hudan_q_fold）。
 * 返回 array( 访问小计, 事件小计 )，各自按访客编号排好：
 *   访问小计  array( 访问的键, 16 项小计, 询盘数, 其中没有访客编号的 )，访客取这次访问第一条事件上的；
 *   事件小计  array( 访客编号（没有时是空串）, 是不是没有访问编号的, 按天 => array( 浏览量, 询盘 ), 页面 => 条数, 事件名 => 条数 )，
 *             按事件上的访客编号分开（一次访问中途换了访客编号时会有好几行）。$with_events 为 false 时不算，是空的。
 */
function hudan_q_visit_side( array $db, array $plan, bool $with_events ): array {
	$where = hudan_q_range_where( $db, $plan['range'] );
	if ( null === $where || ( ! $plan['side'] && ! $plan['anon'] ) ) {
		return array( array(), array() );
	}
	$f          = $plan['f'];
	$want_paths = isset( $f['page'] );
	$want_names = isset( $f['event'] );
	$S          = array();
	$L          = array();
	$P          = array();
	$M          = array();
	$G          = array(); // 访问的键 => 访客编号 => array( 按天, 页面, 事件 )
	$I          = array();
	$fold       = function ( array $x ) use ( &$S, &$L, &$P, &$M, &$G, &$I, $want_paths, $want_names, $with_events ) {
		$k = hudan_q_session_key( $x );
		if ( ! isset( $S[ $k ] ) ) {
			$S[ $k ] = hudan_q_new_session( $x, $I );
		}
		hudan_q_fold( $S[ $k ], $x, $I );
		$name = (string) $x['name'];
		$path = null === $x['path'] ? '/' : (string) $x['path'];
		if ( $want_names ) {
			$M[ $k ][ $name ] = true;
		}
		if ( $want_paths && 'page_view' === $name ) {
			$P[ $k ][ $path ] = true;
		}
		if ( 'generate_lead' === $name ) {
			if ( ! isset( $L[ $k ] ) ) {
				$L[ $k ] = array( 0, 0 );
			}
			$L[ $k ][0]++;
			if ( null === $x['visitor_id'] ) {
				$L[ $k ][1]++;
			}
		}
		if ( $with_events ) { // 和 hudan_q_count_event 记的是同样的东西
			$gv = null === $x['visitor_id'] ? '' : (string) $x['visitor_id'];
			if ( ! isset( $G[ $k ][ $gv ] ) ) {
				$G[ $k ][ $gv ] = array( array(), array(), array() );
			}
			$g   = &$G[ $k ][ $gv ];
			$day = (string) $x['day_sh'];
			if ( ! isset( $g[0][ $day ] ) ) {
				$g[0][ $day ] = array( 0, 0 );
			}
			$g[2][ $name ] = ( $g[2][ $name ] ?? 0 ) + 1;
			if ( 'page_view' === $name ) {
				$g[0][ $day ][0]++;
				if ( null !== $x['session_id'] ) {
					$g[1][ $path ] = ( $g[1][ $path ] ?? 0 ) + 1;
				}
			} elseif ( 'generate_lead' === $name ) {
				$g[0][ $day ][1]++;
			}
			unset( $g );
		}
	};
	$sql = 'SELECT ' . HUDAN_Q_EVENT_COLS . ' FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE ' . $where . hudan_q_who_where( $plan['who'] );
	foreach ( array_chunk( array_keys( $plan['side'] ), HUDAN_Q_SIDE_CHUNK ) as $sids ) {
		foreach ( call_user_func( $db['rows'], $sql . ' AND session_id IN ' . hudan_stats_in( $db, array_map( 'strval', $sids ) ) . ' ORDER BY created_at, id' ) as $x ) {
			$fold( $x );
		}
	}
	if ( $plan['anon'] ) {
		foreach ( call_user_func( $db['rows'], $sql . ' AND session_id IS NULL AND id > ' . $plan['after'] . ' ORDER BY created_at, id' ) as $x ) {
			$fold( $x );
		}
	}
	unset( $I );

	$visits = array();
	$groups = array();
	foreach ( $S as $k => $ss ) {
		$k    = (string) $k;
		$anon = hudan_q_is_anon( $k );
		if ( null === $ss[ HUDAN_S_CHANNEL ] ) {
			$ss[ HUDAN_S_CHANNEL ] = $anon ? HUDAN_Q_UNKNOWN : 'unassigned';
		}
		if ( ! hudan_q_visit_keep( $f, $ss, $P[ $k ] ?? array(), $M[ $k ] ?? array() ) ) {
			continue;
		}
		$visits[] = array( $k, $ss, isset( $L[ $k ] ) ? $L[ $k ][0] : 0, isset( $L[ $k ] ) ? $L[ $k ][1] : 0 );
		foreach ( $G[ $k ] ?? array() as $gv => $g ) {
			$groups[] = array( (string) $gv, $anon, $g[0], $g[1], $g[2] );
		}
	}
	usort(
		$visits,
		function ( array $a, array $b ): int {
			return strcmp( (string) $a[1][ HUDAN_S_VID ], (string) $b[1][ HUDAN_S_VID ] ) ?: strcmp( $a[0], $b[0] );
		}
	);
	usort(
		$groups,
		function ( array $a, array $b ): int {
			return strcmp( $a[0], $b[0] );
		}
	);
	return array( $visits, $groups );
}

/**
 * 把这次查询里留下来的访问，按访客编号从小到大一次一次交出去（小结表的主键以访客编号开头，按主键读就是这个顺序；旁路的按同样的顺序并进来）。
 *   $on_visit( string 访问的键, array 16 项小计, int 询盘数, int 其中没有访客编号的 )   访客是小计的第 0 项
 *   $on_group( string 访客编号, bool 是不是没有访问编号的, array 按天 => array( 浏览量, 询盘 ), array 页面 => 条数, array 事件名 => 条数 )
 * $on_group 是 null 时不算事件小计（访问列表用不着）。两种各自保证按访客编号的顺序来；同一位访客的会挨在一起。
 * 筛选作用在访问上：没留下的访问两种都不交。
 */
function hudan_q_visit_walk( array $db, array $plan, callable $on_visit, ?callable $on_group ): void {
	list( $sv, $sg ) = hudan_q_visit_side( $db, $plan, null !== $on_group );
	$ia = 0;
	$ig = 0;
	$na = count( $sv );
	$ng = count( $sg );
	$f  = $plan['f'];
	$cls   = array( 'all' => null, 'bot' => '1, 3', 'real' => '0, 2', 'ext' => '0' );
	$where = hudan_q_visit_clean( $db, $plan['range'], $cls[ $plan['who'] ] );
	if ( null !== $where ) {
		$need_paths = null !== $on_group || isset( $f['page'] );
		$need_names = null !== $on_group || isset( $f['event'] );
		// 路径、事件名两列大多数访问用不着读：只看了一两页的，路径就是入口页、退出页；只有浏览的，事件名就只有 page_view
		$sql = 'SELECT visitor_id, skey, day_sh, first_at, n, pv, leave_s, flags, leads, entry, exit_p, ch, ch_ref, ch_source, ch_campaign, country, device, browser, os'
			. ( $need_paths ? ', IF(pv > 2, paths, NULL) AS paths' : '' ) . ( $need_names ? ', IF(n > pv, names, NULL) AS names' : '' )
			. ' FROM ' . call_user_func( $db['table'], 'hd_visit' ) . ' WHERE ' . $where;
		$skip = $plan['side'] + $plan['anon'];
		$v    = '';
		$k    = '';
		do {
			$ev   = call_user_func( $db['esc'], $v );
			$rows = call_user_func( $db['rows'], $sql . ' AND visitor_id >= ' . $ev . ' AND (visitor_id > ' . $ev . ' OR skey > ' . call_user_func( $db['esc'], $k ) . ') ORDER BY visitor_id, skey LIMIT ' . HUDAN_Q_VISIT_PAGE );
			foreach ( $rows as $r ) {
				$v = (string) $r['visitor_id'];
				$k = (string) $r['skey'];
				if ( isset( $skip[ $k ] ) ) {
					continue; // 这次访问走旁路
				}
				while ( $ia < $na && strcmp( (string) $sv[ $ia ][1][ HUDAN_S_VID ], $v ) < 0 ) {
					call_user_func_array( $on_visit, $sv[ $ia++ ] );
				}
				while ( $ig < $ng && strcmp( $sg[ $ig ][0], $v ) < 0 ) {
					call_user_func_array( $on_group, $sg[ $ig++ ] );
				}
				$anon = hudan_q_is_anon( $k );
				$n    = (int) $r['n'];
				$pv   = (int) $r['pv'];
				$ss   = array(
					'' === $v ? null : $v, (int) $r['first_at'], $n, $pv, $r['entry'], $r['exit_p'], (int) $r['leave_s'], (int) $r['flags'],
					null === $r['ch'] ? ( $anon ? HUDAN_Q_UNKNOWN : 'unassigned' ) : $r['ch'], $r['ch_ref'], $r['ch_source'], $r['ch_campaign'],
					$r['country'], $r['device'], $r['browser'], $r['os'],
				);
				$pages = array(); // 路径 => 条数
				$names = array(); // 事件名 => 条数
				if ( $need_paths && $pv > 0 ) {
					if ( $pv > 2 ) {
						$pages = array_count_values( json_decode( (string) $r['paths'], true ) );
					} elseif ( 2 === $pv && $r['exit_p'] !== $r['entry'] ) {
						$pages = array( $r['entry'] => 1, $r['exit_p'] => 1 );
					} else {
						$pages = array( $r['entry'] => $pv );
					}
				}
				if ( $need_names ) {
					$names = $n > $pv ? json_decode( (string) $r['names'], true ) : array( 'page_view' => $pv );
				}
				if ( $f && ! hudan_q_visit_keep( $f, $ss, $pages, $names ) ) {
					continue;
				}
				$leads = (int) $r['leads'];
				call_user_func( $on_visit, $k, $ss, $leads, '' === $v ? $leads : 0 );
				if ( null !== $on_group ) {
					// 没有访问编号的事件：它的页面不算进"页面"面板（现在的算法也不算），筛选时照样认
					call_user_func( $on_group, $v, $anon, array( (string) $r['day_sh'] => array( $pv, $leads ) ), $anon ? array() : $pages, $names );
				}
			}
		} while ( count( $rows ) === HUDAN_Q_VISIT_PAGE );
	}
	while ( $ia < $na ) {
		call_user_func_array( $on_visit, $sv[ $ia++ ] );
	}
	while ( $ig < $ng ) {
		call_user_func_array( $on_group, $sg[ $ig++ ] );
	}
}

/**
 * "机器事件有多少条"（概览里机器的三个数之一，不随"看谁"和筛选变）：拆得干净的从小结表加，其余的从事件表数。
 * 要从事件表数的访问太多时返回 null。
 */
function hudan_q_visit_bot_events( array $db, array $plan ): ?int {
	$range = $plan['range'];
	$clean = hudan_q_visit_clean( $db, $range, '1, 3' );
	if ( null === $clean ) {
		return 0;
	}
	$visit = call_user_func( $db['table'], 'hd_visit' );
	$event = call_user_func( $db['table'], 'hd_event' );
	$count = function ( string $sql ) use ( $db ): int {
		return (int) call_user_func( $db['rows'], $sql )[0]['n'];
	};
	$n = $count( 'SELECT SUM(n) AS n FROM ' . $visit . ' WHERE ' . $clean );
	foreach ( array_chunk( array_merge( array_keys( $plan['fresh'] ), array_keys( $plan['anon'] ) ), HUDAN_Q_SIDE_CHUNK ) as $keys ) {
		$n -= $count( 'SELECT SUM(n) AS n FROM ' . $visit . ' WHERE ' . $clean . ' AND skey IN ' . hudan_stats_in( $db, array_map( 'strval', $keys ) ) );
	}
	$sids = $plan['fresh'];
	$rows = call_user_func( $db['rows'], 'SELECT skey FROM ' . $visit . ' WHERE ' . hudan_q_visit_overlap( $db, $range ) . ' AND (cls_mask & 10) <> 0 LIMIT ' . ( $plan['side_max'] + 1 ) );
	if ( count( $rows ) > $plan['side_max'] ) {
		return null;
	}
	foreach ( $rows as $r ) {
		$sids[ (string) $r['skey'] ] = true;
	}
	$bots = 'SELECT COUNT(*) AS n FROM ' . $event . ' WHERE ' . hudan_q_range_where( $db, $range ) . ' AND ' . HUDAN_Q_IS_BOT;
	foreach ( array_chunk( array_keys( $sids ), HUDAN_Q_SIDE_CHUNK ) as $chunk ) {
		$n += $count( $bots . ' AND session_id IN ' . hudan_stats_in( $db, array_map( 'strval', $chunk ) ) );
	}
	if ( $plan['anon'] ) {
		$n += $count( $bots . ' AND session_id IS NULL AND id > ' . $plan['after'] );
	}
	return $n;
}

/**
 * 概览，读小结的那条路。入参和返回的形状、每一个数，都和 hudan_q_overview_scan() 一样。不能用小结时返回 null。
 * 数据库出错时抛 RuntimeException( 'stats_db_failed' )。
 */
function hudan_q_overview_visit( array $db, array $in ): ?array {
	$plan = hudan_q_visit_plan( $db, $in );
	if ( null === $plan ) {
		return null;
	}
	$bot_events = hudan_q_visit_bot_events( $db, $plan );
	if ( null === $bot_events ) {
		return null;
	}
	$range = $plan['range'];

	// 每一项计数都另记"上一次计进来的访客"：访问是按访客编号的顺序来的，访客编号和它不同才算多了一位
	$stats = array( 'events' => 0, 'visitors' => 0, 'sessions' => 0, 'pv' => 0, 'bounce' => 0, 'timed' => 0, 'avg_dur' => null, 'leads' => 0, 'anon_leads' => 0 );
	$leave = 0;
	$last  = null;
	$dims  = array(); // 九个面板：维度、小计里的下标、为空时是不是记成 (none)
	foreach ( array( 'channel', 'ref', 'campaign', 'country', 'device', 'browser', 'os', 'entry', 'exit' ) as $d ) {
		$dims[] = array( $d, HUDAN_S_DIM[ $d ], in_array( $d, HUDAN_S_ENV, true ) );
	}
	$A = array(); // 维度 => 键 => array( 访问数, 访客数, 询盘数, 上一位访客 )
	$D = array(); // 日期 => array( 浏览量, 询盘, 访客数, 上一位访客 )
	$P = array(); // 页面 => array( 条数, 访客数, 上一位访客 )
	$E = array(); // 事件名 => array( 条数, 访客数, 上一位访客 )
	$T = array(); // 按周、按月时：段的第一天 => array( 浏览量, 询盘, 访客数, 上一位访客 )
	$gran = hudan_q_gran( $in['gran'] ?? null );
	hudan_q_visit_walk(
		$db,
		$plan,
		function ( string $k, array $ss, int $leads, int $anon_leads ) use ( &$stats, &$leave, &$last, &$A, $dims ) {
			$anon = hudan_q_is_anon( $k );
			$vid  = $ss[ HUDAN_S_VID ];
			$stats['events']     += $ss[ HUDAN_S_N ];
			$stats['leads']      += $leads;
			$stats['anon_leads'] += $anon_leads;
			if ( ! $anon ) { // 没有访问编号的：只算事件数和询盘数
				$stats['sessions']++;
				$stats['pv'] += $ss[ HUDAN_S_PV ];
				if ( null !== $vid && $last !== $vid ) {
					$stats['visitors']++;
					$last = $vid;
				}
				if ( 1 === $ss[ HUDAN_S_PV ] && ! ( $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_INTERACT ) ) {
					$stats['bounce']++;
				}
				if ( $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_HAS_LEAVE ) {
					$stats['timed']++;
					$leave += $ss[ HUDAN_S_LEAVE ];
				}
			}
			foreach ( $dims as $dim ) { // 面板：访问数、访客数只数有访问编号的访问；询盘数连没有访问编号的询盘也算
				$key = $ss[ $dim[1] ];
				if ( null === $key ) {
					if ( ! $dim[2] ) {
						continue;
					}
					$key = HUDAN_Q_NONE;
				}
				if ( ! isset( $A[ $dim[0] ][ $key ] ) ) {
					$A[ $dim[0] ][ $key ] = array( 0, 0, 0, null );
				}
				$b = &$A[ $dim[0] ][ $key ];
				if ( ! $anon ) {
					$b[0]++;
					if ( null !== $vid && $b[3] !== $vid ) {
						$b[1]++;
						$b[3] = $vid;
					}
				}
				$b[2] += $leads;
				unset( $b );
			}
		},
		function ( string $visitor, bool $anon, array $days, array $pages, array $events ) use ( &$D, &$P, &$E, &$T, $gran ) {
			foreach ( $days as $day => $c ) {
				if ( ! isset( $D[ $day ] ) ) {
					$D[ $day ] = array( 0, 0, 0, '' );
				}
				$D[ $day ][0] += $c[0];
				$D[ $day ][1] += $c[1];
				if ( '' !== $visitor && $D[ $day ][3] !== $visitor ) {
					$D[ $day ][2]++;
					$D[ $day ][3] = $visitor;
				}
				if ( '' !== $gran ) {
					$k = hudan_q_seg( (string) $day, $gran );
					if ( ! isset( $T[ $k ] ) ) {
						$T[ $k ] = array( 0, 0, 0, '' );
					}
					$T[ $k ][0] += $c[0];
					$T[ $k ][1] += $c[1];
					if ( '' !== $visitor && $T[ $k ][3] !== $visitor ) {
						$T[ $k ][2]++;
						$T[ $k ][3] = $visitor;
					}
				}
			}
			foreach ( $pages as $path => $c ) {
				hudan_q_tick( $P, $path, $c, $visitor );
			}
			foreach ( $events as $name => $c ) {
				hudan_q_tick( $E, $name, $c, $visitor );
			}
		}
	);
	if ( $stats['timed'] ) {
		$stats['avg_dur'] = floor( $leave / $stats['timed'] * 10 + 0.5 ) / 10; // 保留一位，逢五进一（和看板的 Math.round 一样）
	}

	$panels = array();
	foreach ( $dims as $dim ) {
		$list = array();
		foreach ( $A[ $dim[0] ] ?? array() as $key => $b ) {
			if ( $b[0] || $b[2] ) {
				$list[] = array( 'k' => (string) $key, 'sessions' => $b[0], 'visitors' => $b[1], 'leads' => $b[2] );
			}
		}
		$panels[ $dim[0] ] = hudan_q_top( $list, 'sessions', $dim[2] ? HUDAN_Q_PANEL_LIMIT_ENV : HUDAN_Q_PANEL_LIMIT );
	}
	unset( $A );

	$out_days = array();
	if ( null !== $range['d0'] && null !== $range['d1'] ) {
		$t = strtotime( $range['d0'] . ' 00:00:00 UTC' );
		for ( $n = 0; $n < 800; $n++, $t += 86400 ) {
			$day = gmdate( 'Y-m-d', $t );
			if ( $day > $range['d1'] ) {
				break;
			}
			$b          = $D[ $day ] ?? array( 0, 0, 0 );
			$out_days[] = array( 'day' => $day, 'visitors' => $b[2], 'pv' => $b[0], 'leads' => $b[1] );
		}
	}
	foreach ( array( 'page' => array( $P, 'pv' ), 'event' => array( $E, 'count' ) ) as $d => $spec ) {
		$list = array();
		foreach ( $spec[0] as $k => $b ) {
			$list[] = array( 'k' => (string) $k, $spec[1] => $b[0], 'visitors' => $b[1] );
		}
		$panels[ $d ] = hudan_q_top( $list, $spec[1] );
	}

	$bots = array( 'events' => $bot_events, 'idle_sessions' => 0, 'pending_sessions' => 0 );
	foreach ( call_user_func( $db['rows'], 'SELECT verdict, COUNT(*) AS n FROM ' . call_user_func( $db['table'], 'hd_session' ) . " WHERE verdict IN ('idle', 'pending') GROUP BY verdict" ) as $r ) {
		$bots[ $r['verdict'] . '_sessions' ] = (int) $r['n'];
	}
	$out = array( 'meta' => $plan['meta'], 'range' => $range, 'stats' => $stats, 'bots' => $bots, 'days' => $out_days, 'panels' => $panels );
	if ( '' !== $gran ) {
		$out['trend'] = hudan_q_trend( $range, $gran, $T );
	}
	return $out;
}

/** 往"键 => array( 条数, 访客数, 上一位访客 )"里记 $c 条。访客编号是空串时不算访客。 */
function hudan_q_tick( array &$acc, $key, int $c, string $visitor ): void {
	if ( ! isset( $acc[ $key ] ) ) {
		$acc[ $key ] = array( 0, 0, '' );
	}
	$acc[ $key ][0] += $c;
	if ( '' !== $visitor && $acc[ $key ][2] !== $visitor ) {
		$acc[ $key ][1]++;
		$acc[ $key ][2] = $visitor;
	}
}

/**
 * 概览。先试读小结的那条路；它说用不了（返回 null）或者出了错，就用现在的算法。两条路给的每一个数都一样。
 * 发现小结和事件表对不上（stats_visit_stale）：记下"要全部从头整理"（hudan_visit_stale）。
 * 表没了、列没了（数据库错误号 1146、1054）：记下"小结不能用了、表要重建"（hudan_visit_broken），数据接口下一次调用会重建表、从头补。
 * 别的错（等锁超时、连接闪断……）：小结本身没坏，只这一次用现在的算法，什么都不记。要是也当成"表坏了"，
 * 数据库抖一下就会把整张小结表清空重补，数据多的站重补期间后台又会打不开。
 * $in、返回值见 hudan_q_overview_scan()。
 */
function hudan_q_overview( array $db, array $in ): array {
	try {
		$out = hudan_q_overview_visit( $db, $in );
	} catch ( \RuntimeException $e ) {
		$out = null;
		hudan_q_visit_failed( $db, $e );
	}
	return null === $out ? hudan_q_overview_scan( $db, $in ) : $out;
}

/** 读小结的那条路出了错：按错的种类记下来（见 hudan_q_overview 的说明）。记不了就算了，调用的地方照样用现在的算法。 */
function hudan_q_visit_failed( array $db, \RuntimeException $e ): void {
	try {
		if ( 'stats_visit_stale' === $e->getMessage() ) {
			hudan_visit_stale( $db );
		} elseif ( in_array( (int) $e->getCode(), array( 1146, 1054 ), true ) ) {
			hudan_visit_broken( $db );
		}
	} catch ( \RuntimeException $e2 ) {
		// 记不了就算了
	}
}

const HUDAN_Q_VISITS_MAX  = 200; // 访问列表一次最多给几行
const HUDAN_Q_VISITOR_MAX = 12;  // 单次访问页里，这位访客的访问最多列最近几次
// 单次访问页里，事件参数只给出这些键。别的（表单内容、询盘编号、任何没列在这里的）一律不给。
// 咨询按钮的认法、站外点击和文件下载的去向、复制的是邮箱还是电话、自定义事件的标记（_custom）。
// 自定义事件（props 里有 _custom）另外把它自己的参数都给出来：那些是站点自己起的，最多 10 个、每个最长 100 个字符，入库时像邮箱和电话的已经丢掉了。
const HUDAN_Q_PROPS = array( 'time_on_page', 'scroll_depth', 'read_complete', 'cta_label', 'cta_position', 'cta_destination', 'contact_position', 'form_id', 'form_location', 'search_results',
	'cta_match', 'outbound_domain', 'outbound_path', 'link_position', 'file_name', 'file_extension', 'contact_type', '_custom' );

/**
 * 访问列表，现在的算法（把范围内的事件一条条读出来归成访问）。读小结的那条路（hudan_q_visits_visit）用不了时用它，测试里也拿它当对照。
 * 范围、"看谁"、筛选和概览一致（$in 同 hudan_q_overview）；不含没有访问编号的；按开始时间从新到旧，同一时刻的按访问编号。
 * 返回 array( 'total' => 一共几次访问, 'rows' => 第 $offset 行起的 $limit 行 )。$limit 在 1 到 HUDAN_Q_VISITS_MAX 之间。
 * 每行：id、start（秒）、country、device、channel、source、ref、entry、pv、leave_s（没有离开事件时为 null）、leads、vtype（new / returning）。
 * 回访（returning）：这次访问取到来源的那条事件上"首次来源和这次来源的时间不同"，或者访问表里它不是这位访客的第一次访问。
 *
 * 接着取下一批有两种办法：$offset（从第几行起），或者 $after = array( 上一批最后一行的 start, 它的 id )（从那一行后面起）。
 * 页面用后一种：两次取数之间如果有访问进了列表或者离开了列表，按第几行起取会重复或者漏行，按"那一行后面"取不会。给了 $after 就不看 $offset。
 */
function hudan_q_visits_scan( array $db, array $in, int $limit = 20, int $offset = 0, ?array $after = null ): array {
	$limit  = max( 1, min( HUDAN_Q_VISITS_MAX, $limit ) );
	$offset = max( 0, $offset );
	$who    = hudan_q_who( $in['who'] ?? null );
	list( $S, , $L ) = hudan_q_sessions( $db, hudan_q_range( hudan_q_meta( $db ), $in ), $who, $in, false );
	$list            = array();
	foreach ( $S as $sid => $ss ) {
		if ( ! hudan_q_is_anon( (string) $sid ) ) {
			$list[] = (string) $sid;
		}
	}
	unset( $ss );
	usort(
		$list,
		function ( string $a, string $b ) use ( &$S ): int {
			return $S[ $b ][ HUDAN_S_START ] <=> $S[ $a ][ HUDAN_S_START ] ?: strcmp( $a, $b );
		}
	);
	if ( null !== $after ) {
		// 列表是按"开始时间从新到旧、同一时刻按访问编号"排的；找到排在 $after 后面的第一行
		$offset = count( $list );
		foreach ( $list as $i => $sid ) {
			$start = $S[ $sid ][ HUDAN_S_START ];
			if ( $start < $after[0] || ( $start === $after[0] && strcmp( $sid, $after[1] ) > 0 ) ) {
				$offset = $i;
				break;
			}
		}
	}
	$page      = array_slice( $list, $offset, $limit );
	$not_first = array();
	if ( $page ) {
		foreach ( call_user_func( $db['rows'], 'SELECT session_id FROM ' . call_user_func( $db['table'], 'hd_session' ) . ' WHERE is_first = 0 AND session_id IN ' . hudan_stats_in( $db, $page ) ) as $r ) {
			$not_first[ $r['session_id'] ] = true;
		}
	}
	$rows = array();
	foreach ( $page as $sid ) {
		$ss     = $S[ $sid ];
		$rows[] = array(
			'id' => $sid, 'start' => $ss[ HUDAN_S_START ], 'country' => $ss[ HUDAN_S_COUNTRY ], 'device' => $ss[ HUDAN_S_DEVICE ], 'channel' => $ss[ HUDAN_S_CHANNEL ],
			'source' => $ss[ HUDAN_S_SOURCE ], 'ref' => $ss[ HUDAN_S_REF ], 'entry' => $ss[ HUDAN_S_ENTRY ], 'pv' => $ss[ HUDAN_S_PV ],
			'leave_s' => $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_HAS_LEAVE ? $ss[ HUDAN_S_LEAVE ] : null, 'leads' => isset( $L[ $sid ] ) ? $L[ $sid ][0] : 0,
			'vtype' => $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_FT_NE_LT || isset( $not_first[ $sid ] ) ? 'returning' : 'new',
		);
	}
	return array( 'total' => count( $list ), 'rows' => $rows );
}

/**
 * 访问列表，读小结的那条路。入参和返回的形状、每一行，都和 hudan_q_visits_scan() 一样。不能用小结时返回 null。
 * 把留下的访问读一遍（hudan_q_visit_walk，和概览用的是同一段）：一边数 total，一边只留"排在要的那一页之前和之内"的行。
 * 小结是按访客的顺序读的，不是按时间，所以要自己挑：留着的行攒到上限就排一次、把排在后面的丢掉，
 * 之后排在"留着的最后一行"后面的访问直接不要。内存里最多留 $offset + $limit 行的一倍多一点；给了 $after 时是 $limit 行的一倍多一点。
 * 数据库出错时抛 RuntimeException。
 */
function hudan_q_visits_visit( array $db, array $in, int $limit, int $offset, ?array $after ): ?array {
	$limit  = max( 1, min( HUDAN_Q_VISITS_MAX, $limit ) );
	$offset = max( 0, $offset );
	$plan   = hudan_q_visit_plan( $db, $in );
	if ( null === $plan ) {
		return null;
	}
	$keep  = null === $after ? $offset + $limit : $limit;
	$cap   = $keep + max( 50, intdiv( $keep, 4 ) ); // 攒到这么多行就排一次
	$total = 0;
	$top   = array(); // 留着的行：array( 访问编号, 16 项小计, 询盘数 )
	$worst = null;    // 排过一次以后，留着的行里排在最后的那一行
	$order = function ( array $a, array $b ): int { // 开始时间从新到旧，同一时刻按访问编号
		return $b[1][ HUDAN_S_START ] <=> $a[1][ HUDAN_S_START ] ?: strcmp( $a[0], $b[0] );
	};
	hudan_q_visit_walk(
		$db,
		$plan,
		function ( string $k, array $ss, int $leads, int $anon_leads ) use ( &$total, &$top, &$worst, $order, $after, $keep, $cap ) {
			if ( hudan_q_is_anon( $k ) ) {
				return; // 没有访问编号的不进列表
			}
			$total++;
			$start = $ss[ HUDAN_S_START ];
			if ( null !== $after && ! ( $start < $after[0] || ( $start === $after[0] && strcmp( $k, $after[1] ) > 0 ) ) ) {
				return; // 不在 $after 那一行的后面
			}
			$row = array( $k, $ss, $leads );
			if ( null !== $worst && $order( $row, $worst ) > 0 ) {
				return;
			}
			$top[] = $row;
			if ( count( $top ) >= $cap ) {
				usort( $top, $order );
				array_splice( $top, $keep );
				$worst = $top[ $keep - 1 ];
			}
		},
		null
	);
	usort( $top, $order );
	$page      = array_slice( $top, null === $after ? $offset : 0, $limit );
	$not_first = array();
	if ( $page ) {
		foreach ( call_user_func( $db['rows'], 'SELECT session_id FROM ' . call_user_func( $db['table'], 'hd_session' ) . ' WHERE is_first = 0 AND session_id IN ' . hudan_stats_in( $db, array_column( $page, 0 ) ) ) as $r ) {
			$not_first[ $r['session_id'] ] = true;
		}
	}
	$rows = array();
	foreach ( $page as $p ) {
		list( $sid, $ss, $leads ) = $p;
		$rows[] = array(
			'id' => $sid, 'start' => $ss[ HUDAN_S_START ], 'country' => $ss[ HUDAN_S_COUNTRY ], 'device' => $ss[ HUDAN_S_DEVICE ], 'channel' => $ss[ HUDAN_S_CHANNEL ],
			'source' => $ss[ HUDAN_S_SOURCE ], 'ref' => $ss[ HUDAN_S_REF ], 'entry' => $ss[ HUDAN_S_ENTRY ], 'pv' => $ss[ HUDAN_S_PV ],
			'leave_s' => $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_HAS_LEAVE ? $ss[ HUDAN_S_LEAVE ] : null, 'leads' => $leads,
			'vtype' => $ss[ HUDAN_S_FLAGS ] & HUDAN_SF_FT_NE_LT || isset( $not_first[ $sid ] ) ? 'returning' : 'new',
		);
	}
	return array( 'total' => $total, 'rows' => $rows );
}

/**
 * 访问列表。先试读小结的那条路；它说用不了（返回 null）或者出了错，就用现在的算法。两条路给的 total 和每一行都一样。
 * 出错时怎么记，和概览一样（hudan_q_visit_failed）。入参、返回值见 hudan_q_visits_scan()。
 */
function hudan_q_visits( array $db, array $in, int $limit = 20, int $offset = 0, ?array $after = null ): array {
	try {
		$out = hudan_q_visits_visit( $db, $in, $limit, $offset, $after );
	} catch ( \RuntimeException $e ) {
		$out = null;
		hudan_q_visit_failed( $db, $e );
	}
	return null === $out ? hudan_q_visits_scan( $db, $in, $limit, $offset, $after ) : $out;
}

/**
 * 单次访问：它的全部事件（按时间），和这位访客最近的几次访问（visitor.visits，最多 HUDAN_Q_VISITOR_MAX 次；visitor.total 是一共来过几次）。
 * 不受时间范围和"看谁"影响。找不到返回 null。
 * 事件的参数只给 HUDAN_Q_PROPS 里列的键。
 * 另外两样只在有的时候才给（没有时应答和以前一样）：
 *   ch、ch_js、ch_by  这次访问的渠道和访客的浏览器当时判的不一样时给：ch 现在的渠道，ch_js 浏览器判的，ch_by 按什么判的
 *                     （rule:<规则编号>、click、utm、ref、direct，见 hudan_channel_judge）；是自己加的规则改的，再给 ch_default：没有这条规则时是什么。
 *   leads             这次访问里每条询盘的三个来源：t 提交时间、first、last、last_non_direct（见 hudan_channel_lead_sources）。渠道跟现在的规则走。
 */
function hudan_q_visit( array $db, string $sid ): ?array {
	if ( ! hudan_is_uuid( $sid ) ) {
		return null;
	}
	$event = call_user_func( $db['table'], 'hd_event' );
	$nb    = hudan_q_not_backoffice( $db );
	$rows  = call_user_func( $db['rows'], "SELECT created_at, name, path, props, visitor_id, IF(name = 'generate_lead', attr, NULL) AS attr FROM " . $event . ' WHERE session_id = ' . call_user_func( $db['esc'], $sid ) . ' AND ' . $nb . ' ORDER BY created_at, id' );
	if ( ! $rows ) {
		return null;
	}
	$judge  = hudan_channel_ctx( $db ); // 渠道由服务器判时是自己加的规则；由浏览器判时是 null
	$events = array();
	$leads  = array();
	foreach ( $rows as $r ) {
		if ( null !== $r['attr'] ) {
			$three = hudan_channel_lead_sources( array( 'attribution' => hudan_stats_obj( json_decode( (string) $r['attr'], true ) ) ), null === $judge ? null : $judge['rules'] );
			if ( null !== $three['first'] ) {
				$leads[] = array( 't' => (int) $r['created_at'] ) + $three;
			}
		}
		$all   = json_decode( (string) $r['props'], true );
		$props = array();
		if ( is_array( $all ) && isset( $all['_custom'] ) ) {
			foreach ( $all as $k => $v ) {
				if ( is_string( $k ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $k ) && is_scalar( $v ) ) {
					$props[ $k ] = $v;
				}
			}
		}
		foreach ( HUDAN_Q_PROPS as $k ) {
			if ( is_array( $all ) && array_key_exists( $k, $all ) && ( is_scalar( $all[ $k ] ) || null === $all[ $k ] ) ) {
				$props[ $k ] = $all[ $k ];
			}
		}
		$events[] = array( 't' => (int) $r['created_at'], 'name' => (string) $r['name'], 'path' => $r['path'], 'props' => $props );
	}
	$vid = $rows[0]['visitor_id']; // 访客取第一条事件上的，和访问表一样
	// 这位访客的访问：直接从事件表数，不依赖整理进度
	$where  = null === $vid ? 'session_id = ' . call_user_func( $db['esc'], $sid ) : 'visitor_id = ' . call_user_func( $db['esc'], $vid ) . ' AND session_id IS NOT NULL';
	$visits = array();
	foreach ( call_user_func(
		$db['rows'],
		"SELECT session_id, MIN(created_at) AS start, SUM(name = 'page_view') AS pv, SUM(name = 'generate_lead') AS leads FROM " . $event . ' WHERE ' . $where . ' AND ' . $nb
		. ' GROUP BY session_id ORDER BY start DESC, session_id LIMIT ' . HUDAN_Q_VISITOR_MAX
	) as $r ) {
		$visits[ $r['session_id'] ] = array( 'id' => (string) $r['session_id'], 'start' => (int) $r['start'], 'pv' => (int) $r['pv'], 'leads' => (int) $r['leads'], 'channel' => 'unassigned' );
	}
	$seen = array();
	foreach ( call_user_func( $db['rows'], 'SELECT session_id, ch FROM ' . $event . ' WHERE session_id IN ' . hudan_stats_in( $db, array_map( 'strval', array_keys( $visits ) ) ) . ' AND ch IS NOT NULL AND ' . $nb . ' ORDER BY created_at, id' ) as $r ) {
		if ( ! isset( $seen[ $r['session_id'] ] ) ) { // 第一条带渠道的事件
			$seen[ $r['session_id'] ]              = true;
			$visits[ $r['session_id'] ]['channel'] = (string) $r['ch'];
		}
	}
	$total = call_user_func( $db['rows'], 'SELECT COUNT(DISTINCT session_id) AS n FROM ' . $event . ' WHERE ' . $where . ' AND ' . $nb );
	$out = array( 'events' => $events, 'visitor' => array( 'id' => $vid, 'total' => (int) $total[0]['n'], 'visits' => array_values( $visits ) ) );
	// 这次访问的渠道取自第一条带渠道的事件：拿它的来源信息看浏览器当时判的是什么
	$first = call_user_func( $db['rows'], 'SELECT ch, click_id, attr FROM ' . $event . ' WHERE session_id = ' . call_user_func( $db['esc'], $sid ) . ' AND ch IS NOT NULL AND ' . $nb . ' ORDER BY created_at, id LIMIT 1' );
	if ( $first ) {
		$a  = hudan_stats_obj( json_decode( (string) $first[0]['attr'], true ) );
		$js = hudan_event_ch( $a, $first[0]['click_id'], null ) ?? 'unassigned';
		if ( $js !== $first[0]['ch'] ) {
			$src = hudan_channel_src( $a, $first[0]['click_id'] );
			$by  = hudan_channel_judge( $src, null === $judge ? array() : $judge['rules'] )['by'];
			$out += array( 'ch' => (string) $first[0]['ch'], 'ch_js' => $js, 'ch_by' => $by );
			if ( 0 === strpos( $by, 'rule:' ) ) {
				$plain             = hudan_channel_judge( $src, array() )['ch'];
				$out['ch_default'] = '' === $plain ? 'unassigned' : $plain;
			}
		}
	}
	if ( $leads ) {
		$out['leads'] = $leads;
	}
	return $out;
}

/** 当前在线：最近 300 秒里（收到时间不早于 $now - 300）、符合"看谁"的事件，有几位不同的访客。 */
function hudan_q_online( array $db, string $who, int $now ): int {
	$r = call_user_func(
		$db['rows'],
		'SELECT COUNT(DISTINCT visitor_id) AS n FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE created_at >= ' . ( $now - 300 ) . ' AND ' . hudan_q_not_backoffice( $db ) . hudan_q_who_where( $who )
	);
	return (int) $r[0]['n'];
}
