<?php
/**
 * 站内统计：访问小结（hd_visit，一次访问一行）。这里管"一次访问的小结怎么算"。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 util.php（hudan_json）和 stats_query.php（hudan_q_new_session、hudan_q_fold、hudan_q_is_anon、HUDAN_S_*）。
 *
 * 小结是给概览和访问列表省时间用的：事件多了以后，把事件一条条读出来再归成访问太慢。
 * 小结里的数和从事件现算的数必须一样，所以 16 项小计直接用查询那边的同一段代码（hudan_q_fold）算，这里不另写一套规则。
 * 表的每一列是什么意思见 stats_schema.php 开头。这张表里不放 IP、浏览器标识、联系人。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_VISIT_PATHS_MAX   = 500;    // 一次访问的 page_view 超过这么多条：不存路径，这次访问查询时从事件现算
const HUDAN_VISIT_PATHS_BYTES = 200000; // 路径存下来超过这么多字节：同上（一条写入语句不能太大，有的数据库上限只有 1MB）
const HUDAN_VISIT_PUT_BYTES   = 800000; // 一条写入语句最多这么多字节
/** hudan_visit_row() 要的事件字段：整理任务、补小结、查询时从事件现算，读事件都读这几列。 */
const HUDAN_VISIT_EVENT_COLS  = 'id, event_id, created_at, day_sh, name, visitor_id, session_id, path, country, device, browser, os, ch, ch_ref, ch_source, ch_campaign, ft_ne_lt, top_s, bot_score, idle, is_internal, ch_medium, ch_term, ch_content, click_id';

/**
 * 一条事件的类别：0 外部真人、1 外部机器、2 自己人、3 自己人里的机器。
 * "机器"和查询那边的 HUDAN_Q_IS_BOT 是同一个定义：机器分数 60 及以上，或者整理任务判成了"整次访问没有动作"（idle = 1）。
 * $event 要有 bot_score、idle、is_internal。
 */
function hudan_visit_cls( array $event ): int {
	$bot = (int) $event['bot_score'] >= 60 || 1 === (int) $event['idle'];
	return ( 1 === (int) $event['is_internal'] ? 2 : 0 ) + ( $bot ? 1 : 0 );
}

/**
 * 一次访问 → hd_visit 的一行（列名 => 值，顺序就是表里列的顺序）。
 * $skey 是访问的键（hudan_q_session_key 给的：访问编号，或者 anon:<事件编号>）。
 * $events 是这次访问的全部事件，不含后台阶段事件，已按 created_at、id 排好，至少一条；每条要有
 *   event_id、created_at、day_sh、name、visitor_id、session_id、path、country、device、browser、os、
 *   ch、ch_ref、ch_source、ch_campaign、ft_ne_lt、top_s、bot_score、idle、is_internal；
 *   ch_medium、ch_term、ch_content、click_id 可以没有（没有就当空）。
 * $sig_since 是"升级以来"的起点（秒）；还不知道时给 null。
 *
 * mixed = 1（拆不干净）的几种情况：事件不在同一个上海日期；类别不都一样；访客编号不都一样；一部分在起点之前、一部分在之后；
 * page_view 超过 HUDAN_VISIT_PATHS_MAX 条，或者路径存下来超过 HUDAN_VISIT_PATHS_BYTES 字节。时间范围和"看谁"是按每一条事件切的，这样的访问可能只有一部分事件落在查询范围里，
 * 整行小结用不上，查询时要从事件现算。
 */
function hudan_visit_row( string $skey, array $events, ?int $sig_since ): array {
	$acc = hudan_visit_acc( $events[0] );
	foreach ( $events as $x ) {
		hudan_visit_acc_add( $acc, $x, $sig_since );
	}
	return hudan_visit_acc_row( $skey, $acc );
}

/**
 * 算一行小结要记的东西的初值。$first 是这次访问的第一条事件。
 * 事件特别多的访问不能一次读进内存，所以拆成三步：初值、一条条事件交进来（hudan_visit_acc_add）、最后出一行（hudan_visit_acc_row）。
 * hudan_visit_row() 也是走这三步，所以一页一页读和一次读完，算出来的是同一行。
 */
