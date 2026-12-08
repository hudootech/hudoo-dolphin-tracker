<?php
/**
 * 前台加载采集脚本。页面缓存只嵌入站点静态配置，访客信息在浏览器运行时读取。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function hudan_enqueue(): void {
	if ( ! hudan_config_ready() || is_admin() || is_preview() || is_customize_preview() ) {
		return;
	}
	$c = hudan_config();
	wp_enqueue_script( 'hudan-track', plugins_url( 'assets/track.js', __DIR__ . '/../hudoo-dolphin-tracker.php' ), array(), HUDAN_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
	$search_results = null;
	if ( is_search() ) {
		global $wp_query;
		$search_results = (int) $wp_query->found_posts;
	}
	// 不用 wp_localize_script：它会把 null / 数字都转成字符串。
	$cfg = array(
		'endpoint'        => rest_url( 'hudan/v1/collect' ),
			'pageType'        => hudan_page_type(),
			'contentGroup'    => $c['content_group'],
			'lang'            => hudan_page_language(),
			'ctaSelector'     => $c['cta_selector'],
			'wechatSelector'  => $c['wechat_selector'],
			'searchResults'   => $search_results,
			'euDefault'       => $c['consent_eu_default'],
			'otherDefault'    => $c['consent_other_default'],
			'privacyUrl'      => esc_url_raw( (string) get_privacy_policy_url() ),
			'postId'          => (int) get_queried_object_id(),
			'ctxField'        => HUDAN_CTX_FIELD,
	);
	if ( 'settings' === ( $c['source'] ?? '' ) ) {
		// 新装的站：同意方式取后台的设置（none = 不显示弹窗，按地区取上面两个默认值）；可以用 ?hd_internal=1 把这台设备标成自己人。
		// 老装法的站不加这两项，前台配置和以前一字不差。
		$cfg['consentUi']     = 'banner' === ( $c['consent_ui'] ?? '' ) ? 'banner' : 'none';
		$cfg['internalParam'] = 'hd_internal';
	}
	if ( hudan_wp_english_site() ) {
		$cfg['ui'] = 'en'; // 同意弹窗用英文
	}
	if ( 'on' === $c['visitor_ip'] ) {
		$cfg['ip'] = 1; // 记录访客 IP：弹窗文字跟着变，采集脚本判断这位访客能不能存
	}
	// 采集选项：有才加。老装法没写 options 的站，前台配置和 0.4.0 一字不差
	if ( isset( $c['options'] ) && is_array( $c['options'] ) ) {
		$cfg += hudan_options_client( $c['options'] );
		if ( is_404() && 'on' === $c['options']['ev_404'] ) {
			$cfg['pageType'] = 'not_found'; // 这一页是 404：打开页面照记，页面类型标成 not_found
		}
	}
	wp_add_inline_script( 'hudan-track', 'window.HUDAN_CFG=' . wp_json_encode( $cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . ';', 'before' );
}
