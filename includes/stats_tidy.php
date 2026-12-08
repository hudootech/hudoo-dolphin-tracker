<?php
/**
 * 站内统计的整理任务：把事件归成一次次访问（hd_session），并按访问判"整次访问没有任何鼠标、键盘、触摸动作"。
 * 不依赖任何 CMS。兼容 PHP 7.4。依赖 stats_schema.php（$db 的约定、读写设置）。
 *
 * 判断规则照搬本机看板（dashboard/board.html:360-372）。这一条要看完整次访问，采集的时候判不了，所以放在这里事后判；
 * 结论可以反悔：访问后来又来了新事件，会重新判一遍。
 *
 * 一次访问的结论（hd_session.verdict），按顺序判断：
 *   nosig    没有一条事件带真人信号（旧版脚本采的）：不判
 *   human    有任何一条事件动过鼠标、键盘或触摸；或者这次访问有询盘（询盘都有人看，不能被藏起来）
 *   bot      所有事件的机器分数都在 60 及以上：本来就是机器，不重复算进"没有动作"
 *   pending  最后一条不是"离开页面"，而且离现在不到 30 分钟：访客可能还在看，先不判
 *   idle     其余：整次访问没有任何动作，算机器。这次访问里不是机器的事件，hd_event.idle 记 1
 *
 * 后台阶段事件（HUDAN_STATS_BACKOFFICE）不算进访问。没有访问编号的事件不进访问表。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_STATS_BACKOFFICE = array( 'lead_received', 'qualify_lead', 'lead_rejected', 'sales_accepted', 'close_convert_lead' );
const HUDAN_STATS_PENDING_S  = 1800; // 最后一条不是"离开页面"时，多少秒之内算"可能还在看"
const HUDAN_STATS_TIDY_CHUNK = 200;  // 一批处理几个访问
const HUDAN_STATS_SETTLE_S   = 10;   // 收到不满这么多秒的事件：照常整理，但整理进度不越过它
const HUDAN_STATS_TIDY_ANON  = 2000; // 一轮最多给多少条没有访问编号的事件写小结
const HUDAN_STATS_BIG_VISIT  = 5000; // 一次从事件表读回来的事件不超过这么多条：一批访问的事件加起来不超过它；一次访问自己就超过的，一页一页读
const HUDAN_STATS_BIG_PAGE   = 2000; // 一页一页读的时候，一页几条

require_once __DIR__ . '/stats_visit.php'; // 访问小结怎么算、怎么写（它用到 stats_query.php 里的函数，调用整理任务之前那个文件也要加载好）

/** 把一组值拼成 SQL 的 IN 列表：('a', 'b')。 */
function hudan_stats_in( array $db, array $values ): string {
	return '(' . implode( ', ', array_map( $db['esc'], array_values( $values ) ) ) . ')';
}

/**
 * 一次访问的结论。$events 是这次访问的全部事件（已按 created_at、id 排好），每条要有 name、sig、bot_score、created_at。
 */
function hudan_stats_verdict( array $events, int $now ): string {
	$st = hudan_stats_verdict_new();
	foreach ( $events as $e ) {
		hudan_stats_verdict_see( $st, $e );
	}
	return hudan_stats_verdict_of( $st, $now );
}

/**
 * 判结论要记的几件事的初值。事件特别多的访问不能一次读进内存，所以拆成"看一条、记一下"（hudan_stats_verdict_see），看完再下结论（hudan_stats_verdict_of）。
 * 依次是：有没有带真人信号的事件、动过没有、有没有询盘、是不是全是机器、最后一条事件的名字、最后一条事件的收到时间。
 */
function hudan_stats_verdict_new(): array {
	return array( false, false, false, true, '', 0 );
}

/** 看一条事件（要按 created_at、id 的顺序交进来）。$e 要有 name、sig、bot_score、created_at。 */
function hudan_stats_verdict_see( array &$st, array $e ): void {
	if ( null !== $e['sig'] ) {
		$st[0] = true;
		if ( (int) $e['sig'] & 7 ) { // 1 鼠标、2 键盘、4 触摸；第 8 位是"自动化浏览器"，不算动作
			$st[1] = true;
		}
	}
	if ( 'generate_lead' === $e['name'] ) {
		$st[2] = true;
	}
	if ( (int) $e['bot_score'] < 60 ) {
		$st[3] = false;
	}
	$st[4] = (string) $e['name'];
	$st[5] = (int) $e['created_at'];
}