function hudan_visit_acc( array $first ): array {
	$I  = array();
	$ss = hudan_q_new_session( $first, $I );
	return array(
		'I' => $I, 'ss' => $ss, 'vid' => $first['visitor_id'], 'day0' => (string) $first['day_sh'], 'day1' => (string) $first['day_sh'],
		'cls_mask' => 0, 'pre_mask' => 0, 'same_vid' => true, 'leads' => 0, 'paths' => array(), 'names' => array(), 'src4' => null,
	);
}

/** 交进来一条事件（要按 created_at、id 的顺序）。事件要有的字段、$sig_since 的意思见 hudan_visit_row()。 */
function hudan_visit_acc_add( array &$acc, array $x, ?int $sig_since ): void {
	$had_ch = null !== $acc['ss'][ HUDAN_S_CHANNEL ];
	hudan_q_fold( $acc['ss'], $x, $acc['I'] );
	if ( ! $had_ch && null !== $acc['ss'][ HUDAN_S_CHANNEL ] ) { // 渠道就是从这条事件上取的：媒介、关键词、内容、点击编号也取它的
		$acc['src4'] = array();
		foreach ( array_keys( HUDAN_VISIT_SRC_COLS ) as $col ) {
			$acc['src4'][ $col ] = isset( $x[ $col ] ) ? (string) $x[ $col ] : null;
		}
	}
	$name                  = (string) $x['name'];
	$acc['names'][ $name ] = ( $acc['names'][ $name ] ?? 0 ) + 1;
	if ( 'page_view' === $name ) {
		if ( count( $acc['paths'] ) <= HUDAN_VISIT_PATHS_MAX ) { // 超过上限的访问不存路径（见 hudan_visit_acc_row），不用接着攒
			$acc['paths'][] = null === $x['path'] ? '/' : (string) $x['path'];
		}
	} elseif ( 'generate_lead' === $name ) {
		$acc['leads']++;
	}
	$day = (string) $x['day_sh'];
	if ( $day < $acc['day0'] ) {
		$acc['day0'] = $day;
	} elseif ( $day > $acc['day1'] ) {
		$acc['day1'] = $day;
	}
	$acc['cls_mask'] |= 1 << hudan_visit_cls( $x );
	$acc['pre_mask'] |= null === $sig_since || (int) $x['created_at'] < $sig_since ? 1 : 2;
	if ( $x['visitor_id'] !== $acc['vid'] ) {
		$acc['same_vid'] = false;
	}
}

/** 事件都交完了：出 hd_visit 的一行。$skey 是访问的键。 */
function hudan_visit_acc_row( string $skey, array $acc ): array {
	$ss       = $acc['ss'];
	$vid      = $acc['vid'];
	$day0     = $acc['day0'];
	$day1     = $acc['day1'];
	$cls_mask = $acc['cls_mask'];
	$pre_mask = $acc['pre_mask'];
	$same_vid = $acc['same_vid'];
	$leads    = $acc['leads'];
	$paths    = $acc['paths'];
	$names    = $acc['names'];
	if ( hudan_q_is_anon( $skey ) ) {
		$paths = array(); // 没有访问编号的事件：现在的算法不把它的页面算进"页面"面板
	}
	$too_big    = $ss[ HUDAN_S_PV ] > HUDAN_VISIT_PATHS_MAX;
	$paths_json = $too_big ? '[]' : hudan_json( $paths );
	if ( strlen( $paths_json ) > HUDAN_VISIT_PATHS_BYTES ) {
		$too_big    = true;
		$paths_json = '[]';
	}
	$one_cls = array( 1 => 0, 2 => 1, 4 => 2, 8 => 3 );
	$messy   = $day0 !== $day1 || ! isset( $one_cls[ $cls_mask ] ) || 3 === $pre_mask || ! $same_vid || $too_big;
	return array(
		'visitor_id'  => null === $vid ? '' : (string) $vid,
		'skey'        => $skey,
		'mixed'       => $messy ? 1 : 0,
		'day_sh'      => $day0,
		'day_max'     => $day1,
		'cls'         => $messy ? 0 : $one_cls[ $cls_mask ],
		'cls_mask'    => $cls_mask,
		'pre_mask'    => $pre_mask,
		'first_at'    => $ss[ HUDAN_S_START ],
		'n'           => $ss[ HUDAN_S_N ],
		'pv'          => $ss[ HUDAN_S_PV ],
		'leave_s'     => $ss[ HUDAN_S_LEAVE ],
		'flags'       => $ss[ HUDAN_S_FLAGS ],
		'leads'       => $leads,
		'entry'       => $ss[ HUDAN_S_ENTRY ],
		'exit_p'      => $ss[ HUDAN_S_EXIT ],
		'ch'          => $ss[ HUDAN_S_CHANNEL ],
		'ch_ref'      => $ss[ HUDAN_S_REF ],
		'ch_source'   => $ss[ HUDAN_S_SOURCE ],
		'ch_campaign' => $ss[ HUDAN_S_CAMPAIGN ],
		'country'     => $ss[ HUDAN_S_COUNTRY ],
		'device'      => $ss[ HUDAN_S_DEVICE ],
		'browser'     => $ss[ HUDAN_S_BROWSER ],
		'os'          => $ss[ HUDAN_S_OS ],
		'paths'       => $paths_json,
		'names'       => hudan_json( $names ),
		'ch_medium'   => $acc['src4']['ch_medium'] ?? null,
		'ch_term'     => $acc['src4']['ch_term'] ?? null,
		'ch_content'  => $acc['src4']['ch_content'] ?? null,
		'click_id'    => $acc['src4']['click_id'] ?? null,
	);
}

