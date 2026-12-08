<?php
/**
 * 同域公开接口 POST /wp-json/hudan/v1/collect：只收浏览器行为事件。
 * 固定允许的 Origin、限制体积和条数、字段白名单校验；以 event_id 写入待发箱后应答。
 * 事件里没有 IP。站点打开了"记录访客 IP"时另存一张表，见 visitor_ip.php。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/collect_core.php';

function hudan_register_rest(): void {
	register_rest_route(
		'hudan/v1',
		'/collect',
		array(
			'methods'             => 'POST',
			'callback'            => 'hudan_rest_collect',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * 入口薄壳：取请求要素交给纯逻辑，便于测试。
 * 采集选项里只管服务器的两项在这里起作用（老装法没写 options 的站两样都不做）：
 * - internal_admin 开着：这个浏览器登录着后台，就把这批事件改成自己人。
 *   老装法的站不能靠"请求里没有 Cookie"来挡：离开页面那一批是 sendBeacon 发的，一直带 Cookie。
 * - vid_cookie 开着：这一批至少收下一条、访客编号都相同时，应答里续写访客 Cookie（395 天）。
 */
function hudan_rest_collect( WP_REST_Request $req ) {
	$origin = (string) $req->get_header( 'origin' );
	$extra  = array();
	$cookie = null;
	$opt    = hudan_wp_options();
	if ( null !== $opt && hudan_config_ready() ) {
		if ( 'on' === $opt['internal_admin'] ) {
			$extra['internal'] = hudan_wp_is_staff_browser();
		}
		if ( 'on' === $opt['vid_cookie'] ) {
			$extra['on_ok'] = function ( array $events ) use ( &$cookie, $origin ) {
				$vid    = hudan_collect_vid( $events );
				$cookie = null === $vid ? null : hudan_vid_cookie_header( $vid, $origin );
			};
		}
	}
	if ( 'on' === hudan_config()['visitor_ip'] ) {
		$extra['on_ip'] = function ( array $events ) {
			hudan_ip_record( hudan_wp_stats_db(), $events, $_SERVER, time() );
		};
	}
	$res = hudan_collect_handle(
		$origin,
		(string) $req->get_header( 'content_type' ),
		$req->get_body(),
		hudan_server_geo( $_SERVER ),
		$extra
	);
	$r = new WP_REST_Response( $res['body'], $res['status'] );
	$r->header( 'Cache-Control', 'no-store' );
	if ( null !== $cookie ) {
		$r->header( 'Set-Cookie', $cookie ); // 值是核心按固定格式拼的，只含一个校验过的访客编号
	}
	return $r;
}

/** $extra 并进交给核心的那几样东西里（给 internal、on_ok 用，见 collect_core.php）；不给时和以前一样。 */
function hudan_collect_handle( string $origin, string $content_type, string $body, array $geo = array( 'country' => null, 'is_bot' => false ), array $extra = array() ): array {
	$c = hudan_config();
	if ( hudan_ids_ready( $c ) && 'off' === ( $c['collect'] ?? 'on' ) ) {
		return array( 'status' => 503, 'body' => array( 'code' => 'collect_off' ) ); // 后台把采集关掉了：不校验、不限流计数、不写库
	}
	// 处理逻辑在 collect_core.php（与迅睿共用），这里只提供 WordPress 的配置、限流和待发箱。
	return hudan_collect_process(
		$origin,
		$content_type,
		$body,
		$geo,
		array(
			'ready'   => hudan_config_ready(),
			'origins' => hudan_allowed_origins(),
			'rate_ok' => 'hudan_rate_ok',
			'put'     => 'hudan_outbox_put',
		) + $extra
	);
}

/**
 * 全站每分钟上限（不按访客 IP 计，因为不碰 IP）。超过即 429，浏览器丢弃本批。
 */
function hudan_rate_ok( int $n ): bool {
	$key   = 'hudan_rate_' . gmdate( 'YmdHi' );
	$count = (int) get_transient( $key );
	if ( $count + $n > 3000 ) {
		return false;
	}
	set_transient( $key, $count + $n, 120 );
	return true;
}
