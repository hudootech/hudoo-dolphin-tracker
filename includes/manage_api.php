<?php
/**
 * 后台"体检与设置"用的接口。不依赖任何 CMS：有没有权限由各系统判断好了传进来，这里只认 $can_manage。兼容 PHP 7.4。
 * 依赖 stats_schema.php、settings.php、options.php、stats_api.php（借用它的建表和记错误的两个函数）、health.php、internal_report.php、
 * channel_store.php（渠道规则）、links.php（链接生成器和链接台账）。
 *
 * 和看数据的接口（stats_api.php）分开：看数据的权限给客户也可以，这里的不行。各系统的入口要另外把好两道关：
 * 只理页面自己的脚本发来的请求；改设置的请求要确认是从本站发出来的（见迅睿的 Controllers/Admin/Setting.php）。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

/**
 * $method 是请求方法，$q 是网址参数，$body 是 POST 正文解出来的数组，$site 是给体检用的站点信息（见 health.php），
 * $log 是各系统给的记日志的回调（收一行文字，出错回 500 时调一次，里面没有语句原文和请求内容）。
 * 返回 array( 'status' => HTTP 状态码, 'body' => 要输出成 JSON 的数组 )：
 *
 *   没权限                    403 forbidden（什么都不做，连表都不建）
 *   GET  q=health             200 ok、now、data = hudan_health() 的结果
 *   GET  q=settings           200 ok、now、data = values（9 个键）、editable（能改的键 => 允许的值）、source
 *                                 文件模式（老装法）下 values、editable 都是空的：设置表里的值对它不起作用
 *   POST q=settings           正文是 { "settings": { 键: 值, … } }
 *                             存成功 200 ok、now、saved；值不对 422 invalid + errors；文件模式 409 file_mode
 *   GET  q=options            200 ok、now、data = values（18 个采集选项）、editable（能改的键 => 允许的值，文字类给 null）、source、internal_auto
 *                                 文件模式下 values、editable 都是空的，道理同上
 *                                 internal_auto：$site['internal_auto'] 为真时为真 =「登录后台自动算自己人」开着，并且服务器确实把这次请求的
 *                                 浏览器认成了后台的人（各系统的对接层判断好了传进来）。页面靠它决定"自己人"那一项能不能写"自动算"，只看开关不够
 *   POST q=options            正文是 { "options": { 键: 值, … } }，应答同 POST q=settings
 *   GET  q=internal_report    200 ok、now、data = hudan_internal_report() 的结果（自己人对照表）。&days=<天数>，不给是 30；老装法也能看
 *   POST q=rule_add           正文是 { "rule": { "source": …, "medium": …, "campaign": …, "ch": … } }（三个条件至少填一个）
 *                             加成了 200 ok、now、id（历史数据之后由数据接口一段一段重算）；规则不合格 422 invalid + errors（哪一项 => 代号）；
 *                             渠道由浏览器判的站 409 browser_mode（规则在那种站上不起作用）
 *   POST q=rule_delete        正文是 { "id": 规则编号 }。删成了 200 ok、now、deleted；没有这条规则 404 not_found
 *   POST q=rule_preview       正文是 { "rule": { … } }（加这条规则会改动什么）或者 { "delete": 规则编号 }（删这条规则会改动什么）。只看不改
 *                             200 ok、now、data = hudan_channel_preview() 的结果（会改动几次访问、几条询盘，改之前改之后各渠道的访问数，差在哪些访问上）；
 *                             规则不合格 422；没有这条规则 404；渠道由浏览器判的站 409 browser_mode；访问小结还没补完 409 busy（过一会儿再来）
 *                             这三个接口老装法的站也能调（不看 file_mode）。谁改的取 $site['who']（各系统的对接层给的后台账号的名字，见 hudan_manage_who）
 *   POST q=channel_preview    正文是 { "mode": "server" 或 "browser" }。切换"渠道由谁判"之前先看对照表，只看不改。
 *                             200 ok、now、data = hudan_channel_preview() 的结果；mode 不对 422；访问小结还没补完 409 busy
 *   POST q=channel_mode       正文同上。切换，记一笔改动记录，历史数据之后由数据接口一段一段重算。200 ok、now、mode；mode 不对 422。
 *                             已经是这一种时什么都不做，照样回 200。老装法的站也能调
 *   POST q=link_save          正文是 { "link": { "scene": …, "path": 落地页, "source": …, "medium": …, "campaign": …, "content": …, "term": …, "note": … } }
 *                             生成一条带 UTM 的链接并存进链接台账（见 links.php）。200 ok、now、link：
 *                               id、existed（来源、媒介、广告系列、创意都相同的早就登记过：没有新增，下面几项是原来那一行的）、
 *                               url（按这一次填的生成）、suffix（Google 搜索广告才有）、hints（提示，不拦）、
 *                               scene、path、source、medium、campaign、content、term、note、who、created_at
 *                             不合格 422 invalid + errors（哪一项 => 代号）。本站的网址取 $site['origin']（各系统的对接层给的）。
 *                             老装法的站、渠道由浏览器判的站都能用。浏览器判的站上媒介是 b2b_platform、paid_other 的链接会被采集脚本判成未归类，
 *                             hints 里多一条 browser_mode_unassigned
 *   GET  q=share              200 ok、now、data = { exists：有没有分享链接, created_at：什么时候生成的 }（不给密钥），见 share.php
 *   POST q=share_new          生成一条新的分享链接，原来的马上失效。200 ok、now、url（$site['share_url'] 后面接 #k=密钥：明文密钥只有这一次给出）、data（同上）
 *   POST q=share_revoke       作废分享链接。200 ok、now、data（同上）
 *   其他、正文不对            400 bad_query
 *   数据库出错                500 server_error
 */