/**
 * 把几行小结（hudan_visit_row 的结果）写进 hd_visit。同一个 skey 已经有的那一行被换掉：
 * 用 REPLACE，一条语句里"去掉旧的、写进新的"，别的请求不会读到"这一行暂时没有"的样子；
 * 访客编号变了（主键变了）也只留新的一行，因为 skey 另有唯一索引。
 * 一条语句不超过 HUDAN_STATS_TIDY_CHUNK 行、HUDAN_VISIT_PUT_BYTES 字节。数据库出错时抛 RuntimeException( 'stats_db_failed' )。
 */
function hudan_visit_put( array $db, array $rows ): void {
	$head   = '';
	$values = array();
	$bytes  = 0;
	foreach ( $rows as $row ) {
		$v = '(' . implode( ', ', array_map( $db['esc'], array_values( $row ) ) ) . ')';
		if ( $values && ( $bytes + strlen( $v ) > HUDAN_VISIT_PUT_BYTES || count( $values ) >= HUDAN_STATS_TIDY_CHUNK ) ) {
			call_user_func( $db['exec'], $head . implode( ', ', $values ) );
			$values = array();
			$bytes  = 0;
		}
		$head     = 'REPLACE INTO ' . call_user_func( $db['table'], 'hd_visit' ) . ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES ';
		$values[] = $v;
		$bytes   += strlen( $v );
	}
	if ( $values ) {
		call_user_func( $db['exec'], $head . implode( ', ', $values ) );
	}
}

/** 已有的小结要全部重补：查询先不用小结，补小结的进度回到开头。 */
function hudan_visit_restart( array $db ): void {
	hudan_stats_setting_set( $db, 'visit_ready', '0' );
	hudan_stats_setting_set( $db, 'visit_fill_after', '' );
	hudan_stats_setting_set( $db, 'visit_fill_anon', '0' );
}

/** 写小结，写不进去不抛异常。返回 true = 写好了（或者没有要写的），false = 写不进去。 */
function hudan_visit_try_put( array $db, array $rows ): bool {
	try {
		hudan_visit_put( $db, $rows );
	} catch ( \RuntimeException $e ) {
		return false;
	}
	return true;
}

/**
 * 小结表写不进去了（被删了、坏了）：查询先不用小结；把记下的表结构版本号清掉，
 * 数据接口下一次调用时（hudan_stats_ready）会重新建表，补小结的任务从头补。
 */
function hudan_visit_broken( array $db ): void {
	hudan_visit_restart( $db );
	hudan_stats_setting_set( $db, 'stats_schema', '' );
}

/** 小结能不能用：旧数据的小结补完了没有（设置 visit_ready 是 '1'）。 */
function hudan_visit_usable( array $db ): bool {
	return '1' === hudan_stats_setting_get( $db, 'visit_ready' );
}

