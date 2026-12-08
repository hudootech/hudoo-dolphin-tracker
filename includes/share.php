<?php
/**
 * 共用核心：分享链接。不登录、凭一个带密钥的网址看，只读。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 stats_schema.php（设置表）、stats_api.php（查询）。
 *
 * 
 *   - 每个站只有一条。换一条新的，旧的马上失效；作废，就没有了。
 *   - 密钥 32 个随机字节（写成 64 位十六进制），只在生成那一刻给管理员看一次。库里只存它的 SHA-256（设置 share_key_hash），核对用 hash_equals。
 *   - 密钥放在网址的 # 后面（…?hudan_share=1#k=密钥）：浏览器不把 # 后面发给服务器，所以不进服务器日志、也不随"来源网址"泄露。
 *     页面打开后用请求头 X-Hudan-Share 把密钥交给数据接口。
 *   - 能看：概览（没有"当前在线"）、事件与转化、来源与广告参数里的五个数据标签（渠道、来源、广告系列、UTM 明细、点击编号）和链接台账的数字。
 *     看不到：访客轨迹、单次访问、询盘、待归类、渠道规则、链接生成器、设置。也就是看不到任何单个访客的记录。
 *     台账里不给谁建的、备注（别的列照给：场景、落地页、来源、媒介、广告系列、创意、关键词、什么时候建的、访问数、询盘数）。
 *   - 分享页最多每 5 分钟顺手整理一次数据（设置 share_tidy_at），其余时候只读：谁都能打开分享链接，反复刷不能拖慢网站。数字最多晚 5 分钟。
 *
 * 询盘少的站上，筛选能把范围缩到一位访客。所以：
 *   - 分享页只能选时间（升级以来、全部、最近 7、14、30 天）和看谁。点行筛选（f_ 开头的参数，包括"只看某位访客"）、自定义日期一律拿掉，带了也不起作用。
 *     这一条收回了 12-03 同意的"点行筛选照常能用"。
 *   - 事件与转化里不给"询盘的人在询盘前看过的页面"（只有一个人询盘时，列出来的就是他看过的全部页面）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_SHARE_TIDY_S = 300; // 分享页最多多少秒顺手整理一次
const HUDAN_SHARE_TABS   = array( 'channel', 'source', 'campaign', 'utm', 'click' ); // 来源与广告参数里能看的标签
// 分享的数据接口和页面都带的应答头：不缓存、不把网址当来源网址发给别的网站、不让搜索引擎收录
const HUDAN_SHARE_HEADERS = array( 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff' );

/** 生成一条新的分享链接（原来有的就此失效），返回明文密钥。只有这一次拿得到明文。 */
function hudan_share_new( array $db, int $now ): string {
	$key = bin2hex( random_bytes( 32 ) );
	hudan_stats_setting_set( $db, 'share_key_hash', hash( 'sha256', $key ) );
	hudan_stats_setting_set( $db, 'share_created_at', (string) $now );
	return $key;
}

/** 作废分享链接。 */
function hudan_share_revoke( array $db ): void {
	call_user_func( $db['exec'], 'DELETE FROM ' . call_user_func( $db['table'], 'hd_setting' ) . ' WHERE k IN ' . hudan_stats_in( $db, array( 'share_key_hash', 'share_created_at', 'share_tidy_at' ) ) );
}

/** 有没有分享链接、什么时候生成的（不给密钥）。 */
function hudan_share_status( array $db ): array {
	$at = hudan_stats_setting_get( $db, 'share_created_at' );
	$on = null !== hudan_stats_setting_get( $db, 'share_key_hash' );
	return array( 'exists' => $on, 'created_at' => $on && null !== $at ? (int) $at : null );
}

/** 这个密钥对不对。写法不对（不是 64 位小写十六进制）直接不对；对比用 hash_equals，耗时不随"对了几位"变。 */
function hudan_share_ok( array $db, ?string $key ): bool {
	$want = hudan_stats_setting_get( $db, 'share_key_hash' );
	if ( null === $want || null === $key || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
		return false;
	}
	return hash_equals( $want, hash( 'sha256', $key ) );
}

/**
 * 分享的数据接口。$q 是网址参数，$key 是请求头 X-Hudan-Share 里的密钥（没带是 null）。$log 同 hudan_stats_api。
 * 密钥不对、要的不在能看的里面：403 forbidden（什么都不做）。其余交给 hudan_stats_api，按上面的规矩拿掉不给看的东西、不认的筛选。
 * 应答头由各系统的入口加（HUDAN_SHARE_HEADERS）。
 */
function hudan_share_api( array $db, array $q, ?string $key, int $now, ?callable $log = null ): array {
	$no   = array( 'status' => 403, 'body' => array( 'code' => 'forbidden' ) );
	$what = $q['q'] ?? null;
	$tab  = $q['tab'] ?? null;
	$ok   = in_array( $what, array( 'overview', 'events', 'links' ), true ) || ( 'sources' === $what && in_array( $tab, HUDAN_SHARE_TABS, true ) );
	try {
		if ( ! $ok || ! hudan_share_ok( $db, $key ) ) {
			return $no;
		}
		// 只认时间和看谁：筛选、自定义日期都拿掉（自定义日期当成没给时间）
		foreach ( array_keys( $q ) as $k ) {
			if ( 0 === strpos( (string) $k, 'f_' ) || 'from' === $k || 'to' === $k || ( 'range' === $k && 'custom' === $q[ $k ] ) ) {
				unset( $q[ $k ] );
			}
		}
		// 最多每 5 分钟整理一次：先记下这一次，同时来的别的请求就只读
		$work = $now - (int) hudan_stats_setting_get( $db, 'share_tidy_at', '0' ) >= HUDAN_SHARE_TIDY_S;
		if ( $work ) {
			hudan_stats_setting_set( $db, 'share_tidy_at', (string) $now );
		}
	} catch ( \Throwable $e ) {
		if ( null !== $log ) {
			try {
				call_user_func( $log, hudan_stats_error_line( 'share', $e ) );
			} catch ( \Throwable $e2 ) {
				// 日志记不了也不能让接口出错
			}
		}
		return array( 'status' => 500, 'body' => array( 'code' => 'server_error' ) );
	}
	$r = hudan_stats_api( $db, $q, true, $now, $log, null, $work );
	if ( 200 !== $r['status'] ) {
		return $r;
	}
	unset( $r['body']['data']['online'], $r['body']['data']['lead_pages'] );
	if ( 'links' === $what ) {
		// 场景表照给（一张固定的中文名对照表，页面用它显示场景）；每一行拿掉谁建的、备注
		foreach ( $r['body']['data']['rows'] as $i => $row ) {
			unset( $r['body']['data']['rows'][ $i ]['who'], $r['body']['data']['rows'][ $i ]['note'] );
		}
	}
	return $r;
}