/** 全部事件看完以后下结论。 */
function hudan_stats_verdict_of( array $st, int $now ): string {
	if ( ! $st[0] ) {
		return 'nosig';
	}
	if ( $st[1] || $st[2] ) {
		return 'human';
	}
	if ( $st[3] ) {
		return 'bot';
	}
	if ( 'page_leave' !== $st[4] && $now - $st[5] < HUDAN_STATS_PENDING_S ) {
		return 'pending';
	}
	return 'idle';
}

/**
 * 把一组访问分成几批，免得一次把太多事件读进内存（爬虫式的访问一次能有几万条事件）。
 * 返回 array( array( 访问编号的列表, 是不是"单独一次的大访问" ), … )：
 *   普通的一批  这些访问的事件加起来不超过 HUDAN_STATS_BIG_VISIT 条，可以一次读回来；
 *   大访问      一次访问自己就超过 HUDAN_STATS_BIG_VISIT 条，单独成一批，调用的地方要一页一页读它（hudan_stats_each_event）。
 * 数事件的时候连后台阶段事件一起数（只会多算，不会少算）。$sids 里的访问编号都要是字符串。
 */
function hudan_stats_batches( array $db, array $sids ): array {
	$n = array();
	foreach ( call_user_func( $db['rows'], 'SELECT session_id, COUNT(*) AS n FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE session_id IN ' . hudan_stats_in( $db, $sids ) . ' GROUP BY session_id' ) as $r ) {
		$n[ (string) $r['session_id'] ] = (int) $r['n'];
	}
	$out = array();
	$cur = array();
	$sum = 0;
	foreach ( $sids as $sid ) {
		$c = $n[ $sid ] ?? 0;
		if ( $c > HUDAN_STATS_BIG_VISIT ) {
			$out[] = array( array( $sid ), true );
			continue;
		}
		if ( $cur && $sum + $c > HUDAN_STATS_BIG_VISIT ) {
			$out[] = array( $cur, false );
			$cur   = array();
			$sum   = 0;
		}
		$cur[] = $sid;
		$sum  += $c;
	}
	if ( $cur ) {
		$out[] = array( $cur, false );
	}
	return $out;
}

/**
 * 把一次访问的事件（不含后台阶段事件）按 created_at、id 的顺序一条条交给 $fn，一页一页地读，不一次读进内存。
 * $cols 是要读的列，里面要有 id 和 created_at。
 */
function hudan_stats_each_event( array $db, string $sid, string $cols, callable $fn ): void {
	$sql = 'SELECT ' . $cols . ' FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE session_id = ' . call_user_func( $db['esc'], $sid )
		. ' AND name NOT IN ' . hudan_stats_in( $db, HUDAN_STATS_BACKOFFICE );
	$t   = 0;
	$id  = 0;
	do {
		$rows = call_user_func( $db['rows'], $sql . ' AND (created_at > ' . $t . ' OR (created_at = ' . $t . ' AND id > ' . $id . ')) ORDER BY created_at, id LIMIT ' . HUDAN_STATS_BIG_PAGE );
		foreach ( $rows as $r ) {
			call_user_func( $fn, $r );
			$t  = (int) $r['created_at'];
			$id = (int) $r['id'];
		}
	} while ( count( $rows ) === HUDAN_STATS_BIG_PAGE );
}

