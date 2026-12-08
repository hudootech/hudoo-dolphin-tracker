<?php
/**
 * 共用核心：在服务器上判"这次来访算哪个渠道"。
 *
 * 全是纯函数：不连数据库，不读全局变量，同样的输入一定得到同样的结果。WordPress 和迅睿共用。
 *
 * 判断顺序：
 *   1. 后台里自己加的规则（按顺序，先匹配到的算数）
 *   2. 这一次来访的点击编号
 *   3. UTM 的媒介
 *   4. 只有 UTM 的来源、没有媒介：来源在名单里的按名单判
 *   5. 来源网站，按五份名单；都不在的算外站引荐
 *   6. 没有来源网站：带了 UTM 的算未归类；什么都没有的算直接访问
 * 比较时不分大小写，去掉首尾空格。
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** 渠道的 12 个取值（和事件表里存的相同）。validate.php 里的 HUDAN_CHANNELS 是浏览器上报用的旧名字，不是这一套。 */
const HUDAN_CHANNEL_NAMES = array( 'seo', 'sem', 'ai_assistant', 'social_paid', 'social_organic', 'b2b_platform', 'email', 'referral', 'direct', 'paid_other', 'offline', 'unassigned' );

/** 浏览器上报的旧名字 → 现在的名字。 */
const HUDAN_CHANNEL_OLD = array( 'organic_search' => 'seo', 'paid_search' => 'sem', 'ai_search' => 'ai_assistant', 'paid_social' => 'social_paid', 'organic_social' => 'social_organic' );

/** 点击编号：哪几种算搜索广告，哪几种算社媒广告。fbclid 单独一类（单独出现不算付费）。 */
const HUDAN_CHANNEL_CLICK_SEARCH = array( 'gclid', 'gbraid', 'wbraid', 'msclkid', 'yclid' );
const HUDAN_CHANNEL_CLICK_SOCIAL = array( 'ttclid', 'li_fat_id', 'twclid' );

/**
 * 五份名单。一项是一个域名，匹配它自己和它的子域名；以 ".*" 结尾的匹配任意后缀（google.* 匹配 google.com、google.com.hk）。
 * 顺序就是看的先后：AI 助手、网页邮箱要排在搜索引擎前面（gemini.google.com、mail.google.com 不是搜索）。
 * 底子是采集脚本里的名单；360.cn、quora.com、snapchat.com、messenger.com、t.me、line.me 是对照 GA4 公布的名单加的。
 */
