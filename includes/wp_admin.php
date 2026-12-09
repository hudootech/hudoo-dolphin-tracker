<?php
/**
 * 站内统计在 WordPress 后台的入口：菜单、页面、两个接口、启用后跳到体检。
 *
 *   菜单      站内统计 → 概览（admin.php?page=hudan-stats）、体检与设置（admin.php?page=hudan-manage）
 *   页面      菜单页里放一个占满工作区的 iframe，里面是 assets/backend.html（和迅睿后台用的是同一个文件），
 *             由 admin-ajax.php?action=hudan_panel 输出
 *   数据接口  GET  /wp-json/hudan/v1/stats?q=overview|visits|visit|leads|lead  → includes/stats_api.php
 *   管理接口  GET  /wp-json/hudan/v1/manage?q=health|settings            → includes/manage_api.php
 *             POST /wp-json/hudan/v1/manage?q=settings  正文 {"settings":{…}}
 *   标分级    POST /wp-json/hudan/v1/lead?q=mark&id=<询盘事件编号>  正文 {"grade":…,"note":…} → includes/lead_mark.php
 *   分享      页面 <首页>?hudan_share=1#k=<密钥>（不登录）；数据 GET /wp-json/hudan/v1/share?q=…，请求头 X-Hudan-Share 带密钥 → includes/share.php
 *
 * 谁能进来：
 *   管理  有 manage_options 的账号（管理员）：什么都能看、能改设置。
 *   查看  有 hudan_view 权限的账号：看全部栏目、能标询盘分级，改不了设置。插件建一个只有 read 和 hudan_view 两项权限的角色"站内统计查看"（hudan_viewer），
 *         给客户开账号时选这个角色；管理员也加上 hudan_view。别的角色一概不动，要给编辑之类的角色看，由管理员自己用角色插件加 hudan_view。
 * 别的网站借不了管理员的登录：WordPress 的规矩是用登录 Cookie 调接口必须同时带上令牌（请求头 X-WP-Nonce），不带就按没登录算；
 * 令牌只在后台页面里给出（下面的 hudan_admin_panel），别的网站读不到。
 * 接口的应答里没有联系人、浏览器标识；不让缓存。站点打开了"记录访客 IP"时，访问和询盘的应答里有 IP 和城市，管理、查看两种账号都看得到（visitor_ip.php）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function hudan_admin_can(): bool {
	return current_user_can( 'manage_options' );
}

/** 能不能看统计、标询盘分级：有 hudan_view，或者是管理员（角色还没补上的那一刻管理员也照样能用）。 */
function hudan_view_can(): bool {
	return current_user_can( 'hudan_view' ) || hudan_admin_can();
}

/**
 * 后台显示英文吗：包里带着英文页面（只有公开版带），并且这个账号的语言不是中文。没登录的人（分享页）按站点的语言。
 */
function hudan_wp_english(): bool {
	static $has = null;
	$has = $has ?? ( hudan_wp_has_english() && is_file( __DIR__ . '/i18n-en.php' ) );
	return $has && 0 !== strpos( strtolower( get_user_locale() ), 'zh' );
}

/** 前台的弹窗显示英文吗：看页面的语言，不看是谁在看。 */
function hudan_wp_english_site(): bool {
	return hudan_wp_has_english() && 0 !== strpos( strtolower( get_locale() ), 'zh' );
}

/** 包里带着英文页面吗（只有公开版带；打包后是拆开的 backend-en-body.html 等三个文件，源码里是 backend-en.html）。 */
function hudan_wp_has_english(): bool {
	$a = dirname( __DIR__ ) . '/assets/';
	return is_file( $a . 'backend-en-body.html' ) || is_file( $a . 'backend-en.html' );
}

const HUDAN_ROLES_V = '2'; // 角色的版本：改了角色的权限或名字就加 1，各站下一次请求时自己补。2：角色改叫"海豚探针查看"

/**
 * 建"海豚探针查看"角色（改名以前叫"站内统计查看"）、给管理员加 hudan_view。启用插件时做一次；换文件升级的站（不触发启用）在下一次请求时由 hudan_wp_roles_maybe() 补做。
 * 不把任何账号加进这个角色。
 */
