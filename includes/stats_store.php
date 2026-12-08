<?php
/**
 * 站内统计：把一条事件变成事件表（hd_event）的一行，并写进去；从待发箱把历史事件补写进来。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 util.php（hudan_json、hudan_is_uuid）和 stats_schema.php（$db 的约定、读写设置见那里）。
 *
 * 这里的取值规则照搬本机看板（dashboard/board.html）的算法：
 * - 渠道：归因里有 lnd_channel_group 就用 lnd_ 这一组，否则用 lt_ 这一组；五个旧名字换成新名字，不认识的名字记成 unassigned。
 *   这是"浏览器判的渠道"。站点改成由服务器判（设置 channel_mode = server，见 channel_store.php）以后，ch 列写服务器判的；
 *   浏览器判的那个一直原样留在 attr 列里。
 * - 点击编号：只记类型（gclid 等），按 HUDAN_STATS_CLICK_KEYS 的顺序取第一种。
 *
 * 这张表里不放的东西（待发箱里原样还在，这里是给后台页面看的那一份）：
 * - 联系人密文（contact_envelope）。
 * - 点击编号的值：归因列（attr）里把 gclid 这类键的值换成 true，触点路径里去掉 click_id_value，只留"有这种编号"和类型。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/channel.php';       // 判渠道的纯函数
require_once __DIR__ . '/channel_store.php'; // 这个站的渠道由谁判、自己加的规则

const HUDAN_STATS_CHANNELS   = array( 'seo', 'sem', 'ai_assistant', 'social_paid', 'social_organic', 'b2b_platform', 'email', 'referral', 'direct', 'paid_other', 'offline', 'unassigned' );
const HUDAN_STATS_OLD_CH     = array( 'organic_search' => 'seo', 'paid_search' => 'sem', 'ai_search' => 'ai_assistant', 'paid_social' => 'social_paid', 'organic_social' => 'social_organic' );
const HUDAN_STATS_CLICK_KEYS = array( 'gclid', 'gbraid', 'wbraid', 'msclkid', 'fbclid', 'ttclid', 'twclid', 'yclid', 'li_fat_id' );

/** 渠道名换成现在的叫法。空值返回 null；不认识的名字返回 unassigned。 */
function hudan_stats_norm_channel( $c ): ?string {
	if ( ! is_string( $c ) || '' === $c ) {
		return null;
	}
	$c = HUDAN_STATS_OLD_CH[ $c ] ?? $c;
	return in_array( $c, HUDAN_STATS_CHANNELS, true ) ? $c : 'unassigned';
}

/** 取一个文字值：不是文字或数字、或是空串时返回 null；超过 $max 个字的截断（按字截，不会截出半个汉字）。 */
function hudan_stats_str( $v, int $max ): ?string {
	if ( is_int( $v ) || is_float( $v ) ) {
		$v = (string) $v;
	}
	if ( ! is_string( $v ) || '' === $v ) {
		return null;
	}
	return 1 === preg_match( '/^.{1,' . $max . '}/us', $v, $m ) ? $m[0] : null; // 不是合法 UTF-8 时记空
}

/**
 * 取事件里的一个"对象"（页面、归因、参数）：关联数组原样返回，对象转成数组；其他（列表、文字、空）返回空数组。
 * 收集流程交来的事件里它们是对象，从待发箱读回来的是数组，两种都要认。
 */
function hudan_stats_obj( $v ): array {
	if ( is_object( $v ) ) {
		$v = get_object_vars( $v );
	}
	return is_array( $v ) && $v && ! array_is_list( $v ) ? $v : array();
}

/**
 * 一条事件的 ch 列该写什么。入库和重算（channel_store.php）都用这一个函数，两边不会判出两样。
 * $a 是事件的 attribution（入库时是刚收到的，重算时是从 attr 列读回来的：点击编号的值已经换成 true，不影响结果）；
 * $click 是 click_id 列的值；$judge 是 hudan_channel_ctx() 的结果：null = 浏览器判的，给了 = 服务器按规则判的。
 */
function hudan_event_ch( array $a, ?string $click, ?array $judge ): ?string {
	if ( null === $judge ) {
		$pre = hudan_stats_str( $a['lnd_channel_group'] ?? null, 255 ) !== null ? 'lnd_' : 'lt_';
		return hudan_stats_norm_channel( $a[ $pre . 'channel_group' ] ?? null );
	}
	$ch = hudan_channel_judge( hudan_channel_src( $a, $click ), $judge['rules'] )['ch'];
	return '' === $ch ? null : $ch; // 完全没有来源信息的事件，ch 留空
}

/**
 * 一条事件 → 事件表的一行。键就是 hd_event 的列名（不含自增的 id 和整理任务才写的 idle）。
 * $created_at 是服务器收到这条事件的时间（Unix 秒），和待发箱那一行的 created_at 相同。
 * $judge 是 hudan_channel_ctx() 的结果：null = ch 写浏览器判的渠道（和以前一样）；给了 = ch 写服务器按规则判的渠道。
 */
