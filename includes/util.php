<?php
/**
 * 纯函数工具：不依赖任何 CMS，WordPress 和迅睿共用这一份，单元测试直接加载。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

// ---- PHP 7.4 兼容（这两个函数 PHP 8 才自带）----
if ( ! function_exists( 'array_is_list' ) ) {
	function array_is_list( array $a ): bool {
		$i = 0;
		foreach ( $a as $k => $_ ) {
			if ( $k !== $i++ ) {
				return false;
			}
		}
		return true;
	}
}
if ( ! function_exists( 'str_starts_with' ) ) {
	function str_starts_with( string $haystack, string $needle ): bool {
		return '' === $needle || 0 === strncmp( $haystack, $needle, strlen( $needle ) );
	}
}

/**
 * 界面文字：默认原样返回中文。公开版带着英文对照表（includes/i18n-en.php），WordPress 的语言不是中文时换成英文（wp_admin.php 的 hudan_wp_english）。
 * 带数字、名字的文字写成 %1$s 这样的占位，外面套 sprintf()。
 */
function hudan_t( string $zh ): string {
	static $en = null;
	if ( ! function_exists( 'hudan_wp_english' ) || ! hudan_wp_english() ) {
		return $zh;
	}
	if ( null === $en ) {
		$en = require __DIR__ . '/i18n-en.php';
	}
	return $en[ $zh ] ?? $zh;
}

// ---- 协议常量（两边共用）：WordPress 主文件已经定义过的不重复定义；迅睿对接层只需自己定义 HUDAN_VERSION ----
defined( 'HUDAN_SCHEMA_VERSION' ) || define( 'HUDAN_SCHEMA_VERSION', 1 ); // 数据协议的版本
defined( 'HUDAN_SPEC_VERSION' ) || define( 'HUDAN_SPEC_VERSION', 5 );     // 事件标准的版本
// 生成编号用的固定命名空间，不能改
defined( 'HUDAN_NS_LEAD' ) || define( 'HUDAN_NS_LEAD', '971964c5-4c76-470f-b2a2-397b0d452d36' );
defined( 'HUDAN_NS_EVENT' ) || define( 'HUDAN_NS_EVENT', '9fd1fd12-10a7-4165-b4db-c7679142cf60' );

function hudan_json( $v ): string {
	return json_encode( $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
}

/** 租户 / 项目 / 站点三个编号是否都配齐且格式合格。没配齐就什么都不采（宁可不采，不采错归属）。 */
function hudan_ids_ready( array $c ): bool {
	foreach ( array( 'tenant_id', 'project_id', 'site_id' ) as $k ) {
		if ( ! isset( $c[ $k ] ) || ! is_string( $c[ $k ] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $c[ $k ] ) ) {
			return false;
		}
	}
	return true;
}

function hudan_uuid4(): string {
	$b    = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
	$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
	return hudan_bytes_to_uuid( $b );
}

function hudan_bytes_to_uuid( string $b ): string {
	$h = bin2hex( $b );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
}

/** RFC 4122 UUIDv5（SHA-1）。 */
function hudan_uuid5( string $namespace, string $name ): string {
	$ns   = hex2bin( str_replace( '-', '', $namespace ) );
	$hash = sha1( $ns . $name, true );
	$b    = substr( $hash, 0, 16 );
	$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x50 );
	$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
	return hudan_bytes_to_uuid( $b );
}

/**
 * 纯字符串数组的 RFC 8785 规范 JSON。
 * 对字符串，RFC 8785 与 ES JSON.stringify 一致：不转义 "/" 与非 ASCII，控制字符用小写 \u00xx。
 */
