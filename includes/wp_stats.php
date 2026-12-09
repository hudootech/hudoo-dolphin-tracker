<?php
/**
 * 站内统计在 WordPress 这边的对接：数据库回调、把写进待发箱的每条事件再按列写一份到事件表、给后台接口用的入口。
 * 做法和迅睿那边（xunrui-app/Hudan/Adapter/stats.php）相同，只是换了数据库接口。
 *
 * 两条规矩：
 * 1. 事件表这一份写不成，原来的流程（待发箱、询盘档案、表单提交）一点不受影响：所有出错都在这里吞掉，只记一个计数（配置项 hudan_errors 里的 stats）。
 * 2. 询盘是在事务里写待发箱的。事件表这一份等事务提交成功以后再写（hold / release），事务退回就丢掉：免得询盘没建成，事件表里却多出一条。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

/**
 * 告诉 WordPress：插件的表按 utf8mb4 检查。
 *
 * WordPress 执行语句前会按"这张表的编码"检查语句里的字。事件表、访问表里编号那几列是纯英文编码（ascii），别的列是 utf8mb4。
 * 一张表里混着两种编码时，WordPress 把整张表当成只收英文的：语句里只要有中文（按钮文字、中文的广告系列、搜索词），
 * 整条就被它拒掉（"contains invalid data"），到不了数据库。入库时这条事件进不了统计；补历史数据时卡在这一条，后台整个报错。
 * WordPress 不让插件关这个检查，但留了这个入口（pre_get_table_charset）让插件说明一张表的编码。
 * 编号在入库前都校验过格式（只有十六进制数字和连字符），不会把中文写进纯英文的那几列。
 */
function hudan_wp_table_charset( $charset, $table ) {
	global $wpdb;
	return is_string( $table ) && 0 === strpos( strtolower( $table ), strtolower( $wpdb->prefix . 'hudan_' ) ) ? 'utf8mb4' : $charset;
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'pre_get_table_charset', 'hudan_wp_table_charset', 10, 2 );
}

/**
 * 给核心（includes/stats_*.php、settings.php）用的数据库回调，约定见 stats_schema.php 开头。
 *
 * 每条语句都经过 $wpdb->prepare()：核心拼好整条语句交过来，语句里的值都是 esc 回调给的。这里的 esc 不自己转义，
 * 而是给一个记号，把值原样装在记号里（hudan_wp_esc）；执行前把记号按出现的先后换成 %s、%d，表名换成 %i，
 * 值和表名按同样的先后交给 $wpdb->prepare()（hudan_wp_prepare）。值里的百分号由 WordPress 自己处理，原样存下。
 */
