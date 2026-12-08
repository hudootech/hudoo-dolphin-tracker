<?php
/**
 * 共用核心：渠道由谁判、自己加的规则、重算。要连数据库的部分都在这里；判渠道本身是 channel.php 里的纯函数。
 * $db 的形状同 stats_schema.php 开头写的回调数组。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

/**
 * 这个站的渠道现在由谁判。
 *   browser  沿用访客的浏览器判的（升级上来的站、老装法的站都是这样，数字和以前一样）
 *   server   服务器按规则判
 * 设置里没有这个键、或者是别的值，都按 browser。
 */
function hudan_channel_mode( array $db ): string {
	return 'server' === hudan_stats_setting_get( $db, 'channel_mode' ) ? 'server' : 'browser';
}

/** 自己加的规则，按顺序排好（先匹配到的算数）。每条有 id、source、medium、campaign（空 = 不限）、ch。 */
function hudan_channel_rules( array $db ): array {
	return call_user_func( $db['rows'], 'SELECT id, source, medium, campaign, ch FROM ' . call_user_func( $db['table'], 'hd_rule' ) . ' ORDER BY pos, id' );
}

/**
 * 给后台"渠道规则"标签看的：
 *   mode      这个站的渠道现在由谁判
 *   rules     自己加的规则，按先后（先匹配到的算数）：id、source、medium、campaign（不限的是空串）、ch、who 谁加的、created_at
 *   defaults  默认规则（hudan_channel_defaults()）
 *   log       最近 50 条改动记录，新的在前：at、who、action（mode 切换由谁判、add 加规则、delete 删规则）、detail 改了什么、
 *             changed_sessions、changed_leads（这次改动让多少次访问、多少条询盘的渠道变了；重算还没做完时是到目前为止的数）
 */
function hudan_channel_rules_view( array $db ): array {
	$rules = array();
	foreach ( call_user_func( $db['rows'], 'SELECT id, source, medium, campaign, ch, who, created_at FROM ' . call_user_func( $db['table'], 'hd_rule' ) . ' ORDER BY pos, id' ) as $r ) {
		$rules[] = array( 'id' => (int) $r['id'], 'source' => (string) $r['source'], 'medium' => (string) $r['medium'], 'campaign' => (string) $r['campaign'], 'ch' => (string) $r['ch'], 'who' => (string) $r['who'], 'created_at' => (int) $r['created_at'] );
	}
	$log = array();
	foreach ( call_user_func( $db['rows'], 'SELECT at, who, action, detail, changed_sessions, changed_leads FROM ' . call_user_func( $db['table'], 'hd_rule_log' ) . ' ORDER BY id DESC LIMIT 50' ) as $r ) {
		$detail = json_decode( (string) $r['detail'], true );
		$log[]  = array( 'at' => (int) $r['at'], 'who' => (string) $r['who'], 'action' => (string) $r['action'], 'detail' => is_array( $detail ) ? $detail : array(), 'changed_sessions' => (int) $r['changed_sessions'], 'changed_leads' => (int) $r['changed_leads'] );
	}
	return array( 'mode' => hudan_channel_mode( $db ), 'rules' => $rules, 'defaults' => hudan_channel_defaults(), 'log' => $log );
}

/**
 * 入库时判渠道要用的东西。渠道由浏览器判的站返回 null（事件表的 ch 照旧写浏览器判的那个）；
 * 由服务器判的站返回 array( 'rules' => 自己加的规则 )，交给 hudan_event_row() 的第三个参数。
 */
function hudan_channel_ctx( array $db ): ?array {
	return 'server' === hudan_channel_mode( $db ) ? array( 'rules' => hudan_channel_rules( $db ) ) : null;
}

const HUDAN_CHANNEL_RULE_MAX = 255; // 规则的一个条件最多几个字（和事件表里来源、媒介、广告系列那几列一样长，再长的值事件表里也存不下）

