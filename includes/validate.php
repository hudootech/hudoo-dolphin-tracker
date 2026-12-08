<?php
/**
 * 浏览器事件的校验与规范化。纯函数，单元测试直接调用。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_CHANNELS = array(
	'organic_search', 'paid_search', 'ai_search', 'paid_social', 'organic_social', 'b2b_platform',
	'email', 'referral', 'direct', 'paid_other', 'offline', 'unassigned',
);
const HUDAN_CLICK_IDS     = array( 'gclid', 'wbraid', 'gbraid', 'msclkid', 'fbclid', 'li_fat_id', 'ttclid', 'yclid', 'twclid' );
const HUDAN_PAGE_TYPES    = array( 'home', 'service', 'solution', 'case', 'blog', 'list', 'about', 'contact', 'legal', 'not_found' );
const HUDAN_CONTENT_GROUP = array( 'web', 'seo', 'geo', 'ads', 'linkedin', 'meta', 'social', 'general' );
const HUDAN_BROWSERS = array( 'chrome', 'safari', 'edge', 'firefox', 'opera', 'samsung', 'wechat', 'other' );
const HUDAN_OSES     = array( 'windows', 'macos', 'ios', 'android', 'linux', 'chromeos', 'other' );
const HUDAN_CTA_POSITIONS = array( 'header', 'hero', 'page_content', 'page_footer', 'floating_contact', 'inquiry_dialog', 'sidebar' );
const HUDAN_BROWSER_EVENTS = array(
	'page_view'      => array(),
	'page_leave'     => array( 'time_on_page' => 'req', 'scroll_depth' => 'req', 'read_complete' => 'req' ),
	'phone_click'    => array( 'contact_position' => 'req' ),
	'wechat_qr_view' => array( 'contact_position' => 'req' ),
	'cta_click'      => array( 'cta_label' => 'req', 'cta_position' => 'req', 'cta_destination' => 'req', 'cta_match' => 'opt' ), // cta_match：哪种认法
	'inquiry_open'   => array( 'contact_position' => 'req' ),
	'form_start'     => array( 'form_id' => 'req', 'form_location' => 'req' ),
	'search_site'    => array( 'search_term' => 'opt', 'search_results' => 'req' ),
	'chat_start'     => array( 'chat_provider' => 'req' ),
	'chat_message'   => array( 'chat_provider' => 'req' ),
	// 自动采集。号码、地址一律不收，只收"在页面的哪个位置点的"。
	'outbound_click' => array( 'outbound_domain' => 'req', 'outbound_path' => 'req', 'link_position' => 'req' ),
	'file_download'  => array( 'file_name' => 'req', 'file_extension' => 'req', 'link_position' => 'req', 'outbound_domain' => 'opt' ), // outbound_domain：站外的文件才有
	'email_click'    => array( 'contact_position' => 'req' ),
	'whatsapp_click' => array( 'contact_position' => 'req' ),
	'contact_copy'   => array( 'contact_type' => 'req' ),
);

/**
 * 自定义事件不能用的名字：全部标准事件，加上只能由服务器或后台产生的事件。
 * 做成函数是因为常量表达式里不能调函数。
 */
function hudan_reserved_events(): array {
	return array_merge(
		array_keys( HUDAN_BROWSER_EVENTS ),
		array( 'generate_lead', 'lead_received', 'qualify_lead', 'lead_rejected', 'sales_accepted', 'close_convert_lead', 'video_play', 'video_complete', 'form_error', 'web_vitals', 'js_error' )
	);
}

/**
 * 自定义事件的名字像不像带着一个号码：一段只有数字和下划线的字里有 7 个以上数字（如 call_86_138_0000_0000）。
 * 名字是站点自己起的，GTM 那条路上还可能是拼出来的（'lead_' + 电话）。联系方式不能靠事件名进库。采集脚本里是同一条规矩（track.js 的 numName）。
 */
