<?php
/**
 * 只有公开版有的部分：给"设置 → 隐私"的隐私政策指南提供一段现成的说明。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'admin_init',
	function () {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = hudan_wp_english_site()
			? array(
				'We keep our own analytics of visits to this site. For each visit we record the pages viewed, clicks on contact buttons, where the visit came from (referring site, campaign tags and ad click IDs), the country, device type, browser, operating system and language. A random visitor number is stored in a first-party cookie so that repeat visits can be recognised.',
				'When you submit a form, the analytics record that a form was submitted and where the visit came from. They do not record what you typed into the form.',
				'The analytics are stored in this site\'s own database and are not sent to any other company.',
				'If "Record visitor IP" is turned on, add: We also record the IP address and city of visits. They are deleted automatically after 90 days.',
			)
			: array(
				'本站用自有统计记录访问情况：看了哪些页面、点了哪些联系按钮、从哪里来（来源网站、广告系列标记、广告点击编号）、国家、设备类型、浏览器、操作系统和语言。浏览器里会存一个随机的访客编号（本站 Cookie），用来认出再次来访。',
				'你提交表单时，统计只记"提交了一张表单"和这次访问的来源，不记你填写的内容。',
				'统计数据存在本站自己的数据库里，不发给别的公司。',
				'如果打开了"记录访客 IP"，请加上：我们还会记录访问的 IP 地址和所在城市，满 90 天自动删除。',
			);
		wp_add_privacy_policy_content( hudan_t( '海豚探针' ), wp_kses_post( '<p>' . implode( '</p><p>', $text ) . '</p>' ) );
	}
);