function hudan_manage_api( array $db, string $method, array $q, array $body, bool $can_manage, array $site, int $now, ?callable $log = null ): array {
	if ( ! $can_manage ) {
		return array( 'status' => 403, 'body' => array( 'code' => 'forbidden' ) );
	}
	$bad  = array( 'status' => 400, 'body' => array( 'code' => 'bad_query' ) );
	$what = isset( $q['q'] ) && is_string( $q['q'] ) ? $q['q'] : '';
	$file = 'file' === ( $site['source'] ?? '' );
	$read = 'GET' === $method && in_array( $what, array( 'health', 'settings', 'options', 'internal_report' ), true );
	$save = 'POST' === $method && in_array( $what, array( 'settings', 'options' ), true );
	$rule = 'POST' === $method && in_array( $what, array( 'rule_add', 'rule_delete', 'rule_preview' ), true );
	$link = 'POST' === $method && 'link_save' === $what;
	$mode = 'POST' === $method && in_array( $what, array( 'channel_preview', 'channel_mode' ), true );
	$share = ( 'GET' === $method && 'share' === $what ) || ( 'POST' === $method && in_array( $what, array( 'share_new', 'share_revoke' ), true ) );
	if ( ! $read && ! $save && ! $rule && ! $link && ! $mode && ! $share ) {
		return $bad;
	}
	if ( $mode && ! is_string( $body['mode'] ?? null ) ) {
		return $bad;
	}
	if ( $link && ( ! isset( $body['link'] ) || ! is_array( $body['link'] ) ) ) {
		return $bad;
	}
	if ( $rule ) {
		// 正文的形状：规则是一个对象；规则编号是正整数（数字或者数字写成的文字）
		$is_id   = function ( $v ): bool {
			return ( is_int( $v ) || ( is_string( $v ) && 1 === preg_match( '/^\d{1,9}$/D', $v ) ) ) && (int) $v > 0;
		};
		$is_rule = isset( $body['rule'] ) && is_array( $body['rule'] );
		$is_del  = $is_id( $body['delete'] ?? null );
		if ( ( 'rule_add' === $what && ! $is_rule ) || ( 'rule_delete' === $what && ! $is_id( $body['id'] ?? null ) ) || ( 'rule_preview' === $what && $is_rule === $is_del ) ) {
			return $bad;
		}
		if ( 'rule_preview' === $what && array_key_exists( 'delete', $body ) && ! $is_del ) {
			return $bad;
		}
	}
	$days = 30;
	if ( 'internal_report' === $what && isset( $q['days'] ) ) {
		if ( ! is_string( $q['days'] ) || 1 !== preg_match( '/^\d{1,4}$/D', $q['days'] ) ) {
			return $bad;
		}
		$days = (int) $q['days'];
	}
	if ( $save ) {
		// 正文里那一层的名字和 q 相同：q=settings 认 settings，q=options 认 options
		if ( ! isset( $body[ $what ] ) || ! is_array( $body[ $what ] ) ) {
			return $bad;
		}
		if ( $file ) {
			return array( 'status' => 409, 'body' => array( 'code' => 'file_mode' ) );
		}
	}
	$step = 'ready'; // 走到哪一步了：ready 建表、init 生成站点编号、health 体检、settings 读设置、options 读采集选项、internal_report 对照表、save 存设置或采集选项
	try {
		hudan_stats_ready( $db );
		if ( ! $file ) {
			$step = 'init';
			hudan_settings_init( $db, $now ); // 全新的站第一次打开后台时，站点编号在这里生成
		}
		if ( $share ) {
			$step = $what;
			$more = array();
			if ( 'share_new' === $what ) {
				$more['url'] = (string) ( $site['share_url'] ?? '' ) . '#k=' . hudan_share_new( $db, $now );
			} elseif ( 'share_revoke' === $what ) {
				hudan_share_revoke( $db );
			}
			return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now ) + $more + array( 'data' => hudan_share_status( $db ) ) );
		}
		if ( $rule ) {
			$step = $what;
			return hudan_manage_rule( $db, $what, $body, hudan_manage_who( $site ), $now );
		}
		if ( $mode ) {
			$step = $what;
			try {
				if ( 'channel_preview' === $what ) {
					return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now, 'data' => hudan_channel_preview( $db, null, $body['mode'] ) ) );
				}
				hudan_channel_set_mode( $db, $body['mode'], hudan_manage_who( $site ), $now );
				return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now, 'mode' => hudan_channel_mode( $db ) ) );
			} catch ( Hudan_Invalid $e ) {
				return array( 'status' => 422, 'body' => array( 'code' => 'invalid', 'errors' => array( $e->field => $e->getMessage() ) ) );
			} catch ( \RuntimeException $e ) {
				if ( 'stats_busy' === $e->getMessage() ) {
					return array( 'status' => 409, 'body' => array( 'code' => 'busy' ) );
				}
				throw $e;
			}
		}
		if ( $link ) {
			$step = $what;
			try {
				$built = hudan_link_build( is_string( $site['origin'] ?? null ) ? $site['origin'] : '', $body['link'] );
				$row   = hudan_link_save( $db, $built['params'], hudan_manage_who( $site ), $now );
			} catch ( Hudan_Invalid $e ) {
				return array( 'status' => 422, 'body' => array( 'code' => 'invalid', 'errors' => array( $e->field => $e->getMessage() ) ) );
			}
			if ( 'server' !== hudan_channel_mode( $db ) && in_array( $built['params']['medium'], array( 'b2b_platform', 'paid_other' ), true ) ) {
				$built['hints'][] = 'browser_mode_unassigned'; // 采集脚本不认这两种媒介
			}
			return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now, 'link' => array( 'id' => $row['id'], 'existed' => $row['existed'], 'url' => $built['url'], 'suffix' => $built['suffix'], 'hints' => $built['hints'] ) + $row ) );
		}
		if ( $save ) {
			$step = 'save';
			$r    = 'options' === $what ? hudan_options_save( $db, $body['options'] ) : hudan_settings_save( $db, $body['settings'] );
			if ( $r['errors'] ) {
				return array( 'status' => 422, 'body' => array( 'code' => 'invalid', 'errors' => $r['errors'] ) );
			}
			return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now, 'saved' => $r['saved'] ) );
		}
		if ( 'health' === $what ) {
			$step = 'health';
			$data = hudan_health( $db, $site, $now );
		} elseif ( 'internal_report' === $what ) {
			$step = 'internal_report';
			$data = hudan_internal_report( $db, $now, $days );
		} else {
			$step     = $what;
			$opt      = 'options' === $what;
			$editable = array();
			foreach ( $opt ? hudan_options_spec() : hudan_settings_spec() as $k => $rule ) {
				if ( $rule['editable'] ) {
					$editable[ $k ] = $rule['values'];
				}
			}
			$values = array();
			if ( ! $file ) {
				$values = $opt ? hudan_options_get( $db ) : hudan_settings_get( $db );
			}
			$data = array(
				'values'   => $values,
				'editable' => $file ? array() : $editable,
				'source'   => $file ? 'file' : 'settings',
			);
			if ( $opt ) {
				$data['internal_auto'] = ! empty( $site['internal_auto'] );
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
	return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now, 'data' => $data ) );
}