function hudan_name_has_number( string $name ): bool {
	if ( preg_match_all( '/[0-9_]+/', $name, $m ) ) {
		foreach ( $m[0] as $run ) {
			if ( strlen( str_replace( '_', '', $run ) ) >= 7 ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * 自定义事件的参数里，键一看就是个人信息的（称呼、账号、联系方式、令牌、哈希）：整项丢掉。采集脚本里是同一条（track.js 的 PII_KEY）。
 * product_name、company_name、file_name、name 这些不算；hotel、shipping 里虽然有 tel、ip 这几个字母，也不算。
 */
const HUDAN_PII_KEY = '/e_?mail|phone|mobile|whatsapp|wechat|passw|pwd|token|secret|(first|last|full|user|customer|contact|buyer|nick|real|sur|given|family)_?name|(^|_)(tel|qq|addr|address|uid|user_?id|client_?id|ip|md5|sha\d*|hash|hashed)(_|$)/';

class Hudan_Invalid extends Exception {
	public string $field;
	public function __construct( string $field, string $code ) {
		parent::__construct( $code );
		$this->field = $field;
	}
}

function hudan_v_str( $v, string $field, int $max, bool $nullable = false, ?string $pattern = null ): ?string {
	if ( null === $v && $nullable ) {
		return null;
	}
	if ( ! is_string( $v ) || '' === $v || mb_strlen( $v ) > $max ) {
		throw new Hudan_Invalid( $field, 'invalid_string' );
	}
	if ( $pattern && ! preg_match( $pattern, $v ) ) {
		throw new Hudan_Invalid( $field, 'invalid_format' );
	}
	return $v;
}

function hudan_v_enum( $v, string $field, array $allowed ): string {
	if ( ! is_string( $v ) || ! in_array( $v, $allowed, true ) ) {
		throw new Hudan_Invalid( $field, 'invalid_enum' );
	}
	return $v;
}

function hudan_v_int( $v, string $field, int $min, int $max ): int {
	if ( ! is_int( $v ) || $v < $min || $v > $max ) {
		throw new Hudan_Invalid( $field, 'invalid_int' );
	}
	return $v;
}

/** 来源字段（source / medium / campaign 等）：去个人信息、截断。 */
function hudan_v_text( $v, string $field, int $max = 256 ): string {
	if ( ! is_string( $v ) || '' === $v ) {
		throw new Hudan_Invalid( $field, 'invalid_string' );
	}
	$s = hudan_scrub_text( $v, $max );
	if ( '' === $s ) {
		throw new Hudan_Invalid( $field, 'invalid_string' );
	}
	return $s;
}

function hudan_v_host( $v, string $field ): string {
	if ( ! is_string( $v ) || ! preg_match( '/^[a-z0-9.\-]{1,253}$/', strtolower( $v ) ) ) {
		throw new Hudan_Invalid( $field, 'invalid_host' );
	}
	return strtolower( $v );
}

/** 一个触点。$ads 为 false 时去掉点击编号。 */
function hudan_v_touch( $t, string $f, bool $ads ): array {
	if ( ! is_array( $t ) ) {
		throw new Hudan_Invalid( $f, 'invalid_object' );
	}
	$o = array(
		'touchpoint_id' => hudan_v_str( $t['touchpoint_id'] ?? null, "$f.touchpoint_id", 36, false, '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/' ),
		'touch_time'    => hudan_v_str( $t['touch_time'] ?? null, "$f.touch_time", 40 ),
		'touch_seq'     => hudan_v_int( $t['touch_seq'] ?? null, "$f.touch_seq", 0, 1000 ),
		'channel_group' => hudan_v_enum( $t['channel_group'] ?? null, "$f.channel_group", HUDAN_CHANNELS ),
	);
	if ( ! hudan_is_shanghai_time( $o['touch_time'] ) ) {
		throw new Hudan_Invalid( "$f.touch_time", 'invalid_time' );
	}
	foreach ( array( 'source', 'medium', 'campaign', 'term', 'content', 'post_track_code', 'device_type' ) as $k ) {
		if ( isset( $t[ $k ] ) ) {
			$o[ $k ] = hudan_v_text( $t[ $k ], "$f.$k" );
		}
	}
	if ( isset( $t['landing_path'] ) ) {
		$o['landing_path'] = hudan_clean_path( hudan_v_str( $t['landing_path'], "$f.landing_path", 2048 ) );
	}
	if ( isset( $t['referrer_host'] ) ) {
		$o['referrer_host'] = hudan_v_host( $t['referrer_host'], "$f.referrer_host" );
	}
	if ( $ads && isset( $t['click_id_type'], $t['click_id_value'] ) ) {
		$o['click_id_type']  = hudan_v_enum( $t['click_id_type'], "$f.click_id_type", HUDAN_CLICK_IDS );
		$o['click_id_value'] = hudan_v_str( $t['click_id_value'], "$f.click_id_value", 512, false, '/^[A-Za-z0-9_\-.~]+$/' );
	}
	return $o;
}

/** 归因对象。只认 schema 里列出的字段；没同意广告追踪就去掉全部点击编号。 */
function hudan_v_attribution( $a, bool $ads ): array {
	if ( ! is_array( $a ) ) {
		throw new Hudan_Invalid( 'attribution', 'invalid_object' );
	}
	$o = array();
	foreach ( array( 'ft', 'lt' ) as $p ) {
		foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $k ) {
			if ( isset( $a[ "{$p}_{$k}" ] ) ) {
				$o[ "{$p}_{$k}" ] = hudan_v_text( $a[ "{$p}_{$k}" ], "attribution.{$p}_{$k}" );
			}
		}
		if ( isset( $a[ "{$p}_time" ] ) ) {
			$o[ "{$p}_time" ] = hudan_v_str( $a[ "{$p}_time" ], "attribution.{$p}_time", 40 );
			if ( ! hudan_is_shanghai_time( $o[ "{$p}_time" ] ) ) {
				throw new Hudan_Invalid( "attribution.{$p}_time", 'invalid_time' );
			}
		}
		if ( isset( $a[ "{$p}_channel_group" ] ) ) {
			$o[ "{$p}_channel_group" ] = hudan_v_enum( $a[ "{$p}_channel_group" ], "attribution.{$p}_channel_group", HUDAN_CHANNELS );
		}
		if ( isset( $a[ "{$p}_landing_path" ] ) ) {
			$o[ "{$p}_landing_path" ] = hudan_clean_path( hudan_v_str( $a[ "{$p}_landing_path" ], "attribution.{$p}_landing_path", 2048 ) );
		}
		if ( isset( $a[ "{$p}_referrer_host" ] ) ) {
			$o[ "{$p}_referrer_host" ] = hudan_v_host( $a[ "{$p}_referrer_host" ], "attribution.{$p}_referrer_host" );
		}
		// 这一次来访（lt）、第一次来访（ft）带的点击编号是哪一种。只有类型；和点击编号的值一样，没同意广告追踪就去掉
		if ( $ads && isset( $a[ "{$p}_click_id_type" ] ) ) {
			$o[ "{$p}_click_id_type" ] = hudan_v_enum( $a[ "{$p}_click_id_type" ], "attribution.{$p}_click_id_type", HUDAN_CLICK_IDS );
		}
	}
	if ( isset( $a['ft_device'] ) ) {
		$o['ft_device'] = hudan_v_text( $a['ft_device'], 'attribution.ft_device', 32 );
	}
	if ( isset( $a['post_track_code'] ) ) {
		$o['post_track_code'] = hudan_v_str( $a['post_track_code'], 'attribution.post_track_code', 64, false, '/^[A-Za-z0-9_\-]+$/' );
	}
	foreach ( array( 'touch_count', 'sessions_to_lead', 'pages_to_lead', 'days_to_lead' ) as $k ) {
		if ( isset( $a[ $k ] ) ) {
			$o[ $k ] = hudan_v_int( $a[ $k ], "attribution.$k", 0, 100000 );
		}
	}
	if ( $ads ) {
		foreach ( HUDAN_CLICK_IDS as $k ) {
			if ( isset( $a[ $k ] ) ) {
				$o[ $k ] = hudan_v_str( $a[ $k ], "attribution.$k", 512, false, '/^[A-Za-z0-9_\-.~]+$/' );
			}
		}
	}
	if ( isset( $a['touch_path'] ) ) {
		if ( ! is_array( $a['touch_path'] ) || ! array_is_list( $a['touch_path'] ) || count( $a['touch_path'] ) > 20 ) {
			throw new Hudan_Invalid( 'attribution.touch_path', 'invalid_array' );
		}
		$seen = array();
		$tp   = array();
		foreach ( $a['touch_path'] as $i => $t ) {
			$one = hudan_v_touch( $t, "attribution.touch_path[$i]", $ads );
			if ( isset( $seen[ $one['touchpoint_id'] ] ) ) {
				throw new Hudan_Invalid( "attribution.touch_path[$i].touchpoint_id", 'duplicate' );
			}
			$seen[ $one['touchpoint_id'] ] = true;
			$tp[]                          = $one;
		}
		if ( $tp ) {
			$o['touch_path'] = $tp;
		}
	}
	return $o;
}

function hudan_v_page( $p ): array {
	if ( ! is_array( $p ) ) {
		throw new Hudan_Invalid( 'page', 'invalid_object' );
	}
	return array(
		'page_path'     => hudan_clean_path( hudan_v_str( $p['page_path'] ?? null, 'page.page_path', 2048 ) ),
		'page_type'     => hudan_v_enum( $p['page_type'] ?? null, 'page.page_type', HUDAN_PAGE_TYPES ),
		'content_group' => hudan_v_enum( $p['content_group'] ?? null, 'page.content_group', HUDAN_CONTENT_GROUP ),
		'page_language' => hudan_v_str( $p['page_language'] ?? null, 'page.page_language', 16, false, '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/' ),
	);
}

function hudan_v_properties( string $name, $props ): array {
	if ( ! is_array( $props ) ) {
		throw new Hudan_Invalid( 'properties', 'invalid_object' );
	}
	$spec = HUDAN_BROWSER_EVENTS[ $name ];
	foreach ( array_keys( $props ) as $k ) {
		if ( ! isset( $spec[ $k ] ) ) {
			throw new Hudan_Invalid( "properties.$k", 'unknown_field' );
		}
	}
	$o = array();
	foreach ( $spec as $k => $need ) {
		if ( ! array_key_exists( $k, $props ) ) {
			if ( 'req' === $need ) {
				throw new Hudan_Invalid( "properties.$k", 'required' );
			}
			continue;
		}
		$v = $props[ $k ];
		if ( 'file_name' === $k && is_string( $v ) ) {
			$v = rawurldecode( $v ); // 文件名先解码，下面才认得出编码过的邮箱和电话（john%40example.com.pdf）；outbound_path、page_path 也是先解码
		}
		switch ( $k ) {
			case 'cta_position':
			case 'link_position':
				$o[ $k ] = hudan_v_enum( $v, "properties.$k", HUDAN_CTA_POSITIONS );
				break;
			case 'cta_match':
				$o[ $k ] = hudan_v_enum( $v, "properties.$k", array( 'tag', 'rule', 'text' ) );
				break;
			case 'contact_type': // 只记复制的是邮箱还是电话，内容不收
				$o[ $k ] = hudan_v_enum( $v, "properties.$k", array( 'email', 'phone' ) );
				break;
			case 'outbound_domain':
				$o[ $k ] = hudan_v_host( $v, "properties.$k" );
				break;
			case 'outbound_path': // 只留路径：查询参数、# 后面的部分丢掉，路径里像邮箱或电话的片段换掉（WhatsApp 链接的路径就是号码）
				$o[ $k ] = hudan_clean_path( hudan_v_str( $v, "properties.$k", 2048 ) );
				break;
			case 'file_extension':
				$o[ $k ] = hudan_v_str( $v, "properties.$k", 8, false, '/^[a-z0-9]{1,8}$/D' );
				break;
			case 'search_results':
				$o[ $k ] = hudan_v_int( $v, "properties.$k", 0, 1000000 );
				break;
			case 'time_on_page': // 页面在前台的秒数，最多一天
				$o[ $k ] = hudan_v_int( $v, "properties.$k", 0, 86400 );
				break;
			case 'scroll_depth': // 最深滚到哪一档
				if ( ! is_int( $v ) || ! in_array( $v, array( 0, 25, 50, 75, 90 ), true ) ) {
					throw new Hudan_Invalid( "properties.$k", 'invalid_enum' );
				}
				$o[ $k ] = $v;
				break;
			case 'read_complete':
				if ( ! is_bool( $v ) ) {
					throw new Hudan_Invalid( "properties.$k", 'invalid_bool' );
				}
				$o[ $k ] = $v;
				break;
			case 'cta_destination':
				$s       = hudan_v_str( $v, "properties.$k", 2048 );
				$host    = wp_parse_url( $s, PHP_URL_HOST );
				$o[ $k ] = ( $host ? strtolower( $host ) : '' ) . hudan_clean_path( $s );
				break;
			case 'search_term':
				$o[ $k ] = hudan_v_text( $v, "properties.$k", 128 );
				break;
			default:
				$o[ $k ] = hudan_v_text( $v, "properties.$k", 128 );
		}
	}
	return $o;
}

/**
 * 自定义事件的参数：最多 10 个；键是小写字母开头的小写字母、数字、下划线，最长 40；值是文字，最长 100。
 * 值里有像邮箱或电话的内容时，这一项整个丢掉，不报错：页面标注和 GTM 推来的参数不归我们管，不能因为一项不合适就丢整条事件。
 */
function hudan_v_custom_props( $props ): array {
	if ( ! is_array( $props ) ) {
		throw new Hudan_Invalid( 'properties', 'invalid_object' );
	}
	if ( count( $props ) > 10 ) {
		throw new Hudan_Invalid( 'properties', 'too_many' );
	}
	$o = array();
	foreach ( $props as $k => $v ) {
		$k = (string) $k;
		if ( ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $k ) ) {
			throw new Hudan_Invalid( "properties.$k", 'invalid_key' );
		}
		if ( ! is_string( $v ) ) {
			throw new Hudan_Invalid( "properties.$k", 'invalid_string' );
		}
		if ( preg_match( HUDAN_PII_KEY, $k ) ) {
			continue; // 键一看就是个人信息：不管值是什么，整项丢掉
		}
		$s = preg_replace( '/\s+/u', ' ', $v );
		if ( ! is_string( $s ) ) {
			continue; // 不是合法的 UTF-8
		}
		$s = trim( $s );
		// 先看整段有没有个人信息，再截断：邮箱在第 100 个字符以后的也算
		if ( '' === $s || hudan_scrub_text( $s, PHP_INT_MAX ) !== $s ) {
			continue;
		}
		$o[ $k ] = mb_substr( $s, 0, 100 );
	}
	return $o;
}

/**
 * 访客环境：浏览器、系统只要大类；语言只要主标签。
 */
function hudan_v_client( array $e ): array {
	$o = array( 'browser' => null, 'os' => null, 'visitor_language' => null );
	if ( isset( $e['browser'] ) ) {
		$o['browser'] = hudan_v_enum( $e['browser'], 'browser', HUDAN_BROWSERS );
	}
	if ( isset( $e['os'] ) ) {
		$o['os'] = hudan_v_enum( $e['os'], 'os', HUDAN_OSES );
	}
	if ( isset( $e['visitor_language'] ) ) {
		$o['visitor_language'] = hudan_v_str( $e['visitor_language'], 'visitor_language', 16, false, '/^[a-z]{2,3}(-[A-Z]{2})?$/' );
	}
	return $o;
}

/**
 * 自己人标记：可选，只认布尔。没传时统一为 false（旧版脚本不带这个字段）。
 */
function hudan_v_internal( array $e ): bool {
	if ( ! array_key_exists( 'is_internal', $e ) ) {
		return false;
	}
	if ( ! is_bool( $e['is_internal'] ) ) {
		throw new Hudan_Invalid( 'is_internal', 'invalid_bool' );
	}
	return $e['is_internal'];
}

/**
 * 四个真人信号：这次访问到目前为止有没有鼠标、键盘、触摸动作；是不是自动化浏览器。
 * 可选，只认布尔。没传时存 null，表示"采集脚本没采"（旧版脚本），和"采了、没有动作"的 false 分开。
 */
function hudan_v_signals( array $e ): array {
	$o = array();
	foreach ( array( 'has_pointer', 'has_key', 'has_touch', 'webdriver' ) as $k ) {
		if ( ! array_key_exists( $k, $e ) ) {
			$o[ $k ] = null;
			continue;
		}
		if ( ! is_bool( $e[ $k ] ) ) {
			throw new Hudan_Invalid( $k, 'invalid_bool' );
		}
		$o[ $k ] = $e[ $k ];
	}
	return $o;
}

/**
 * 从完整的浏览器标识里认出自报家门的爬虫和自动化工具，返回一个短名字；不是则返回 null。
 * 只在收到请求的那一刻用，标识原文不落库。2026-11-17 线上核对：70 条事件里 51 条靠这一条就能认出。
 */
function hudan_ua_bot_name( string $ua ): ?string {
	if ( '' === $ua ) {
		return null;
	}
	static $named = array(
		'googlebot'        => '/googlebot/i',
		'googleother'      => '/googleother/i',
		'google_tool'      => '/google-inspectiontool|adsbot-google|storebot-google|feedfetcher-google|google-read-aloud|chrome-lighthouse|pagespeed/i',
		'bingbot'          => '/bingbot|bingpreview|msnbot/i',
		'yandexbot'        => '/yandexbot|yandeximages|yandexmetrika/i',
		'baiduspider'      => '/baiduspider/i',
		'duckduckbot'      => '/duckduckbot/i',
		'applebot'         => '/applebot/i',
		'gptbot'           => '/gptbot|chatgpt-user|oai-searchbot/i',
		'claudebot'        => '/claudebot|claude-user|anthropic-ai/i',
		'perplexitybot'    => '/perplexitybot|perplexity-user/i',
		'bytespider'       => '/bytespider/i',
		'amazonbot'        => '/amazonbot/i',
		'ccbot'            => '/ccbot/i',
		'meta_crawler'     => '/facebookexternalhit|meta-externalagent/i',
		'ahrefsbot'        => '/ahrefsbot/i',
		'semrushbot'       => '/semrushbot/i',
		'mj12bot'          => '/mj12bot/i',
		'dotbot'           => '/dotbot/i',
		'petalbot'         => '/petalbot/i',
		'headless_browser' => '/headlesschrome|phantomjs|puppeteer|playwright|selenium|cypress/i',
		'monitor'          => '/uptimerobot|pingdom|gtmetrix|statuscake|site24x7/i',
		'http_client'      => '#^(curl|wget|python|go-http-client|okhttp|java|axios|node|scrapy|libwww-perl|php|ruby|guzzlehttp)[/ \-]#i',
	);
	foreach ( $named as $name => $re ) {
		if ( preg_match( $re, $ua ) ) {
			return $name;
		}
	}
	// 没在名单里、但按爬虫的惯例在标识里留了自己的网址（"+http..."）的，也算。
	// 不用"含 bot 字样"判断：有的手机品牌名字里带 bot。
	if ( preg_match( '#\(compatible;[^)]*\+https?://#i', $ua ) || preg_match( '#;\s*\+https?://#i', $ua ) ) {
		return 'other_bot';
	}
	return null;
}

/**
 * 平台在边缘算好的国家和爬虫标记（WordPress.com：$_SERVER['GEOIP_COUNTRY_CODE']、HTTP_X_IS_CRAWLER；Cloudflare：HTTP_CF_IPCOUNTRY），
 * 加上我们自己对浏览器标识的判断。不读 IP；浏览器标识只在这里看一眼，不往外传。
 * 0.2.1：平台标记的取值不确定（线上 52 条被平台标了爬虫，0.2.0 一条没认出），改成"不是否定值就算命中"。
 */
function hudan_server_geo( array $server ): array {
	// 国家代码来源，按顺序取第一个有效的：WordPress.com 边缘的 GEOIP_COUNTRY_CODE，Cloudflare 传给源站的 HTTP_CF_IPCOUNTRY。
	$country = null;
	foreach ( array( 'GEOIP_COUNTRY_CODE', 'HTTP_CF_IPCOUNTRY' ) as $k ) {
		$cc = strtoupper( trim( (string) ( $server[ $k ] ?? '' ) ) );
		// XX = 未知，T1 = Tor，A1 / A2 / O1 = 匿名代理、卫星、其他：都不是国家，丢掉。
		if ( preg_match( '/^[A-Z]{2}$/', $cc ) && ! in_array( $cc, array( 'XX', 'T1', 'A1', 'A2', 'O1' ), true ) ) {
			$country = $cc;
			break;
		}
	}
	$cr      = strtolower( trim( (string) ( $server['HTTP_X_IS_CRAWLER'] ?? '' ) ) );
	$name    = hudan_ua_bot_name( (string) ( $server['HTTP_USER_AGENT'] ?? '' ) );
	$reasons = array();
	if ( '' !== $cr && ! in_array( $cr, array( '0', 'false', 'no', 'off' ), true ) ) {
		$reasons[] = 'platform_flag';
	}
	if ( null !== $name ) {
		$reasons[] = 'declared_crawler';
	}
	return array(
		'country'    => $country,
		'is_bot'     => (bool) $reasons,
		'bot_reason' => $reasons,
		'bot_name'   => $name,
	);
}

/**
 * 校验一条浏览器事件并输出规范化事件。
 * 没同意分析追踪的行为事件一律拒收：本期不采这类访客的浏览行为。
 */
function hudan_normalize_browser_event( $e, array $geo = array( 'country' => null, 'is_bot' => false ) ): array {
	if ( ! is_array( $e ) ) {
		throw new Hudan_Invalid( 'event', 'invalid_object' );
	}
	$allowed = array( 'event_id', 'event_name', 'event_time', 'visitor_id', 'session_id', 'ga_client_id', 'device_type', 'browser', 'os', 'visitor_language', 'is_internal', 'has_pointer', 'has_key', 'has_touch', 'webdriver', 'consent_analytics', 'consent_ads', 'page', 'attribution', 'properties', 'custom' );
	foreach ( array_keys( $e ) as $k ) {
		if ( ! in_array( $k, $allowed, true ) ) {
			throw new Hudan_Invalid( $k, 'unknown_field' );
		}
	}
	$name = $e['event_name'] ?? null;
	// 自定义事件：最外层带 custom 标记的才按自定义事件校验，tag = 页面标注，gtm = 来自 GTM。
	// 不带标记的照旧只认标准事件：写错的标准事件名不会混进来。
	$custom = null;
	if ( array_key_exists( 'custom', $e ) ) {
		$custom = hudan_v_enum( $e['custom'], 'custom', array( 'tag', 'gtm' ) );
		if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_]{1,40}$/D', $name ) || hudan_name_has_number( $name ) ) {
			throw new Hudan_Invalid( 'event_name', 'invalid_format' );
		}
		if ( in_array( $name, hudan_reserved_events(), true ) ) {
			throw new Hudan_Invalid( 'event_name', 'reserved' );
		}
	} elseif ( ! is_string( $name ) || ! isset( HUDAN_BROWSER_EVENTS[ $name ] ) ) {
		throw new Hudan_Invalid( 'event_name', 'invalid_enum' );
	}
	if ( ! is_bool( $e['consent_analytics'] ?? null ) || ! is_bool( $e['consent_ads'] ?? null ) ) {
		throw new Hudan_Invalid( 'consent', 'required' );
	}
	if ( true !== $e['consent_analytics'] ) {
		throw new Hudan_Invalid( 'consent_analytics', 'consent_denied' );
	}
	$ads = $e['consent_ads'];
	if ( ! hudan_is_uuid( $e['event_id'] ?? null ) ) {
		throw new Hudan_Invalid( 'event_id', 'invalid_format' );
	}
	foreach ( array( 'visitor_id', 'session_id' ) as $k ) {
		if ( ! hudan_is_uuid( $e[ $k ] ?? null ) ) {
			throw new Hudan_Invalid( $k, 'invalid_format' );
		}
	}
	if ( ! hudan_is_shanghai_time( $e['event_time'] ?? null ) ) {
		throw new Hudan_Invalid( 'event_time', 'invalid_time' );
	}
	$device = $e['device_type'] ?? null;
	if ( null !== $device ) {
		$device = hudan_v_enum( $device, 'device_type', array( 'desktop', 'mobile', 'tablet' ) );
	}
	$client = hudan_v_client( $e );
	$sig    = hudan_v_signals( $e );
	// 机器分数：平台标记或浏览器标识命中记 100；自动化浏览器记 90。
	// "整次访问没有任何动作"要看完整次访问才知道，收到单条事件时不判，留给报表按访问来算。
	$reasons = ! empty( $geo['bot_reason'] ) ? array_values( $geo['bot_reason'] ) : array();
	$score   = $geo['is_bot'] ? 100 : null;
	if ( true === $sig['webdriver'] ) {
		$reasons[] = 'webdriver';
		$score     = $score ?? 90;
	}
	$out = array(
		'event_id'          => $e['event_id'],
		'event_name'        => $name,
		'event_time'        => $e['event_time'],
		'source_system'     => 'track_js',
		'producer_version'  => HUDAN_VERSION,
		'schema_version'    => HUDAN_SCHEMA_VERSION,
		'spec_version'      => HUDAN_SPEC_VERSION,
		'visitor_id'        => $e['visitor_id'],
		'session_id'        => $e['session_id'],
		'ga_client_id'      => isset( $e['ga_client_id'] ) ? hudan_v_str( $e['ga_client_id'], 'ga_client_id', 64, false, '/^\d{1,20}\.\d{1,20}$/' ) : null,
		'device_type'       => $device,
		'browser'           => $client['browser'],
		'os'                => $client['os'],
		'visitor_language'  => $client['visitor_language'],
		'country'           => $geo['country'],
		'bot_score'         => $score,
		'bot_reason'        => $reasons ? $reasons : null,
		'bot_name'          => $geo['bot_name'] ?? null,
		'has_pointer'       => $sig['has_pointer'],
		'has_key'           => $sig['has_key'],
		'has_touch'         => $sig['has_touch'],
		'webdriver'         => $sig['webdriver'],
		'is_internal'       => hudan_v_internal( $e ),
		'consent_analytics' => true,
		'consent_ads'       => $ads,
		'page'              => hudan_v_page( $e['page'] ?? null ),
		'attribution'       => (object) hudan_v_attribution( $e['attribution'] ?? array(), $ads ),
		'properties'        => (object) ( null === $custom ? hudan_v_properties( $name, $e['properties'] ?? array() ) : hudan_v_custom_props( $e['properties'] ?? array() ) ),
	);
	if ( null !== $custom ) {
		$out['custom'] = $custom; // 标准事件的结果里没有这个键
	}
	return $out;
}
