<?php
/**
 * 站内统计的表和自动升级：不依赖任何 CMS，WordPress 和迅睿共用这一份。兼容 PHP 7.4。
 *
 * 所有 stats_* 函数的第一个参数 $db 是各系统提供的回调数组：
 *   table  callable( string $name ): string   带前缀、加反引号的表名，如 `dr_hd_event`
 *   exec   callable( string $sql ): int       写语句，返回影响的行数；失败抛 RuntimeException( 'stats_db_failed' )
 *   rows   callable( string $sql ): array     读语句，返回关联数组的列表；失败同上
 *   esc    callable( $value ): string         带引号并转义好的字面量；null 返回 NULL；整数原样
 *
 * SQL 只用 MySQL 5.7 和 MariaDB 10.3 都支持的写法（不用窗口函数、WITH、JSON 函数）。
 * 这几张表里不放 IP（访客 IP 另有一张表，见 visitor_ip.php）、不放完整的浏览器标识、不放联系人（连密文也不放）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_STATS_SCHEMA = 4; // 2：加访问小结表 hd_visit（2026-11-29）。3：小结表加媒介、关键词、内容、点击编号四列；加渠道规则、规则改动记录、链接台账三张表（2026-12-01，渠道在服务器上判）。4：加询盘分级表 hd_lead_mark（2026-12-03）

/** 版本 3 给小结表加的四列：这次访问里第一条带渠道的事件上的媒介、关键词、内容、点击编号类型。 */
const HUDAN_VISIT_SRC_COLS = array( 'ch_medium' => 'varchar(255)', 'ch_term' => 'varchar(255)', 'ch_content' => 'varchar(255)', 'click_id' => 'varchar(16)' );

/**
 * 建表语句。$table 把不带前缀的表名换成带前缀、加反引号的表名。前四张是统计用的，接着三张（hd_rule、hd_rule_log、hd_link）是渠道规则和链接台账，最后一张 hd_lead_mark 是询盘分级，各自的说明写在语句前面。
 *
 * hd_event    每条事件一行，常用字段各占一列。
 * hd_session  每次访问一行（只收有 session_id 的事件），由整理任务维护。
 * hd_setting  键值设置。
 * hd_visit    每次访问的小结一行，概览和访问列表读它，不用把事件一条条读出来现算。由整理任务维护。各列的含义：
 *   visitor_id  这次访问第一条事件上的访客编号；没有时是空串。主键以它开头，按主键读就是按访客排好的
 *   skey        访问编号；没有访问编号的事件每条一行，写成 anon:<事件编号>
 *   mixed       1 = 拆不干净（事件的日期、类别、访客编号不全相同，或者跨着"升级以来"的起点，或者页面太多），查询时从事件现算，小结各列不用
 *   day_sh、day_max  最早、最晚一条事件的上海日期
 *   cls         不混的：0 外部真人、1 外部机器、2 自己人、3 自己人里的机器；混的：0
 *   cls_mask    出现过哪几种 cls，按位记（1 << cls）
 *   pre_mask    1 = 有"升级以来"的起点之前的事件，2 = 有起点及以后的；起点还不知道时记 1
 *   first_at … os  和 stats_query.php 给每次访问算的 16 项小计逐项相同（HUDAN_S_*）；flags 的位就是 HUDAN_SF_*
 *   leads       询盘（generate_lead）的条数
 *   paths       JSON 数组：看过的页面的路径，按先后；names  JSON 对象：事件名 => 条数
 */
