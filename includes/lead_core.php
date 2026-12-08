<?php
/**
 * 询盘建档里的纯函数：不依赖任何 CMS，WordPress 和迅睿共用这一份，单元测试直接加载。
 * - 源键 (project_id, form_id, source_submission_id)；lead_id / event_id 由 UUIDv5 固定生成。
 * - 首次持久化的快照为准：已建档的直接返回原档案，绝不用当前 Cookie 或重新加密重组。
 * - 联系人只以密文进入事件；明文不进待发箱。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_CTX_FIELD = 'hd_ctx';

/** 解析表单隐藏字段里的来源快照。不合格就当作"没有快照"（按拒绝追踪处理），询盘照常入账。 */
function hudan_parse_ctx( ?string $raw ): array {
	$deny = array( 'consent_analytics' => false, 'consent_ads' => false, 'visitor_id' => null, 'session_id' => null, 'device_type' => null, 'attribution' => array(), 'form_location' => null, 'is_internal' => false, 'ctx_status' => 'missing' );
	if ( null === $raw || '' === $raw ) {
		return $deny;
	}
	if ( strlen( $raw ) > 16384 ) {
		return array( 'ctx_status' => 'invalid' ) + $deny;
	}
	try {
		$c = json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
		if ( ! is_array( $c ) || ! is_bool( $c['consent_analytics'] ?? null ) || ! is_bool( $c['consent_ads'] ?? null ) ) {
			throw new Hudan_Invalid( 'ctx', 'invalid' );
		}
		$internal = hudan_v_internal( $c ); // 自己人标记与是否同意追踪无关，拒绝追踪的快照也可以带
		if ( ! $c['consent_analytics'] ) {
			return array( 'consent_ads' => false, 'is_internal' => $internal, 'ctx_status' => 'denied' ) + $deny;
		}
		if ( ! hudan_is_uuid( $c['visitor_id'] ?? null ) || ! hudan_is_uuid( $c['session_id'] ?? null ) ) {
			throw new Hudan_Invalid( 'ctx', 'invalid' );
		}
		$device = $c['device_type'] ?? null;
		if ( null !== $device ) {
			$device = hudan_v_enum( $device, 'device_type', array( 'desktop', 'mobile', 'tablet' ) );
		}
		$loc    = isset( $c['form_location'] ) ? hudan_v_text( $c['form_location'], 'form_location', 128 ) : null;
		$client = hudan_v_client( $c );
		return array(
			'consent_analytics' => true,
			'consent_ads'       => $c['consent_ads'],
			'visitor_id'        => $c['visitor_id'],
			'session_id'        => $c['session_id'],
			'device_type'       => $device,
			'attribution'       => hudan_v_attribution( $c['attribution'] ?? array(), $c['consent_ads'] ),
			'form_location'     => $loc,
			'client'            => $client,
			'is_internal'       => $internal,
			'ctx_status'        => 'ok',
		);
	} catch ( JsonException | Hudan_Invalid $e ) {
		return array( 'ctx_status' => 'invalid' ) + $deny;
	}
}

/** 由首次触点时间算到询盘为止的天数（上海日历日）。 */
function hudan_days_between( string $from, string $to ): ?int {
	try {
		$tz = new DateTimeZone( 'Asia/Shanghai' );
		$a  = ( new DateTimeImmutable( $from ) )->setTimezone( $tz )->setTime( 0, 0 );
		$b  = ( new DateTimeImmutable( $to ) )->setTimezone( $tz )->setTime( 0, 0 );
		return max( 0, (int) $a->diff( $b )->format( '%r%a' ) );
	} catch ( Exception $e ) {
		return null;
	}
}

/**
 * 从一行扁平的表单数据里按映射取联系人（只用于加密，不落明文）。纯函数。
 * $map = [联系人字段 => 表单字段名]，如 ['name' => 'title', 'phone' => 'phone', 'email' => 'email']。
 * 空值丢掉，所以"只有电话没有邮箱"的询盘得到的就是只含电话的联系人。映射之外的字段一概不读。
 */