function hudan_wp_roles_ensure(): void {
	$role = get_role( 'hudan_viewer' );
	if ( null === $role ) {
		add_role( 'hudan_viewer', hudan_t( '海豚探针查看' ), array( 'read' => true, 'hudan_view' => true ) );
	} elseif ( hudan_t( '海豚探针查看' ) !== ( wp_roles()->role_names['hudan_viewer'] ?? '' ) ) {
		// 改名以前装的站（角色叫"站内统计查看"）：只换显示的名字，权限原样带过去。账号上记的是角色的代号，里面的账号不受影响
		remove_role( 'hudan_viewer' );
		add_role( 'hudan_viewer', hudan_t( '海豚探针查看' ), $role->capabilities );
	}
	$admin = get_role( 'administrator' );
	if ( null !== $admin && ! $admin->has_cap( 'hudan_view' ) ) {
		$admin->add_cap( 'hudan_view' );
	}
	update_option( 'hudan_roles_v', HUDAN_ROLES_V );
}

/** 每次请求看一眼（选项是自动加载的，不多查库）：角色的版本不对就补做。 */
function hudan_wp_roles_maybe(): void {
	if ( HUDAN_ROLES_V !== get_option( 'hudan_roles_v' ) ) {
		hudan_wp_roles_ensure();
	}
}

/** 删除插件时：删掉这个角色（原来在这个角色里的账号就没有角色了，登录只能看个人资料）、去掉管理员的 hudan_view。统计数据不删。 */
function hudan_wp_roles_remove(): void {
	remove_role( 'hudan_viewer' );
	$admin = get_role( 'administrator' );
	if ( null !== $admin ) {
		$admin->remove_cap( 'hudan_view' );
	}
	delete_option( 'hudan_roles_v' );
	// 插件删掉以后没有人再删到期的 IP：这张表一起删。别的表照旧留着
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', hudan_table( 'hd_visitor_ip' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 删除插件时删掉自己的表
}

