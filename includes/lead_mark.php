<?php
/**
 * 共用核心：询盘分级（hd_lead_mark）。不依赖任何 CMS，WordPress 和迅睿共用这一份。兼容 PHP 7.4。
 * 依赖 util.php（hudan_looks_like_contact）、validate.php（Hudan_Invalid）；hudan_lead_api 另外用到 stats_api.php（建表、记错误）和 manage_api.php（hudan_manage_who）。
 *
 * 分级：待判断 → UQL（无效）/ AQL → MQL → SQL → 成交。管理、查看两种账号都能标任何一级，可以跳级、降级。
 * 这一步全部人工标，by 一律存 human；以后 AI 初判写 ai，不从请求里收。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_LEAD_GRADES   = array( 'pending', 'uql', 'aql', 'mql', 'sql', 'won' ); // 页面上：待判断、UQL（无效）、AQL、MQL、SQL、成交
const HUDAN_LEAD_NOTE_MAX = 200; // 备注最多几个字
const HUDAN_LEAD_DATE     = '/(?<!\d)(?:19|20)\d{2}[-\/.]\d{1,2}[-\/.]\d{1,2}(?!\d)/'; // 备注里的日期（2026-12-03、2026/12/3、2026.12.03）

/**
 * 查一遍、收拾好一次标注。$body 的键：grade（必填，六级之一）、note（可选）。别的键不看（包括 by）。
 * 返回 array( 'grade' => …, 'by' => 'human', 'note' => 去掉首尾空白、连着的空白并成一个的备注 )。
 * 不合格抛 Hudan_Invalid：grade / invalid_enum；note / invalid_string 不是文字，too_long 超过 200 个字，looks_like_contact 里面有像邮箱、电话的一段。
 * 备注里的日期不算像电话：先把日期去掉再判断（链接台账、规则不这样做，因为采集脚本会把 UTM 里的日期换掉）。
 */
function hudan_lead_mark_check( array $body ): array {
	$grade = $body['grade'] ?? null;
	if ( ! is_string( $grade ) || ! in_array( $grade, HUDAN_LEAD_GRADES, true ) ) {
		throw new Hudan_Invalid( 'grade', 'invalid_enum' );
	}
	$note = $body['note'] ?? '';
	if ( ! is_string( $note ) ) {
		throw new Hudan_Invalid( 'note', 'invalid_string' );
	}
	$note = trim( (string) preg_replace( '/\s+/u', ' ', $note ) );
	if ( mb_strlen( $note ) > HUDAN_LEAD_NOTE_MAX ) {
		throw new Hudan_Invalid( 'note', 'too_long' );
	}
	// 判断之前先把全角的字母、数字、符号、空格换成半角（中文输入法在全角状态下打的 １３８…、＠ 也要认出来）。存的还是原文
	$probe = function_exists( 'mb_convert_kana' ) ? mb_convert_kana( $note, 'as', 'UTF-8' ) : $note;
	if ( hudan_looks_like_contact( (string) preg_replace( HUDAN_LEAD_DATE, ' ', $probe ) ) ) {
		throw new Hudan_Invalid( 'note', 'looks_like_contact' );
	}
	return array( 'grade' => $grade, 'by' => 'human', 'note' => $note );
}

/**
 * 存一次标注（已经查过的 $mark，见 hudan_lead_mark_check），覆盖这条询盘原来的标注。$event_id 要是事件表里的一条询盘（调用的地方查过）。
 * 返回存下的样子：grade、by、note、who、at。
 */
function hudan_lead_mark_save( array $db, string $event_id, array $mark, string $who, int $now ): array {
	$e   = $db['esc'];
	$row = array( 'grade' => $mark['grade'], 'by' => $mark['by'], 'note' => $mark['note'], 'who' => $who, 'at' => $now );
	call_user_func(
		$db['exec'],
		'INSERT INTO ' . call_user_func( $db['table'], 'hd_lead_mark' ) . ' (event_id, grade, `by`, note, who, at) VALUES ('
		. call_user_func( $e, $event_id ) . ', ' . call_user_func( $e, $row['grade'] ) . ', ' . call_user_func( $e, $row['by'] ) . ', ' . call_user_func( $e, $row['note'] ) . ', ' . call_user_func( $e, $who ) . ', ' . $now
		. ') ON DUPLICATE KEY UPDATE grade = VALUES(grade), `by` = VALUES(`by`), note = VALUES(note), who = VALUES(who), at = VALUES(at)'
	);
	return $row;
}

/**
 * 标分级的接口。和"体检与设置"的接口分开：管理、查看两种账号都能用，只认 $can_view。
 * $site 只用 who、who_id（谁标的，见 hudan_manage_who）。$log 同 hudan_stats_api。
 *   没权限                         403 forbidden（什么都不做）
 *   POST q=mark&id=<询盘事件编号>  正文 { "grade": 六级之一, "note": 备注（可选） }
 *                                  存成功 200 ok、now、mark（grade、by、note、who、at）；正文不合格 422 invalid + errors（哪一项 => 代号）；
 *                                  没有这条询盘（或者这条事件不是询盘）404 not_found
 *   其他                           400 bad_query
 *   数据库出错                     500 server_error
 * 各系统的入口要另外把好两道关：只理页面自己的脚本发来的请求；确认请求是从本站发出来的（同"体检与设置"的写接口）。
 */
function hudan_lead_api( array $db, string $method, array $q, array $body, bool $can_view, array $site, int $now, ?callable $log = null ): array {
	if ( ! $can_view ) {
		return array( 'status' => 403, 'body' => array( 'code' => 'forbidden' ) );
	}
	if ( 'POST' !== $method || 'mark' !== ( $q['q'] ?? null ) ) {
		return array( 'status' => 400, 'body' => array( 'code' => 'bad_query' ) );
	}
	try {
		$mark = hudan_lead_mark_check( $body );
	} catch ( Hudan_Invalid $e ) {
		return array( 'status' => 422, 'body' => array( 'code' => 'invalid', 'errors' => array( $e->field => $e->getMessage() ) ) );
	}
	$id = $q['id'] ?? null;
	try {
		hudan_stats_ready( $db );
		$found = is_string( $id ) && hudan_is_uuid( $id ) && call_user_func(
			$db['rows'],
			'SELECT 1 AS x FROM ' . call_user_func( $db['table'], 'hd_event' ) . ' WHERE event_id = ' . call_user_func( $db['esc'], $id ) . " AND name = 'generate_lead' LIMIT 1"
		);
		if ( ! $found ) {
			return array( 'status' => 404, 'body' => array( 'code' => 'not_found' ) );
		}
		$saved = hudan_lead_mark_save( $db, $id, $mark, hudan_manage_who( $site ), $now );
	} catch ( \Throwable $e ) {
		if ( null !== $log ) {
			try {
				call_user_func( $log, hudan_stats_error_line( 'lead_mark', $e ) );
			} catch ( \Throwable $e2 ) {
				// 日志记不了也不能让接口出错
			}
		}
		return array( 'status' => 500, 'body' => array( 'code' => 'server_error' ) );
	}
	return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now, 'mark' => $saved ) );
}