function hudan_jcs_string_array( array $items ): string {
	foreach ( $items as $v ) {
		if ( ! is_string( $v ) ) {
			throw new InvalidArgumentException( 'only strings' );
		}
	}
	return json_encode( array_values( $items ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
}

function hudan_is_uuid( $v ): bool {
	return is_string( $v ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v );
}

/** 当前时间，北京时间 RFC 3339（+08:00）。 */
function hudan_now_shanghai( ?int $ts = null ): string {
	$d = new DateTimeImmutable( '@' . ( $ts ?? time() ) );
	return $d->setTimezone( new DateTimeZone( 'Asia/Shanghai' ) )->format( 'Y-m-d\TH:i:sP' );
}

function hudan_is_shanghai_time( $v ): bool {
	return is_string( $v ) && (bool) preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?\+08:00$/', $v );
}

/**
 * 去掉自由文本里可能夹带的个人信息（邮箱、电话样式的数字串）。
 */
function hudan_scrub_text( string $s, int $max = 256 ): string {
	$s = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $s );
	$s = preg_replace( '/\+?\d[\d\s\-().]{6,}\d/', '[phone]', $s );
	$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
	return mb_substr( $s, 0, $max );
}

/**
 * 里面有没有像邮箱、电话的一段：和 hudan_scrub_text() 认的完全一样（它会把这样的一段换掉，就算像）。
 * 链接台账、渠道规则、询盘备注都用它拒收联系方式。注意像 2026-12-03 这样的日期也算像电话，因为采集脚本也会把它换掉；
 * 询盘备注不经过采集脚本，要放过日期的，在调用前自己把日期去掉（见 lead_mark.php）。
 */
function hudan_looks_like_contact( string $s ): bool {
	return hudan_scrub_text( $s, PHP_INT_MAX ) !== trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
}

/** 只保留路径：去掉协议、主机、查询串和锚点；路径里夹带的个人信息也去掉。 */
function hudan_clean_path( string $url_or_path, int $max = 512 ): string {
	$p = wp_parse_url( $url_or_path, PHP_URL_PATH );
	if ( ! is_string( $p ) || '' === $p ) {
		$p = '/';
	}
	$p = rawurldecode( $p );
	$p = hudan_scrub_text( $p, $max );
	return '' === $p ? '/' : $p;
}

/**
 * 按路径规则推断页面类型（服务器没有现成页面分类的系统用，如迅睿）。
 * $rules = [[正则字符串, 类型], ...]，按顺序取第一个匹配；都不匹配用 $default。
 * 正则不带定界符，写法要同时能被浏览器的 RegExp 识别（采集脚本用同一份规则）。写坏的规则跳过。
 */
function hudan_page_type_from_rules( string $path, array $rules, string $default ): string {
	foreach ( $rules as $r ) {
		if ( ! is_array( $r ) || ! isset( $r[0], $r[1] ) || ! is_string( $r[0] ) || ! is_string( $r[1] ) ) {
			continue;
		}
		// 用控制字符当定界符，规则里就不用转义任何符号。
		if ( 1 === @preg_match( "\x01" . $r[0] . "\x01", $path ) ) {
			return $r[1];
		}
	}
	return $default;
}

/** 常见免费邮箱后缀；按企业域名归并公司时排除这些。 */
function hudan_is_free_email_domain( string $domain ): bool {
	static $free = array(
		'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'ymail.com', 'hotmail.com', 'outlook.com', 'live.com', 'msn.com',
		'icloud.com', 'me.com', 'aol.com', 'mail.com', 'gmx.com', 'gmx.de', 'web.de', 'proton.me', 'protonmail.com', 'yandex.com',
		'yandex.ru', 'mail.ru', 'qq.com', '163.com', '126.com', 'sina.com', 'foxmail.com', 'zoho.com',
	);
	return in_array( strtolower( $domain ), $free, true );
}

function hudan_email_domain( string $email ): ?string {
	$email = trim( $email );
	if ( ! preg_match( '/^[^@\s]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})$/', $email, $m ) ) {
		return null;
	}
	return strtolower( $m[1] );
}

/** 联系人字段用公钥加密（libsodium sealed box），返回 base64。 */
function hudan_seal( array $contact, string $public_key_b64 ): string {
	if ( ! function_exists( 'sodium_crypto_box_seal' ) ) {
		// 服务器没装 sodium 扩展：明确失败，由调用方决定怎么办；绝不退回去存明文。
		throw new RuntimeException( 'sodium_missing' );
	}
	$pk = base64_decode( $public_key_b64, true );
	if ( false === $pk || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $pk ) ) {
		throw new RuntimeException( 'bad public key' );
	}
	$plain = json_encode( $contact, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	return base64_encode( sodium_crypto_box_seal( $plain, $pk ) );
}