function hudan_contact_from_map( array $row, array $map ): array {
	$out = array();
	foreach ( $map as $key => $field ) {
		$v = $row[ $field ] ?? null;
		if ( ! is_scalar( $v ) ) {
			continue;
		}
		$v = trim( (string) $v );
		if ( '' !== $v ) {
			$out[ $key ] = $v;
		}
	}
	return $out;
}

/**
 * 组装 generate_lead 事件（纯函数）。
 * $a: tenant_id, project_id, site_id, form_id, source_submission_id, submitted_at(ts), page(array), ctx(array),
 *     contact(array 明文，只用于加密), key_id, public_key, is_spam(bool)
 *     on_seal_error(可选回调)：加密失败时不给它就照旧抛出；给了就把异常交给它（只用来记日志），
 *     询盘照常组装但不带联系人密文——任何情况下都不会把明文放进事件。
 */
function hudan_build_lead_event( array $a ): array {
	$name     = hudan_jcs_string_array( array( $a['tenant_id'], $a['project_id'], $a['site_id'], $a['form_id'], $a['source_submission_id'] ) );
	$lead_id  = hudan_uuid5( HUDAN_NS_LEAD, $name );
	$event_id = hudan_uuid5( HUDAN_NS_EVENT, $name );
	$time     = hudan_now_shanghai( $a['submitted_at'] );
	$ctx      = $a['ctx'];
	$attr     = $ctx['attribution'];
	if ( $ctx['consent_analytics'] ) {
		$attr['touch_count'] = isset( $attr['touch_path'] ) ? count( $attr['touch_path'] ) : ( isset( $attr['ft_time'] ) ? 1 : 0 );
		if ( isset( $attr['ft_time'] ) ) {
			$d = hudan_days_between( $attr['ft_time'], $time );
			if ( null !== $d ) {
				$attr['days_to_lead'] = $d;
			}
		}
	}
	$bot_reason = array_values( $a['geo']['bot_reason'] ?? array() );
	if ( ! empty( $a['is_spam'] ) ) {
		$bot_reason[] = 'spam_filter';
	}
	$props = array(
		'lead_id'       => $lead_id,
		'form_id'       => $a['form_id'],
		'form_location' => $ctx['form_location'],
		'method'        => 'form',
		'inquiry_type'  => 'form',
	);
	if ( $a['public_key'] && $a['key_id'] && $a['contact'] ) {
		try {
			$props['contact_envelope'] = array(
				'key_id'     => $a['key_id'],
				// 密文里封装租户、项目、站点和线索编号，接收端解封后核对身份。
				'ciphertext' => hudan_seal(
					array(
						'tenant_id'  => $a['tenant_id'],
						'project_id' => $a['project_id'],
						'site_id'    => $a['site_id'],
						'lead_id'    => $lead_id,
						'contact'    => $a['contact'],
					),
					$a['public_key']
				),
			);
		} catch ( Throwable $e ) {
			if ( empty( $a['on_seal_error'] ) ) {
				throw $e;
			}
			unset( $props['contact_envelope'] );
			call_user_func( $a['on_seal_error'], $e );
		}
	}
	return array(
		'event_id'          => $event_id,
		'event_name'        => 'generate_lead',
		'event_time'        => $time,
		'source_system'     => 'cms_form',
		'producer_version'  => HUDAN_VERSION,
		'schema_version'    => HUDAN_SCHEMA_VERSION,
		'spec_version'      => HUDAN_SPEC_VERSION,
		'visitor_id'        => $ctx['consent_analytics'] ? $ctx['visitor_id'] : null,
		'session_id'        => $ctx['consent_analytics'] ? $ctx['session_id'] : null,
		'ga_client_id'      => null,
		'device_type'       => $ctx['device_type'],
		'browser'           => $ctx['client']['browser'] ?? null,
		'os'                => $ctx['client']['os'] ?? null,
		'visitor_language'  => $ctx['client']['visitor_language'] ?? null,
		// 国家：提交那次请求由平台边缘算出（不需要访客同意追踪，也不碰 IP）
		'country'           => $a['geo']['country'] ?? null,
		'bot_score'         => ( $a['is_spam'] || ! empty( $a['geo']['is_bot'] ) ) ? 100 : null,
		'bot_reason'        => $bot_reason ? $bot_reason : null,
		'bot_name'          => $a['geo']['bot_name'] ?? null,
		'is_internal'       => ! empty( $ctx['is_internal'] ),
		'consent_analytics' => $ctx['consent_analytics'],
		'consent_ads'       => $ctx['consent_ads'],
		'page'              => $a['page'],
		'attribution'       => (object) $attr,
		'properties'        => (object) $props,
	);
}