/**
 * 把一条要加的规则收拾好、查一遍。$in 的键：source、medium、campaign（不填、空 = 不限）、ch。
 * 返回 array( 'source' => …, 'medium' => …, 'campaign' => …, 'ch' => … )：三个条件转成小写、去掉首尾空格（判渠道时本来就这样比），不限的是 null。
 * 不合格抛 Hudan_Invalid( 哪一项, 代号 )：
 *   source / medium / campaign  invalid_string 不是文字；too_long 超过 HUDAN_CHANNEL_RULE_MAX 个字；looks_like_contact 像邮箱、电话（规则表里不放联系方式；判断见 util.php 的 hudan_looks_like_contact）
 *   rule                        required 三个条件都没填；duplicate 已经有一条条件完全相同的规则（先匹配到的算数，后加的永远轮不到）
 *   ch                          invalid_enum 不是 12 个渠道之一
 */
function hudan_channel_rule_clean( array $db, array $in ): array {
	$rule = array();
	foreach ( array( 'source', 'medium', 'campaign' ) as $k ) {
		$v = $in[ $k ] ?? null;
		if ( null !== $v && ! is_string( $v ) ) {
			throw new Hudan_Invalid( $k, 'invalid_string' );
		}
		$v = hudan_channel_norm( $v );
		if ( 1 !== preg_match( '/^.{0,' . HUDAN_CHANNEL_RULE_MAX . '}$/us', $v ) ) {
			throw new Hudan_Invalid( $k, 'too_long' );
		}
		if ( hudan_looks_like_contact( $v ) ) { // 像邮箱、像电话都拒，和链接台账同一个判断
			throw new Hudan_Invalid( $k, 'looks_like_contact' );
		}
		$rule[ $k ] = '' === $v ? null : $v;
	}
	if ( array( null, null, null ) === array_values( $rule ) ) {
		throw new Hudan_Invalid( 'rule', 'required' );
	}
	if ( ! in_array( $in['ch'] ?? null, HUDAN_CHANNEL_NAMES, true ) ) {
		throw new Hudan_Invalid( 'ch', 'invalid_enum' );
	}
	foreach ( hudan_channel_rules( $db ) as $r ) {
		if ( array( hudan_channel_norm( $r['source'] ), hudan_channel_norm( $r['medium'] ), hudan_channel_norm( $r['campaign'] ) ) === array( (string) $rule['source'], (string) $rule['medium'], (string) $rule['campaign'] ) ) {
			throw new Hudan_Invalid( 'rule', 'duplicate' );
		}
	}
	$rule['ch'] = $in['ch'];
	return $rule;
}

/**
 * 加一条规则，排在已有规则的后面，并让历史数据按新规则重算（记一笔改动记录，见 hudan_channel_recalc_start）。
 * 返回 array( 'id' => 规则编号 )。规则不合格抛 Hudan_Invalid（见 hudan_channel_rule_clean）。
 * 渠道由浏览器判的站加不了：规则在那种站上不起作用，抛 RuntimeException( 'browser_mode' )。
 */
function hudan_channel_rule_add( array $db, array $in, string $who, int $now ): array {
	if ( 'server' !== hudan_channel_mode( $db ) ) {
		throw new \RuntimeException( 'browser_mode' );
	}
	$rule = hudan_channel_rule_clean( $db, $in );
	$id   = 0;
	hudan_channel_tx(
		$db,
		function () use ( $db, $rule, $who, $now, &$id ): void {
			$t   = call_user_func( $db['table'], 'hd_rule' );
			$pos = (int) call_user_func( $db['rows'], 'SELECT IFNULL(MAX(pos), 0) + 1 AS p FROM ' . $t )[0]['p'];
			call_user_func(
				$db['exec'],
				'INSERT INTO ' . $t . ' (pos, source, medium, campaign, ch, who, created_at) VALUES (' . $pos . ', ' . implode( ', ', array_map( $db['esc'], array_values( $rule ) ) ) . ', '
				. call_user_func( $db['esc'], (string) hudan_stats_str( $who, 64 ) ) . ', ' . $now . ')'
			);
			$id = (int) call_user_func( $db['rows'], 'SELECT LAST_INSERT_ID() AS id' )[0]['id'];
			hudan_channel_recalc_start( $db, 'add', array( 'id' => $id ) + $rule, $who, $now );
		}
	);
	return array( 'id' => $id );
}