function hudan_wp_stats_db(): array {
	global $wpdb;
	// 执行期间不让 WordPress 把出错的语句打到页面或日志里（语句里是事件内容），执行完恢复原样；失败只抛一个带错误号的代号
	$run = function ( callable $fn ) use ( $wpdb ) {
		$prev = $wpdb->suppress_errors( true );
		try {
			$r   = $fn();
			$err = (string) $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $prev );
		}
		// 出错时 $wpdb->query() 给 false，$wpdb->get_results() 却给空数组（看着和"没有数据"一样）：两种都以 last_error 为准
		if ( false === $r || '' !== $err ) {
			throw new RuntimeException( 'stats_db_failed', hudan_wp_errno( $err ) );
		}
		return $r;
	};
	return array(
		'table' => function ( string $name ): string {
			return '`' . hudan_table( $name ) . '`';
		},
		'exec'  => function ( string $sql ) use ( $wpdb, $run ): int {
			return (int) $run( function () use ( $wpdb, $sql ) {
				$p = hudan_wp_prepare( $sql );
				if ( null === $p[0] ) {
					return $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- 没有值也没有表名的固定语句（如 START TRANSACTION）
				}
				return $wpdb->query( $wpdb->prepare( $p[0], $p[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- $p[0] 里的值和表名都已换成占位符，值在 $p[1] 里，见 hudan_wp_prepare
			} );
		},
		'rows'  => function ( string $sql ) use ( $wpdb, $run ): array {
			$r = $run( function () use ( $wpdb, $sql ) {
				$p = hudan_wp_prepare( $sql );
				if ( null === $p[0] ) {
					return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- 没有值也没有表名的固定语句
				}
				return $wpdb->get_results( $wpdb->prepare( $p[0], $p[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- 同上
			} );
			return is_array( $r ) ? $r : array();
		},
		'esc'   => 'hudan_wp_esc',
	);
}

const HUDAN_WP_MARK = "\x1A"; // 记号两头的字符：核心拼的语句里没有这个控制字符，值在记号里是 base64，也不会有

/** 核心要往语句里放一个值时调它：null 给 NULL；整数、真假给 %d 的记号；别的都当文字，给 %s 的记号。 */
function hudan_wp_esc( $v ): string {
	if ( null === $v ) {
		return 'NULL';
	}
	if ( is_bool( $v ) ) {
		$v = $v ? 1 : 0;
	}
	if ( is_int( $v ) ) {
		return HUDAN_WP_MARK . 'd' . $v . HUDAN_WP_MARK;
	}
	return HUDAN_WP_MARK . 's' . base64_encode( (string) $v ) . HUDAN_WP_MARK;
}

/**
 * 把核心拼好的语句拆成 $wpdb->prepare() 的两个参数：array( 带占位符的语句, 值 )。
 * 记号按出现的先后换成 %s、%d；加了反引号的名字（表名，见上面的 table 回调）换成 %i；语句里原有的百分号（如 LIKE 'cfg.%'）写成 %%。
 * 一个占位符都没有的固定语句：array( null, array() )，原样执行。记号坏了抛 stats_db_failed。
 */
function hudan_wp_prepare( string $sql ): array {
	$args = array();
	$bad  = false;
	$tpl  = preg_replace_callback(
		'/\x1A(?:d(-?[0-9]+)|s([A-Za-z0-9+\/=]*))\x1A|`([A-Za-z0-9_$]+)`/',
		function ( array $m ) use ( &$args, &$bad ): string {
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				$args[] = $m[3];
				return '%i';
			}
			if ( '' !== $m[1] ) {
				$args[] = (int) $m[1];
				return '%d';
			}
			$s = base64_decode( $m[2], true );
			$bad = $bad || false === $s;
			$args[] = (string) $s;
			return '%s';
		},
		str_replace( '%', '%%', $sql )
	);
	if ( $bad || ! is_string( $tpl ) || false !== strpos( $tpl, HUDAN_WP_MARK ) ) {
		throw new RuntimeException( 'stats_db_failed' );
	}
	return array() === $args ? array( null, array() ) : array( $tpl, $args );
}

/** 数据库的错误号：$wpdb 只给错误说明，这里只认核心要区分的两种（1146 表不存在、1054 列不存在），别的给 0。 */
function hudan_wp_errno( string $err ): int {
	if ( 1 === preg_match( "/^Table '[^']*' doesn't exist/", $err ) ) {
		return 1146;
	}
	return 0 === strpos( $err, 'Unknown column ' ) ? 1054 : 0;
}

/**
 * 建统计表、设置表（已有就不动）。启用插件和插件版本变化时调用（schema.php 的 hudan_install）。出错不往外抛，返回建成了没有。
 * 新装的站顺带生成站点编号（hudan_config() 在设置模式下第一次被调用时生成）；老装法的站用自己的编号，设置表里不生成。
 * 返回空串 = 建成了；没建成返回数据库给的出错说明（没有说明时给一句英文）。
 */
function hudan_wp_stats_install(): string {
	global $wpdb;
	try {
		hudan_stats_migrate( hudan_wp_stats_db() );
		hudan_config();
		return '';
	} catch ( Throwable $e ) {
		$err = '' !== (string) $wpdb->last_error ? (string) $wpdb->last_error : 'statistics tables were not created';
		hudan_wp_stats_error();
		return $err;
	}
}

/** 定时任务：删掉满 90 天的访客 IP。 */
function hudan_wp_ip_purge(): void {
	hudan_ip_purge( hudan_wp_stats_db(), time() );
}

/** 记一次"事件表这边出了错"。只记次数，不记内容。 */
function hudan_wp_stats_error(): void {
	$errs          = get_option( 'hudan_errors', array() );
	$errs          = is_array( $errs ) ? $errs : array();
	$errs['stats'] = (int) ( $errs['stats'] ?? 0 ) + 1;
	update_option( 'hudan_errors', $errs, false );
}

/** 把一条事件写进事件表。任何出错都吞掉，只记计数。 */
function hudan_wp_stats_put_quiet( array $event, int $created_at ): void {
	try {
		hudan_stats_put( hudan_wp_stats_db(), $event, $created_at );
	} catch ( Throwable $e ) {
		try {
			hudan_wp_stats_error();
		} catch ( Throwable $e2 ) {
			return;
		}
	}
}

/** 事务开始：之后交来的事件先攒着。 */
function hudan_wp_stats_hold(): void {
	$GLOBALS['hudan_stats_held'] = array();
}

/** 事务结束：$write 为 true（提交成功）就把攒着的写进事件表，否则丢掉。 */
function hudan_wp_stats_release( bool $write ): void {
	$held                        = isset( $GLOBALS['hudan_stats_held'] ) && is_array( $GLOBALS['hudan_stats_held'] ) ? $GLOBALS['hudan_stats_held'] : array();
	$GLOBALS['hudan_stats_held'] = null;
	if ( $write ) {
		foreach ( $held as $h ) {
			hudan_wp_stats_put_quiet( $h[0], $h[1] );
		}
	}
}

/** 待发箱新写入一条事件后调用：在事务里就先攒着，不在事务里就马上写。 */
function hudan_wp_stats_offer( array $event, int $created_at ): void {
	if ( isset( $GLOBALS['hudan_stats_held'] ) && is_array( $GLOBALS['hudan_stats_held'] ) ) {
		$GLOBALS['hudan_stats_held'][] = array( $event, $created_at );
		return;
	}
	hudan_wp_stats_put_quiet( $event, $created_at );
}