/**
 * 渠道规则的三个写接口干活的那一段（q=rule_add、rule_delete、rule_preview）。正文的形状调用的地方已经查过。
 * 返回 array( 'status' => HTTP 状态码, 'body' => … )，各种应答见 hudan_manage_api() 的说明。数据库出错照常抛出去（由调用的地方记日志、回 500）。
 */
/**
 * 记"谁做的"用的名字：对接层给的后台账号的名字（$site['who']），最长 64 个字。
 * 名字里有像邮箱、电话的一段时不存（不少 WordPress 站的登录名、显示名就是邮箱；这三张表有查看权限的人都看得到）：
 * 换成"用户 #编号"（$site['who_id']，对接层给的账号编号）；对接层没给编号就写"管理员"。
 */
function hudan_manage_who( array $site ): string {
	$who = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( hudan_stats_str( $site['who'] ?? null, 64 ) ?? '' ) ) );
	if ( hudan_scrub_text( $who, PHP_INT_MAX ) === $who ) {
		return $who;
	}
	$id = $site['who_id'] ?? null;
	return ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) && (int) $id > 0 ? hudan_t( '用户 #' ) . (int) $id : hudan_t( '管理员' );
}

function hudan_manage_rule( array $db, string $what, array $body, string $who, int $now ): array {
	$ok = function ( array $more ) use ( $now ): array {
		return array( 'status' => 200, 'body' => array( 'ok' => true, 'now' => $now ) + $more );
	};
	try {
		if ( 'rule_add' === $what ) {
			return $ok( array( 'id' => hudan_channel_rule_add( $db, $body['rule'], $who, $now )['id'] ) );
		}
		if ( 'rule_delete' === $what ) {
			$id = (int) $body['id'];
			return hudan_channel_rule_delete( $db, $id, $who, $now ) ? $ok( array( 'deleted' => $id ) ) : array( 'status' => 404, 'body' => array( 'code' => 'not_found' ) );
		}
		if ( 'server' !== hudan_channel_mode( $db ) ) {
			throw new \RuntimeException( 'browser_mode' );
		}
		if ( isset( $body['delete'] ) ) {
			$id = (int) $body['delete'];
			if ( ! in_array( $id, array_map( 'intval', array_column( hudan_channel_rules( $db ), 'id' ) ), true ) ) {
				return array( 'status' => 404, 'body' => array( 'code' => 'not_found' ) );
			}
			return $ok( array( 'data' => hudan_channel_preview( $db, null, null, $id ) ) );
		}
		return $ok( array( 'data' => hudan_channel_preview( $db, hudan_channel_rule_clean( $db, $body['rule'] ), null ) ) );
	} catch ( Hudan_Invalid $e ) {
		return array( 'status' => 422, 'body' => array( 'code' => 'invalid', 'errors' => array( $e->field => $e->getMessage() ) ) );
	} catch ( \RuntimeException $e ) {
		if ( 'browser_mode' === $e->getMessage() ) {
			return array( 'status' => 409, 'body' => array( 'code' => 'browser_mode' ) );
		}
		if ( 'stats_busy' === $e->getMessage() ) {
			return array( 'status' => 409, 'body' => array( 'code' => 'busy' ) );
		}
		throw $e;
	}
}
