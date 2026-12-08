<?php
/**
 * 站内统计后台页面用的数据接口。不依赖任何 CMS：有没有权限由各系统判断好了传进来，这里只认 $can_view。兼容 PHP 7.4。
 * 依赖 stats_schema.php、stats_store.php、stats_tidy.php、stats_query.php、stats_visit.php、sources_query.php（这个文件自己引）。
 *
 * 每次调用先把数据收拾到最新：表没建就建；从待发箱补写一批；整理一批访问；旧数据的访问小结还没补完就补一批；
 * 渠道的判法改过、历史数据还没重算完就重算一会儿（channel_store.php）。所以不依赖定时任务。
 * 因为会顺手写库，各系统的入口只应该理自己页面的脚本发来的请求（见迅睿的 Controllers/Admin/Home.php）。
 * 一次补不完时应答里 catching_up 为 true，页面过一会儿再要一次就行。渠道还在重算时应答里多一项 recalculating: true（平时没有这一项）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/sources_query.php'; // "来源与广告参数"栏目的查询
require_once __DIR__ . '/visitor_ip.php';    // 访客 IP 和城市

const HUDAN_API_BATCH = 2000; // 一次调用最多补写多少条事件、整理多少次访问；补小结一批也是这么多行
const HUDAN_API_SKIP  = 5;    // 补写时遇到"这一批全都已经在事件表里了"，一次调用里最多接着往后看几批
const HUDAN_API_FILL_S = 2.0; // 一次调用里补访问小结最多补多少秒（一批一批补，过了这个时间就留给下一次调用）
const HUDAN_API_RECALC_S = 0.5; // 一次调用里重算渠道最多做多少秒。定 1 秒时，50 万条事件的站上（MySQL 5.7）重算期间读一次概览最长 2.2 秒，超过了 2 秒的门槛

/**
 * 统计表没建、或者版本不是这一版时，建表（升级）；已经是这一版就什么都不做——平时每次调用只多一条很轻的查询，不用每次执行三条建表语句。
 */
function hudan_stats_ready( array $db ): void {
	try {
		if ( (string) HUDAN_STATS_SCHEMA === hudan_stats_setting_get( $db, 'stats_schema' ) ) {
			return;
		}
	} catch ( \RuntimeException $e ) {
		// 设置表还没有：下面建
	}
	hudan_stats_migrate( $db );
}

/**
 * 出错时记进日志的那一行：哪一步、异常的类名、我们自己的代号（如 stats_db_failed）、数据库的错误号（如 1146 表不存在、1054 列不存在）。
 * 异常的说明只有在它是我们自己的代号（只有小写字母和下划线）时才记：别的说明里可能带着语句或数据，不记。
 * 不是数据库的错时，记出错的文件名和行号（不带目录）。
 */
