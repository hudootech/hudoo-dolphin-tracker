<?php
/**
 * 访客 IP 和城市：不依赖任何 CMS，WordPress 和迅睿共用这一份。兼容 PHP 7.4。$db 的约定见 stats_schema.php 开头。
 *
 * 
 *   - IP 只存在网站自己的数据库里，单独一张表 hd_visitor_ip，满 90 天自动删。不进待发箱、事件表，不导出。
 *   - 只有登录后台的人能看，分享链接看不到。城市和 IP 放在一起，同一个规矩。
 *   - 不同意统计的访客不存；欧洲时区的访客没点同意也不存；以前看着"不保存 IP"点过同意的，重新问过才存。
 *     这三条只有浏览器知道，由采集脚本判断（track.js 的 ipOk），可以存时在请求里带 ip: 1。没带（包括旧脚本）就不存。
 *
 * 站点的开关 visitor_ip 默认关着：关着时不存、表也不建，弹窗文字和以前一样。网站的隐私政策写明记录 IP 以后再打开。
 * 表在第一次要存时才建，不算进统计表的版本号：升级、回退都不用动别的表。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HUDAN_IP_KEEP_S = 7776000; // 90 天

// Cloudflare 公布的号段（https://www.cloudflare.com/ips/，2026-12-08 取）。请求从这里来，才信它带的 CF-Connecting-IP
const HUDAN_CF_RANGES = array( '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32' );

/** 统一 IP 的写法；套在 IPv6 里的 IPv4 还原成 IPv4。不是 IP 返回 null。 */
function hudan_ip_norm( $ip ): ?string {
	if ( ! is_string( $ip ) || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return null;
	}
	$b = inet_pton( $ip );
	if ( 16 === strlen( $b ) && 0 === strpos( $b, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
		$b = substr( $b, 12 );
	}
	return inet_ntop( $b );
}

/** 公网地址。100.64.0.0/10 是运营商和云平台内部用的，不算。 */
function hudan_ip_is_public( string $ip ): bool {
	return 1 !== preg_match( '/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

function hudan_ip_is_cf( string $ip ): bool {
	$b = inet_pton( $ip );
	foreach ( HUDAN_CF_RANGES as $r ) {
		list( $net, $bits ) = explode( '/', $r );
		$n    = inet_pton( $net );
		$full = intdiv( (int) $bits, 8 );
		$mask = 0xff << ( 8 - (int) $bits % 8 ) & 0xff;
		if ( strlen( $n ) === strlen( $b ) && 0 === strncmp( $n, $b, $full ) && ( ord( $n[ $full ] ) & $mask ) === ( ord( $b[ $full ] ) & $mask ) ) {
			return true;
		}
	}
	return false;
}

/**
 * 访客的 IP。$server 是 $_SERVER。平时就是 REMOTE_ADDR（WordPress.com 会先把它改成访客的）。
 * 请求是 Cloudflare 或本机、内网的代理转来的，才看 CF-Connecting-IP；直连的访客自己写的不信。拿不准返回 null。
 */
function hudan_visitor_ip( array $server ): ?string {
	$ip = hudan_ip_norm( $server['REMOTE_ADDR'] ?? null );
	if ( null === $ip ) {
		return null;
	}
	if ( ! hudan_ip_is_public( $ip ) || hudan_ip_is_cf( $ip ) ) {
		$ip = hudan_ip_norm( $server['HTTP_CF_CONNECTING_IP'] ?? null );
	}
	return null !== $ip && hudan_ip_is_public( $ip ) ? $ip : null;
}

/** 平台在边缘算好的城市名（WordPress.com 的 GEOIP_CITY，Cloudflare 打开"访客位置"以后的 CF-IPCity）。没有、或不像地名时返回 null。 */
function hudan_visitor_city( array $server ): ?string {
	foreach ( array( 'GEOIP_CITY', 'HTTP_CF_IPCITY' ) as $k ) {
		$v = isset( $server[ $k ] ) && is_string( $server[ $k ] ) ? trim( $server[ $k ] ) : '';
		if ( 1 === preg_match( "/^(?=.*\\p{L})[\\p{L}\\p{M}\\p{N} .,'’()\\/-]{1,64}$/uD", $v ) ) {
			return $v;
		}
	}
	return null;
}

/** 那张表在不在。 */
function hudan_ip_table_exists( array $db ): bool {
	$name = trim( call_user_func( $db['table'], 'hd_visitor_ip' ), '`' );
	return (bool) call_user_func( $db['rows'], 'SELECT 1 AS ok FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . call_user_func( $db['esc'], $name ) );
}

/** 给这一批事件的每次访问记一行（第一次记下的为准），顺手删到期的。出错抛 RuntimeException，由收集流程吞掉。 */
function hudan_ip_record( array $db, array $events, array $server, int $now ): void {
	$ip   = hudan_visitor_ip( $server );
	$sids = array();
	foreach ( $events as $e ) {
		if ( true === ( $e['consent_analytics'] ?? null ) && hudan_is_uuid( $e['session_id'] ?? null ) ) {
			$sids[ $e['session_id'] ] = true;
		}
	}
	if ( null === $ip || ! $sids ) {
		return;
	}
	$t = call_user_func( $db['table'], 'hd_visitor_ip' );
	if ( ! hudan_ip_table_exists( $db ) ) {
		call_user_func( $db['exec'], 'CREATE TABLE IF NOT EXISTS ' . $t . ' (
  session_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ip varchar(45) CHARACTER SET ascii NOT NULL,
  city varchar(64) DEFAULT NULL,
  at int unsigned NOT NULL,
  PRIMARY KEY (session_id),
  KEY ix_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	}
	$tail = ', ' . call_user_func( $db['esc'], $ip ) . ', ' . call_user_func( $db['esc'], hudan_visitor_city( $server ) ) . ', ' . $now . ')';
	$rows = array();
	foreach ( array_keys( $sids ) as $sid ) {
		$rows[] = '(' . call_user_func( $db['esc'], (string) $sid ) . $tail;
	}
	call_user_func( $db['exec'], 'INSERT IGNORE INTO ' . $t . ' (session_id, ip, city, at) VALUES ' . implode( ', ', $rows ) );
	hudan_ip_purge( $db, $now );
}

/** 删掉满 90 天的。没有那张表、出错都不管（下一次再删；读的时候也不给到期的）。 */
function hudan_ip_purge( array $db, int $now ): void {
	try {
		if ( hudan_ip_table_exists( $db ) ) {
			call_user_func( $db['exec'], 'DELETE FROM ' . call_user_func( $db['table'], 'hd_visitor_ip' ) . ' WHERE at <= ' . ( $now - HUDAN_IP_KEEP_S ) );
		}
	} catch ( \Throwable $e ) {
		return;
	}
}

/**
 * 给后台的四种应答（visits、visit、leads、lead）加上 ip、city。$id 是 q=visit 的访问编号。没存的不加这两项。
 * 只有 hudan_stats_api() 在登录的人要这四种时调；分享链接要不到这四种（share.php）。出错就不加，页面照常出。
 */
function hudan_ip_attach( array $db, string $what, array $data, string $id, int $now ): array {
	try {
		if ( ! in_array( $what, array( 'visits', 'visit', 'leads', 'lead' ), true ) || ! hudan_ip_table_exists( $db ) ) {
			return $data;
		}
		$list = isset( $data['rows'] );
		$rows = $list ? $data['rows'] : array( 'visit' === $what ? array( 'id' => $id ) : $data );
		if ( ! $rows ) {
			return $data;
		}
		$in   = hudan_stats_in( $db, array_column( $rows, 'id' ) );
		$ip   = call_user_func( $db['table'], 'hd_visitor_ip' );
		$live = ' AND p.at > ' . ( $now - HUDAN_IP_KEEP_S );
		$sql  = 0 === strpos( $what, 'visit' ) ? 'SELECT p.session_id AS id, p.ip, p.city FROM ' . $ip . ' p WHERE p.session_id IN ' . $in . $live
			: 'SELECT e.event_id AS id, p.ip, p.city FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' e JOIN ' . $ip . ' p ON p.session_id = e.session_id WHERE e.event_id IN ' . $in . $live;
		$got  = array_column( call_user_func( $db['rows'], $sql ), null, 'id' );
		foreach ( $rows as $i => $r ) {
			if ( isset( $got[ $r['id'] ] ) ) {
				$add = array( 'ip' => (string) $got[ $r['id'] ]['ip'], 'city' => $got[ $r['id'] ]['city'] );
				if ( $list ) {
					$data['rows'][ $i ] += $add;
				} else {
					$data += $add;
				}
			}
		}
	} catch ( \RuntimeException $e ) {
		return $data;
	}
	return $data;
}