/**
 * 给旧数据补小结：升级上来的站，以前整理过的访问没有小结；起点挪过、小结表重建过以后，也要从头补一遍。
 * 一次最多补 $max 行。先按访问编号的顺序补访问（访问编号从事件表里列；进度记在设置 visit_fill_after），再按事件编号补没有访问编号的事件（visit_fill_anon），
 * 都补完了把 visit_ready 设成 '1'。每写完一小批就记一次进度，中途断了下次接着补；重复补结果不变。
 * 这期间新来的事件由整理任务写小结，两边写出来的同一行内容相同，谁后写都一样。
 *
 * 返回 array( 'visits' => 这次写了几行, 'more' => 还有没有没补完的 )：
 *   已经补完（visit_ready 是 '1'）        0 / false，什么都不做；
 *   $max 小于 1，或者别的请求正拿着整理锁，或者正等着全部从头整理（visit_resync）  0 / true，这一次不补；
 *   小结写不进去                          记下"小结不能用了、表要重建"（hudan_visit_broken），more 是 false：下一次调用重建表以后从头补。
 * 读事件表、访问表出错时抛 RuntimeException( 'stats_db_failed' )。
 */
function hudan_visit_fill( array $db, int $max ): array {
	if ( hudan_visit_usable( $db ) ) {
		return array( 'visits' => 0, 'more' => false );
	}
	if ( $max < 1 || '1' === hudan_stats_setting_get( $db, 'visit_resync' ) || ! hudan_stats_lock( $db ) ) {
		return array( 'visits' => 0, 'more' => true );
	}
	try {
		return hudan_visit_fill_run( $db, $max );
	} finally {
		hudan_stats_unlock( $db );
	}
}

/** hudan_visit_fill() 干活的那一段（已经拿着锁）。 */
function hudan_visit_fill_run( array $db, int $max ): array {
	$event  = call_user_func( $db['table'], 'hd_event' );
	$not_bo = 'name NOT IN ' . hudan_stats_in( $db, HUDAN_STATS_BACKOFFICE );
	$after  = (string) hudan_stats_setting_get( $db, 'visit_fill_after', '' );
	$anon   = (int) hudan_stats_setting_get( $db, 'visit_fill_anon', '0' );
	if ( '' === $after && 0 === $anon ) {
		// 从头补：先按全部事件把"升级以来"的起点算对（和 hudan_q_meta 同一个算法）。
		// 升级上来的站设置表里还没有起点；整理任务只看它那一批事件，会把起点记得太晚。
		// 一条带信号的事件都没有时记成空串（= 现在没有起点）：事件被清空以后，旧的起点不能留着。
		$r    = call_user_func( $db['rows'], 'SELECT MIN(created_at) AS s FROM ' . $event . ' WHERE sig IS NOT NULL AND session_id IS NOT NULL AND ' . $not_bo );
		$live = isset( $r[0]['s'] ) ? (string) (int) $r[0]['s'] : '';
		if ( $live !== (string) hudan_stats_setting_get( $db, 'sig_since', '' ) ) {
			hudan_stats_setting_set( $db, 'sig_since', $live );
		}
	}
	$since = hudan_visit_since( $db );
	$done  = 0;

	// 1. 访问。访问编号从事件表里列，不从访问表（hd_session）列：旧版的整理任务漏掉过的访问，访问表里没有它，
	//    从访问表列就补不到，读小结时会少这一次访问，而现在的算法是直接读事件的，两边的数就对不上了。
	//    一次读回来的事件有上限；事件特别多的访问单独一批，一页一页读（hudan_stats_batches）。
	$sids = array_column(
		call_user_func( $db['rows'], 'SELECT DISTINCT session_id FROM ' . $event . ' WHERE session_id > ' . call_user_func( $db['esc'], $after ) . ' ORDER BY session_id LIMIT ' . $max ),
		'session_id'
	);
	foreach ( array_chunk( $sids, HUDAN_STATS_TIDY_CHUNK ) as $chunk ) {
		$chunk = array_map( 'strval', $chunk );
		$vrows = array();
		foreach ( hudan_stats_batches( $db, $chunk ) as $batch ) {
			if ( $batch[1] ) {
				$acc = null;
				hudan_stats_each_event(
					$db,
					$batch[0][0],
					HUDAN_VISIT_EVENT_COLS,
					function ( array $x ) use ( &$acc, $since ): void {
						if ( null === $acc ) {
							$acc = hudan_visit_acc( $x );
						}
						hudan_visit_acc_add( $acc, $x, $since );
					}
				);
				if ( null !== $acc ) {
					$vrows[] = hudan_visit_acc_row( $batch[0][0], $acc );
				}
				continue;
			}
			$by = array();
			foreach ( call_user_func( $db['rows'], 'SELECT ' . HUDAN_VISIT_EVENT_COLS . ' FROM ' . $event . ' WHERE session_id IN ' . hudan_stats_in( $db, $batch[0] ) . ' AND ' . $not_bo . ' ORDER BY created_at, id' ) as $x ) {
				$by[ $x['session_id'] ][] = $x;
			}
			foreach ( $by as $sid => $events ) {
				$vrows[] = hudan_visit_row( (string) $sid, $events, $since );
			}
		}
		if ( ! hudan_visit_try_put( $db, $vrows ) ) {
			hudan_visit_broken( $db );
			return array( 'visits' => $done, 'more' => false );
		}
		hudan_stats_setting_set( $db, 'visit_fill_after', $chunk[ count( $chunk ) - 1 ] );
		$done += count( $vrows );
	}
	$room = $max - count( $sids );
	if ( $room < 1 ) {
		return array( 'visits' => $done, 'more' => true );
	}

	// 2. 没有访问编号的事件
	$rows = call_user_func( $db['rows'], 'SELECT ' . HUDAN_VISIT_EVENT_COLS . ' FROM ' . $event . ' WHERE session_id IS NULL AND id > ' . $anon . ' AND ' . $not_bo . ' ORDER BY id LIMIT ' . $room );
	foreach ( array_chunk( $rows, HUDAN_STATS_TIDY_CHUNK ) as $chunk ) {
		$vrows = array();
		foreach ( $chunk as $x ) {
			$vrows[] = hudan_visit_row( hudan_q_session_key( $x ), array( $x ), $since );
		}
		if ( ! hudan_visit_try_put( $db, $vrows ) ) {
			hudan_visit_broken( $db );
			return array( 'visits' => $done, 'more' => false );
		}
		hudan_stats_setting_set( $db, 'visit_fill_anon', (string) (int) $chunk[ count( $chunk ) - 1 ]['id'] );
		$done += count( $vrows );
	}
	if ( count( $rows ) >= $room ) {
		return array( 'visits' => $done, 'more' => true );
	}
	hudan_stats_setting_set( $db, 'visit_ready', '1' );
	return array( 'visits' => $done, 'more' => false );
}