/** 删一条规则，并让历史数据重算（记一笔改动记录）。没有这条规则时返回 false，什么都不做。 */
function hudan_channel_rule_delete( array $db, int $id, string $who, int $now ): bool {
	$t    = call_user_func( $db['table'], 'hd_rule' );
	$rows = call_user_func( $db['rows'], 'SELECT id, source, medium, campaign, ch FROM ' . $t . ' WHERE id = ' . $id );
	if ( ! $rows ) {
		return false;
	}
	$rule = array( 'id' => $id ) + $rows[0];
	hudan_channel_tx(
		$db,
		function () use ( $db, $t, $rule, $who, $now ): void {
			call_user_func( $db['exec'], 'DELETE FROM ' . $t . ' WHERE id = ' . $rule['id'] );
			hudan_channel_recalc_start( $db, 'delete', $rule, $who, $now );
		}
	);
	return true;
}

/*
 * ---------- 重算 ----------
 * 判法变了（切换了由谁判、加了或删了规则）以后，历史事件的 ch 要按现在的判法重写一遍，访问小结跟着改。
 * 事件多的站一次请求做不完，所以一段一段做：进度记在设置 channel_recalc 里（JSON），没有在重算时这个键不存在。
 *   sig    开始时的判法（由谁判、有哪些规则）的摘要。再来时发现和现在的不一样（跑到一半又改了规则）就从头再来
 *   after  事件编号不超过它的已经处理过
 *   tail   开始时事件表里最大的编号再往前留一点。主体做完以后，等 HUDAN_STATS_SETTLE_S 秒再从它往后看一遍（sweep = 1 就是在等这一遍）：
 *          切换的那一刻可能正好有事件按老判法写进来，它们出现得比重算扫过去还晚
 *   at     开始的时间；log 这一次对应 hd_rule_log 的哪一行；cs、cl 到现在一共改了几次访问、几条询盘的渠道
 * 改判法的请求（hudan_channel_recalc_start）不等锁，随时可能把进度换成新的一份。所以重算每次存进度都先核对
 * "库里的还是不是我读到的那一份"（hudan_channel_state_set 的 $was）：不是就说明判法又变了，手上这一段作废，新的那份不能被盖掉。
 * 用到 stats_tidy.php、stats_visit.php、stats_query.php 里的函数：只在后台的接口里调用，那时这几个文件都已经加载。
 */

const HUDAN_CHANNEL_CHUNK    = 500;  // 重算一段处理几条事件
const HUDAN_CHANNEL_SCAN     = 2000; // 对照表一次从事件表读几条
const HUDAN_CHANNEL_DIFF_MAX = 200;  // 对照表最多列出几次访问

/** 几条写语句要么都做、要么都不做。$fn 里出了错：退回，并把错原样抛出去。 */
function hudan_channel_tx( array $db, callable $fn ): void {
	call_user_func( $db['exec'], 'START TRANSACTION' );
	try {
		call_user_func( $fn );
		call_user_func( $db['exec'], 'COMMIT' );
	} catch ( \Throwable $e ) {
		try {
			call_user_func( $db['exec'], 'ROLLBACK' );
		} catch ( \RuntimeException $e2 ) {
			// 连接断了的话数据库自己会退回
		}
		throw $e;
	}
}

/** 现在的判法的摘要。$judge 是 hudan_channel_ctx() 的结果。 */
function hudan_channel_sig( ?array $judge ): string {
	return md5( hudan_json( null === $judge ? array( 'browser' ) : array( 'server', $judge['rules'] ) ) );
}

/** 重算的进度。没有在重算时返回 null。多带一项 raw：库里存的原文，存新进度时拿它核对（见 hudan_channel_state_set）。 */
function hudan_channel_state( array $db ): ?array {
	$v = hudan_stats_setting_get( $db, 'channel_recalc' );
	if ( null === $v ) {
		return null;
	}
	$st = json_decode( $v, true );
	return array( 'raw' => $v ) + ( is_array( $st ) ? $st : array() ) + array( 'sig' => '', 'after' => 0, 'tail' => 0, 'at' => 0, 'log' => 0, 'cs' => 0, 'cl' => 0, 'sweep' => 0 );
}

