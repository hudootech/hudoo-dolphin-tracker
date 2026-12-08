<?php
/**
 * 配置。两种来源：
 * - 老装法（文件模式）：配置项 hudan_tracking_config 里租户 / 项目 / 站点三个编号齐全（用 wp hudan config set 配的）。
 *   一切照旧，这里不改它的任何行为。
 * - 新装的站（设置模式）：没有那三个编号。站点编号第一次用到时自动生成，存在设置表里（includes/settings.php）；
 *   采集开关、同意方式在后台"体检与设置"里改。不带联系人（没有公钥）。
 * 结果里的 source 说明是哪一种：file 或 settings。
 *
 * 采集选项（includes/options.php）：结果里有 options 这个键（18 项）时，前台配置、收集接口、询盘才按它走。
 * - 新装的站：读设置表里 opt. 开头的键。
 * - 老装法：hudan_tracking_config 里写了 options 并且是数组时，按老装法的默认值补齐；没写就没有这个键，一切和 0.4.0 一样。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function hudan_config(): array {
	$defaults = array(
		'tenant_id'        => '',
		'project_id'       => '',
		'site_id'          => '',
		'mode'             => 'hold',   // hold = 只存不发；send = 发往 endpoint（第 2 阶段）
		'endpoint'         => '',
		'key_id'           => '',       // 联系人加密公钥编号
		'public_key'       => '',       // base64，32 字节
		'content_group'    => 'general',
		'cta_selector'     => '[data-hd-cta], a.hd-cta',
		'wechat_selector'  => '[data-hd-wechat]',
		'consent_eu_default' => 'deny', // 欧洲时区访客默认拒绝
		'consent_other_default' => 'grant',
		'visitor_ip'       => 'off',    // on = 记录访客 IP 和城市（visitor_ip.php）。隐私政策写明以后再打开
	);
	$opt = get_option( 'hudan_tracking_config', array() );
	$c   = array_merge( $defaults, is_array( $opt ) ? $opt : array() );
	$given = isset( $c['options'] ) && is_array( $c['options'] ) ? $c['options'] : null;
	unset( $c['options'] );
	if ( hudan_ids_ready( $c ) ) {
		$c['source'] = 'file';
		if ( null !== $given ) {
			$c['options'] = hudan_options_resolve( $given, true );
		}
		return $c;
	}
	// 设置模式。读不到设置（比如数据库出了问题）时按"没配置"处理：什么都不采，也不影响页面和表单
	$c['source'] = 'settings';
	foreach ( array( 'tenant_id', 'project_id', 'site_id', 'key_id', 'public_key' ) as $k ) {
		$c[ $k ] = '';
	}
	$c['visitor_ip'] = 'off';
	static $s = null; // 一次请求只读一次
	static $o = null; // 采集选项，同上；读不出来时和设置读不出来一样：这次请求什么都不采
	if ( null === $s ) {
		try {
			$s = hudan_settings_init( hudan_wp_stats_db(), time() );
			$o = hudan_options_get( hudan_wp_stats_db() );
		} catch ( Throwable $e ) {
			$s = array();
			$o = null;
		}
	}
	if ( $s ) {
		$c['tenant_id']             = $s['tenant_id'];
		$c['project_id']            = $s['project_id'];
		$c['site_id']               = $s['site_id'];
		$c['collect']               = $s['collect'];
		$c['consent_ui']            = $s['consent_ui'];
		$c['consent_eu_default']    = $s['consent_eu'];
		$c['consent_other_default'] = $s['consent_other'];
		$c['visitor_ip']            = $s['visitor_ip'];
		$c['options']               = $o;
	}
	return $c;
}

/** 站点配置里的采集选项（18 项）。老装法没写 options 的站返回 null：一切照 0.4.0 的做法。 */
function hudan_wp_options(): ?array {
	$c = hudan_config();
	return isset( $c['options'] ) && is_array( $c['options'] ) ? $c['options'] : null;
}

/**
 * 这次请求的浏览器是不是登录着后台的人：登录 Cookie 有效，并且账号有 edit_posts 权限（投稿者及以上）。
 * 订阅者、WooCommerce 的顾客不算。收集接口的请求不带令牌，WordPress 会把"当前用户"清成 0，
 * 所以不能用 current_user_can()，要直接校验登录 Cookie。
 * 没有登录 Cookie 时在查库之前就返回。出任何错都返回假。
 */
function hudan_wp_is_staff_browser(): bool {
	try {
		$uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
		return $uid > 0 && user_can( $uid, 'edit_posts' );
	} catch ( Throwable $e ) {
		return false;
	}
}

/** 现在是不是在采集：三个编号齐全，并且采集开关没有关（老装法没有这个开关，一直算开着）。 */
function hudan_config_ready( ?array $c = null ): bool {
	$c = $c ?? hudan_config();
	return hudan_ids_ready( $c ) && 'off' !== ( $c['collect'] ?? 'on' );
}

/** 允许的来源：本站首页的协议 + 主机（含 www / 非 www 两种写法）。 */
function hudan_allowed_origins(): array {
	$p = wp_parse_url( home_url() );
	if ( empty( $p['host'] ) ) {
		return array();
	}
	$scheme = $p['scheme'] ?? 'https';
	$port   = isset( $p['port'] ) ? ':' . $p['port'] : '';
	$host   = strtolower( $p['host'] );
	$alt    = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
	return array( "{$scheme}://{$host}{$port}", "{$scheme}://{$alt}{$port}" );
}

/** 页面分类：page_type。 */
function hudan_page_type(): string {
	if ( is_front_page() || is_home() ) {
		return 'home';
	}
	if ( is_single() ) {
		return 'blog';
	}
	if ( is_archive() || is_search() ) {
		return 'list';
	}
	if ( is_page() ) {
		$slug = (string) get_post_field( 'post_name', get_queried_object_id() );
		if ( preg_match( '/contact|lianxi|联系/i', $slug ) ) {
			return 'contact';
		}
		if ( preg_match( '/about|guanyu|关于/i', $slug ) ) {
			return 'about';
		}
		if ( preg_match( '/privacy|terms|cookie|legal|隐私/i', $slug ) ) {
			return 'legal';
		}
		return 'about';
	}
	return 'list';
}

function hudan_page_language(): string {
	return str_replace( '_', '-', get_locale() );
}
