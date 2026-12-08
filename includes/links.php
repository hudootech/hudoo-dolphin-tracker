<?php
/**
 * 共用核心：链接生成器的场景表、生成带 UTM 的链接、链接台账（hd_link）的读写、"登记过"的匹配。不依赖任何 CMS。兼容 PHP 7.4。
 * 依赖 util.php（hudan_scrub_text）、validate.php（Hudan_Invalid）、channel.php（hudan_channel_norm）、stats_schema.php（$db 的约定）、
 * stats_store.php（hudan_stats_str）；hudan_link_list() 另外用到 sources_query.php（那个文件会把这个文件引进来）。
 *
 * 台账里不放任何访客信息：值里像邮箱、电话的一律拒绝。还有一个原因：采集脚本会把 UTM 值里像邮箱、电话的一段换掉，
 * 这样的链接带来的访问，来源就和台账里登记的对不上了。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 异常里只有字段名和代号，接口用 JSON 返回，不当网页输出

const HUDAN_LINK_VALUE_MAX = 100; // 来源、媒介、广告系列、创意、关键词各最多几个字
const HUDAN_LINK_NOTE_MAX  = 255; // 备注最多几个字
const HUDAN_LINK_PATH_MAX  = 512; // 落地页（路径、参数、锚点）最多几个字
const HUDAN_LINK_UTM       = array( 'source', 'medium', 'campaign', 'content', 'term' ); // 网址里五个 UTM 参数的先后
const HUDAN_LINK_EMAIL     = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i'; // 和 hudan_scrub_text() 认邮箱的写法相同

/**
 * 场景表（媒介的取值对照 GA4 的默认渠道规则核实过）。每行：
 *   id、name     场景的代号、中文名
 *   sources      来源：只有一个 = 定好的；有几个 = 从里面选；空 = 自己填（source_hint 写着该填什么）
 *   medium       媒介；null = 自己填（只有"自定义"）
 *   ch           这个场景的链接会归到哪个渠道；null = 按规则判（只有"自定义"）
 */
function hudan_link_scenes(): array {
	$rows = array(
		array( 'google_ads', 'Google 搜索广告', array( 'google' ), '', 'cpc', 'sem' ),
		array( 'bing_ads', 'Bing 广告', array( 'bing' ), '', 'cpc', 'sem' ),
		array( 'yandex_ads', 'Yandex 广告', array( 'yandex' ), '', 'cpc', 'sem' ),
		array( 'linkedin_ads', 'LinkedIn 广告', array( 'linkedin' ), '', 'paid_social', 'social_paid' ),
		array( 'meta_ads', 'Meta 广告', array( 'facebook', 'instagram' ), '', 'paid_social', 'social_paid' ),
		array( 'tiktok_ads', 'TikTok 广告', array( 'tiktok' ), '', 'paid_social', 'social_paid' ),
		array( 'social_post', 'LinkedIn、Facebook、Instagram、YouTube 自然帖', array( 'linkedin', 'facebook', 'instagram', 'youtube' ), '', 'social', 'social_organic' ),
		array( 'whatsapp', 'WhatsApp 群发', array( 'whatsapp' ), '', 'social', 'social_organic' ),
		array( 'email', '邮件、开发信', array(), '名单或工具的名字', 'email', 'email' ),
		array( 'guest_post', '外链投稿', array(), '对方网站的域名', 'referral', 'referral' ),
		array( 'b2b', 'B2B 平台店铺', array(), '平台名', 'b2b_platform', 'b2b_platform' ),
		array( 'offline', '展会、名片二维码', array(), '展会或物料的名字', 'offline', 'offline' ),
		array( 'paid_other', '其他付费（展示、联盟等）', array(), '平台名', 'paid_other', 'paid_other' ),
		array( 'custom', '自定义', array(), '自己填', null, null ),
	);
	$out  = array();
	foreach ( $rows as $r ) {
		$out[] = array( 'id' => $r[0], 'name' => hudan_t( $r[1] ), 'sources' => $r[2], 'source_hint' => hudan_t( $r[3] ), 'medium' => $r[4], 'ch' => $r[5] );
	}
	return $out;
}

/**
 * 收拾一个填进来的值：连着的空格并成一个、去掉首尾空格。不合格抛 Hudan_Invalid( $field, 代号 )：
 *   invalid_string 不是文字；required 必填的没填；too_long 超过 $max 个字；looks_like_contact 里面有像邮箱、电话的一段。
 */
