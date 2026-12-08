<?php
/**
 * 站点设置：存在设置表 hd_setting 里，键都带前缀 cfg.（和 stats_schema、backfill_after、tidy_after 分开）。
 * 不依赖任何 CMS，WordPress 和迅睿共用这一份。兼容 PHP 7.4。依赖 stats_schema.php（$db 回调数组的约定见那个文件开头）。
 *
 * 新装的站不用配置文件、不用命令行：站点编号第一次用到时自动生成；采集开关、同意方式在后台页面上改。
 * 这里不放任何密钥，也不放联系人。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_SETTING_PREFIX = 'cfg.';

/**
 * 设置的清单：键（不带前缀） => default 默认值、values 允许的值（null = 不限定，看 pattern）、pattern 格式、editable 后台能不能改。
 * 同意方式的默认值是"不显示弹窗；欧洲访客不采，其他地区采"。
 */
function hudan_settings_spec(): array {
	$id = '/^[A-Za-z0-9_-]{1,64}$/';
	return array(
		'collect'       => array( 'default' => 'on', 'values' => array( 'on', 'off' ), 'pattern' => null, 'editable' => true ),
		'consent_ui'    => array( 'default' => 'none', 'values' => array( 'none', 'banner' ), 'pattern' => null, 'editable' => true ),
		'consent_eu'    => array( 'default' => 'deny', 'values' => array( 'grant', 'deny' ), 'pattern' => null, 'editable' => true ),
		'consent_other' => array( 'default' => 'grant', 'values' => array( 'grant', 'deny' ), 'pattern' => null, 'editable' => true ),
		'visitor_ip'    => array( 'default' => 'off', 'values' => array( 'on', 'off' ), 'pattern' => null, 'editable' => true ),
		'tenant_id'     => array( 'default' => 't_local', 'values' => null, 'pattern' => $id, 'editable' => false ),
		'project_id'    => array( 'default' => '', 'values' => null, 'pattern' => $id, 'editable' => false ),
		'site_id'       => array( 'default' => '', 'values' => null, 'pattern' => $id, 'editable' => false ),
		'installed_at'  => array( 'default' => '', 'values' => null, 'pattern' => '/^\d{1,12}$/', 'editable' => false ),
	);
}

/** 一个值合不合这个键的规矩。 */
function hudan_settings_valid( array $rule, $v ): bool {
	if ( ! is_string( $v ) ) {
		return false;
	}
	if ( null !== $rule['values'] ) {
		return in_array( $v, $rule['values'], true );
	}
	return 1 === preg_match( $rule['pattern'], $v );
}

/**
 * 全部设置（9 个键，顺序同清单）。表里没有的、或者表里的值不合规矩的，用默认值。
 * 设置表不存在时抛 RuntimeException（来自 $db 回调）。
 */
function hudan_settings_get( array $db ): array {
	$spec = hudan_settings_spec();
	$rows = call_user_func( $db['rows'], 'SELECT k, v FROM ' . call_user_func( $db['table'], 'hd_setting' ) . " WHERE k LIKE 'cfg.%'" );
	$have = array();
	foreach ( $rows as $r ) {
		$have[ substr( (string) $r['k'], strlen( HUDAN_SETTING_PREFIX ) ) ] = (string) $r['v'];
	}
	$out = array();
	foreach ( $spec as $k => $rule ) {
		$out[ $k ] = isset( $have[ $k ] ) && hudan_settings_valid( $rule, $have[ $k ] ) ? $have[ $k ] : $rule['default'];
	}
	return $out;
}

/**
 * 第一次用到时：生成项目编号、站点编号，记下安装时间。已经有的不动，可以重复调用。返回全部设置。
 * 写入用 INSERT IGNORE，写完再读一遍：两个请求同时第一次用到时，后写的那个读到的是先写进去的编号，两边一致。
 */
function hudan_settings_init( array $db, int $now ): array {
	$s    = hudan_settings_get( $db );
	$make = array();
	if ( '' === $s['project_id'] ) {
		$make['project_id'] = 'p_' . bin2hex( random_bytes( 6 ) );
	}
	if ( '' === $s['site_id'] ) {
		$make['site_id'] = 's_' . bin2hex( random_bytes( 6 ) );
	}
	if ( '' === $s['installed_at'] ) {
		$make['installed_at'] = (string) $now;
	}
	if ( ! $make ) {
		return $s;
	}
	$t = call_user_func( $db['table'], 'hd_setting' );
	foreach ( $make as $k => $v ) {
		call_user_func( $db['exec'], 'INSERT IGNORE INTO ' . $t . ' (k, v) VALUES (' . call_user_func( $db['esc'], HUDAN_SETTING_PREFIX . $k ) . ', ' . call_user_func( $db['esc'], $v ) . ')' );
	}
	if ( isset( $make['site_id'] ) ) {
		// 新装的站（站点编号是这一次才生成的）：渠道由服务器判。升上来的站早就有站点编号，走不到这里，照旧由浏览器判（见 channel_store.php）
		call_user_func( $db['exec'], 'INSERT IGNORE INTO ' . $t . " (k, v) VALUES ('channel_mode', 'server')" );
	}
	return hudan_settings_get( $db );
}

/**
 * 保存后台改的设置。$in 是 键 => 值。只收清单里 editable 的键，值要在允许的范围里。
 * 返回 array( 'saved' => 写进去的键, 'errors' => array( 键 => 'unknown_key'|'not_editable'|'bad_value' ) )。有任何一个错就一条都不写。
 */
function hudan_settings_save( array $db, array $in ): array {
	$spec   = hudan_settings_spec();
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
		hudan_stats_setting_set( $db, HUDAN_SETTING_PREFIX . $k, $v );
		$saved[] = (string) $k;
	}
	return array( 'saved' => $saved, 'errors' => array() );
}