/**
 * 存重算的进度。$st 给 null = 做完了，把这个键去掉。
 * $was 给了的话：只在库里现在存的原文还是 $was 时才写，返回写成了没有（false = 别的请求刚把进度换成了新的一份）。
 * 写成以后 $st['raw'] 是新存进去的原文。
 */
function hudan_channel_state_set( array $db, ?array &$st, ?string $was = null ): bool {
	$t    = call_user_func( $db['table'], 'hd_setting' );
	$same = null === $was ? '' : ' AND BINARY v = ' . call_user_func( $db['esc'], $was );
	if ( null === $st ) {
		return call_user_func( $db['exec'], 'DELETE FROM ' . $t . " WHERE k = 'channel_recalc'" . $same ) > 0 || null === $was;
	}
	unset( $st['raw'] );
	$v = hudan_json( $st );
	if ( null === $was ) {
		hudan_stats_setting_set( $db, 'channel_recalc', $v );
	} elseif ( $v !== $was && call_user_func( $db['exec'], 'UPDATE ' . $t . ' SET v = ' . call_user_func( $db['esc'], $v ) . " WHERE k = 'channel_recalc'" . $same ) < 1 ) {
		return false;
	}
	$st['raw'] = $v;
	return true;
}

/** 从头重算时进度的开头几项。tail 比现在最大的事件编号往前留一段：这一刻正在写入的事件，编号可能比已经看得见的小。 */
function hudan_channel_state_new( array $db, ?array $judge, int $now ): array {
	$max = (int) call_user_func( $db['rows'], 'SELECT MAX(id) AS id FROM ' . call_user_func( $db['table'], 'hd_event' ) )[0]['id'];
	return array( 'sig' => hudan_channel_sig( $judge ), 'after' => 0, 'tail' => max( 0, $max - HUDAN_CHANNEL_CHUNK ), 'at' => $now, 'sweep' => 0 );
}

/**
 * 判法刚改过：记一笔改动记录（hd_rule_log），并让历史数据从头重算（真正干活的是 hudan_channel_recalc）。
 * $action 是 mode（切换由谁判）、add、delete（加、删规则），$detail 是改了什么。要在判法已经改好以后调，和改判法放在同一个 hudan_channel_tx 里。
 * 上一次重算还没做完的，被这一次顶掉（从头再来，结果按现在的判法）。
 */
function hudan_channel_recalc_start( array $db, string $action, array $detail, string $who, int $now ): void {
	call_user_func(
		$db['exec'],
		'INSERT INTO ' . call_user_func( $db['table'], 'hd_rule_log' ) . ' (at, who, action, detail) VALUES (' . $now . ', ' . call_user_func( $db['esc'], (string) hudan_stats_str( $who, 64 ) ) . ', '
		. call_user_func( $db['esc'], $action ) . ', ' . call_user_func( $db['esc'], hudan_json( $detail ) ) . ')'
	);
	$log = (int) call_user_func( $db['rows'], 'SELECT LAST_INSERT_ID() AS id' )[0]['id'];
	$st  = hudan_channel_state_new( $db, hudan_channel_ctx( $db ), $now ) + array( 'log' => $log, 'cs' => 0, 'cl' => 0 );
	hudan_channel_state_set( $db, $st );
}

/**
 * 切换这个站的渠道由谁判：browser 或 server。别的值抛 Hudan_Invalid。已经是这一种时什么都不做。
 * 切换本身不动历史数据，只记下"要重算"；之后每调一次 hudan_channel_recalc 做一段。新来的事件从这一刻起按新判法入库。
 */
function hudan_channel_set_mode( array $db, string $mode, string $who, int $now ): void {
	if ( ! in_array( $mode, array( 'browser', 'server' ), true ) ) {
		throw new Hudan_Invalid( 'mode', 'invalid_enum' );
	}
	$from = hudan_channel_mode( $db );
	if ( $from === $mode ) {
		return;
	}
	hudan_channel_tx(
		$db,
		function () use ( $db, $mode, $from, $who, $now ): void {
			hudan_stats_setting_set( $db, 'channel_mode', $mode );
			hudan_channel_recalc_start( $db, 'mode', array( 'from' => $from, 'to' => $mode ), $who, $now );
		}
	);
}

