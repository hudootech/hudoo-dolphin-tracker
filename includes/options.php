<?php
/**
 * 采集选项：哪些动作要自动记、几样可以改的文字。存在设置表 hd_setting 里，键都带前缀 opt.。
 * 不依赖任何 CMS，WordPress 和迅睿共用这一份。兼容 PHP 7.4。依赖 stats_schema.php、settings.php（借用它判断"值合不合规矩"的函数）。
 *
 * 和站点设置（settings.php，前缀 cfg.）分开存、分开读写：那一份的清单、函数和接口一个字不动。
 * 这里不放任何密钥，也不放联系人。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_OPTION_PREFIX = 'opt.';

/**
 * 采集选项的清单：键（不带前缀） => default 新装的站的默认值、legacy 老装法没写这个键时的值、
 * values 允许的值（null = 不限定，看 pattern）、pattern 格式、editable 后台能不能改。
 *
 * legacy 那一列正好等于 0.4.0 的行为：离开页面、点电话、咨询按钮（按原有的选择器）、开始填表、站内搜索是开着的，其余都没有。
 * 老装法的站只有在配置里写了 options 这个键时才看这张表。
 */
function hudan_options_spec(): array {
	$sw = array( 'on', 'off' );
	$on = function ( string $legacy, bool $editable = true ) use ( $sw ): array {
		return array( 'default' => 'on', 'legacy' => $legacy, 'values' => $sw, 'pattern' => null, 'editable' => $editable );
	};
	$ext   = 'pdf,doc,docx,xls,xlsx,ppt,pptx,zip,rar,dwg,step';
	$words = '咨询,询价,报价,联系我们,获取方案,Get a Quote,Contact Us,Request';
	return array(
		'ev_leave'       => $on( 'on' ),  // 离开页面
		'ev_404'         => $on( 'off' ), // 404 页面标成 not_found
		'ev_outbound'    => $on( 'off' ), // 站外点击
		'ev_download'    => $on( 'off' ), // 文件下载
		'ev_email'       => $on( 'off' ), // 点邮箱
		'ev_phone'       => $on( 'on' ),  // 点电话
		'ev_whatsapp'    => $on( 'off' ), // 点 WhatsApp
		'ev_cta'         => $on( 'on' ),  // 点咨询按钮（模板里标好的、后台里配的规则）
		// 按文字猜咨询按钮：新装的站也默认关。拿官网 10 个页面抽查，认出的 6 种里有 2 种是认错的（标题里带"报价"的文章、文字里带"咨询"的案例卡片）
		'cta_guess'      => array( 'default' => 'off', 'legacy' => 'off', 'values' => $sw, 'pattern' => null, 'editable' => true ),
		'ev_copy'        => $on( 'off' ), // 复制联系方式
		'ev_form_start'  => $on( 'on' ),  // 开始填表
		'ev_search'      => $on( 'on' ),  // 站内搜索
		'gtm_events'     => array( 'default' => 'off', 'legacy' => 'off', 'values' => $sw, 'pattern' => null, 'editable' => true ), // 同时记录 GTM 自定义事件
		'internal_admin' => $on( 'off' ), // 登录后台自动算自己人
		'vid_cookie'     => $on( 'off', false ), // 服务器续写访客 Cookie；后台页面上不显示
		// 算"文件"的扩展名，逗号分隔，最多 40 个
		'download_ext'   => array( 'default' => $ext, 'legacy' => $ext, 'values' => null, 'pattern' => '/^[a-z0-9]{1,8}(,[a-z0-9]{1,8}){0,39}$/D', 'editable' => true ),
		// 咨询按钮的选择器规则：最长 500 个字符，不含尖括号、花括号和控制字符，可以为空
		'cta_selector'   => array( 'default' => '', 'legacy' => '', 'values' => null, 'pattern' => '/^[^<>{}\x00-\x1f\x7f]{0,500}$/Du', 'editable' => true ),
		// 按文字猜用的词，逗号分隔：最长 1000 个字符，不含尖括号和控制字符，至少要有一个词
		'cta_words'      => array( 'default' => $words, 'legacy' => $words, 'values' => null, 'pattern' => '/^(?=.*[^\s,，])[^<>\x00-\x1f\x7f]{1,1000}$/Du', 'editable' => true ),
	);
}

/**
 * 18 个键全给。$given 里合格的值用它；没有的、不合格的，老装法取 legacy，新装的站取 default。不认识的键不理。
 */
