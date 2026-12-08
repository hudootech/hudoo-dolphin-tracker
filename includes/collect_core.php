<?php
/**
 * 收集接口的处理逻辑：不依赖任何 CMS，WordPress 和迅睿共用这一份。
 * 各系统的入口只负责取请求要素、提供"配置是否齐全 / 允许的来源 / 限流 / 写待发箱"四样东西。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_COLLECT_MAX_BYTES  = 65536;
const HUDAN_COLLECT_MAX_EVENTS = 20;
const HUDAN_VID_COOKIE_S       = 34128000; // 服务器续写的访客 Cookie 的有效期：395 天（13 个月）

/**
 * 处理一批浏览器事件：校验来源、内容类型、大小、条数、限流，逐条规范化，按 event_id 去重写入待发箱。
 * $deps 由各系统的入口提供：
 *   ready    bool      站点编号是否配齐
 *   origins  string[]  允许的来源（小写、不带结尾斜杠，如 https://www.example.com）
 *   rate_ok  callable( int $条数 ): bool             限流，返回 false 即 429
 *   put      callable( array $event, string $lane ): bool  写待发箱，新写入返回 true
 * 另有两样可以不给，不给时和原来一字不差：
 *   internal bool      这个浏览器登录着后台。为真时，收下的事件里本来不是自己人的改成是，并加一个键 internal_by => 'admin'
 *                      （进事件表时记成 props 里的 _internal_by）；本来就是自己人的不动、不加这个键
 *   on_ok    callable( array $events ): void  至少收下一条时，写完待发箱之后调一次，给的是收下的那些事件。它出错不影响应答
 *   on_ip    callable( array $events ): void  站点打开了"记录访客 IP"才给。浏览器说可以（请求里 ip 是数字 1）、并且至少收下一条时调一次，见 visitor_ip.php。出错不影响应答
 * 返回 ['status' => HTTP 状态码, 'body' => 应答内容]。这里自己不读 IP，事件里也没有 IP。
 */
function hudan_collect_process( string $origin, string $content_type, string $body, array $geo, array $deps ): array {
	if ( empty( $deps['ready'] ) ) {
		return array( 'status' => 503, 'body' => array( 'code' => 'not_configured' ) );
	}
	if ( ! in_array( rtrim( strtolower( $origin ), '/' ), $deps['origins'], true ) ) {
		return array( 'status' => 403, 'body' => array( 'code' => 'origin_not_allowed' ) );
	}
	if ( ! preg_match( '#^(application/json|text/plain)\b#i', $content_type ) ) {
		return array( 'status' => 415, 'body' => array( 'code' => 'unsupported_media_type' ) );
	}
	if ( strlen( $body ) > HUDAN_COLLECT_MAX_BYTES ) {
		return array( 'status' => 413, 'body' => array( 'code' => 'too_large' ) );
	}
	try {
		$data = json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		return array( 'status' => 400, 'body' => array( 'code' => 'bad_json' ) );
	}
	$events = is_array( $data ) ? ( $data['events'] ?? null ) : null;
	if ( ! is_array( $events ) || ! array_is_list( $events ) || ! $events || count( $events ) > HUDAN_COLLECT_MAX_EVENTS ) {
		return array( 'status' => 400, 'body' => array( 'code' => 'bad_batch' ) );
	}
	if ( ! call_user_func( $deps['rate_ok'], count( $events ) ) ) {
		return array( 'status' => 429, 'body' => array( 'code' => 'rate_limited' ) );
	}
	$errors = array();
	$ok     = array();
	$seen   = array();
	foreach ( $events as $i => $e ) {
		try {
			$n = hudan_normalize_browser_event( $e, $geo );
			if ( isset( $seen[ $n['event_id'] ] ) ) {
				throw new Hudan_Invalid( 'event_id', 'duplicate' );
			}
			$seen[ $n['event_id'] ] = true;
			if ( ! empty( $deps['internal'] ) && true !== $n['is_internal'] ) {
				$n['is_internal'] = true;
				$n['internal_by'] = 'admin';
			}
			$ok[] = $n;
		} catch ( Hudan_Invalid $x ) {
			$errors[] = array( 'index' => $i, 'field' => $x->field, 'code' => $x->getMessage() );
		}
	}
	$stored = 0;
	foreach ( $ok as $n ) {
		$stored += call_user_func( $deps['put'], $n, 'behavior' ) ? 1 : 0;
	}
	if ( $ok && isset( $deps['on_ok'] ) && is_callable( $deps['on_ok'] ) ) {
		try {
			call_user_func( $deps['on_ok'], $ok );
		} catch ( \Throwable $e ) {
			// 事件已经收下了，后面这一步（如准备续写 Cookie）出错不能让应答变成失败
		}
	}
	if ( $ok && 1 === ( $data['ip'] ?? null ) && isset( $deps['on_ip'] ) ) {
		try {
			call_user_func( $deps['on_ip'], $ok );
		} catch ( \Throwable $e ) {
			// IP 没存成，事件照常
		}
	}
	// 合格的照常入箱；不合格的逐条回报（只回错误码、序号、字段路径，不回显内容）。
	return array(
		'status' => $errors ? ( $ok ? 207 : 422 ) : 202,
		'body'   => array( 'accepted' => count( $ok ), 'stored' => $stored, 'errors' => $errors ),
	);
}

/**
 * 这一批收下的事件是不是同一个访客的：访客编号都相同（并且是合格的编号）时返回它，否则返回 null。空的返回 null。
 */
function hudan_collect_vid( array $events ): ?string {
	$vid = null;
	foreach ( $events as $e ) {
		$v = is_array( $e ) ? ( $e['visitor_id'] ?? null ) : null;
		if ( ! hudan_is_uuid( $v ) || ( null !== $vid && $v !== $vid ) ) {
			return null;
		}
		$vid = $v;
	}
	return $vid;
}

/**
 * 续写访客 Cookie 的应答头 Set-Cookie 的值。$origin 是请求的来源，https 的站加 Secure。
 * 不加 HttpOnly：采集脚本要读它。$vid 不是合格的编号时返回 null（不把来历不明的字写进应答头）。
 */
function hudan_vid_cookie_header( string $vid, string $origin ): ?string {
	if ( ! hudan_is_uuid( $vid ) ) {
		return null;
	}
	return '_hd_vid=' . $vid . '; Max-Age=' . HUDAN_VID_COOKIE_S . '; Path=/; SameSite=Lax' . ( 0 === stripos( $origin, 'https://' ) ? '; Secure' : '' );
}
