<?php
/**
 * 体检：装好以后逐项看"采集通不通"。不依赖任何 CMS，WordPress 和迅睿共用这一份。兼容 PHP 7.4。
 * 依赖 stats_schema.php、settings.php。
 *
 * 一共 7 项，顺序固定。每一项是 array( 'id', 'state', 'text', 'fix' )：
 *   state  ok 正常 / warn 要留意 / bad 有问题 / client 要由后台页面在浏览器里检查（服务器这边判断不了）
 *   text   一句话的结果；fix 一句话的处理办法（正常时是空的）
 * 服务器判断 4 项：collect 采集开关、events 收到事件没有、forms 认出的表单、source 设置存在哪。
 * 浏览器检查 3 项：head 页头里有没有采集脚本、endpoint 收集接口通不通、internal 这台设备是不是标成了自己人。
 *   这三项这里只给出 client，怎么查由页面按 probe 里的地址去做（见 assets/backend.html）。
 *
 * 文字写死在这里，页面原样显示。里面没有 IP、浏览器标识、联系人。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_HEALTH_RECENT_S = 86400; // "最近"指 24 小时

/** 秒数 → 上海时间的"月-日 时:分"。 */
function hudan_health_time( int $ts ): string {
	return gmdate( 'm-d H:i', $ts + 8 * 3600 );
}

/**
 * $site 由各系统的对接层给：
 *   source      settings（设置存在本站数据库里）或 file（老装法，用配置文件）
 *   forms       认出的表单的名字（文字的列表）
 *   forms_hint  一张都没认出时显示的话
 *   front       网站首页的网址
 *   endpoint    收集接口的网址
 *   markers     页面里出现其中任何一段文字，就算"页头里有采集脚本"
 * 返回 array( 'items' => 7 项, 'probe' => array( 'front', 'endpoint', 'markers' ) )。数据库出错时抛异常，由调用的地方处理。
 */
function hudan_health( array $db, array $site, int $now ): array {
	$file  = 'file' === ( $site['source'] ?? '' );
	$items = array();

	// 1. 采集开关。老装法没有这个开关，一直算开着
	$on      = $file || 'off' !== hudan_settings_get( $db )['collect'];
	$items[] = $on
		? array( 'id' => 'collect', 'state' => 'ok', 'text' => hudan_t( '采集已打开' ), 'fix' => '' )
		: array( 'id' => 'collect', 'state' => 'bad', 'text' => hudan_t( '采集已关闭' ), 'fix' => hudan_t( '在下面的设置里把采集打开' ) );

	// 2. 收到事件没有。查的是通不通，所以机器发来的也算
	$t    = call_user_func( $db['table'], 'hd_event' );
	$last = call_user_func( $db['rows'], 'SELECT created_at FROM ' . $t . ' ORDER BY created_at DESC, id DESC LIMIT 1' );
	$open = hudan_t( '新开一个浏览器窗口打开网站首页，再回来点重新检查' );
	if ( ! $last ) {
		$items[] = array( 'id' => 'events', 'state' => 'warn', 'text' => hudan_t( '还没有收到事件' ), 'fix' => $open );
	} else {
		$at  = hudan_health_time( (int) $last[0]['created_at'] );
		$cnt = call_user_func( $db['rows'], 'SELECT COUNT(*) AS n FROM ' . $t . ' WHERE created_at > ' . ( $now - HUDAN_HEALTH_RECENT_S ) );
		$n   = $cnt ? (int) $cnt[0]['n'] : 0;
		$items[] = $n > 0
			? array( 'id' => 'events', 'state' => 'ok', 'text' => sprintf( hudan_t( '最近一条 %1$s，24 小时内 %2$d 条' ), $at, $n ), 'fix' => '' )
			: array( 'id' => 'events', 'state' => 'warn', 'text' => sprintf( hudan_t( '最近一条是 %1$s，24 小时内没有新事件' ), $at ), 'fix' => $open );
	}

	// 3. 表单
	$forms = array();
	foreach ( isset( $site['forms'] ) && is_array( $site['forms'] ) ? $site['forms'] : array() as $name ) {
		if ( is_string( $name ) && '' !== trim( $name ) ) {
			$forms[] = trim( $name );
		}
	}
	$items[] = $forms
		? array( 'id' => 'forms', 'state' => 'ok', 'text' => hudan_t( '已对接：' ) . implode( hudan_t( '、' ), $forms ), 'fix' => '' )
		: array( 'id' => 'forms', 'state' => 'warn', 'text' => (string) ( $site['forms_hint'] ?? hudan_t( '没有认出表单' ) ), 'fix' => hudan_t( '站上加了询盘表单后再检查' ) );

	// 4–6. 要在浏览器里查的三项
	foreach ( array( 'head', 'endpoint', 'internal' ) as $id ) {
		$items[] = array( 'id' => $id, 'state' => 'client', 'text' => '', 'fix' => '' );
	}

	// 7. 设置存在哪
	$items[] = $file
		? array( 'id' => 'source', 'state' => 'warn', 'text' => hudan_t( '这个站用的是配置文件（老装法），下面的设置在这里改不了' ), 'fix' => '' )
		: array( 'id' => 'source', 'state' => 'ok', 'text' => hudan_t( '设置存在本站的数据库里，在下面改' ), 'fix' => '' );

	$markers = array();
	foreach ( isset( $site['markers'] ) && is_array( $site['markers'] ) ? $site['markers'] : array() as $mk ) {
		if ( is_string( $mk ) && '' !== $mk ) {
			$markers[] = $mk;
		}
	}
	return array(
		'items' => $items,
		'probe' => array( 'front' => (string) ( $site['front'] ?? '' ), 'endpoint' => (string) ( $site['endpoint'] ?? '' ), 'markers' => $markers ),
	);
}