function hudan_event_row( array $event, int $created_at, ?array $judge = null ): array {
	$page = hudan_stats_obj( $event['page'] ?? null );
	$a    = hudan_stats_obj( $event['attribution'] ?? null );
	$p    = hudan_stats_obj( $event['properties'] ?? null );
	$name = (string) ( $event['event_name'] ?? '' );

	$pre = hudan_stats_str( $a['lnd_channel_group'] ?? null, 255 ) !== null ? 'lnd_' : 'lt_';

	$click = null;
	foreach ( HUDAN_STATS_CLICK_KEYS as $k ) {
		if ( ! empty( $a[ $k ] ) ) {
			$click   = $click ?? $k;
			$a[ $k ] = true; // 值不进这张表
		}
	}
	if ( isset( $a['touch_path'] ) && is_array( $a['touch_path'] ) ) {
		foreach ( $a['touch_path'] as $i => $touch ) {
			$touch = is_object( $touch ) ? get_object_vars( $touch ) : $touch;
			if ( is_array( $touch ) ) {
				unset( $touch['click_id_value'] );
				$a['touch_path'][ $i ] = $touch;
			}
		}
	}
	$ch = hudan_event_ch( $a, $click, $judge );

	$sig = null;
	if ( is_bool( $event['has_pointer'] ?? null ) ) {
		$sig = ( true === $event['has_pointer'] ? 1 : 0 ) | ( true === ( $event['has_key'] ?? null ) ? 2 : 0 )
			| ( true === ( $event['has_touch'] ?? null ) ? 4 : 0 ) | ( true === ( $event['webdriver'] ?? null ) ? 8 : 0 );
	}

	$reason = $event['bot_reason'] ?? null;
	if ( is_array( $reason ) ) {
		$reason = implode( ',', array_filter( $reason, 'is_string' ) );
	}
	$score   = $event['bot_score'] ?? null;
	$country = $event['country'] ?? null;
	$lead    = isset( $event['custom'] ) ? null : ( $p['lead_id'] ?? null ); // 自定义事件的参数是访客给的，不能进询盘编号那一列
	$top     = $p['time_on_page'] ?? null;
	unset( $p['contact_envelope'] );
	// 服务器加的两个标记记在 props 里（事件表没有多余的列）。键以下划线开头：自定义事件的参数键必须以字母开头，访客写不出来。
	if ( in_array( $event['custom'] ?? null, array( 'tag', 'gtm' ), true ) ) {
		$p['_custom'] = $event['custom']; // 自定义事件：tag = 页面标注，gtm = 来自 GTM
	}
	$by = hudan_stats_str( $event['internal_by'] ?? null, 16 );
	if ( null !== $by ) {
		$p['_internal_by'] = $by; // 这条事件是服务器改成自己人的（如 admin = 登录着后台）
	}

	return array(
		'event_id'      => (string) ( $event['event_id'] ?? '' ),
		'created_at'    => $created_at,
		'day_sh'        => gmdate( 'Y-m-d', $created_at + 28800 ),
		'name'          => (string) hudan_stats_str( $name, 40 ),
		'visitor_id'    => hudan_is_uuid( $event['visitor_id'] ?? null ) ? $event['visitor_id'] : null,
		'session_id'    => hudan_is_uuid( $event['session_id'] ?? null ) ? $event['session_id'] : null,
		'path'          => hudan_stats_str( $page['page_path'] ?? null, 512 ),
		'page_type'     => hudan_stats_str( $page['page_type'] ?? null, 32 ),
		'content_group' => hudan_stats_str( $page['content_group'] ?? null, 32 ),
		'page_lang'     => hudan_stats_str( $page['page_language'] ?? null, 32 ),
		'country'       => is_string( $country ) && 1 === preg_match( '/^[A-Za-z0-9]{2}$/', $country ) ? $country : null,
		'device'        => hudan_stats_str( $event['device_type'] ?? null, 32 ),
		'browser'       => hudan_stats_str( $event['browser'] ?? null, 32 ),
		'os'            => hudan_stats_str( $event['os'] ?? null, 32 ),
		'lang'          => hudan_stats_str( $event['visitor_language'] ?? null, 32 ),
		'is_internal'   => true === ( $event['is_internal'] ?? null ) ? 1 : 0,
		'bot_score'     => is_numeric( $score ) ? max( 0, min( 255, (int) $score ) ) : null,
		'bot_name'      => hudan_stats_str( $event['bot_name'] ?? null, 40 ),
		'bot_reason'    => hudan_stats_str( $reason, 160 ),
		'sig'           => $sig,
		'ch'            => $ch,
		'ch_ref'        => hudan_stats_str( $a[ $pre . 'referrer_host' ] ?? null, 255 ),
		'ch_source'     => hudan_stats_str( $a[ $pre . 'source' ] ?? null, 255 ),
		'ch_medium'     => hudan_stats_str( $a[ $pre . 'medium' ] ?? null, 255 ),
		'ch_campaign'   => hudan_stats_str( $a[ $pre . 'campaign' ] ?? null, 255 ),
		'ch_term'       => hudan_stats_str( $a[ $pre . 'term' ] ?? null, 255 ),
		'ch_content'    => hudan_stats_str( $a[ $pre . 'content' ] ?? null, 255 ),
		'click_id'      => $click,
		'ft_ne_lt'      => ! empty( $a['ft_time'] ) && ! empty( $a['lt_time'] ) && $a['ft_time'] !== $a['lt_time'] ? 1 : 0,
		'top_s'         => 'page_leave' === $name ? ( is_numeric( $top ) ? (int) $top : 0 ) : null,
		'lead_id'       => hudan_is_uuid( $lead ) ? $lead : null,
		'props'         => $p ? hudan_json( $p ) : '{}',
		'attr'          => $a ? hudan_json( $a ) : '{}',
	);
}

