<?php
/**
 * Plugin Name: Hudoo Dolphin Tracker
 * Description: See which channel, ad or page each form inquiry came from. Self-hosted: all data stays in your own WordPress database.
 * Version: 1.0.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Hudoo-Tech
 * Author URI: https://www.hudoo-tech.com/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: hudoo-dolphin-tracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 互旦科技自己用的版本（hudan-tracking）已经启用：两份是同一套代码，不能同时加载，这一份让开
if ( defined( 'HUDAN_VERSION' ) || in_array( 'hudan-tracking/hudan-tracking.php', (array) get_option( 'active_plugins', array() ), true ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-warning"><p>Hudoo Dolphin Tracker is not running, because another copy of it (hudan-tracking) is active. Deactivate that copy first.</p></div>';
		}
	);
	return;
}

const HUDAN_VERSION        = '1.0.1';
const HUDAN_SCHEMA_VERSION = 1; // 数据协议的版本
const HUDAN_SPEC_VERSION   = 5; // 事件标准的版本
const HUDAN_DB_VERSION     = 'pub2'; // 2：加站内统计的三张表（事件、访问、设置）。已经装着的站替换文件后会自动补建
// 生成编号用的固定命名空间，不能改
const HUDAN_NS_LEAD  = '971964c5-4c76-470f-b2a2-397b0d452d36';
const HUDAN_NS_EVENT = '9fd1fd12-10a7-4165-b4db-c7679142cf60';

require_once __DIR__ . '/includes/util.php';
// 站内统计的共用核心（和迅睿插件用的是同一份）
require_once __DIR__ . '/includes/stats_schema.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/options.php';
require_once __DIR__ . '/includes/stats_store.php';
require_once __DIR__ . '/includes/stats_tidy.php';
require_once __DIR__ . '/includes/stats_query.php';
require_once __DIR__ . '/includes/stats_visit.php';
require_once __DIR__ . '/includes/stats_api.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/internal_report.php';
require_once __DIR__ . '/includes/channel.php';
require_once __DIR__ . '/includes/channel_store.php';
require_once __DIR__ . '/includes/manage_api.php';
require_once __DIR__ . '/includes/lead_mark.php';
require_once __DIR__ . '/includes/leads_query.php';
require_once __DIR__ . '/includes/events_query.php';
require_once __DIR__ . '/includes/share.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/wp_stats.php';
require_once __DIR__ . '/includes/validate.php';
require_once __DIR__ . '/includes/outbox.php';
require_once __DIR__ . '/includes/collect.php';
require_once __DIR__ . '/includes/lead.php';
require_once __DIR__ . '/includes/jetpack.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/frontend.php';
require_once __DIR__ . '/includes/wp_admin.php';
require_once __DIR__ . '/includes/public.php';

register_activation_hook( __FILE__, 'hudan_install' );
add_action( 'plugins_loaded', 'hudan_maybe_upgrade' );
add_action( 'rest_api_init', 'hudan_register_rest' );
// 站内统计的后台：菜单、页面、两个接口、启用后跳到体检（includes/wp_admin.php）
register_activation_hook( __FILE__, 'hudan_admin_on_activate' );
// 两种账号：启用时建"站内统计查看"角色；换文件升级的站下一次请求时补；删除插件时删掉角色（includes/wp_admin.php）
register_activation_hook( __FILE__, 'hudan_wp_roles_ensure' );
add_action( 'init', 'hudan_wp_roles_maybe' );
register_uninstall_hook( __FILE__, 'hudan_wp_roles_remove' );
add_action( 'rest_api_init', 'hudan_register_admin_rest' );
add_action( 'admin_menu', 'hudan_admin_menu' );
add_action( 'admin_enqueue_scripts', 'hudan_admin_enqueue' );
add_action( 'admin_init', 'hudan_admin_maybe_go_health' );
add_action( 'admin_notices', 'hudan_install_notice' ); // 表没建成时的提示和"重试"按钮（includes/wp_admin.php）
add_action( 'admin_post_hudan_retry_install', 'hudan_retry_install' );
add_action( 'wp_ajax_hudan_panel', 'hudan_admin_panel' );
add_action( 'template_redirect', 'hudan_share_page', 0 ); // 分享页（includes/wp_admin.php）
add_action( 'wp_enqueue_scripts', 'hudan_enqueue' );
add_action( 'grunion_after_feedback_post_inserted', 'hudan_jetpack_after_feedback', 10, 4 );
add_action( 'wpcf7_submit', 'hudan_cf7_submit', 10, 2 );
add_action( 'wpforms_process_complete', 'hudan_wpforms_complete', 10, 3 );

// 定时发送：托管站由平台调度 WP-Cron；hold 模式只计数不外发。
add_filter( 'cron_schedules', function ( $s ) {
	$s['hudan_5min'] = array( 'interval' => 300, 'display' => 'Dolphin Tracker: every 5 minutes' );
	return $s;
} );
add_action( 'hudan_outbox_flush', 'hudan_outbox_flush' );
add_action( 'hudan_outbox_flush', 'hudan_wp_ip_purge' ); // 满 90 天的访客 IP：没人来、没人打开后台也照删
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'hudan_outbox_flush' ) ) {
		wp_schedule_event( time() + 60, 'hudan_5min', 'hudan_outbox_flush' );
	}
} );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'hudan_outbox_flush' );
} );