function hudan_channel_lists(): array {
	return array(
		'ai'     => array( 'chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'gemini.google.com', 'copilot.microsoft.com', 'claude.ai', 'deepseek.com', 'kimi.moonshot.cn', 'kimi.com', 'doubao.com', 'yuanbao.tencent.com', 'grok.com', 'you.com', 'poe.com', 'meta.ai', 'chat.mistral.ai' ),
		'mail'   => array( 'mail.google.com', 'outlook.live.com', 'outlook.office.com', 'mail.yahoo.com', 'mail.qq.com', 'mail.163.com', 'exmail.qq.com' ),
		'search' => array( 'google.*', 'bing.com', 'baidu.com', 'yandex.*', 'duckduckgo.com', 'search.yahoo.com', 'yahoo.*', 'sogou.com', 'so.com', 'sm.cn', 'naver.com', 'ecosia.org', 'seznam.cz', 'search.brave.com', '360.cn' ),
		'social' => array( 'facebook.com', 'fb.com', 'instagram.com', 'linkedin.com', 'lnkd.in', 't.co', 'x.com', 'twitter.com', 'youtube.com', 'tiktok.com', 'pinterest.*', 'reddit.com', 'weibo.com', 'zhihu.com', 'xiaohongshu.com', 'douyin.com', 'bilibili.com', 'mp.weixin.qq.com', 'vk.com', 'whatsapp.com', 'quora.com', 'snapchat.com', 'messenger.com', 't.me', 'line.me' ),
		'b2b'    => array( 'alibaba.com', 'made-in-china.com', 'globalsources.com', 'tradeindia.com', 'indiamart.com', 'ec21.com', 'dhgate.com', '1688.com', 'tradekey.com' ),
	);
}

/** 一个主机名在不在某份名单里。 */
function hudan_channel_in_list( string $host, array $list ): bool {
	if ( '' === $host ) {
		return false;
	}
	foreach ( $list as $d ) {
		if ( '.*' === substr( $d, -2 ) ) {
			if ( 1 === preg_match( '/(^|\.)' . preg_quote( substr( $d, 0, -2 ), '/' ) . '\.[a-z.]+$/', $host ) ) {
				return true;
			}
		} elseif ( $host === $d || substr( $host, -strlen( $d ) - 1 ) === '.' . $d ) {
			return true;
		}
	}
	return false;
}

/** 值不是文字的当作空；转小写，去掉首尾空格。 */
function hudan_channel_norm( $v ): string {
	return is_string( $v ) ? strtolower( trim( $v ) ) : '';
}

/**
 * 从事件的 attr（已经解码成数组）里取判渠道要用的来源信息。
 *
 * 有 lnd_ 这一组就用它，否则用 lt_ 这一组（和入库时取渠道的办法一样）。
 * click 是"这一次来访"的点击编号类型：
 *   - 新脚本会单独上报（lt_click_id_type），有就用它；
 *   - 老事件只有最外层的 gclid 这类键，那是最近 90 天里点过的，不一定是这一次。
 *     只在浏览器当时判的渠道和它对得上时才算：搜索广告的对付费搜索，社媒广告的对社媒付费，fbclid 对社媒付费或社媒自然。
 *
 * @param array       $attr      事件的 attribution。
 * @param string|null $click_col 事件表 click_id 列的值（attr 里没有点击编号的键时用它去对）。
 * @return array source、medium、campaign、ref、click、js 六项，都是小写的文字，没有就是空字符串。
 */
function hudan_channel_src( array $attr, ?string $click_col ): array {
	$p  = isset( $attr['lnd_channel_group'] ) && is_string( $attr['lnd_channel_group'] ) && '' !== $attr['lnd_channel_group'] ? 'lnd_' : 'lt_';
	$js = hudan_channel_norm( $attr[ $p . 'channel_group' ] ?? null );
	if ( '' !== $js ) {
		$js = HUDAN_CHANNEL_OLD[ $js ] ?? $js;
		$js = in_array( $js, HUDAN_CHANNEL_NAMES, true ) ? $js : 'unassigned';
	}
	$all   = array_merge( HUDAN_CHANNEL_CLICK_SEARCH, HUDAN_CHANNEL_CLICK_SOCIAL, array( 'fbclid' ) );
	$click = '';
	if ( array_key_exists( $p . 'click_id_type', $attr ) ) {
		$t     = hudan_channel_norm( $attr[ $p . 'click_id_type' ] );
		$click = in_array( $t, $all, true ) ? $t : '';
	} else {
		$have = array();
		foreach ( $all as $k ) {
			if ( ! empty( $attr[ $k ] ) ) {
				$have[] = $k;
			}
		}
		$col = hudan_channel_norm( $click_col );
		if ( ! $have && in_array( $col, $all, true ) ) {
			$have[] = $col;
		}
		foreach ( $have as $k ) {
			$fits = in_array( $k, HUDAN_CHANNEL_CLICK_SEARCH, true ) ? 'sem' === $js
				: ( in_array( $k, HUDAN_CHANNEL_CLICK_SOCIAL, true ) ? 'social_paid' === $js : in_array( $js, array( 'social_paid', 'social_organic' ), true ) );
			if ( $fits ) {
				$click = $k;
				break;
			}
		}
	}
	return array(
		'source'   => hudan_channel_norm( $attr[ $p . 'source' ] ?? null ),
		'medium'   => hudan_channel_norm( $attr[ $p . 'medium' ] ?? null ),
		'campaign' => hudan_channel_norm( $attr[ $p . 'campaign' ] ?? null ),
		'ref'      => hudan_channel_norm( $attr[ $p . 'referrer_host' ] ?? null ),
		'click'    => $click,
		'js'       => $js,
	);
}

/**
 * 默认规则，写成给人看的话，后台"渠道规则"标签原样列出来（只能看）。先后就是 hudan_channel_judge() 里判的先后，自己加的规则排在它们前面。
 * 改 hudan_channel_judge() 的时候，这里要跟着改。每行：when 什么情况、ch 归到哪个渠道。
 */
function hudan_channel_defaults(): array {
	$rows = array(
		array( '这一次来访带搜索广告的点击编号（gclid、gbraid、wbraid、msclkid、yclid）', 'sem' ),
		array( '这一次来访带社媒广告的点击编号（ttclid、li_fat_id、twclid），或者带 fbclid 并且媒介里有 paid、cpc、cpm，或以 ad、ads 结尾', 'social_paid' ),
		array( '媒介是 cpc、ppc、paid_search、sem，来源是搜索引擎', 'sem' ),
		array( '媒介是 cpc、ppc、paid_search、sem，来源是社交平台', 'social_paid' ),
		array( '媒介是 cpc、ppc、paid_search、sem，来源既不是搜索引擎也不是社交平台（多半是拼错了）', 'unassigned' ),
		array( '媒介是 paid_social（或 social_paid、paidsocial）', 'social_paid' ),
		array( '媒介是 social（或 social-network、social-media、sm、organic_social）', 'social_organic' ),
		array( '媒介是 email（或 e-mail、newsletter、edm、sales）', 'email' ),
		array( '媒介是 organic', 'seo' ),
		array( '媒介是 referral', 'referral' ),
		array( '媒介是 b2b_platform（或 b2b）', 'b2b_platform' ),
		array( '媒介是 ai-assistant（或 ai_assistant）', 'ai_assistant' ),
		array( '媒介是 display、banner、cpm、affiliate、paid、cpv、video、paid_other', 'paid_other' ),
		array( '媒介是 qr、offline、print、expo、event', 'offline' ),
		array( '媒介是别的词', 'unassigned' ),
		array( '没有媒介，来源是 AI 助手（ChatGPT、Perplexity、Gemini 等）', 'ai_assistant' ),
		array( '没有媒介，来源是搜索引擎', 'seo' ),
		array( '没有媒介，来源是社交平台', 'social_organic' ),
		array( '上面都对不上（没有媒介，来源也不在上面三行里，或者没带来源）：访客是从 AI 助手的网站点过来的', 'ai_assistant' ),
		array( '同上：从网页邮箱点过来的', 'email' ),
		array( '同上：从搜索引擎点过来的', 'seo' ),
		array( '同上：从社交平台点过来的', 'social_organic' ),
		array( '同上：从 B2B 平台点过来的', 'b2b_platform' ),
		array( '同上：从别的网站点过来的', 'referral' ),
		array( '同上：不是从别的网站点过来的，带着 fbclid', 'social_organic' ),
		array( '同上：不是从别的网站点过来的，但带了 UTM（来源或广告系列）', 'unassigned' ),
		array( '什么来源信息都没有', 'direct' ),
	);
	$out  = array();
	foreach ( $rows as $r ) {
		$out[] = array( 'when' => hudan_t( $r[0] ), 'ch' => $r[1] );
	}
	return $out;
}

/**
 * 这次来访带没带 UTM：媒介不空，或广告系列不空，或来源不空并且不等于来源网站。
 * （没有 utm_source 时，采集脚本会把来源网站的主机名填进"来源"。）
 */
function hudan_channel_has_utm( array $src ): bool {
	$s = hudan_channel_norm( $src['source'] ?? null );
	return '' !== hudan_channel_norm( $src['medium'] ?? null ) || '' !== hudan_channel_norm( $src['campaign'] ?? null )
		|| ( '' !== $s && hudan_channel_norm( $src['ref'] ?? null ) !== $s );
}

/**
 * 判渠道。
 *
 * @param array $src   来源信息：source、medium、campaign、ref、click、js（见 hudan_channel_src）。
 * @param array $rules 自己加的规则，已按顺序排好。每条有 id、source、medium、campaign（空 = 不限）、ch。
 * @return array ch = 渠道（12 个之一；完全没有来源信息、浏览器也没判过时是空字符串），
 *               by = 按什么判的：rule:<编号>、click、utm、ref、direct、none。
 */
function hudan_channel_judge( array $src, array $rules ): array {
	$s     = hudan_channel_norm( $src['source'] ?? null );
	$m     = hudan_channel_norm( $src['medium'] ?? null );
	$c     = hudan_channel_norm( $src['campaign'] ?? null );
	$ref   = hudan_channel_norm( $src['ref'] ?? null );
	$click = hudan_channel_norm( $src['click'] ?? null );
	$js    = hudan_channel_norm( $src['js'] ?? null );
	$out   = function ( string $ch, string $by ): array {
		return array( 'ch' => $ch, 'by' => $by );
	};

	// 1. 自己加的规则
	foreach ( $rules as $r ) {
		if ( ! is_array( $r ) || ! in_array( $r['ch'] ?? null, HUDAN_CHANNEL_NAMES, true ) ) {
			continue;
		}
		$want = array( hudan_channel_norm( $r['source'] ?? null ), hudan_channel_norm( $r['medium'] ?? null ), hudan_channel_norm( $r['campaign'] ?? null ) );
		if ( array( '', '', '' ) === $want ) {
			continue; // 三个条件都没填的规则不起作用
		}
		if ( ( '' === $want[0] || $want[0] === $s ) && ( '' === $want[1] || $want[1] === $m ) && ( '' === $want[2] || $want[2] === $c ) ) {
			return $out( $r['ch'], 'rule:' . (int) ( $r['id'] ?? 0 ) );
		}
	}

	// 2. 这一次来访的点击编号
	$fb = false;
	if ( in_array( $click, HUDAN_CHANNEL_CLICK_SEARCH, true ) ) {
		return $out( 'sem', 'click' );
	}
	if ( in_array( $click, HUDAN_CHANNEL_CLICK_SOCIAL, true ) ) {
		return $out( 'social_paid', 'click' );
	}
	if ( 'fbclid' === $click ) {
		if ( 1 === preg_match( '/paid|cpc|cpm|ads?$/', $m ) ) {
			return $out( 'social_paid', 'click' );
		}
		$fb = true; // fbclid 单独出现不算付费：往下判，最后什么都没有时算社媒自然
	}

	$lists = hudan_channel_lists();
	$host  = (string) preg_replace( '#^https?://#', '', $s );
	$host  = explode( '/', $host )[0];
	// 来源写的是平台的简称（utm_source=linkedin）还是域名（utm_source=linkedin.com），都认
	$is_social = 1 === preg_match( '/^(facebook|fb|instagram|ig|linkedin|twitter|x|tiktok|youtube|pinterest|reddit|weibo|wechat|zhihu|xiaohongshu|meta|whatsapp)$/', $s ) || hudan_channel_in_list( $host, $lists['social'] );
	$is_search = 1 === preg_match( '/^(google|bing|baidu|yandex|duckduckgo|yahoo|naver|sogou)$/', $s ) || hudan_channel_in_list( $host, $lists['search'] );

	// 3. UTM 的媒介
	if ( '' !== $m ) {
		if ( 1 === preg_match( '/^(cpc|ppc|paid_?search|sem|paidsearch)$/', $m ) ) {
			// 点击付费：来源是社交平台算社媒付费，是搜索引擎算付费搜索；来源不认识的进未归类（比如拼错的 Linkedln / cpc）
			return $out( $is_social ? 'social_paid' : ( $is_search ? 'sem' : 'unassigned' ), 'utm' );
		}
		$map = array(
			'/^(paid_?social|social_?paid|paidsocial|social-paid)$/'                   => 'social_paid',
			'/^(social|social-network|social-media|sm|social_?organic|organic_?social)$/' => 'social_organic',
			'/^(email|e-mail|e_mail|newsletter|edm|sales)$/'                           => 'email',
			'/^organic$/'                                                              => 'seo',
			'/^referral$/'                                                             => 'referral',
			'/^(b2b_?platform|b2b)$/'                                                  => 'b2b_platform',
			'/^ai[-_]assistant$/'                                                      => 'ai_assistant',
			'/^(display|banner|cpm|affiliate|paid|cpv|video|paid_?other)$/'            => 'paid_other',
			'/^(qr|offline|print|expo|event)$/'                                        => 'offline',
		);
		foreach ( $map as $re => $ch ) {
			if ( 1 === preg_match( $re, $m ) ) {
				return $out( $ch, 'utm' );
			}
		}
		return $out( 'unassigned', 'utm' );
	}

	// 4. 只有 UTM 的来源、没有媒介：来源在名单里的按名单判，不在的接着看来源网站
	if ( '' !== $s && $s !== $ref ) {
		if ( hudan_channel_in_list( $host, $lists['ai'] ) || 1 === preg_match( '/^(chatgpt|openai|perplexity|gemini|copilot|claude|deepseek|kimi|doubao)/', $s ) ) {
			return $out( 'ai_assistant', 'utm' );
		}
		if ( $is_search ) {
			return $out( 'seo', 'utm' );
		}
		if ( $is_social ) {
			return $out( 'social_organic', 'utm' );
		}
	}

	// 5. 来源网站
	if ( '' !== $ref ) {
		foreach ( array( 'ai' => 'ai_assistant', 'mail' => 'email', 'search' => 'seo', 'social' => 'social_organic', 'b2b' => 'b2b_platform' ) as $k => $ch ) {
			if ( hudan_channel_in_list( $ref, $lists[ $k ] ) ) {
				return $out( $ch, 'ref' );
			}
		}
		return $out( 'referral', 'ref' );
	}

	// 6. 没有来源网站
	if ( $fb ) {
		return $out( 'social_organic', 'click' ); // 只可能来自 Facebook 或 Instagram：应用里的浏览器不带来源网站
	}
	if ( hudan_channel_has_utm( array( 'source' => $s, 'medium' => $m, 'campaign' => $c, 'ref' => $ref ) ) ) {
		return $out( 'unassigned', 'utm' );
	}
	if ( '' === $js ) {
		return $out( '', 'none' ); // 完全没有来源信息、浏览器也没判过的老事件：保持为空，不改成直接访问
	}
	return $out( 'direct', 'direct' );
}

/**
 * 一条询盘的三个来源：first 首次来源、last 末次来源、last_non_direct 末次非直接来源。
 *
 * 从询盘自带的来源路径（attribution.touch_path，最多 20 个触点、90 天）里取：第一个触点、最后一个触点、
 * 从后往前数第一个不是"直接访问"的触点（都是直接访问时就是最后一个）。每个触点按它自己的来源、媒介、来源网站、点击编号类型判渠道。
 * 没有来源路径的询盘（不是从表单带上来的）：用事件上的"首次来源"（ft_）、"这次来源"（lnd_ 或 lt_）两组；只有一组时三个都是它。
 *
 * @param array      $payload 询盘事件（用的是它的 attribution；值不改）。
 * @param array|null $rules   自己加的规则（见 hudan_channel_judge）。给 null = 这个站的渠道由浏览器判：用触点上浏览器当时判的那个。
 * @return array first、last、last_non_direct，每个是 source、medium、campaign、ref、click、js（同 hudan_channel_src）加上 ch 渠道、time 这个触点的时间；
 *               完全没有来源信息时三个都是 null。
 */
function hudan_channel_lead_sources( array $payload, ?array $rules ): array {
	$list = hudan_channel_lead_path( $payload, $rules );
	if ( ! $list ) {
		return array( 'first' => null, 'last' => null, 'last_non_direct' => null );
	}
	$last = $list[ count( $list ) - 1 ];
	$lnd  = $last;
	for ( $i = count( $list ) - 1; $i >= 0; $i-- ) {
		if ( ! in_array( $list[ $i ]['ch'], array( 'direct', '' ), true ) ) {
			$lnd = $list[ $i ];
			break;
		}
	}
	return array( 'first' => $list[0], 'last' => $last, 'last_non_direct' => $lnd );
}

/**
 * 一条询盘的来源路径：每个触点一项（形状同 hudan_channel_lead_sources 的 first），按先后。取法见 hudan_channel_lead_sources 的说明；
 * 完全没有来源信息时是空数组。询盘详情页显示它，三个来源也从它取。
 */
function hudan_channel_lead_path( array $payload, ?array $rules ): array {
	$arr = function ( $v ): array {
		$v = is_object( $v ) ? get_object_vars( $v ) : $v;
		return is_array( $v ) ? $v : array();
	};
	$a   = $arr( $payload['attribution'] ?? null );
	$one = function ( array $attr, $time ) use ( $rules ): array {
		$src = hudan_channel_src( $attr, null );
		return $src + array( 'ch' => null === $rules ? $src['js'] : hudan_channel_judge( $src, $rules )['ch'], 'time' => is_string( $time ) ? $time : '' );
	};
	// 把一组来源信息换成 hudan_channel_src() 认的写法（lt_ 开头）。$p 是原来的前缀；触点没有前缀。
	// 只带这一组自己的几项：最外层那些"90 天内点过的广告编号"不带过去，所以点击编号只认这一组自己报的类型
	$as_lt = function ( array $from, string $p ): array {
		$out = array();
		foreach ( array( 'channel_group', 'source', 'medium', 'campaign', 'referrer_host', 'click_id_type' ) as $k ) {
			if ( array_key_exists( $p . $k, $from ) ) {
				$out[ 'lt_' . $k ] = $from[ $p . $k ];
			}
		}
		return $out;
	};
	$list = array();
	foreach ( $arr( $a['touch_path'] ?? null ) as $t ) {
		$t = is_object( $t ) ? get_object_vars( $t ) : $t;
		if ( is_array( $t ) ) {
			$list[] = $one( $as_lt( $t, '' ), $t['touch_time'] ?? null );
		}
	}
	if ( ! $list ) {
		$has = function ( string $p ) use ( $a ): bool {
			foreach ( array( 'channel_group', 'source', 'medium', 'campaign', 'referrer_host' ) as $k ) {
				if ( isset( $a[ $p . $k ] ) && is_string( $a[ $p . $k ] ) && '' !== $a[ $p . $k ] ) {
					return true;
				}
			}
			return false;
		};
		if ( $has( 'ft_' ) ) {
			$list[] = $one( $as_lt( $a, 'ft_' ), $a['ft_time'] ?? null );
		}
		if ( $has( 'lt_' ) || $has( 'lnd_' ) ) {
			$list[] = $one( $a, $a['lt_time'] ?? null );
		}
	}
	return $list;
}