/** 记一行错误日志（只有代号和错误号，没有语句原文和请求内容，见 stats_api.php 的 hudan_stats_error_line）。 */
function hudan_wp_log( string $line ): void {
	error_log( 'hudan: ' . $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

// ---------- 菜单和页面 ----------

function hudan_admin_menu(): void {
	// "概览"的门槛：有 hudan_view 的看得到；管理员即使角色还没补上 hudan_view 也看得到
	$view = hudan_admin_can() ? 'manage_options' : 'hudan_view';
	$GLOBALS['hudan_admin_hooks'] = array_filter(
		array(
			add_menu_page( hudan_t( '海豚探针' ), hudan_t( '海豚探针' ), $view, 'hudan-stats', 'hudan_admin_page', 'dashicons-chart-area', 81 ),
			add_submenu_page( 'hudan-stats', hudan_t( '概览' ), hudan_t( '概览' ), $view, 'hudan-stats', 'hudan_admin_page' ),
			add_submenu_page( 'hudan-stats', hudan_t( '体检与设置' ), hudan_t( '体检与设置' ), 'manage_options', 'hudan-manage', 'hudan_admin_page' ),
		)
	);
}

/** 菜单页的样式（assets/admin.css）：只在插件自己的两个菜单页加载，别的后台页面不受影响。 */
function hudan_admin_enqueue( $hook ): void {
	if ( in_array( $hook, (array) ( $GLOBALS['hudan_admin_hooks'] ?? array() ), true ) ) {
		wp_enqueue_style( 'hudan-admin', plugins_url( 'assets/admin.css', __DIR__ ), array(), HUDAN_VERSION );
		add_filter(
			'admin_body_class',
			function ( $c ) {
				return $c . ' hudan-admin-page';
			}
		);
	}
}

/** 菜单页：一个占满工作区的 iframe。页面本身不引用任何外面的资源。 */
function hudan_admin_page(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只用来决定先显示哪一栏
	$view = isset( $_GET['page'] ) && 'hudan-manage' === $_GET['page'] ? 'manage' : 'overview';
	$src  = add_query_arg( array( 'action' => 'hudan_panel', 'view' => $view ), admin_url( 'admin-ajax.php' ) );
	echo '<iframe class="hudan-frame" id="hudan-frame" title="' . esc_attr( hudan_t( '海豚探针' ) ) . '" src="' . esc_url( $src ) . '"></iframe>';
}

/**
 * iframe 里的页面（hudan_wp_page_out 输出）。页面的配置告诉它接口在哪、先显示哪一栏、调接口用的令牌。
 * 查看账号拿到的配置里没有管理接口：页面上就没有"体检与设置"这一栏，也没有加规则、存链接、切换由谁判这些按钮。
 */
function hudan_admin_panel(): void {
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Frame-Options: SAMEORIGIN' );
	if ( ! hudan_view_can() ) {
		status_header( 403 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( hudan_t( '请先登录网站后台' ) );
		exit;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只用来决定先显示哪一栏
	$view    = isset( $_GET['view'] ) && 'manage' === $_GET['view'] && hudan_admin_can() ? 'manage' : 'overview';
	$backend = array( 'api' => rest_url( 'hudan/v1/stats' ) );
	if ( hudan_admin_can() ) {
		$backend['manage'] = rest_url( 'hudan/v1/manage' );
	}
	$backend += array(
		'lead'  => rest_url( 'hudan/v1/lead' ),
		'view'  => $view,
		'nonce' => wp_create_nonce( 'wp_rest' ),
	);
	hudan_wp_page_out( $backend, false );
	exit;
}

// ---------- 接口 ----------

function hudan_register_admin_rest(): void {
	register_rest_route( 'hudan/v1', '/stats', array( 'methods' => 'GET', 'callback' => 'hudan_rest_stats', 'permission_callback' => 'hudan_view_can' ) );
	register_rest_route( 'hudan/v1', '/manage', array( 'methods' => array( 'GET', 'POST' ), 'callback' => 'hudan_rest_manage', 'permission_callback' => 'hudan_admin_can' ) );
	register_rest_route( 'hudan/v1', '/lead', array( 'methods' => 'POST', 'callback' => 'hudan_rest_lead', 'permission_callback' => 'hudan_view_can' ) );
	// 分享的数据接口谁都能调：凭密钥，密钥不对就 403（见 share.php）
	register_rest_route( 'hudan/v1', '/share', array( 'methods' => 'GET', 'callback' => 'hudan_rest_share', 'permission_callback' => '__return_true' ) );
}

function hudan_rest_share( WP_REST_Request $req ) {
	$key = $req->get_header( 'x_hudan_share' );
	$res = hudan_share_api( hudan_wp_stats_db(), (array) $req->get_query_params(), is_string( $key ) ? $key : null, time(), 'hudan_wp_log' );
	$r   = new WP_REST_Response( $res['body'], $res['status'] );
	foreach ( HUDAN_SHARE_HEADERS as $k => $v ) {
		$r->header( $k, $v );
	}
	return $r;
}

/**
 * 分享页：<首页>?hudan_share=1。谁都能打开；不带密钥的页面什么数据都拿不到。输出后台那一个页面文件，配置里只有分享的数据接口，
 * 赶在主题和别的插件输出任何东西之前结束（不加采集脚本、不进主题模板）。
 */
function hudan_share_page(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只认一个开关，不改任何东西
	if ( ! isset( $_GET['hudan_share'] ) || is_admin() ) {
		return;
	}
	nocache_headers();
	foreach ( HUDAN_SHARE_HEADERS as $k => $v ) {
		header( $k . ': ' . $v );
	}
	header( 'X-Frame-Options: SAMEORIGIN' );
	status_header( 200 );
	hudan_wp_page_out( array( 'api' => rest_url( 'hudan/v1/share' ), 'share' => true ), true );
	exit;
}

/**
 * 输出后台页面（菜单页里那个框架里的页面、分享页）：一个完整的网页，样式和脚本用 WordPress 的 wp_print_styles / wp_print_scripts 输出，
 * 页面要的配置（接口地址、令牌等，$backend）用 wp_add_inline_script 放在脚本前面，脚本里读 window.HD_BACKEND。$share：分享页（不让搜索引擎收、不带来源网址）。
 *
 * 页面的原稿是 assets/backend.html（迅睿后台直接用这一个文件）。打包时（tools/build_wp.py、tools/build_wporg.py）用下面的 hudan_wp_split_page
 * 把它拆成 backend.css、backend.js、backend-body.html 三个文件（英文页是 backend-en.*）：样式、脚本按文件加载，浏览器能缓存，第二次打开不用再下载。
 * 三个文件不全时（直接用源码目录的开发环境），从 backend.html 里拆出来，样式、脚本用 wp_add_inline_style / wp_add_inline_script 放进页面。
 */
function hudan_wp_page_out( array $backend, bool $share ): void {
	$dir  = dirname( __DIR__ ) . '/assets/';
	$base = hudan_wp_english() ? 'backend-en' : 'backend';
	$body = null;
	if ( is_file( $dir . $base . '.css' ) && is_file( $dir . $base . '.js' ) && is_file( $dir . $base . '-body.html' ) ) {
		wp_register_style( 'hudan-backend', plugins_url( 'assets/' . $base . '.css', __DIR__ ), array(), HUDAN_VERSION );
		wp_register_script( 'hudan-backend', plugins_url( 'assets/' . $base . '.js', __DIR__ ), array(), HUDAN_VERSION, true );
		$body = file_get_contents( $dir . $base . '-body.html' );
	} elseif ( is_file( $dir . $base . '.html' ) ) {
		$parts = hudan_wp_split_page( (string) file_get_contents( $dir . $base . '.html' ) );
		if ( null !== $parts ) {
			wp_register_style( 'hudan-backend', false, array(), HUDAN_VERSION );
			wp_add_inline_style( 'hudan-backend', $parts['css'] );
			wp_register_script( 'hudan-backend', false, array(), HUDAN_VERSION, true );
			wp_add_inline_script( 'hudan-backend', $parts['js'] );
			$body = $parts['body'];
		}
	}
	if ( ! is_string( $body ) || '' === $body ) {
		status_header( 500 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( hudan_t( '页面暂时打不开' ) );
		return;
	}
	wp_add_inline_script( 'hudan-backend', 'window.HD_BACKEND=' . wp_json_encode( $backend, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ) . ';', 'before' );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html lang="' . esc_attr( hudan_wp_english() ? 'en' : 'zh-CN' ) . '"><head><meta charset="utf-8">'
		. '<meta name="viewport" content="width=device-width, initial-scale=1">'
		. ( $share ? '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">' : '<meta name="robots" content="noindex">' ) . '<title>' . esc_html( hudan_t( '海豚探针' ) ) . '</title>';
	wp_print_styles( 'hudan-backend' );
	echo "</head>\n<body>\n" . $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 插件自带的页面主体（静态文件），里面没有任何外来的内容
	wp_print_scripts( 'hudan-backend' );
	echo "</body>\n</html>\n";
}

/**
 * 把后台页面的原稿拆成三份：<head> 里各段 <style> 的内容（接在一起）、<body> 里各段 <script> 的内容（按先后接在一起）、
 * <body> 里去掉脚本以后剩下的主体。原稿的样子不对（没有 head、body，或者主体后面除了脚本还有别的）返回 null。
 * 打包脚本也用它生成那三个文件（tools/split_page.php），两边拆法一致。
 */
function hudan_wp_split_page( string $html ): ?array {
	$h = stripos( $html, '</head>' );
	$b = stripos( $html, '<body>' );
	$e = strripos( $html, '</body>' );
	if ( false === $h || false === $b || false === $e || $b < $h || $e < $b ) {
		return null;
	}
	$head = substr( $html, 0, $h );
	$main = substr( $html, $b + 6, $e - $b - 6 );
	if ( ! preg_match_all( '#<style>(.*?)</style>#s', $head, $css ) || ! preg_match_all( '#<script>(.*?)</script>#s', $main, $js, PREG_OFFSET_CAPTURE ) ) {
		return null;
	}
	$first = $js[0][0][1];
	$tail  = (string) preg_replace( '#<script>.*?</script>#s', '', substr( $main, $first ) );
	if ( '' !== trim( $tail ) || false !== stripos( substr( $main, 0, $first ), '<script' ) ) {
		return null; // 脚本中间、后面还夹着页面内容：拆开会改变先后，不拆
	}
	return array(
		'css'  => implode( "\n", $css[1] ),
		'js'   => implode( "\n;\n", array_column( $js[1], 0 ) ),
		'body' => rtrim( substr( $main, 0, $first ) ) . "\n",
	);
}

function hudan_rest_reply( array $res ): WP_REST_Response {
	$r = new WP_REST_Response( $res['body'], $res['status'] );
	$r->header( 'Cache-Control', 'no-store' );
	$r->header( 'X-Content-Type-Options', 'nosniff' );
	return $r;
}

function hudan_rest_stats( WP_REST_Request $req ) {
	return hudan_rest_reply( hudan_stats_api( hudan_wp_stats_db(), (array) $req->get_query_params(), true, time(), 'hudan_wp_log', 'hudan_wp_record_url' ) );
}

/** 标询盘分级。谁标的记后台账号的显示名（像邮箱、电话时只记编号，见 hudan_manage_who）。用登录 Cookie 调要带令牌，别的网站借不了登录（见文件开头）。 */
function hudan_rest_lead( WP_REST_Request $req ) {
	$body = $req->get_json_params();
	$site = array( 'who' => (string) wp_get_current_user()->display_name, 'who_id' => (int) get_current_user_id() );
	return hudan_rest_reply( hudan_lead_api( hudan_wp_stats_db(), (string) $req->get_method(), (array) $req->get_query_params(), is_array( $body ) ? $body : array(), true, $site, time(), 'hudan_wp_log' ) );
}

/**
 * 询盘页上"去网站后台看联系方式"的链接。只认 Jetpack 联系表单的询盘（表单编号 jetpack: 开头，表单记录编号就是 Jetpack 那条回复的编号，见 jetpack.php）。
 * 用 Jetpack 自己给的网址，不自己拼：Jetpack 7.25 起有 Dashboard::get_single_response_admin_url()（直接打开这一条）；更老的有 get_forms_admin_url()；
 * 都没有（Jetpack 没装、没开）就给回复列表页。依据：博客上 Jetpack 16.5 和本机 Jetpack 16.4 的源码。
 * 别的表单、编号写法不对：null（页面上就不显示这个链接）。
 */
function hudan_wp_record_url( string $form_id, string $submission_id ): ?string {
	if ( 0 !== strpos( $form_id, 'jetpack:' ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/', $submission_id ) ) {
		return null;
	}
	$dash = 'Automattic\Jetpack\Forms\Dashboard\Dashboard';
	try {
		if ( class_exists( $dash ) && method_exists( $dash, 'get_single_response_admin_url' ) ) {
			$u = call_user_func( array( $dash, 'get_single_response_admin_url' ), (int) $submission_id );
		} elseif ( class_exists( $dash ) && method_exists( $dash, 'get_forms_admin_url' ) ) {
			$u = call_user_func( array( $dash, 'get_forms_admin_url' ), 'response', (int) $submission_id );
		} else {
			$u = admin_url( 'edit.php?post_type=feedback' );
		}
	} catch ( \Throwable $e ) {
		$u = admin_url( 'edit.php?post_type=feedback' );
	}
	return is_string( $u ) && '' !== $u ? $u : null;
}

function hudan_rest_manage( WP_REST_Request $req ) {
	$body = $req->get_json_params();
	return hudan_rest_reply( hudan_manage_api( hudan_wp_stats_db(), (string) $req->get_method(), (array) $req->get_query_params(), is_array( $body ) ? $body : array(), true, hudan_wp_site(), time(), 'hudan_wp_log' ) );
}

/**
 * 给体检用的站点信息（形状见 includes/health.php）。
 * 表单：能自动对接 Jetpack 联系表单、Contact Form 7、WPForms（后两个看插件自己的版本常量在不在）。Jetpack 的是 Jetpack 的一个模块，开没开用 Jetpack::is_module_active() 判断
 * （Jetpack 16.4 class.jetpack.php:2629；表单的类是自动加载的，模块没开时 class_exists 也可能是真，不能拿它判断）。
 * 页头里有没有采集脚本：看首页里有没有采集脚本的那份配置。
 */
function hudan_wp_site(): array {
	$c   = hudan_config();
	$jet = class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'contact-form' );
	$opt = hudan_wp_options();
	$forms = array_keys( array_filter( array(
		hudan_t( 'Jetpack 联系表单' ) => $jet,
		'Contact Form 7'   => defined( 'WPCF7_VERSION' ),
		'WPForms'          => defined( 'WPFORMS_VERSION' ),
	) ) );
	return array(
		'source'        => 'file' === ( $c['source'] ?? '' ) ? 'file' : 'settings',
		'forms'         => $forms,
		'forms_hint'    => hudan_t( '没有认出表单插件。目前能自动对接的是 Jetpack 联系表单、Contact Form 7、WPForms' ),
		'front'         => home_url( '/' ),
		'endpoint'      => rest_url( 'hudan/v1/collect' ),
		'markers'       => array( 'window.HUDAN_CFG=', 'hudan-track.js' ),
		// "登录后台自动算自己人"开着，并且这次请求的浏览器确实被认成了后台的人（和收集接口用的是同一个判断）
		'internal_auto' => null !== $opt && 'on' === $opt['internal_admin'] && hudan_wp_is_staff_browser(),
		// 后台账号的显示名和编号：改渠道规则、存链接时记下谁做的（显示名像邮箱、电话时只记编号，见 hudan_manage_who）
		'who'           => function_exists( 'wp_get_current_user' ) ? (string) wp_get_current_user()->display_name : '',
		'who_id'        => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		// 本站的网址：链接生成器生成链接用
		'origin'        => home_url( '/' ),
		// 分享页的地址（后面接 #k=密钥）
		'share_url'     => add_query_arg( 'hudan_share', '1', home_url( '/' ) ),
	);
}

// ---------- 启用后跳到体检 ----------

/** 启用插件时记一笔：下一次打开后台页面时跳到"体检与设置"。 */
/**
 * 表没建成（schema.php 的 hudan_install 记下了"几点以后再试"）：每个后台页面顶部给管理员一条提示，写明数据库的出错说明，带一个"重试"按钮。
 * 不提示的话，插件看着启用了，实际什么都不记。
 */
function hudan_install_notice(): void {
	if ( ! hudan_admin_can() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只决定显示哪句话
	if ( isset( $_GET['hudan_install'] ) && 'ok' === $_GET['hudan_install'] && HUDAN_DB_VERSION === get_option( 'hudan_db_version' ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( hudan_t( '海豚探针的数据表已经建好，开始记录。' ) ) . '</p></div>';
		return;
	}
	if ( 0 !== strpos( (string) get_option( 'hudan_db_version' ), HUDAN_DB_VERSION . ':retry:' ) ) {
		return;
	}
	$err = (string) get_option( 'hudan_install_error', '' );
	$url = wp_nonce_url( admin_url( 'admin-post.php?action=hudan_retry_install' ), 'hudan_retry_install' );
	echo '<div class="notice notice-error"><p><strong>' . esc_html( hudan_t( '海豚探针没能建好数据表，现在不记录访问和询盘。' ) ) . '</strong></p>';
	if ( '' !== $err ) {
		echo '<p>' . esc_html( hudan_t( '数据库的回复：' ) ) . ' <code>' . esc_html( $err ) . '</code></p>';
	}
	echo '<p>' . esc_html( hudan_t( '常见原因是网站的数据库账号没有建表的权限。请网站管理员或主机商处理后，点下面的按钮再试一次。' ) ) . '</p>';
	echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( hudan_t( '重试' ) ) . '</a></p></div>';
}

/** "重试"按钮：再建一次表，回到原来的页面。建成了显示一条"已经建好"，没建成上面的提示照旧在。 */
function hudan_retry_install(): void {
	if ( ! hudan_admin_can() ) {
		wp_die( esc_html( hudan_t( '没有权限' ) ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'hudan_retry_install' );
	hudan_install();
	$back = wp_get_referer();
	$ok   = HUDAN_DB_VERSION === get_option( 'hudan_db_version' );
	wp_safe_redirect( add_query_arg( 'hudan_install', $ok ? 'ok' : 'failed', $back ? $back : admin_url() ) );
	exit;
}

function hudan_admin_on_activate(): void {
	update_option( 'hudan_go_health', '1', false );
}

/**
 * 启用后第一次打开后台页面：跳到"体检与设置"，只跳这一次。
 * 一次启用好几个插件时（网址里有 activate-multi）不跳；后台的异步请求、定时任务里不跳。
 */
function hudan_admin_maybe_go_health(): void {
	if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ! get_option( 'hudan_go_health' ) ) {
		return;
	}
	if ( ! hudan_admin_can() ) {
		return; // 先打开后台的不是管理员：标记留着，等管理员来了再跳
	}
	delete_option( 'hudan_go_health' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只读一个标记
	if ( isset( $_GET['activate-multi'] ) ) {
		return;
	}
	wp_safe_redirect( admin_url( 'admin.php?page=hudan-manage' ) );
	exit;
}