/**
 * 几次访问各自的小结行，算两遍：按事件表里现在的渠道算一遍，把每条事件的渠道换成 $new_ch 给的再算一遍。
 * $sids 是访问编号（字符串）；$cols 是除了 HUDAN_VISIT_EVENT_COLS 以外还要多读的列（如 ', attr'）；$new_ch( 事件行 ) 返回这条事件的新渠道（没有是 null）。
 * 返回 访问编号 => array( 现在的小结行, 换了以后的小结行 )。只有后台阶段事件的访问不在里面。
 * 读事件的办法和补小结（hudan_visit_fill_run）一样，小结行也是同一个函数算的，所以"换了以后的小结行"就是把事件改完再从头补会得到的那一行。
 */
function hudan_channel_fold( array $db, array $sids, string $cols, callable $new_ch ): array {
	$event = call_user_func( $db['table'], 'hd_event' );
	$since = hudan_visit_since( $db );
	$out   = array();
	foreach ( hudan_stats_batches( $db, $sids ) as $batch ) {
		if ( $batch[1] ) { // 事件特别多的访问：一页一页读
			$old = null;
			$new = null;
			hudan_stats_each_event(
				$db,
				$batch[0][0],
				HUDAN_VISIT_EVENT_COLS . $cols,
				function ( array $x ) use ( &$old, &$new, $since, $new_ch ): void {
					$y       = $x;
					$y['ch'] = call_user_func( $new_ch, $x );
					if ( null === $old ) {
						$old = hudan_visit_acc( $x );
						$new = hudan_visit_acc( $y );
					}
					hudan_visit_acc_add( $old, $x, $since );
					hudan_visit_acc_add( $new, $y, $since );
				}
			);
			if ( null !== $old ) {
				$out[ $batch[0][0] ] = array( hudan_visit_acc_row( $batch[0][0], $old ), hudan_visit_acc_row( $batch[0][0], $new ) );
			}
			continue;
		}
		$by   = array();
		$rows = call_user_func(
			$db['rows'],
			'SELECT ' . HUDAN_VISIT_EVENT_COLS . $cols . ' FROM ' . $event . ' WHERE session_id IN ' . hudan_stats_in( $db, $batch[0] ) . ' AND name NOT IN ' . hudan_stats_in( $db, HUDAN_STATS_BACKOFFICE ) . ' ORDER BY created_at, id'
		);
		foreach ( $rows as $x ) {
			$by[ $x['session_id'] ][] = $x;
		}
		unset( $rows );
		foreach ( $by as $sid => $events ) {
			$changed = $events;
			foreach ( $changed as $i => $x ) {
				$changed[ $i ]['ch'] = call_user_func( $new_ch, $x );
			}
			$out[ (string) $sid ] = array( hudan_visit_row( (string) $sid, $events, $since ), hudan_visit_row( (string) $sid, $changed, $since ) );
		}
	}
	return $out;
}

/** 后台里显示的渠道：没有渠道的访问算在未归类里。"这次访问的渠道变没变"按显示的比。 */
function hudan_channel_shown( $ch ): string {
	return null === $ch ? 'unassigned' : (string) $ch;
}

/**
 * 重算一段：事件编号大于 $st['after'] 的 HUDAN_CHANNEL_CHUNK 条。只改 ch 真的变了的事件，它们所在的访问的小结整行重算。
 * 小结、事件、进度在同一笔事务里写：中途出错就都不动，不会留下只改了一半、对不上的两张表。
 * 小结写不进去（表坏了）不连累事件：记下"小结要重建"（hudan_visit_broken），和整理任务的做法一样。
 * 返回这一段读到了几条事件（不满一段 = 扫到头了）。$st、$out 跟着更新。
 * 存进度时发现别的请求刚改了判法（进度被换成了新的一份）：这一段全部退回，抛 RuntimeException( 'channel_changed' )。
 */