function hudan_stats_ddl( callable $table ): array {
	return array(
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_event' ) . ' (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  event_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at int unsigned NOT NULL,
  day_sh date NOT NULL,
  name varchar(40) NOT NULL,
  visitor_id char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  session_id char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  path varchar(512) DEFAULT NULL,
  page_type varchar(32) DEFAULT NULL,
  content_group varchar(32) DEFAULT NULL,
  page_lang varchar(32) DEFAULT NULL,
  country char(2) DEFAULT NULL,
  device varchar(32) DEFAULT NULL,
  browser varchar(32) DEFAULT NULL,
  os varchar(32) DEFAULT NULL,
  lang varchar(32) DEFAULT NULL,
  is_internal tinyint NOT NULL DEFAULT 0,
  bot_score tinyint unsigned DEFAULT NULL,
  bot_name varchar(40) DEFAULT NULL,
  bot_reason varchar(160) DEFAULT NULL,
  sig tinyint DEFAULT NULL,
  idle tinyint NOT NULL DEFAULT 0,
  ch varchar(24) DEFAULT NULL,
  ch_ref varchar(255) DEFAULT NULL,
  ch_source varchar(255) DEFAULT NULL,
  ch_medium varchar(255) DEFAULT NULL,
  ch_campaign varchar(255) DEFAULT NULL,
  ch_term varchar(255) DEFAULT NULL,
  ch_content varchar(255) DEFAULT NULL,
  click_id varchar(16) DEFAULT NULL,
  ft_ne_lt tinyint NOT NULL DEFAULT 0,
  top_s int DEFAULT NULL,
  lead_id char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  props mediumtext,
  attr mediumtext,
  PRIMARY KEY (id),
  UNIQUE KEY uq_event (event_id),
  KEY ix_time (created_at, id),
  KEY ix_session (session_id),
  KEY ix_visitor (visitor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_session' ) . ' (
  session_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  visitor_id char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  first_at int unsigned NOT NULL,
  last_at int unsigned NOT NULL,
  n_events int unsigned NOT NULL DEFAULT 0,
  is_first tinyint NOT NULL DEFAULT 1,
  verdict varchar(8) NOT NULL,
  PRIMARY KEY (session_id),
  KEY ix_visitor (visitor_id, first_at),
  KEY ix_verdict (verdict)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_setting' ) . ' (
  k varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  v text NOT NULL,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_visit' ) . ' (
  visitor_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
  skey varchar(41) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mixed tinyint NOT NULL DEFAULT 0,
  day_sh date NOT NULL,
  day_max date NOT NULL,
  cls tinyint NOT NULL DEFAULT 0,
  cls_mask tinyint NOT NULL DEFAULT 0,
  pre_mask tinyint NOT NULL DEFAULT 0,
  first_at int unsigned NOT NULL,
  n int unsigned NOT NULL DEFAULT 0,
  pv int unsigned NOT NULL DEFAULT 0,
  leave_s int unsigned NOT NULL DEFAULT 0,
  flags tinyint unsigned NOT NULL DEFAULT 0,
  leads int unsigned NOT NULL DEFAULT 0,
  entry varchar(512) DEFAULT NULL,
  exit_p varchar(512) DEFAULT NULL,
  ch varchar(24) DEFAULT NULL,
  ch_ref varchar(255) DEFAULT NULL,
  ch_source varchar(255) DEFAULT NULL,
  ch_campaign varchar(255) DEFAULT NULL,
  country char(2) DEFAULT NULL,
  device varchar(32) DEFAULT NULL,
  browser varchar(32) DEFAULT NULL,
  os varchar(32) DEFAULT NULL,
  paths mediumtext,
  names text,
  ch_medium varchar(255) DEFAULT NULL,
  ch_term varchar(255) DEFAULT NULL,
  ch_content varchar(255) DEFAULT NULL,
  click_id varchar(16) DEFAULT NULL,
  PRIMARY KEY (visitor_id, skey),
  UNIQUE KEY uq_skey (skey),
  KEY ix_mixed (mixed, day_sh)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
		// 自己加的渠道规则：来源、媒介、广告系列三个条件（空 = 不限），按 pos 从小到大，先匹配到的算数
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_rule' ) . ' (
  id int unsigned NOT NULL AUTO_INCREMENT,
  pos int unsigned NOT NULL DEFAULT 0,
  source varchar(255) DEFAULT NULL,
  medium varchar(255) DEFAULT NULL,
  campaign varchar(255) DEFAULT NULL,
  ch varchar(24) NOT NULL,
  who varchar(64) NOT NULL DEFAULT \'\',
  created_at int unsigned NOT NULL,
  PRIMARY KEY (id),
  KEY ix_pos (pos)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
		// 每次改规则、切换"渠道由谁判"记一笔：谁、什么时候、改了什么、多少次访问和多少条询盘的渠道因此变了
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_rule_log' ) . ' (
  id int unsigned NOT NULL AUTO_INCREMENT,
  at int unsigned NOT NULL,
  who varchar(64) NOT NULL DEFAULT \'\',
  action varchar(16) NOT NULL,
  detail text,
  changed_sessions int unsigned NOT NULL DEFAULT 0,
  changed_leads int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
		// 链接台账：链接生成器生成过的每条链接。不放任何访客信息
		'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_link' ) . ' (
  id int unsigned NOT NULL AUTO_INCREMENT,
  scene varchar(32) NOT NULL DEFAULT \'\',
  path varchar(512) NOT NULL DEFAULT \'\',
  source varchar(255) NOT NULL DEFAULT \'\',
  medium varchar(255) NOT NULL DEFAULT \'\',
  campaign varchar(255) NOT NULL DEFAULT \'\',
  content varchar(255) NOT NULL DEFAULT \'\',
  term varchar(255) NOT NULL DEFAULT \'\',
  note varchar(255) NOT NULL DEFAULT \'\',
  who varchar(64) NOT NULL DEFAULT \'\',
  created_at int unsigned NOT NULL,
  PRIMARY KEY (id),
  KEY ix_smc (source(64), medium(64), campaign(64))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
			// 询盘分级：每条询盘（generate_lead 事件，按 event_id 对上）现在是哪一级、谁标的、什么时候、一句备注。只留最新一次。
			// 没有行 = 待判断。by：human 人工标的（这一步只有这种），以后 AI 初判写 ai。by 是 SQL 的保留字，语句里要加反引号。不放联系方式
			'CREATE TABLE IF NOT EXISTS ' . $table( 'hd_lead_mark' ) . ' (
  event_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  grade varchar(16) CHARACTER SET ascii NOT NULL,
  `by` varchar(8) CHARACTER SET ascii NOT NULL DEFAULT \'human\',
  note varchar(200) NOT NULL DEFAULT \'\',
  who varchar(64) NOT NULL DEFAULT \'\',
  at int unsigned NOT NULL,
  PRIMARY KEY (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
	);
}

/** 读一个设置。没有这个键时返回 $default。 */
function hudan_stats_setting_get( array $db, string $k, ?string $default = null ): ?string {
	$rows = call_user_func( $db['rows'], 'SELECT v FROM ' . call_user_func( $db['table'], 'hd_setting' ) . ' WHERE k=' . call_user_func( $db['esc'], $k ) );
	return $rows ? (string) $rows[0]['v'] : $default;
}

/** 写一个设置。已有这个键时覆盖。 */
function hudan_stats_setting_set( array $db, string $k, string $v ): void {
	$ev = call_user_func( $db['esc'], $v );
	call_user_func(
		$db['exec'],
		'INSERT INTO ' . call_user_func( $db['table'], 'hd_setting' ) . ' (k, v) VALUES (' . call_user_func( $db['esc'], $k ) . ', ' . $ev . ') ON DUPLICATE KEY UPDATE v=' . $ev
	);
}

const HUDAN_STATS_LOCK_WAIT_S = 5; // 要清空访问小结时，等整理锁最多等几秒

/** 这个站的整理锁叫什么（SQL 表达式）。按库名和表名取，同一台数据库上的别的站互不相干。 */
function hudan_stats_lock_name( array $db ): string {
	return "CONCAT('hudan_tidy_', MD5(CONCAT(DATABASE(), " . call_user_func( $db['esc'], call_user_func( $db['table'], 'hd_event' ) ) . ')))';
}

/**
 * 拿整理锁：整理、补小结、清空小结表，这三件事同一时刻只让一个请求做。$wait_s 是最多等几秒，0 是不等。
 * 返回 false = 别的连接正拿着；true = 拿到了。
 * 数据库不支持这种锁、或者拿锁出错时也返回 true：照以前没有锁的样子做，不能因为这个不整理。
 * 锁跟着数据库连接走，请求结束、连接断开时数据库会自动放开。
 */
function hudan_stats_lock( array $db, int $wait_s = 0 ): bool {
	try {
		$r = call_user_func( $db['rows'], 'SELECT GET_LOCK(' . hudan_stats_lock_name( $db ) . ', ' . max( 0, $wait_s ) . ') AS ok' );
	} catch ( \RuntimeException $e ) {
		return true;
	}
	return ! ( $r && '0' === (string) ( $r[0]['ok'] ?? '' ) );
}

/** 放开整理锁。出错不管。 */
function hudan_stats_unlock( array $db ): void {
	try {
		call_user_func( $db['rows'], 'SELECT RELEASE_LOCK(' . hudan_stats_lock_name( $db ) . ') AS ok' );
	} catch ( \RuntimeException $e ) {
		// 连接断开时数据库自己会放
	}
}

/**
 * 表不存在就建，并把版本号记进设置。可以重复调用。返回当前版本号。
 * 以后改表结构：把 HUDAN_STATS_SCHEMA 加 1，在这里按已记下的版本号补做差的那几步。
 *
 * 记下的版本号不是这一版时（全新的库，或者从旧版升上来，或者回退到旧版又升回来）：访问小结还没有、或者可能不全，
 * 把"小结能不能用"记成不能（visit_ready = 0），补小结的进度清零，由补小结的任务从头补。已经是这一版时这三个键不动。
 * 这时小结表里要是有行（回退到旧版期间没人维护它；或者小结坏了、对不上号以后要重建），都不可信，清空；
 * "小结和事件表对得上号"的记录（visit_sync，见 stats_visit.php）也清掉，整理任务下一次重新数。
 *
 * 清表、清进度要拿着整理锁做（补小结、整理也是拿着这把锁写小结的）。不拿锁的话：别的请求正补到一半，这里把表清了，
 * 它不知道，接着补完、记下"小结可以用了"，前面那些行就一直缺着，后台的数会偏小，而且没有哪一步会发现。
 * 等 HUDAN_STATS_LOCK_WAIT_S 秒还拿不到锁：这一次不清，抛 RuntimeException( 'stats_busy' )，版本号不记，下一次调用再来。
 * 拿到锁以后再看一眼版本号：等的时候别的请求可能已经做完了。
 */
function hudan_stats_migrate( array $db ): int {
	foreach ( hudan_stats_ddl( $db['table'] ) as $sql ) {
		call_user_func( $db['exec'], $sql );
	}
	if ( (string) HUDAN_STATS_SCHEMA !== hudan_stats_setting_get( $db, 'stats_schema' ) ) {
		if ( ! hudan_stats_lock( $db, HUDAN_STATS_LOCK_WAIT_S ) ) {
			throw new \RuntimeException( 'stats_busy' );
		}
		try {
			$had = hudan_stats_setting_get( $db, 'stats_schema' );
			if ( (string) HUDAN_STATS_SCHEMA !== $had ) {
				call_user_func( $db['exec'], 'DELETE FROM ' . call_user_func( $db['table'], 'hd_visit' ) );
				// 版本 3 的四列：从版本 2 升上来的库，小结表是早就建好的，"不存在才建"加不上列。表刚清空，这时加列是一瞬间的事。
				// 已经有这几列的（回退到旧版又升回来）不重复加。
				$have = array_column( call_user_func( $db['rows'], 'SHOW COLUMNS FROM ' . call_user_func( $db['table'], 'hd_visit' ) ), 'Field' );
				$add  = array();
				foreach ( HUDAN_VISIT_SRC_COLS as $col => $type ) {
					if ( ! in_array( $col, $have, true ) ) {
						$add[] = "ADD COLUMN $col $type DEFAULT NULL";
					}
				}
				if ( $add ) {
					call_user_func( $db['exec'], 'ALTER TABLE ' . call_user_func( $db['table'], 'hd_visit' ) . ' ' . implode( ', ', $add ) );
				}
				hudan_stats_setting_set( $db, 'visit_sync', '' );
				hudan_stats_setting_set( $db, 'visit_ready', '0' );
				hudan_stats_setting_set( $db, 'visit_fill_after', '' );
				hudan_stats_setting_set( $db, 'visit_fill_anon', '0' );
				// 渠道已经由服务器判的站，库里却记着别的版本号：它回退到旧版又升回来了。旧版不认"由谁判"，回退期间的事件是按浏览器判的入库的。
				// 安排一次渠道重算把它们改过来（见 channel_store.php 的 hudan_channel_recalc）：把进度里的判法摘要写成空的，重算发现对不上就从头来。
				// 回退前没做完的那一次重算也一样从头来。不记改动记录：判法没有变。全新的库（还没有版本号）、浏览器判的站不用。
				if ( null !== $had && '' !== $had && 'server' === hudan_stats_setting_get( $db, 'channel_mode' ) ) {
					$st = json_decode( (string) hudan_stats_setting_get( $db, 'channel_recalc' ), true );
					hudan_stats_setting_set( $db, 'channel_recalc', (string) json_encode( array( 'sig' => '' ) + ( is_array( $st ) ? $st : array() ) ) );
				}
				hudan_stats_setting_set( $db, 'stats_schema', (string) HUDAN_STATS_SCHEMA ); // 版本号最后记：前面哪一步断了，下次还会再来一遍
			}
		} finally {
			hudan_stats_unlock( $db );
		}
	}
	return HUDAN_STATS_SCHEMA;
}