function hudan_options_resolve( array $given, bool $legacy ): array {
	$out = array();
	foreach ( hudan_options_spec() as $k => $rule ) {
		$out[ $k ] = array_key_exists( $k, $given ) && hudan_settings_valid( $rule, $given[ $k ] ) ? $given[ $k ] : $rule[ $legacy ? 'legacy' : 'default' ];
	}
	return $out;
}

/**
 * 新装的站的全部采集选项：读设置表里 opt. 开头的键。设置表不存在时抛 RuntimeException（来自 $db 回调）。
 */
function hudan_options_get( array $db ): array {
	$rows = call_user_func( $db['rows'], 'SELECT k, v FROM ' . call_user_func( $db['table'], 'hd_setting' ) . " WHERE k LIKE 'opt.%'" );
	$have = array();
	foreach ( $rows as $r ) {
		$have[ substr( (string) $r['k'], strlen( HUDAN_OPTION_PREFIX ) ) ] = (string) $r['v'];
	}
	return hudan_options_resolve( $have, false );
}

/**
 * 保存后台改的采集选项。$in 是 键 => 值。只收清单里 editable 的键，值要合规矩。
 * 返回形状同 hudan_settings_save()：array( 'saved' => 写进去的键, 'errors' => array( 键 => 'unknown_key'|'not_editable'|'bad_value' ) )。
 * 有任何一个错就一条都不写。
 */
function hudan_options_save( array $db, array $in ): array {
	$spec   = hudan_options_spec();
	$errors = array();
	foreach ( $in as $k => $v ) {
		$k = (string) $k;
		if ( ! isset( $spec[ $k ] ) ) {
			$errors[ $k ] = 'unknown_key';
		} elseif ( ! $spec[ $k ]['editable'] ) {
			$errors[ $k ] = 'not_editable';
		} elseif ( ! hudan_settings_valid( $spec[ $k ], $v ) ) {
			$errors[ $k ] = 'bad_value';
		}
	}
	if ( $errors ) {
		return array( 'saved' => array(), 'errors' => $errors );
	}
	$saved = array();
	foreach ( $in as $k => $v ) {
		hudan_stats_setting_set( $db, HUDAN_OPTION_PREFIX . $k, $v );
		$saved[] = (string) $k;
	}
	return array( 'saved' => $saved, 'errors' => array() );
}

/**
 * 采集选项 → 前台配置里新增的那几个键（$o 是 hudan_options_resolve() 或 hudan_options_get() 的结果）：
 *   auto         13 个布尔值，采集脚本看到它才走新的路
 *   downloadExt  算"文件"的扩展名
 *   ctaWords     按文字猜用的词：去掉首尾空格、空格压成一个、转小写、去重；中文逗号也算分隔
 *   ctaRule      咨询按钮的选择器规则，为空时不给这个键
 *   vidServer    true = 服务器会续写访客 Cookie，脚本看到访客 Cookie 已经有了就不再自己重写；服务器不续写的站不给这个键
 * 只管服务器的两项（登录后台算自己人、续写访客 Cookie）的开关本身不进前台配置。
 */
function hudan_options_client( array $o ): array {
	$map  = array(
		'leave'     => 'ev_leave',
		'notFound'  => 'ev_404',
		'outbound'  => 'ev_outbound',
		'download'  => 'ev_download',
		'email'     => 'ev_email',
		'phone'     => 'ev_phone',
		'whatsapp'  => 'ev_whatsapp',
		'cta'       => 'ev_cta',
		'ctaGuess'  => 'cta_guess',
		'copy'      => 'ev_copy',
		'formStart' => 'ev_form_start',
		'search'    => 'ev_search',
		'gtm'       => 'gtm_events',
	);
	$auto = array();
	foreach ( $map as $js => $k ) {
		$auto[ $js ] = 'on' === $o[ $k ];
	}
	$words = array();
	foreach ( preg_split( '/[,，]/u', (string) $o['cta_words'] ) ?: array() as $w ) {
		$w = trim( (string) preg_replace( '/\s+/u', ' ', $w ) );
		$w = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w ) : strtolower( $w ); // 没装 mbstring 的服务器：英文照样转小写
		if ( '' !== $w && ! in_array( $w, $words, true ) ) {
			$words[] = $w;
		}
	}
	$out = array(
		'auto'        => $auto,
		'downloadExt' => explode( ',', (string) $o['download_ext'] ),
		'ctaWords'    => $words,
	);
	if ( '' !== $o['cta_selector'] ) {
		$out['ctaRule'] = $o['cta_selector'];
	}
	if ( 'on' === $o['vid_cookie'] ) {
		$out['vidServer'] = true;
	}
	return $out;
}