function hudan_channel_recalc_chunk( array $db, array &$st, ?array $judge, array &$out ): int {
	$event = call_user_func( $db['table'], 'hd_event' );
	$rows  = call_user_func( $db['rows'], 'SELECT id, name, session_id, ch, click_id, attr FROM ' . $event . ' WHERE id > ' . (int) $st['after'] . ' ORDER BY id LIMIT ' . HUDAN_CHANNEL_CHUNK );
	if ( ! $rows ) {
		return 0;
	}
	$new  = array(); // 事件编号 => 新渠道（只有变了的）
	$sids = array();
	$anon = array();
	foreach ( $rows as $r ) {
		$ch = hudan_event_ch( hudan_stats_obj( json_decode( (string) $r['attr'], true ) ), $r['click_id'], $judge );
		if ( $ch === $r['ch'] ) {
			continue;
		}
		$new[ (int) $r['id'] ] = $ch;
		if ( in_array( $r['name'], HUDAN_STATS_BACKOFFICE, true ) ) {
			continue; // 后台阶段事件不算进访问
		}
		if ( null === $r['session_id'] ) {
			$anon[] = (int) $r['id'];
		} else {
			$sids[ $r['session_id'] ] = true;
		}
	}
	$next = $st;
	$next['after'] = (int) $rows[ count( $rows ) - 1 ]['id'];
	$n             = count( $rows );
	unset( $rows );

	$vrows = array();
	$cs    = 0;
	$pick  = function ( array $x ) use ( $new ) {
		$id = (int) $x['id'];
		return array_key_exists( $id, $new ) ? $new[ $id ] : $x['ch'];
	};
	foreach ( array_chunk( array_map( 'strval', array_keys( $sids ) ), HUDAN_STATS_TIDY_CHUNK ) as $chunk ) {
		foreach ( hudan_channel_fold( $db, $chunk, '', $pick ) as $pair ) {
			$vrows[] = $pair[1];
			if ( hudan_channel_shown( $pair[0]['ch'] ) !== hudan_channel_shown( $pair[1]['ch'] ) ) {
				$cs++;
				$next['cl'] += $pair[1]['leads'];
			}
		}
	}
	if ( $anon ) { // 没有访问编号的事件：每条一行小结
		$since = hudan_visit_since( $db );
		foreach ( call_user_func( $db['rows'], 'SELECT ' . HUDAN_VISIT_EVENT_COLS . ' FROM ' . $event . ' WHERE id IN (' . implode( ', ', $anon ) . ') ORDER BY id' ) as $x ) {
			$x['ch']     = $new[ (int) $x['id'] ];
			$vrows[]     = hudan_visit_row( hudan_q_session_key( $x ), array( $x ), $since );
			$next['cl'] += 'generate_lead' === $x['name'] ? 1 : 0;
		}
	}
	$next['cs'] += $cs;

	$visits_ok = true;
	hudan_channel_tx(
		$db,
		function () use ( $db, $event, $new, $vrows, &$next, $st, &$visits_ok ): void {
			$visits_ok = hudan_visit_try_put( $db, $vrows );
			$by        = array();
			foreach ( $new as $id => $ch ) {
				$by[ (string) $ch ][] = $id;
			}
			foreach ( $by as $ch => $ids ) {
				call_user_func( $db['exec'], 'UPDATE ' . $event . ' SET ch = ' . call_user_func( $db['esc'], '' === (string) $ch ? null : (string) $ch ) . ' WHERE id IN (' . implode( ', ', $ids ) . ')' );
			}
			if ( ! hudan_channel_state_set( $db, $next, $st['raw'] ) ) {
				throw new \RuntimeException( 'channel_changed' );
			}
		}
	);
	if ( ! $visits_ok ) {
		hudan_visit_broken( $db );
	}
	$st                       = $next;
	$out['changed_events']   += count( $new );
	$out['changed_sessions'] += $cs;
	return $n;
}

/**
 * 重算做一会儿：最多 $budget_s 秒（至少做一段）。$now 是"现在"的 Unix 秒。
 * 返回 array( 'done' => 做完了没有, 'changed_events' => 这一次改了几条事件, 'changed_sessions' => 这一次改了几次访问的渠道 )：
 *   没有要重算的                    done = true，两个数是 0
 *   别的请求正在重算（或正在整理）  done = false，立刻返回，什么都不做
 *   做的时候别的请求又改了判法      done = false，手上这一段不算数，下一次调用按新的判法从头来
 *   主体做完了                      done = true，并把一共改了几次访问、几条询盘记进这一次的改动记录
 * 主体做完时离开始还不到 HUDAN_STATS_SETTLE_S 秒：进度先留着，到时间以后的下一次调用再看一遍最后那一段（见文件里"重算"开头的说明），
 * 这期间调用都返回 done = true。
 * 和整理任务用同一把锁：两边都要重写访问小结，同时做会互相盖掉。数据库出错时抛 RuntimeException( 'stats_db_failed' )，已经做完的那几段保留。
 */