/**
 * 建档并入待发箱里与存储无关的流程，WordPress 和迅睿共用。并发或重复调用只产生一条档案、一条 generate_lead。
 * $c  站点配置：tenant_id, project_id, site_id, key_id, public_key
 * $a  同 hudan_build_lead_event 的参数，去掉配置那几项
 * $db 各系统提供的存储回调：
 *     begin() / commit() / rollback()                       事务
 *     find( project_id, form_id, source_submission_id )     加锁读已有档案，返回含 lead_id / event_id / event_payload 的数组，没有则返回空
 *     insert( array $row ): bool                            写档案（重复则忽略）；真的新写入了才返回 true
 *     outbox_put( array $event, string $lane ): bool        写待发箱
 * 返回 ['lead_id'=>..., 'event_id'=>..., 'created'=>bool]
 */
function hudan_record_lead_with( array $c, array $a, array $db ): array {
	if ( ! hudan_ids_ready( $c ) ) {
		throw new RuntimeException( 'not_configured' );
	}
	call_user_func( $db['begin'] );
	try {
		$row = call_user_func( $db['find'], $c['project_id'], $a['form_id'], $a['source_submission_id'] );
		if ( $row ) {
			call_user_func( $db['commit'] );
			// 已有档案：确保待发记录存在（用原 payload），不重建。
			call_user_func( $db['outbox_put'], json_decode( $row['event_payload'], true ), 'lead' );
			return array( 'lead_id' => $row['lead_id'], 'event_id' => $row['event_id'], 'created' => false );
		}
		$event = hudan_build_lead_event(
			array(
				'tenant_id'  => $c['tenant_id'],
				'project_id' => $c['project_id'],
				'site_id'    => $c['site_id'],
				'key_id'     => $c['key_id'],
				'public_key' => $c['public_key'],
			) + $a
		);
		$payload = hudan_json( $event );
		$new     = call_user_func(
			$db['insert'],
			array(
				'project_id'           => $c['project_id'],
				'form_id'              => $a['form_id'],
				'source_submission_id' => $a['source_submission_id'],
				'lead_id'              => $event['properties']->lead_id,
				'event_id'             => $event['event_id'],
				'event_payload'        => $payload,
				'submitted_at'         => $a['submitted_at'],
				'created_at'           => time(),
			)
		);
		if ( ! $new ) {
			// 并发时别的请求先写入：采用胜出的那一份（只重读一次，避免死循环）。
			call_user_func( $db['rollback'] );
			if ( ! empty( $a['_retried'] ) ) {
				throw new RuntimeException( 'lead_write_conflict' );
			}
			return hudan_record_lead_with( $c, array( '_retried' => true ) + $a, $db );
		}
		call_user_func( $db['outbox_put'], json_decode( $payload, true ), 'lead' );
		call_user_func( $db['commit'] );
		return array( 'lead_id' => $event['properties']->lead_id, 'event_id' => $event['event_id'], 'created' => true );
	} catch ( Throwable $e ) {
		call_user_func( $db['rollback'] );
		throw $e;
	}
}