/**
 * 把几行（hudan_event_row 的结果）用一条语句写进事件表。event_id 已经有的那几行跳过，不报错。返回新写入的行数。
 */
function hudan_stats_put_rows( array $db, array $rows ): int {
	if ( ! $rows ) {
		return 0;
	}
	$values = array();
	foreach ( $rows as $row ) {
		$values[] = '(' . implode( ', ', array_map( $db['esc'], array_values( $row ) ) ) . ')';
	}
	return call_user_func(
		$db['exec'],
		'INSERT IGNORE INTO ' . call_user_func( $db['table'], 'hd_event' ) . ' (' . implode( ', ', array_keys( reset( $rows ) ) ) . ') VALUES ' . implode( ', ', $values )
	);
}

/** 把一条事件写进事件表。同一个 event_id 再写不报错也不重复。返回 true = 新写入，false = 已经有了。 */
function hudan_stats_put( array $db, array $event, int $created_at ): bool {
	return 1 === hudan_stats_put_rows( $db, array( hudan_event_row( $event, $created_at, hudan_channel_ctx( $db ) ) ) );
}

const HUDAN_STATS_CHUNK = 50; // 回填时一条语句写几行

/**
 * 从待发箱把事件补写进事件表：读编号大于"回填进度"（设置 backfill_after）的行，按编号从小到大，最多 $batch 行。
 * 收到时间用待发箱那一行的。已经在事件表里的（新事件到来时已经多写过一份的）跳过。
 * 每写完一小批就把进度推进一次，所以中途断了下次接着跑，重复跑也不会多出行。
 * 待发箱里读不懂的行（不是合法 JSON、不是对象、没有 event_id）跳过，进度照样推进。
 *
 * 返回 array( 'read' => 读了几行, 'stored' => 新写入几行, 'more' => 后面还有没有 )。没有待发箱表时三个都是 0 / false。
 * 要先 hudan_stats_migrate()。数据库出错时抛 RuntimeException( 'stats_db_failed' )，已经推进的进度保留。
 */
function hudan_stats_backfill( array $db, int $batch = 500 ): array {
	$out    = array( 'read' => 0, 'stored' => 0, 'more' => false );
	$outbox = call_user_func( $db['table'], 'hd_outbox' );
	$exists = call_user_func(
		$db['rows'],
		'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ' . call_user_func( $db['esc'], trim( $outbox, '`' ) )
	);
	if ( ! $exists ) {
		return $out;
	}
	$after = (int) hudan_stats_setting_get( $db, 'backfill_after', '0' );
	$judge = hudan_channel_ctx( $db );
	while ( $out['read'] < $batch ) {
		$rows = call_user_func(
			$db['rows'],
			'SELECT id, created_at, payload FROM ' . $outbox . ' WHERE id > ' . $after . ' ORDER BY id LIMIT ' . min( HUDAN_STATS_CHUNK, $batch - $out['read'] )
		);
		if ( ! $rows ) {
			return $out;
		}
		$put = array();
		foreach ( $rows as $r ) {
			$event = json_decode( (string) $r['payload'], true );
			if ( is_array( $event ) && is_string( $event['event_id'] ?? null ) ) {
				$put[] = hudan_event_row( $event, (int) $r['created_at'], $judge );
			}
			$after = (int) $r['id'];
		}
		$out['stored'] += hudan_stats_put_rows( $db, $put );
		$out['read']   += count( $rows );
		hudan_stats_setting_set( $db, 'backfill_after', (string) $after );
	}
	$out['more'] = (bool) call_user_func( $db['rows'], 'SELECT 1 FROM ' . $outbox . ' WHERE id > ' . $after . ' LIMIT 1' );
	return $out;
}
