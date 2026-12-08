<?php
/**
 * Jetpack 联系表单适配器。
 * 钩子签名按 Jetpack 16.4 源码核实（jetpack-forms/src/contact-form/class-contact-form.php:3352）：
 *   grunion_after_feedback_post_inserted( $post_id, $visible_fields, $is_spam, $entry_values )
 * 字段对象：get_attribute('id'|'type'|'label')、->value；$entry_values['entry_permalink']。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** 把 Jetpack 字段整理成联系人（只用于加密，不落明文）。纯函数。 */
function hudan_contact_from_fields( array $fields ): array {
	$out = array();
	foreach ( $fields as $f ) {
		if ( ! is_object( $f ) || ! method_exists( $f, 'get_attribute' ) ) {
			continue;
		}
		$type  = (string) $f->get_attribute( 'type' );
		$label = (string) $f->get_attribute( 'label' );
		$val   = $f->value ?? '';
		if ( is_array( $val ) ) {
			$val = implode( ', ', array_map( 'strval', $val ) );
		}
		$val = trim( (string) $val );
		if ( '' === $val ) {
			continue;
		}
		switch ( $type ) {
			case 'email':
				$out['email'] = $val;
				break;
			case 'name':
				$out['name'] = $val;
				break;
			case 'telephone':
			case 'phone':
				$out['phone'] = $val;
				break;
			case 'textarea':
				$out['message'] = $val;
				break;
			default:
				$out['other'][] = array( 'label' => $label, 'value' => $val );
		}
	}
	return $out;
}

function hudan_jetpack_after_feedback( $post_id, $fields, $is_spam, $entry_values ): void {
	try {
		if ( ! hudan_config_ready() ) {
			return;
		}
		$permalink = is_array( $entry_values ) ? (string) ( $entry_values['entry_permalink'] ?? '' ) : '';
		$page_id   = $permalink ? url_to_postid( $permalink ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 是一段 JSON，由 hudan_parse_ctx() 逐项校验；只读本插件注入的隐藏字段，Jetpack 已完成校验
		$raw = isset( $_POST[ HUDAN_CTX_FIELD ] ) ? wp_unslash( (string) $_POST[ HUDAN_CTX_FIELD ] ) : null;
		$ctx = hudan_parse_ctx( $raw );
		if ( null === $ctx['form_location'] ) {
			$ctx['form_location'] = 'page_content';
		}
		// 登录着后台的人提交的：这条询盘算自己人（"登录后台自动算自己人"开着时才看）
		$opt = hudan_wp_options();
		if ( null !== $opt && 'on' === $opt['internal_admin'] && hudan_wp_is_staff_browser() ) {
			$ctx['is_internal'] = true;
		}
		hudan_record_lead(
			array(
				'form_id'              => 'jetpack:' . ( $page_id ?: 'unknown' ),
				'source_submission_id' => (string) (int) $post_id,
				'submitted_at'         => (int) get_post_time( 'U', true, (int) $post_id ) ?: time(),
				'page'                 => hudan_page_for_url( $permalink ?: home_url( '/' ) ),
				'ctx'                  => $ctx,
				'contact'              => hudan_contact_from_fields( is_array( $fields ) ? $fields : array() ),
				'geo'                  => hudan_server_geo( $_SERVER ),
				'is_spam'              => (bool) $is_spam, // Akismet 判的垃圾也入账，只标记不删除
			)
		);
	} catch ( Throwable $e ) {
		// 不能因为埋点出错影响访客提交表单；只记计数和错误码，便于 wp hudan status 发现。
		$errs                     = get_option( 'hudan_errors', array() );
		$errs['jetpack']          = ( $errs['jetpack'] ?? 0 ) + 1;
		$errs['last_jetpack_err'] = substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 200 );
		update_option( 'hudan_errors', $errs, false );
	}
}