function hudan_link_text( $v, string $field, int $max, bool $required ): string {
	if ( null !== $v && ! is_string( $v ) ) {
		throw new Hudan_Invalid( $field, 'invalid_string' );
	}
	$v = trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) );
	if ( '' === $v ) {
		if ( $required ) {
			throw new Hudan_Invalid( $field, 'required' );
		}
		return '';
	}
	if ( mb_strlen( $v ) > $max ) {
		throw new Hudan_Invalid( $field, 'too_long' );
	}
	if ( hudan_looks_like_contact( $v ) ) {
		throw new Hudan_Invalid( $field, 'looks_like_contact' );
	}
	return $v;
}

/**
 * 查一遍、收拾好一条链接的场景和参数。$in 的键：scene、source、medium、campaign、content（创意）、term（关键词）、note（备注）。
 * 返回这七项（没填的是空串）。场景定好的来源、媒介以场景为准，填进来的不算。广告系列必填。
 * 不合格抛 Hudan_Invalid：scene / source 的 invalid_enum（不认识的场景；来源不在这个场景能选的里面），其余见 hudan_link_text()。
 */
function hudan_link_values( array $in ): array {
	$scene = null;
	foreach ( hudan_link_scenes() as $s ) {
		if ( $s['id'] === ( $in['scene'] ?? null ) ) {
			$scene = $s;
		}
	}
	if ( null === $scene ) {
		throw new Hudan_Invalid( 'scene', 'invalid_enum' );
	}
	if ( 1 === count( $scene['sources'] ) ) {
		$source = $scene['sources'][0];
	} else {
		$source = hudan_link_text( $in['source'] ?? null, 'source', HUDAN_LINK_VALUE_MAX, true );
		if ( $scene['sources'] ) {
			$source = strtolower( $source );
			if ( ! in_array( $source, $scene['sources'], true ) ) {
				throw new Hudan_Invalid( 'source', 'invalid_enum' );
			}
		}
	}
	return array(
		'scene'    => $scene['id'],
		'source'   => $source,
		'medium'   => null !== $scene['medium'] ? $scene['medium'] : hudan_link_text( $in['medium'] ?? null, 'medium', HUDAN_LINK_VALUE_MAX, true ),
		'campaign' => hudan_link_text( $in['campaign'] ?? null, 'campaign', HUDAN_LINK_VALUE_MAX, true ),
		'content'  => hudan_link_text( $in['content'] ?? null, 'content', HUDAN_LINK_VALUE_MAX, false ),
		'term'     => hudan_link_text( $in['term'] ?? null, 'term', HUDAN_LINK_VALUE_MAX, false ),
		'note'     => hudan_link_text( $in['note'] ?? null, 'note', HUDAN_LINK_NOTE_MAX, false ),
	);
}

/**
 * 查一个本站的落地页：以 / 开头的路径，后面可以带参数和锚点（如 /services/seo/?a=1#top）。不填就是首页。
 * 返回去掉了原有 UTM 参数的落地页。不合格抛 Hudan_Invalid( 'path', … )：
 *   invalid_format 不是文字、有空白、不是 / 开头、里面有像邮箱的一段；too_long 超过 HUDAN_LINK_PATH_MAX 个字。
 */