/**
 * 整理一批访问。$now 是"现在"的 Unix 秒（判"可能还在看"用）。一次最多处理 $max 个访问。
 *
 * 要处理的访问有两种：
 *   1. 上次整理之后有新事件的访问（事件编号大于设置 tidy_after）；
 *   2. 之前判成"先不判"、现在已经过了 30 分钟的访问。
 * 每个访问都读它的全部事件重判一遍，重写 hd_session 那一行和它的事件的 idle 标记；再把这些访问的访客"哪次是第一次来"重算一遍
 * （历史数据可能后写进来，更早的访问会后出现）。
 *
 * 返回 array( 'sessions' => 处理了几个访问, 'more' => 还有没有没处理的 )。
 * 整理进度 tidy_after 在这一次全部处理完以后才推进，中途断了下次从原处重来；重复整理结果不变。
 * 进度不越过刚收到（HUDAN_STATS_SETTLE_S 秒以内）的事件：两条事件同时写入时，编号小的那条可能晚一点才看得见，
 * 进度要是已经越过它，它就再也不会被整理了。留着不越过，下一次会把这一小段再看一遍。
 * 数据库出错时抛 RuntimeException( 'stats_db_failed' )。
 *
 * 顺手写访问小结（hd_visit，见 stats_visit.php）：每处理一次访问，把它的小结整行换成新的；没有访问编号的事件每条一行。
 * - 同一时刻只让一个请求整理（hudan_stats_lock，在 stats_schema.php）。别的请求正在整理时这一次什么都不做，返回 0 / true：
 *   两个请求同时整理同一次访问时，读得早、写得晚的那个会把旧的小结盖在新的上面，而整理进度已经过去了，再没有人来改正。
 *   more 说 true，是因为这一次没整理成，接下来查出来的数可能带着还没判定的访问：数据接口会报 catching_up，页面过一会儿再取一次。
 * - 小结写不进去（表被删了、坏了）不连累整理：记下"小结不能用了、表要重建"（hudan_visit_broken），这一轮剩下的不再写小结。
 *   查询会改用从事件现算的老办法；数据接口下一次调用时重建表，补小结的任务从头补。
 * - "升级以来"的起点（设置 sig_since）在这里维护：见到更早的"带真人信号、有访问编号"的事件就往前挪。
 *   挪了以后，已有的小结是按旧起点算的，要全部重补（hudan_visit_restart）；小结表还是空的时候不用。
 */
function hudan_stats_tidy( array $db, int $now, int $max = 2000 ): array {
	if ( ! hudan_stats_lock( $db ) ) {
		return array( 'sessions' => 0, 'more' => true );
	}
	try {
		return hudan_stats_tidy_run( $db, $now, $max );
	} finally {
		hudan_stats_unlock( $db );
	}
}