function hudan_channel_recalc( array $db, int $now, float $budget_s ): array {
	$out = array( 'done' => true, 'changed_events' => 0, 'changed_sessions' => 0 );
	$st  = hudan_channel_state( $db );
	if ( null === $st || ( $st['sweep'] && $now < (int) $st['at'] + HUDAN_STATS_SETTLE_S ) ) {
		return $out;
	}
	if ( ! hudan_stats_lock( $db ) ) {
		$out['done'] = false;
		return $out;
	}
	try {
		$st = hudan_channel_state( $db ); // 拿到锁以后再读一遍：别的请求可能刚做完
		if ( null === $st ) {
			return $out;
		}
		$judge = hudan_channel_ctx( $db );
		$was   = $st['raw'];
		$n     = HUDAN_CHANNEL_CHUNK;
		$ok    = true; // 进度还是不是自己手上这一份
		if ( hudan_channel_sig( $judge ) !== $st['sig'] ) { // 判法又变了（跑到一半又加了规则）：从头再来
			$st = hudan_channel_state_new( $db, $judge, $now ) + $st;
			$ok = hudan_channel_state_set( $db, $st, $was );
		}
		$until = microtime( true ) + $budget_s;
		try {
			while ( $ok ) {
				$n = hudan_channel_recalc_chunk( $db, $st, $judge, $out );
				if ( HUDAN_CHANNEL_CHUNK !== $n || microtime( true ) >= $until ) {
					break;
				}
			}
		} catch ( \RuntimeException $e ) {
			if ( 'channel_changed' !== $e->getMessage() ) {
				throw $e;
			}
			$ok = false;
		}
		if ( $ok && HUDAN_CHANNEL_CHUNK !== $n ) { // 扫到头了：到时间了就去掉进度，没到就留着等再看一遍
			$was = $st['raw'];
			$end = $now >= (int) $st['at'] + HUDAN_STATS_SETTLE_S ? null : array( 'after' => min( (int) $st['after'], (int) $st['tail'] ), 'sweep' => 1 ) + $st;
			$ok  = hudan_channel_state_set( $db, $end, $was );
			if ( $ok ) {
				call_user_func( $db['exec'], 'UPDATE ' . call_user_func( $db['table'], 'hd_rule_log' ) . ' SET changed_sessions = ' . (int) $st['cs'] . ', changed_leads = ' . (int) $st['cl'] . ' WHERE id = ' . (int) $st['log'] );
				return $out;
			}
		}
		$out['done'] = false; // 没做完；或者别的请求刚改了判法，下一次调用按新的从头来
		return $out;
	} finally {
		hudan_stats_unlock( $db );
	}
}

/**
 * 对照表：换一种判法（$mode）、多加一条规则（$extra_rule：source、medium、campaign、ch）、或者删掉一条规则（$without：规则编号）以后，
 * 各渠道的访问数会怎么变。只读，不改任何数据。
 * $mode 给 null = 就按现在由谁判；别的值抛 Hudan_Invalid。$extra_rule 排在已有规则的后面。规则只在服务器判时起作用。
 * 返回：
 *   before、after  渠道 => 访问数（12 个渠道都有；只数有访问编号的访问；没有渠道的访问算在未归类里，和后台显示的一样；机器和自己人也数在内）
 *   sessions       渠道会变的访问一共几次
 *   leads          这些访问里的询盘条数，加上没有访问编号、自己的渠道会变的询盘
 *   diff           渠道会变的访问，最多 HUDAN_CHANNEL_DIFF_MAX 行：id 访问编号、entry 入口页、from 原来的渠道、to 新的渠道
 * 按访问小结算，所以小结还没补完时抛 RuntimeException( 'stats_busy' )（过一会儿再来）；刚进来、还没整理到的访问不在里面。
 * 事件表从头读到尾，事件多的站要等几秒。
 */