function hudan_stats_error_line( string $step, \Throwable $e ): string {
	$line = 'stats_api_failed step=' . $step . ' ' . get_class( $e );
	if ( 1 === preg_match( '/^[a-z_]{1,40}$/', $e->getMessage() ) ) {
		$line .= ' ' . $e->getMessage();
	}
	if ( (int) $e->getCode() > 0 ) {
		$line .= ' #' . (int) $e->getCode();
	}
	if ( ! $e instanceof \RuntimeException ) {
		$line .= ' @' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
	return $line;
}

/**
 * $q 是网址参数（都当文字看，不是文字的当作没给）：
 *   q=overview  概览（who、range、from、to、f_*），data 里多一个 online（当前在线）
 *   q=visits    访问列表（同上，加 limit、offset；或者用 after_start、after_id 从上一批最后一行后面接着取）
 *   q=visit     单次访问（id）
 *   q=sources   "来源与广告参数"栏目（tab、who、range、from、to）。tab 是 channel、source、campaign、utm、click、pending 之一，见 sources_query.php
 *   q=links     链接台账（who、range、from、to 只影响每条链接的访问数、询盘数），见 links.php；data 里多两项：mode（现在由谁判）、scenes（场景表）
 *   q=rules     渠道规则：现在由谁判、自己加的规则、默认规则、最近的改动记录，见 channel_store.php 的 hudan_channel_rules_view()
 *   q=leads     询盘列表（who、range、from、to、grade，加 limit、offset），见 leads_query.php 的 hudan_q_leads()
 *   q=lead      一条询盘的详情（id 是询盘事件的编号），见 hudan_q_lead()；找不到 404 not_found
 *   q=events    事件与转化（who、range、from、to），见 events_query.php 的 hudan_q_events()
 *   q=board     概览右栏：分级条数、上期对比、待确认 MQL 清单（参数同概览），见 leads_query.php 的 hudan_q_board()
 * 返回 array( 'status' => HTTP 状态码, 'body' => 要输出成 JSON 的数组 )：
 *   没权限 403 forbidden（什么都不做）；q 不认识 400 bad_query；访问找不到 404 not_found；数据库出错 500 server_error（不带错误原文）；
 *   成功 200：ok、now、catching_up、data；渠道还在重算时多一项 recalculating: true。
 *
 * $work 为 false 时只查询：不补写、不整理、不补小结、不重算渠道（分享链接用，见 share.php：不登录的人反复打开不能拖慢网站）。
 *
 * $record_url 是各系统给的"去网站后台看这条询盘"的网址函数（表单编号, 表单记录编号）=> 网址或 null，只有 q=leads、q=lead、q=board 用；不给就没有这个链接。
 *
 * $log 是各系统给的记日志的回调（收一行文字）。出错回 500 时调一次，告诉它错在哪一步、什么错，方便在服务器上查原因；
 * 这一行里没有语句原文、没有请求内容，见 hudan_stats_error_line()。
 */
function hudan_stats_api( array $db, array $q, bool $can_view, int $now, ?callable $log = null, ?callable $record_url = null, bool $work = true ): array {
	if ( ! $can_view ) {
		return array( 'status' => 403, 'body' => array( 'code' => 'forbidden' ) );
	}
	$in = array();
	foreach ( $q as $k => $v ) {
		if ( is_string( $k ) && is_string( $v ) ) {
			$in[ $k ] = $v;
		}
	}
	$what = $in['q'] ?? '';
	if ( ! in_array( $what, array( 'overview', 'visits', 'visit', 'sources', 'links', 'rules', 'leads', 'lead', 'events', 'board' ), true ) || ( 'sources' === $what && ! isset( HUDAN_SOURCES_COLS[ $in['tab'] ?? '' ] ) ) ) {
		return array( 'status' => 400, 'body' => array( 'code' => 'bad_query' ) );
	}
	$step = 'ready'; // 走到哪一步了：ready 建表、backfill 补写、tidy 整理、fill 补小结、recalc 重算渠道、query 查询
	$redo = false;   // 渠道是不是还在重算
	$filled = array( 'more' => false );
	$tidied = array( 'more' => false );
	$fill   = array( 'more' => false );
	try {
		hudan_stats_ready( $db );
		if ( $work ) {
			$step   = 'backfill';
			// 平时新事件到来时已经多写过一份，待发箱里的新行只是"核对一遍、发现都在"：这种批次很快，接着往后看，
			// 免得很久没打开后台时白白报几次"正在整理历史数据"。真有东西要补写的批次（历史数据），一次调用只做一批。
			$tries = 0;
			do {
				$filled = hudan_stats_backfill( $db, HUDAN_API_BATCH );
				$tries++;
			} while ( $filled['more'] && 0 === $filled['stored'] && $tries < HUDAN_API_SKIP );
			$step   = 'tidy';
			$tidied = hudan_stats_tidy( $db, $now, HUDAN_API_BATCH );
			$step   = 'fill';
			// 整理完了才补小结。没补完时查询走从事件现算的老办法，数字一样，只是慢，所以一次调用里多补几批（最多 HUDAN_API_FILL_S 秒）。
			$until = microtime( true ) + HUDAN_API_FILL_S;
			do {
				$fill = hudan_visit_fill( $db, $tidied['more'] ? 0 : HUDAN_API_BATCH );
			} while ( $fill['more'] && $fill['visits'] > 0 && microtime( true ) < $until );
			// 渠道的判法改过：历史数据接着重算一会儿。这一步出错只记一行日志，页面照常出（重算停在原地，下一次调用再试）
			try {
				$redo = ! hudan_channel_recalc( $db, $now, HUDAN_API_RECALC_S )['done'];
			} catch ( \Throwable $e ) {
				$redo = true;
				if ( null !== $log ) {
					try {
						call_user_func( $log, hudan_stats_error_line( 'recalc', $e ) );
					} catch ( \Throwable $e2 ) {
						// 日志记不了也不能让接口出错
					}
				}
			}
		}
		$step   = 'query';
		if ( 'overview' === $what ) {
			$data           = hudan_q_overview( $db, $in );
			$data['online'] = hudan_q_online( $db, hudan_q_who( $in['who'] ?? null ), $now );
		} elseif ( 'visits' === $what ) {
			$after = null;
			if ( isset( $in['after_start'], $in['after_id'] ) && 1 === preg_match( '/^\d{1,12}$/', $in['after_start'] ) && hudan_is_uuid( $in['after_id'] ) ) {
				$after = array( (int) $in['after_start'], $in['after_id'] );
			}
			$data = hudan_q_visits( $db, $in, isset( $in['limit'] ) ? (int) $in['limit'] : 20, isset( $in['offset'] ) ? (int) $in['offset'] : 0, $after );
		} elseif ( 'sources' === $what ) {
			$data = hudan_sources_tab( $db, $in );
		} elseif ( 'links' === $what ) {
			$data = hudan_link_list( $db, $in ) + array( 'mode' => hudan_channel_mode( $db ), 'scenes' => hudan_link_scenes() );
		} elseif ( 'rules' === $what ) {
			$data = hudan_channel_rules_view( $db );
		} elseif ( 'leads' === $what ) {
			$data = hudan_q_leads( $db, $in, isset( $in['limit'] ) ? (int) $in['limit'] : 50, isset( $in['offset'] ) ? (int) $in['offset'] : 0, $record_url );
		} elseif ( 'board' === $what ) {
			$data = hudan_q_board( $db, $in, $now, $record_url );
		} elseif ( 'events' === $what ) {
			$data = hudan_q_events( $db, $in );
		} elseif ( 'lead' === $what ) {
			$data = hudan_q_lead( $db, $in['id'] ?? '', $record_url );
			if ( null === $data ) {
				return array( 'status' => 404, 'body' => array( 'code' => 'not_found' ) );
			}
		} else {
			$data = hudan_q_visit( $db, $in['id'] ?? '' );
			if ( null === $data ) {
				return array( 'status' => 404, 'body' => array( 'code' => 'not_found' ) );
			}
		}
		hudan_ip_purge( $db, $now );
		$data = hudan_ip_attach( $db, $what, $data, $in['id'] ?? '', $now );
		if ( null !== $log && ! hudan_visit_usable( $db ) ) {
			// 小结用不了的两种要留线索的情况，各记一行，页面照常出：
			//   stats_visit_broken  写不进去、读不出来（表被删了、坏了），版本号已经清掉，下一次调用会重建表；
			//   stats_visit_stale   和事件表对不上（有人直接动过事件表），下一次调用会全部从头整理。
			$why = (string) HUDAN_STATS_SCHEMA !== hudan_stats_setting_get( $db, 'stats_schema' ) ? 'stats_visit_broken' : ( '1' === hudan_stats_setting_get( $db, 'visit_resync' ) ? 'stats_visit_stale' : '' );
			if ( '' !== $why ) {
				try {
					call_user_func( $log, $why );
				} catch ( \Throwable $e2 ) {
					// 日志记不了也不能让接口出错
				}
			}
		}
	} catch ( \Throwable $e ) {
		if ( null !== $log ) {
			try {
				call_user_func( $log, hudan_stats_error_line( $step, $e ) );
			} catch ( \Throwable $e2 ) {
				// 日志记不了也不能让接口再出错
			}
		}
		return array( 'status' => 500, 'body' => array( 'code' => 'server_error' ) );
	}
	$body = array( 'ok' => true, 'now' => $now, 'catching_up' => $filled['more'] || $tidied['more'] || $fill['more'], 'data' => $data );
	if ( $redo ) {
		$body['recalculating'] = true;
	}
	return array( 'status' => 200, 'body' => $body );
}