/** hudan_stats_tidy() 干活的那一段（已经拿着锁）。 */
function hudan_stats_tidy_run( array $db, int $now, int $max ): array {
	$max     = max( 1, $max );
	$event   = call_user_func( $db['table'], 'hd_event' );
	$session = call_user_func( $db['table'], 'hd_session' );
	$not_bo  = 'name NOT IN ' . hudan_stats_in( $db, HUDAN_STATS_BACKOFFICE );
	$more    = false;

	// 1. 有新事件的访问：按事件编号往后看，凑够 $max 个访问就停。进度只推进到"它前面的事件所属的访问都在这一批里"的地方。
	$after = (int) hudan_stats_setting_get( $db, 'tidy_after', '0' );
	$mark  = $after;
	$hold  = null; // 第一条刚收到的事件之前的那个编号

	// 小结和事件表对不对得上号（见 stats_visit.php 的 hudan_visit_sync）。两种情况要全部从头来：
	//   查询时发现对不上（有人直接删过事件、清空过事件表），记了 visit_resync；
	//   记录里的整理进度和现在的不一样（有人动过整理进度）。
	// 事件表清空以后新事件的编号会从 1 重新开始，落在旧的整理进度之内，照旧的进度往后看就永远看不到它们。
	// 所以不只是小结作废，整理进度也拨回开头，全部事件重新整理一遍。先拨进度、清记录，最后才去掉 visit_resync：中途断了下次还会再来。
	$visits_ok = true;
	$sync      = hudan_visit_sync( $db );
	if ( '1' === hudan_stats_setting_get( $db, 'visit_resync' ) || ( null !== $sync && $sync[0] !== $after ) ) {
		$visits_ok = hudan_visit_reset( $db );
		hudan_stats_setting_set( $db, 'tidy_after', '0' );
		hudan_stats_setting_set( $db, 'visit_sync', '' );
		hudan_stats_setting_set( $db, 'visit_resync', '0' );
		$after = 0;
		$mark  = 0;
		$sync  = null;
	}
	if ( null !== $sync ) {
		$seen = $sync[1];
		$sum  = $sync[2];
	} else { // 还没有记录（刚建表、刚升级、刚从头来）：数一遍
		$r    = $after > 0 ? call_user_func( $db['rows'], 'SELECT COUNT(*) AS n, SUM(created_at) AS s FROM ' . $event . ' WHERE id <= ' . $after )[0] : array( 'n' => 0, 's' => 0 );
		$seen = (int) $r['n'];
		$sum  = (int) $r['s'];
	}
	$hold_seen = $seen;
	$hold_sum  = $sum;
	$sids  = array();
	$anon  = array(); // 没有访问编号、又不是后台阶段事件的：事件的编号。它们不进访问表，只写小结
	do {
		$rows = call_user_func( $db['rows'], 'SELECT id, session_id, created_at, name FROM ' . $event . ' WHERE id > ' . $mark . ' ORDER BY id LIMIT 1000' );
		foreach ( $rows as $r ) {
			if ( null === $hold && (int) $r['created_at'] > $now - HUDAN_STATS_SETTLE_S ) {
				$hold      = $mark;
				$hold_seen = $seen;
				$hold_sum  = $sum;
			}
			$sid = $r['session_id'];
			if ( null === $sid ) {
				if ( ! in_array( $r['name'], HUDAN_STATS_BACKOFFICE, true ) ) {
					if ( count( $anon ) >= HUDAN_STATS_TIDY_ANON ) {
						$more = true;
						break 2;
					}
					$anon[] = (int) $r['id'];
				}
			} elseif ( ! isset( $sids[ $sid ] ) ) {
				if ( count( $sids ) >= $max ) {
					$more = true;
					break 2;
				}
				$sids[ $sid ] = true;
			}
			$mark = (int) $r['id'];
			$seen++;
			$sum += (int) $r['created_at'];
		}
	} while ( $rows );

	// 2. 之前"先不判"、现在到时间了的访问：用剩下的名额
	$room = $max - count( $sids );
	$due  = call_user_func(
		$db['rows'],
		'SELECT session_id FROM ' . $session . " WHERE verdict = 'pending' AND last_at <= " . ( $now - HUDAN_STATS_PENDING_S ) . ' ORDER BY last_at, session_id LIMIT ' . ( $max + 1 )
	);
	foreach ( $due as $r ) {
		if ( isset( $sids[ $r['session_id'] ] ) ) {
			continue;
		}
		if ( $room < 1 ) {
			$more = true;
			break;
		}
		$sids[ $r['session_id'] ] = true;
		$room--;
	}

	// 3. 一批一批地重判，顺手写小结。一次读回来的事件有上限（hudan_stats_batches）；事件特别多的访问单独一批，一页一页读
	$done  = 0;
	$since = hudan_visit_since( $db ); // "升级以来"的起点；还没有时是 null
	$see   = function ( array $r ) use ( &$since, &$moved ): void { // 见到更早的带真人信号的事件：起点往前挪
		if ( null !== $r['sig'] && ( null === $since || (int) $r['created_at'] < $since ) ) {
			$since = (int) $r['created_at'];
			$moved = true;
		}
	};
	$batches = array();
	foreach ( array_chunk( array_map( 'strval', array_keys( $sids ) ), HUDAN_STATS_TIDY_CHUNK ) as $chunk ) {
		$batches = array_merge( $batches, hudan_stats_batches( $db, $chunk ) );
	}
	foreach ( $batches as $batch ) {
		list( $ids, $big ) = $batch;
		$by    = array(); // 普通的一批：访问编号 => 它的全部事件
		$facts = array(); // 访问编号 => array( 第一条事件上的访客, 第一条的收到时间, 最后一条的收到时间, 事件数, 结论 )
		$moved = false;
		if ( $big ) {
			$st    = hudan_stats_verdict_new();
			$count = 0;
			$first = null;
			hudan_stats_each_event(
				$db,
				$ids[0],
				'id, created_at, name, visitor_id, sig, bot_score',
				function ( array $r ) use ( $see, &$st, &$count, &$first ): void {
					$see( $r );
					hudan_stats_verdict_see( $st, $r );
					if ( 0 === $count++ ) {
						$first = $r;
					}
				}
			);
			if ( $count > 0 ) {
				$facts[ $ids[0] ] = array( $first['visitor_id'], (int) $first['created_at'], $st[5], $count, hudan_stats_verdict_of( $st, $now ) );
			}
		} else {
			$rows = call_user_func(
				$db['rows'],
				'SELECT ' . HUDAN_VISIT_EVENT_COLS . ', sig FROM ' . $event . ' WHERE session_id IN ' . hudan_stats_in( $db, $ids ) . ' AND ' . $not_bo . ' ORDER BY created_at, id'
			);
			foreach ( $rows as $r ) {
				$by[ $r['session_id'] ][] = $r;
				$see( $r );
			}
			unset( $rows );
			foreach ( $by as $sid => $events ) {
				$facts[ (string) $sid ] = array( $events[0]['visitor_id'], (int) $events[0]['created_at'], (int) $events[ count( $events ) - 1 ]['created_at'], count( $events ), hudan_stats_verdict( $events, $now ) );
			}
		}
		if ( $moved ) {
			hudan_stats_setting_set( $db, 'sig_since', (string) $since );
			// 已经写进去的小结是按旧起点算的，要全部重补。小结表还是空的（全新的站收到第一批事件）就没有要重补的
			try {
				if ( call_user_func( $db['rows'], 'SELECT 1 FROM ' . call_user_func( $db['table'], 'hd_visit' ) . ' LIMIT 1' ) ) {
					hudan_visit_restart( $db );
				}
			} catch ( \RuntimeException $e ) {
				$visits_ok = false; // 小结表读不了：和写不进去一样处理
			}
		}
		$values   = array();
		$idle     = array();
		$not_idle = array();
		$visitors = array();
		$vrows    = array();
		foreach ( $facts as $sid => $fact ) {
			$sid      = (string) $sid;
			$verdict  = $fact[4];
			$is_idle  = 'idle' === $verdict;
			$values[] = '(' . implode( ', ', array(
				call_user_func( $db['esc'], $sid ),
				call_user_func( $db['esc'], $fact[0] ), // 访客取第一条事件上的，和看板一样
				$fact[1],
				$fact[2],
				$fact[3],
				call_user_func( $db['esc'], $verdict ),
			) ) . ')';
			if ( $is_idle ) {
				$idle[] = $sid;
			} else {
				$not_idle[] = $sid;
			}
			// 小结：事件上的 idle 用刚判出来的结论（和下面两条 UPDATE 写进库的一样），不再读一遍库
			if ( $big ) {
				$acc = null;
				hudan_stats_each_event(
					$db,
					$sid,
					HUDAN_VISIT_EVENT_COLS,
					function ( array $x ) use ( &$acc, $is_idle, $since ): void {
						$x['idle'] = $is_idle && (int) $x['bot_score'] < 60 ? 1 : 0;
						if ( null === $acc ) {
							$acc = hudan_visit_acc( $x );
						}
						hudan_visit_acc_add( $acc, $x, $since );
					}
				);
				if ( null !== $acc ) {
					$vrows[] = hudan_visit_acc_row( $sid, $acc );
				}
			} else {
				$events = $by[ $sid ];
				foreach ( $events as $i => $e ) {
					$events[ $i ]['idle'] = $is_idle && (int) $e['bot_score'] < 60 ? 1 : 0;
				}
				$vrows[] = hudan_visit_row( $sid, $events, $since );
			}
			if ( null !== $fact[0] ) {
				$visitors[ $fact[0] ] = true;
			}
		}
		if ( ! $values ) {
			continue; // 这一批的访问都只有后台阶段事件
		}
		call_user_func(
			$db['exec'],
			'INSERT INTO ' . $session . ' (session_id, visitor_id, first_at, last_at, n_events, verdict) VALUES ' . implode( ', ', $values )
			. ' ON DUPLICATE KEY UPDATE visitor_id = VALUES(visitor_id), first_at = VALUES(first_at), last_at = VALUES(last_at), n_events = VALUES(n_events), verdict = VALUES(verdict)'
		);
		if ( $idle ) {
			call_user_func( $db['exec'], 'UPDATE ' . $event . ' SET idle = 1 WHERE session_id IN ' . hudan_stats_in( $db, $idle ) . ' AND idle = 0 AND (bot_score IS NULL OR bot_score < 60) AND ' . $not_bo );
		}
		if ( $not_idle ) {
			call_user_func( $db['exec'], 'UPDATE ' . $event . ' SET idle = 0 WHERE session_id IN ' . hudan_stats_in( $db, $not_idle ) . ' AND idle = 1' );
		}
		if ( $visitors ) {
			hudan_stats_tidy_first( $db, array_map( 'strval', array_keys( $visitors ) ) );
		}
		$visits_ok = $visits_ok && hudan_visit_try_put( $db, $vrows );
		$done     += count( $facts );
	}

	// 4. 没有访问编号的事件：每条一行小结
	foreach ( array_chunk( $anon, HUDAN_STATS_TIDY_CHUNK ) as $ids ) {
		if ( ! $visits_ok ) {
			break;
		}
		$vrows = array();
		foreach ( call_user_func( $db['rows'], 'SELECT ' . HUDAN_VISIT_EVENT_COLS . ' FROM ' . $event . ' WHERE id IN (' . implode( ', ', $ids ) . ') ORDER BY id' ) as $x ) {
			$vrows[] = hudan_visit_row( hudan_q_session_key( $x ), array( $x ), $since );
		}
		$visits_ok = hudan_visit_try_put( $db, $vrows );
	}
	if ( ! $visits_ok ) {
		hudan_visit_broken( $db );
	}

	if ( null !== $hold && $hold < $mark ) {
		$mark = $hold;
		$seen = $hold_seen;
		$sum  = $hold_sum;
	}
	if ( $mark !== $after ) {
		hudan_stats_setting_set( $db, 'tidy_after', (string) $mark );
	}
	if ( null === $sync || $mark !== $after ) {
		hudan_stats_setting_set( $db, 'visit_sync', $mark . ':' . $seen . ':' . $sum );
	}
	return array( 'sessions' => $done, 'more' => $more );
}