function hudan_channel_preview( array $db, ?array $extra_rule, ?string $mode, int $without = 0 ): array {
	if ( null !== $mode && ! in_array( $mode, array( 'browser', 'server' ), true ) ) {
		throw new Hudan_Invalid( 'mode', 'invalid_enum' );
	}
	if ( ! hudan_visit_usable( $db ) ) {
		throw new \RuntimeException( 'stats_busy' );
	}
	$judge = null;
	if ( 'server' === ( $mode ?? hudan_channel_mode( $db ) ) ) {
		$rules = array();
		foreach ( hudan_channel_rules( $db ) as $r ) {
			if ( (int) $r['id'] !== $without ) {
				$rules[] = $r;
			}
		}
		if ( null !== $extra_rule ) {
			$rules[] = array( 'id' => 0 ) + $extra_rule;
		}
		$judge = array( 'rules' => $rules );
	}
	$event  = call_user_func( $db['table'], 'hd_event' );
	$visit  = call_user_func( $db['table'], 'hd_visit' );
	$new_ch = function ( array $x ) use ( $judge ) {
		return hudan_event_ch( hudan_stats_obj( json_decode( (string) $x['attr'], true ) ), $x['click_id'], $judge );
	};

	// 1. 渠道会变的事件在哪些访问里
	$sids  = array();
	$leads = 0;
	$after = 0;
	do {
		$rows = call_user_func( $db['rows'], 'SELECT id, name, session_id, ch, click_id, attr FROM ' . $event . ' WHERE id > ' . $after . ' ORDER BY id LIMIT ' . HUDAN_CHANNEL_SCAN );
		foreach ( $rows as $r ) {
			$after = (int) $r['id'];
			if ( call_user_func( $new_ch, $r ) === $r['ch'] || in_array( $r['name'], HUDAN_STATS_BACKOFFICE, true ) ) {
				continue;
			}
			if ( null !== $r['session_id'] ) {
				$sids[ $r['session_id'] ] = true;
			} elseif ( 'generate_lead' === $r['name'] ) {
				$leads++;
			}
		}
	} while ( HUDAN_CHANNEL_SCAN === count( $rows ) );
	unset( $rows );

	// 2. 改之前各渠道的访问数
	$before = array_fill_keys( HUDAN_CHANNEL_NAMES, 0 );
	foreach ( call_user_func( $db['rows'], "SELECT IFNULL(ch, 'unassigned') AS c, COUNT(*) AS n FROM " . $visit . " WHERE skey NOT LIKE 'anon:%' GROUP BY c" ) as $r ) {
		$before[ (string) $r['c'] ] = (int) $r['n'];
	}

	// 3. 这些访问改之后是什么渠道
	$out = array( 'before' => $before, 'after' => $before, 'sessions' => 0, 'leads' => 0, 'diff' => array() );
	foreach ( array_chunk( array_map( 'strval', array_keys( $sids ) ), HUDAN_STATS_TIDY_CHUNK ) as $chunk ) {
		$have = array();
		foreach ( call_user_func( $db['rows'], 'SELECT skey, ch FROM ' . $visit . ' WHERE skey IN ' . hudan_stats_in( $db, $chunk ) ) as $r ) {
			$have[ (string) $r['skey'] ] = hudan_channel_shown( $r['ch'] );
		}
		foreach ( hudan_channel_fold( $db, $chunk, ', attr', $new_ch ) as $sid => $pair ) {
			$to = hudan_channel_shown( $pair[1]['ch'] );
			if ( ! isset( $have[ $sid ] ) || $have[ $sid ] === $to ) {
				continue; // 没变；或者是刚进来、还没整理到的访问（改之前的数里没有它，这里也不算）
			}
			$out['after'][ $have[ $sid ] ]--;
			$out['after'][ $to ]++;
			$out['sessions']++;
			$leads += $pair[1]['leads'];
			if ( count( $out['diff'] ) < HUDAN_CHANNEL_DIFF_MAX ) {
				$out['diff'][] = array( 'id' => (string) $sid, 'entry' => $pair[1]['entry'], 'from' => $have[ $sid ], 'to' => $to );
			}
		}
	}
	$out['leads'] = $leads;
	return $out;
}
