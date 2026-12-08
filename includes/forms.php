<?php
/**
 * Contact Form 7、WPForms 的适配器。只记"这张表单交上来一条"和它的来源，不读访客填的内容（联系方式去表单插件或邮箱里看）。
 * 钩子按源码核实：
 *   Contact Form 7 6.2.6  includes/contact-form.php      do_action( 'wpcf7_submit', $contact_form, $result )
 *   WPForms Lite 2.0.5.3  includes/class-process.php     do_action( 'wpforms_process_complete', $fields, $entry, $form_data, $entry_id )
 * 两个插件都不保证有提交记录的编号（CF7 不存提交，WPForms 免费版也不存），所以每次提交生成一个编号。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** CF7：发出去了、邮件没发出去（人已经填完交了）、被判成垃圾的都入账，垃圾只标记。没通过校验、被中止的不算。 */
function hudan_cf7_submit( $form, $result ): void {
	$status = is_array( $result ) ? ( $result['status'] ?? '' ) : '';
	if ( ! in_array( $status, array( 'mail_sent', 'mail_failed', 'spam' ), true ) ) {
		return;
	}
	$sub = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
	hudan_form_lead( 'cf7:' . (int) $form->id(), $sub ? (string) $sub->get_meta( 'url' ) : '', 'spam' === $status );
}

function hudan_wpforms_complete( $fields, $entry, $form_data ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WPForms 已完成校验；这里只读页面地址
	$url = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['page_url'] ) ) : '';
	hudan_form_lead( 'wpforms:' . (int) ( $form_data['id'] ?? 0 ), $url, false );
}

/** 记一条询盘。出任何错都不影响访客提交表单，只记次数和错误码。 */
function hudan_form_lead( string $form_id, string $url, bool $is_spam ): void {
	try {
		if ( ! hudan_config_ready() ) {
			return;
		}
		hudan_record_lead(
			array(
				'form_id'              => $form_id,
				'source_submission_id' => wp_generate_uuid4(),
				'submitted_at'         => time(),
				'page'                 => hudan_page_for_url( '' !== $url ? $url : home_url( '/' ) ),
				'ctx'                  => hudan_form_ctx(),
				'contact'              => array(),
				'geo'                  => hudan_server_geo( $_SERVER ),
				'is_spam'              => $is_spam,
			)
		);
	} catch ( Throwable $e ) {
		hudan_form_error( 'forms', $e );
	}
}

/** 这次提交带来的来源快照（采集脚本放进表单的隐藏字段）。登录着后台的人提交的算自己人（"登录后台自动算自己人"开着时才看）。 */
function hudan_form_ctx(): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 是一段 JSON，由 hudan_parse_ctx() 逐项校验；只读本插件注入的隐藏字段，表单插件已完成校验
	$raw = isset( $_POST[ HUDAN_CTX_FIELD ] ) ? wp_unslash( (string) $_POST[ HUDAN_CTX_FIELD ] ) : null;
	$ctx = hudan_parse_ctx( $raw );
	if ( null === $ctx['form_location'] ) {
		$ctx['form_location'] = 'page_content';
	}
	$opt = hudan_wp_options();
	if ( null !== $opt && 'on' === $opt['internal_admin'] && hudan_wp_is_staff_browser() ) {
		$ctx['is_internal'] = true;
	}
	return $ctx;
}

/** 便于 wp hudan status 发现。 */
function hudan_form_error( string $key, Throwable $e ): void {
	$errs                         = get_option( 'hudan_errors', array() );
	$errs                         = is_array( $errs ) ? $errs : array();
	$errs[ $key ]                 = ( $errs[ $key ] ?? 0 ) + 1;
	$errs[ 'last_' . $key . '_err' ] = substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 200 );
	update_option( 'hudan_errors', $errs, false );
}