function hudan_link_local_path( $page ): string {
	if ( null === $page || '' === $page ) {
		return '/';
	}
	if ( ! is_string( $page ) || 1 === preg_match( '/[\s\x00-\x1f]/', $page ) || '/' !== $page[0] || 0 === strpos( $page, '//' ) || 1 === preg_match( HUDAN_LINK_EMAIL, $page ) ) {
		throw new Hudan_Invalid( 'path', 'invalid_format' );
	}
	if ( mb_strlen( $page ) > HUDAN_LINK_PATH_MAX ) {
		throw new Hudan_Invalid( 'path', 'too_long' );
	}
	$hash  = strpos( $page, '#' );
	$frag  = false === $hash ? '' : substr( $page, $hash );
	$page  = false === $hash ? $page : substr( $page, 0, $hash );
	$mark  = strpos( $page, '?' );
	$query = array();
	foreach ( false === $mark ? array() : explode( '&', substr( $page, $mark + 1 ) ) as $pair ) {
		$key = strtolower( rawurldecode( explode( '=', $pair, 2 )[0] ) );
		if ( '' !== $pair && ! in_array( $key, array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term' ), true ) ) {
			$query[] = $pair; // 落地页上原有的 UTM 不留：生成的链接会带新的
		}
	}
	return ( false === $mark ? $page : substr( $page, 0, $mark ) ) . ( $query ? '?' . implode( '&', $query ) : '' ) . $frag;
}

/**
 * 生成一条带 UTM 的链接。$site 是本站的网址（只取协议、域名、端口）；$in 是场景和参数（见 hudan_link_values），另有 path 落地页：
 * 可以写成 / 开头的路径，也可以写成带域名的完整网址（必须是本站）。
 * 返回：
 *   url     落地页原有的参数和锚点保留，UTM 参数按 来源、媒介、广告系列、创意、关键词 的顺序加在参数后面，值做网址编码
 *   suffix  只有 Google 搜索广告场景有：不带问号的那段 UTM 参数，贴进广告后台的"最终到达网址后缀"；别的场景是 null
 *   hints   提示（不拦）：campaign_format = 广告系列里有小写字母、数字、下划线以外的字
 *   params  收拾好的 scene、path、source、medium、campaign、content、term、note，交给 hudan_link_save() 存
 * 不合格抛 Hudan_Invalid：site 的 invalid_host（本站网址不对）；path 的 invalid_host（落地页是别的域名）；其余见上面几个函数。
 */
function hudan_link_build( string $site, array $in ): array {
	$o = wp_parse_url( $site );
	if ( ! is_array( $o ) || ! in_array( strtolower( (string) ( $o['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || empty( $o['host'] ) ) {
		throw new Hudan_Invalid( 'site', 'invalid_host' );
	}
	$origin = strtolower( $o['scheme'] ) . '://' . strtolower( $o['host'] ) . ( isset( $o['port'] ) ? ':' . $o['port'] : '' );
	$v      = hudan_link_values( $in );
	$page   = $in['path'] ?? null;
	if ( is_string( $page ) && ( 1 === preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $page ) || 0 === strpos( $page, '//' ) ) ) {
		// 带域名的写法：协议、域名、端口都要和本站相同
		$p = wp_parse_url( $page );
		if ( ! is_array( $p ) || empty( $p['host'] ) || strtolower( ( $p['scheme'] ?? '' ) . '://' . $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) !== $origin ) {
			throw new Hudan_Invalid( 'path', 'invalid_host' );
		}
		$page = ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' ) . ( isset( $p['fragment'] ) ? '#' . $p['fragment'] : '' );
	}
	$path = hudan_link_local_path( $page );
	$utm  = array();
	foreach ( HUDAN_LINK_UTM as $k ) {
		if ( '' !== $v[ $k ] ) {
			$utm[] = 'utm_' . $k . '=' . rawurlencode( $v[ $k ] );
		}
	}
	$utm  = implode( '&', $utm );
	$hash = strpos( $path, '#' );
	$base = false === $hash ? $path : substr( $path, 0, $hash );
	return array(
		'url'    => $origin . $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . $utm . ( false === $hash ? '' : substr( $path, $hash ) ),
		'suffix' => 'google_ads' === $v['scene'] ? $utm : null,
		'hints'  => 1 === preg_match( '/^[a-z0-9_]+$/', $v['campaign'] ) ? array() : array( 'campaign_format' ),
		'params' => array( 'scene' => $v['scene'], 'path' => $path ) + $v,
	);
}

/** 台账表里读出来的一行 → 给外面的样子（编号、时间是整数）。 */
function hudan_link_row( array $r ): array {
	return array(
		'id' => (int) $r['id'], 'scene' => (string) $r['scene'], 'path' => (string) $r['path'], 'source' => (string) $r['source'], 'medium' => (string) $r['medium'], 'campaign' => (string) $r['campaign'],
		'content' => (string) $r['content'], 'term' => (string) $r['term'], 'note' => (string) $r['note'], 'who' => (string) $r['who'], 'created_at' => (int) $r['created_at'],
	);
}

/** "来源、媒介、广告系列"三项拼成的键：小写、去掉首尾空格，用 "\x1f" 连起来。访问和台账用这个键对。 */
function hudan_link_key( $source, $medium, $campaign ): string {
	return hudan_channel_norm( $source ) . "\x1f" . hudan_channel_norm( $medium ) . "\x1f" . hudan_channel_norm( $campaign );
}

/**
 * 把一条链接存进台账。$in 是 hudan_link_build() 返回的 params（这里再查一遍，不合格照样抛 Hudan_Invalid）。
 * 来源、媒介、广告系列、创意四项都相同（不分大小写）的已经有了：不新增，返回已有的那一行。
 * 返回台账里的这一行（id、scene、path、source、medium、campaign、content、term、note、who、created_at），多一项 existed：是不是早就有了。
 */
function hudan_link_save( array $db, array $in, string $who, int $now ): array {
	$v     = array( 'path' => hudan_link_local_path( $in['path'] ?? null ) ) + hudan_link_values( $in );
	$t     = call_user_func( $db['table'], 'hd_link' );
	$esc   = $db['esc'];
	$found = call_user_func( $db['rows'], 'SELECT * FROM ' . $t . ' WHERE source = ' . $esc( $v['source'] ) . ' AND medium = ' . $esc( $v['medium'] ) . ' AND campaign = ' . $esc( $v['campaign'] ) . ' AND content = ' . $esc( $v['content'] ) . ' ORDER BY id' );
	foreach ( $found as $r ) { // 数据库比文字比得松（不分重音之类），这里再严格比一遍
		if ( hudan_link_key( $r['source'], $r['medium'], $r['campaign'] ) === hudan_link_key( $v['source'], $v['medium'], $v['campaign'] ) && hudan_channel_norm( $r['content'] ) === hudan_channel_norm( $v['content'] ) ) {
			return array( 'existed' => true ) + hudan_link_row( $r );
		}
	}
	$row = array( 'scene' => $v['scene'], 'path' => $v['path'], 'source' => $v['source'], 'medium' => $v['medium'], 'campaign' => $v['campaign'], 'content' => $v['content'], 'term' => $v['term'], 'note' => $v['note'], 'who' => (string) hudan_stats_str( $who, 64 ), 'created_at' => $now );
	call_user_func( $db['exec'], 'INSERT INTO ' . $t . ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES (' . implode( ', ', array_map( $esc, array_values( $row ) ) ) . ')' );
	$id = (int) call_user_func( $db['rows'], 'SELECT LAST_INSERT_ID() AS id' )[0]['id'];
	return array( 'existed' => false ) + hudan_link_row( array( 'id' => $id ) + $row );
}

/** 台账里登记过的"来源、媒介、广告系列"：键见 hudan_link_key()，值是 true。三项都相同才算登记过。 */
function hudan_link_registered( array $db ): array {
	$out = array();
	foreach ( call_user_func( $db['rows'], 'SELECT DISTINCT source, medium, campaign FROM ' . call_user_func( $db['table'], 'hd_link' ) ) as $r ) {
		$out[ hudan_link_key( $r['source'], $r['medium'], $r['campaign'] ) ] = true;
	}
	return $out;
}

/**
 * 链接台账：最近建的排在前面，最多 HUDAN_SOURCES_LIMIT 行。$in 的 who、range、from、to 同概览（只影响访问数、询盘数那两列）。
 * 返回 range（实际生效的时间范围）、rows、more（没给全）。rows 每行是台账的一行，加上：
 *   sessions、leads  来源、媒介、广告系列三项和这条链接相同（不分大小写）的访问数、询盘数（连没有访问编号的询盘也算）。
 *                    这三项相同、只是创意不同的几条链接，这两个数是一样的。
 */
function hudan_link_list( array $db, array $in ): array {
	$rows = call_user_func( $db['rows'], 'SELECT * FROM ' . call_user_func( $db['table'], 'hd_link' ) . ' ORDER BY created_at DESC, id DESC LIMIT ' . ( HUDAN_SOURCES_LIMIT + 1 ) );
	$more = count( $rows ) > HUDAN_SOURCES_LIMIT;
	$rows = array_slice( $rows, 0, HUDAN_SOURCES_LIMIT );
	$N    = array(); // 键 => array( 访问数, 询盘数 )。只数台账里有的那几组
	foreach ( $rows as $r ) {
		$N[ hudan_link_key( $r['source'], $r['medium'], $r['campaign'] ) ] = array( 0, 0 );
	}
	$range = hudan_sources_walk(
		$db,
		$in,
		function ( array $v ) use ( &$N ): void {
			$key = hudan_link_key( $v['source'], $v['medium'], $v['campaign'] );
			if ( isset( $N[ $key ] ) ) {
				$N[ $key ][0] += $v['anon'] ? 0 : 1;
				$N[ $key ][1] += $v['leads'];
			}
		}
	);
	$out = array();
	foreach ( $rows as $r ) {
		$n     = $N[ hudan_link_key( $r['source'], $r['medium'], $r['campaign'] ) ];
		$out[] = hudan_link_row( $r ) + array( 'sessions' => $n[0], 'leads' => $n[1] );
	}
	return array( 'range' => $range, 'rows' => $out, 'more' => $more );
}