/**
 * 给这些访客重算"哪次访问是第一次来"：这位访客最早的那条事件（按收到时间，同一秒的按事件编号）所在的访问记 1，其余记 0。
 * 和看板的算法一样（board.html 的 firstSid）。
 */
function hudan_stats_tidy_first( array $db, array $visitors ): void {
	$event   = call_user_func( $db['table'], 'hd_event' );
	$session = call_user_func( $db['table'], 'hd_session' );
	$in      = hudan_stats_in( $db, $visitors );
	$where   = 'session_id IS NOT NULL AND name NOT IN ' . hudan_stats_in( $db, HUDAN_STATS_BACKOFFICE );
	$rows    = call_user_func(
		$db['rows'],
		'SELECT e.visitor_id, e.session_id FROM ' . $event . ' e JOIN (SELECT visitor_id AS v, MIN(created_at) AS m FROM ' . $event . ' WHERE visitor_id IN ' . $in . ' AND ' . $where
		. ' GROUP BY visitor_id) f ON e.visitor_id = f.v AND e.created_at = f.m WHERE e.' . $where . ' ORDER BY e.id'
	);
	$first = array();
	foreach ( $rows as $r ) {
		if ( ! isset( $first[ $r['visitor_id'] ] ) ) {
			$first[ $r['visitor_id'] ] = $r['session_id'];
		}
	}
	if ( ! $first ) {
		return;
	}
	call_user_func(
		$db['exec'],
		'UPDATE ' . $session . ' SET is_first = CASE WHEN session_id IN ' . hudan_stats_in( $db, array_values( $first ) ) . ' THEN 1 ELSE 0 END WHERE visitor_id IN ' . $in
	);
}