/**
 * 小结和事件表对得上号的记录（设置 visit_sync）：整理任务每次推进进度时记一次，写成
 *   "整理进度:事件表里编号不超过它的行数:这些行的收到时间之和"。
 * 返回 array( 整理进度, 行数, 时间之和 )；还没有记录时返回 null。
 *
 * 用处：小结是从事件算出来另存的一份。有人直接去库里删事件、清空事件表、改整理进度，小结不会跟着变，读小结就会给出旧的数。
 * 所以读小结之前拿这条记录和事件表现在的样子对一下（hudan_q_visit_plan），整理任务开头拿它和整理进度对一下，
 * 对不上就不用小结，全部从头整理（hudan_visit_stale）。
 * 只对行数不够：事件表清空以后再写进同样多的行，行数一样，所以再对一个时间之和。三个数记在同一个键里，读一次就是配好的一组。
 */
function hudan_visit_sync( array $db ): ?array {
	$v = (string) hudan_stats_setting_get( $db, 'visit_sync', '' );
	return 1 === preg_match( '/^(\d{1,18}):(\d{1,18}):(\d{1,18})$/', $v, $m ) ? array( (int) $m[1], (int) $m[2], (int) $m[3] ) : null;
}

/**
 * 发现小结和事件表对不上了：查询先不用小结，并记下"要全部从头整理"（设置 visit_resync）。
 * 真正动手在整理任务里（它拿着锁）：清空小结表、把整理进度拨回开头，再把全部事件重新整理一遍。
 */
function hudan_visit_stale( array $db ): void {
	hudan_stats_setting_set( $db, 'visit_resync', '1' );
	hudan_visit_restart( $db );
}

/** 已有的小结全部作废：清空小结表，补小结的进度回到开头。清不掉（表没了）返回 false。 */
function hudan_visit_reset( array $db ): bool {
	try {
		call_user_func( $db['exec'], 'DELETE FROM ' . call_user_func( $db['table'], 'hd_visit' ) );
	} catch ( \RuntimeException $e ) {
		return false;
	}
	hudan_visit_restart( $db );
	return true;
}

/** 设置表里记的"升级以来"的起点（秒）。没有这个键、或者记的是空串（现在一条带真人信号的事件都没有）时返回 null。 */
function hudan_visit_since( array $db ): ?int {
	$v = hudan_stats_setting_get( $db, 'sig_since' );
	return null === $v || '' === $v ? null : (int) $v;
}
