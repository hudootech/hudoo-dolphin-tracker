/* 公共探针 track_js 0.2.0
 * 脚本不读取 IP；网址只留路径；同意前（欧洲时区默认拒绝）不写任何追踪 Cookie / 存储。
 * WordPress 和迅睿共用这一份。下面这些配置都是可选的，不给时行为与 0.2.0 相同：
 *   consentUi: 'none'            不建弹窗、不加"统计设置"链接；同意状态取 consentDefault（'grant' = 统计和广告都同意）
 *                                没给 consentDefault 时按地区：欧洲时区的访客取 euDefault，其他取 otherDefault（'grant' / 'deny'）
 *   internalParam: 'hd_internal' 网址带 ?hd_internal=1 把这台设备标为自己人（长期 Cookie），=0 取消；之后事件带 is_internal: true
 *   pageTypeRules / pageTypeDefault  没给 pageType 时按路径规则推断页面类型：[[正则字符串, 类型], ...]
 *   formSelector / formId / formLocationMap  表单选择器、表单编号、按表单 name 取表单位置
 *   langPrefixes: {en: 'en'}     网址第一段是语言前缀时，页面语言取对应的值，判断页面类型和内容分组前先去掉前缀
 *   contentGroupRules            按路径规则推断内容分组（写法同 pageTypeRules），都不匹配用 contentGroup
 *   positionRules                [[选择器, 位置], ...]：元素在哪个选择器里面就算哪个位置（给没有 header / footer 标签的模板用），都不在再按标签判断
 * 《B2B 埋点方案 v6》第 3.1、4、7.1 节新增（不用配置）：每个事件带四个真人信号 has_pointer / has_key / has_touch / webdriver；
 *   页面第一次切到后台或关闭时发一次 page_leave。服务器端要先升到认识这些字段的版本，否则事件会被拒收。
 * 全部挂在 auto 这个配置上；配置里没有 auto 时，脚本的行为和上面说的一字不差（老装法的站就是这样保持不变的）：
 *   auto: { outbound, download, email, phone, whatsapp, cta, ctaGuess, copy, … }  每种自动采集的开关，由服务器按"采集选项"生成
 *   downloadExt / ctaWords / ctaRule   算"文件"的扩展名、按文字猜咨询按钮用的词（小写）、后台配的咨询按钮选择器
 *   模板里给元素写 data-hd-event="名字"，点它就记一个事件；data-hd-<键>="值" 是这个事件的参数。见下面"自动采集的点击"。
 *   formIdBy: 'action'           每张表单的编号按它自己的提交地址（s=form&c=<表名>）或 data-hd-form="<表名>" 取，一页上几张表单各记一次开始填表
 *   服务器写在本脚本那一行标签上的标记：data-hd-pt="not_found"（这一页是 404）、data-hd-sr="<结果数>" data-hd-sk="<搜索词的参数名>"（这一页是搜索结果页）。
 *   单页应用换了路径（pushState / replaceState / 后退）补记一次打开页面，补记之前先给上一页发离开页面。
 *   收集请求改成带着本站的 Cookie（服务器才看得到后台登录，浏览器才收应答里续写的访客 Cookie）；访客 Cookie 的有效期 395 天。
 *   vidServer: true              服务器会续写访客 Cookie：脚本只在没有时创建，已经有了就不重写（留着服务器写的那一份）
 *   auto.gtm 开着时，网站推给 window.dataLayer 的 {event: '名字', …} 也记成自定义事件。见下面"同时记录 GTM 自定义事件"。
 *   ip: 1                        站点要记录访客 IP（服务器存，见 visitor_ip.php）：弹窗文字写明 IP；能存的访客，请求里带 ip: 1，见 ipOk()
 *   点击编号多认一种 twclid（X 的广告）。来源信息里多报两项：lt_click_id_type = 这一次来访带的点击编号是哪一种，
 *   ft_click_id_type = 第一次来访带的是哪一种（没带就没有这一项）。服务器靠它分清"这一次点了广告"和"90 天内点过广告"。 */
(function () {
  'use strict';
  var C = window.HUDAN_CFG;
  if (!C || !window.fetch || !window.JSON) return;
  // 同一页把本脚本加载了两次（模板里手工加了一行，插件又自动加了一行）：有 auto 时第二次什么都不做，不然每个事件都记两遍。老装法不改
  if (C.auto) { if (window.__hudanTrack) return; window.__hudanTrack = 1; }

  var DAY = 864e5, Y365 = 365 * DAY, D395 = 395 * DAY, D90 = 90 * DAY, SESSION_IDLE = 30 * 60e3;
  var CLICK_IDS = ['gclid', 'wbraid', 'gbraid', 'msclkid', 'fbclid', 'li_fat_id', 'ttclid', 'yclid'];
  if (C.auto) CLICK_IDS.push('twclid'); // 老装法不采 twclid
  var HOST = location.hostname.replace(/^www\./, '');
  var NO_UI = C.consentUi === 'none';
  // 服务器告诉脚本"这一页是什么"的标记，写在本脚本那一行标签上。只在有 auto 时看；只对刚加载的这个网址有效（换了路径以后不再看）
  var TAG_EL = C.auto ? document.currentScript : null;
  function tagAttr(n, re) { var v = TAG_EL && TAG_EL.getAttribute ? TAG_EL.getAttribute(n) : null; return v && re.test(v) ? v : ''; }
  var TAG_PT = tagAttr('data-hd-pt', /^[a-z_]{1,32}$/), TAG_SR = tagAttr('data-hd-sr', /^\d{1,7}$/), TAG_SK = tagAttr('data-hd-sk', /^[A-Za-z0-9_\-\[\]]{1,40}$/);
  var navigated = false; // 单页应用已经换过路径
  var copied = {}; // 这一页已经记过哪几种"复制联系方式"；单页应用换了路径重新数

  // ---------- 小工具 ----------
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = new Uint8Array(16); crypto.getRandomValues(b);
    b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
    var h = Array.prototype.map.call(b, function (x) { return (x + 256).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  // 北京时间 RFC 3339（+08:00）
  function sh(ts) {
    var d = new Date((ts || Date.now()) + 8 * 36e5);
    return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()) + 'T' +
      pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds()) + '+08:00';
  }
  function shDay(ts) { return sh(ts).slice(0, 10); }
  function getCookie(n) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + n.replace(/[.$?*|{}()[\]\\/+^]/g, '\\$&') + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }
  function setCookie(n, v, ms) {
    document.cookie = n + '=' + encodeURIComponent(v) + '; Max-Age=' + Math.floor(ms / 1000) + '; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }
  function delCookie(n) { document.cookie = n + '=; Max-Age=0; Path=/'; }
  function lsGet(k) { try { return JSON.parse(localStorage.getItem(k)); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
  function lsDel(k) { try { localStorage.removeItem(k); } catch (e) {} }
  function jget(n) { try { return JSON.parse(getCookie(n)); } catch (e) { return null; } }
  // 去掉自由文本里的邮箱、电话样式数字
  function scrub(s, max) {
    s = String(s || '').replace(/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/gi, '[email]')
      .replace(/\+?\d[\d\s\-().]{6,}\d/g, '[phone]').replace(/\s+/g, ' ').trim();
    return s.slice(0, max || 128);
  }
  function cleanPath(p) { try { return decodeURIComponent(p || '/').slice(0, 512) || '/'; } catch (e) { return '/'; } }
  function device() {
    var ua = navigator.userAgent || '';
    if (/iPad|Tablet/i.test(ua) || (/Android/i.test(ua) && !/Mobile/i.test(ua))) return 'tablet';
    if (/Mobi|iPhone|Android/i.test(ua)) return 'mobile';
    return 'desktop';
  }
  // 访客环境：只要大类，不存完整 UA
  function browserFamily() {
    var ua = navigator.userAgent || '';
    if (/MicroMessenger/i.test(ua)) return 'wechat';
    if (/SamsungBrowser/i.test(ua)) return 'samsung';
    if (/Edg\//.test(ua)) return 'edge';
    if (/OPR\/|Opera/.test(ua)) return 'opera';
    if (/Firefox\/|FxiOS/.test(ua)) return 'firefox';
    if (/Chrome\/|CriOS/.test(ua)) return 'chrome';
    if (/Safari\//.test(ua)) return 'safari';
    return 'other';
  }
  function osFamily() {
    var ua = navigator.userAgent || '';
    if (/iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)) return 'ios';
    if (/Android/.test(ua)) return 'android';
    if (/CrOS/.test(ua)) return 'chromeos';
    if (/Windows/.test(ua)) return 'windows';
    if (/Mac OS X|Macintosh/.test(ua)) return 'macos';
    if (/Linux/.test(ua)) return 'linux';
    return 'other';
  }
  function visitorLang() {
    var m = String(navigator.language || '').match(/^([a-zA-Z]{2,3})(?:[-_]([a-zA-Z]{2}))?/);
    return m ? m[1].toLowerCase() + (m[2] ? '-' + m[2].toUpperCase() : '') : null;
  }
  function gaClientId() {
    var g = getCookie('_ga'); if (!g) return null;
    var m = g.match(/^GA\d\.\d+\.(\d+\.\d+)$/); return m ? m[1] : null;
  }

  // ---------- 同意 ----------
  function isEuropeTz() {
    try {
      var tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
      return /^Europe\//.test(tz) || /^Atlantic\/(Canary|Madeira|Azores|Reykjavik|Faroe)$/.test(tz);
    } catch (e) { return true; } // 判断不了时按欧洲处理（偏保守）
  }
  function decision() { var d = jget('_hd_consent'); return d && typeof d.a === 'boolean' ? d : null; }
  function consentState() {
    if (NO_UI) {
      // 不显示弹窗：给了 consentDefault 就全站用它；没给就按地区取 euDefault / otherDefault（都没给等于不采）
      var n = C.consentDefault ? C.consentDefault === 'grant' : (isEuropeTz() ? C.euDefault : C.otherDefault) === 'grant';
      return { analytics: n, ads: n, decided: true };
    }
    var d = decision();
    if (d) return { analytics: d.a, ads: d.d, decided: true };
    var g = (isEuropeTz() ? C.euDefault : C.otherDefault) === 'grant';
    return { analytics: g, ads: g, decided: false };
  }
  // 这位访客的 IP 能不能存（站点配置了 ip 才可能）：点过选择的，要是看着写明 IP 的弹窗（v 2）点的同意；没点过的，欧洲时区不存。
  // 这里的欧洲比 isEuropeTz() 多几个地方（西班牙的休达、塞浦路斯、斯瓦尔巴、法罗群岛的另一种写法），取不到时区也不存
  function ipOk() {
    if (!C.ip || !cs || !cs.analytics) return false;
    var d = decision();
    if (d) return d.a && d.v >= 2;
    try {
      var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
      return !!tz && !isEuropeTz() && !/^(Africa\/Ceuta|Asia\/(Nicosia|Famagusta)|Arctic\/Longyearbyen|Atlantic\/(Faeroe|Jan_Mayen))$/.test(tz);
    } catch (e) { return false; }
  }
  // 访客没同意追踪时，访客 Cookie 不该在：在就删掉
  // 访客同意着、Cookie 里的编号却不是脚本正在用的那个（"拒绝"之前那一批的应答晚到，把旧编号写了回来）：改回正在用的
  function sweep() {
    if (!(cs && cs.analytics)) { if (getCookie('_hd_vid')) delCookie('_hd_vid'); return; }
    if (vid && getCookie('_hd_vid') !== vid) setCookie('_hd_vid', vid, D395);
  }
  function clearTracking() {
    ['_hd_vid', '_hd_sid', '_hd_ft'].forEach(delCookie);
    lsDel('hd_tp'); queue.length = 0;
  }
  function decide(a) {
    cs = { analytics: a, ads: a, decided: true };
    setCookie('_hd_consent', JSON.stringify({ a: a, d: a, t: Math.floor(Date.now() / 1000), v: C.ip ? 2 : 1 }), Y365);
    hideBanner();
    if (!a) {
      clearTracking();
      // 有 auto 的站，服务器会在应答里续写访客 Cookie。"拒绝"之前发出的请求，应答可能这时才到、把它写回来：
      // 看得到应答的（fetch）在 post() 里一到就删；看不到的（离开页面那一批是 sendBeacon 发的）靠这里隔一会儿再扫几次
      if (C.auto) [1500, 6000, 20000].forEach(function (ms) { setTimeout(sweep, ms); });
      return;
    }
    if (started) { identity(); } else { start(true); }
  }

  // 弹窗和"统计设置"的文字：配置里 ui 是 en 用英文（公开版装在非中文的站上），别的都用中文
  function say(zh, en) { return C.ui === 'en' ? en : zh; }
  var banner;
  function showBanner() {
    if (banner || !document.body) return;
    banner = document.createElement('div');
    banner.setAttribute('role', 'dialog'); banner.setAttribute('aria-label', say('统计与隐私', 'Analytics and privacy'));
    banner.style.cssText = 'position:fixed;left:12px;right:12px;bottom:12px;z-index:99999;max-width:640px;margin:0 auto;' +
      'background:#fff;color:#1b1b1b;border:1px solid rgba(0,0,0,.12);border-radius:10px;box-shadow:0 6px 24px rgba(0,0,0,.14);' +
      'padding:14px 16px;font:14px/1.6 system-ui,-apple-system,"PingFang SC","Microsoft YaHei",sans-serif';
    var priv = C.privacyUrl ? ' <a href="' + C.privacyUrl + '" style="color:inherit">' + say('隐私政策', 'Privacy policy') + '</a>' : '';
    banner.innerHTML = '<div>' + (C.ip
      ? say('本站用自有统计记录访问来源、页面互动和 IP 地址，用于改进内容、识别异常访问。IP 保存 90 天。不收集姓名、邮箱。', 'This site keeps its own analytics of where visits come from, how pages are used, and IP addresses, to improve its content and spot abnormal visits. IP addresses are kept for 90 days. Names and email addresses are not collected.')
      : say('本站用自有统计记录访问来源和页面互动，用于改进内容。不收集姓名、邮箱，不保存 IP。', 'This site keeps its own analytics of where visits come from and how pages are used, to improve its content. Names and email addresses are not collected, and IP addresses are not stored.')) + priv + '</div>' +
      '<div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">' +
      '<button type="button" data-hd-accept style="padding:6px 14px;border-radius:6px;border:0;background:#1A96B1;color:#fff;cursor:pointer">' + say('同意', 'Accept') + '</button>' +
      '<button type="button" data-hd-reject style="padding:6px 14px;border-radius:6px;border:1px solid rgba(0,0,0,.2);background:#fff;color:#1b1b1b;cursor:pointer">' + say('拒绝', 'Decline') + '</button></div>';
    banner.querySelector('[data-hd-accept]').onclick = function () { decide(true); };
    banner.querySelector('[data-hd-reject]').onclick = function () { decide(false); };
    document.body.appendChild(banner);
  }
  function hideBanner() { if (banner) { banner.remove(); banner = null; } }
  // 随时可改：页脚放一个"统计设置"，或任何带 data-hd-consent-open 的元素
  function addSettingsLink() {
    if (document.querySelector('[data-hd-consent-open]')) return;
    var host = document.querySelector('footer') || document.body;
    var a = document.createElement('button');
    a.type = 'button'; a.setAttribute('data-hd-consent-open', '');
    a.textContent = say('统计设置', 'Analytics settings');
    a.style.cssText = 'background:none;border:0;padding:4px 0;margin:8px auto;display:block;color:inherit;opacity:.65;font-size:12px;cursor:pointer;text-decoration:underline';
    host.appendChild(a);
  }
  if (!NO_UI) document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-hd-consent-open]')) showBanner();
  });

  // ---------- 自己人标记（只在配置了 internalParam 时启用） ----------
  var internal = false;
  function readInternal() {
    if (!C.internalParam) return;
    var v = new URLSearchParams(location.search).get(C.internalParam);
    if (v === '1') setCookie('_hd_internal', '1', Y365);
    else if (v === '0') delCookie('_hd_internal');
    internal = getCookie('_hd_internal') === '1';
  }

  // ---------- 渠道判定（12 组：追踪标准的 9 组 + paid_other / offline / unassigned） ----------
  var AI = /(^|\.)(chatgpt\.com|chat\.openai\.com|perplexity\.ai|gemini\.google\.com|copilot\.microsoft\.com|claude\.ai|deepseek\.com|kimi\.moonshot\.cn|kimi\.com|doubao\.com|yuanbao\.tencent\.com|grok\.com|you\.com|poe\.com|meta\.ai|chat\.mistral\.ai)$/;
  var SEARCH = /(^|\.)(google\.[a-z.]+|bing\.com|baidu\.com|yandex\.[a-z.]+|duckduckgo\.com|search\.yahoo\.com|yahoo\.[a-z.]+|sogou\.com|so\.com|sm\.cn|naver\.com|ecosia\.org|seznam\.cz|search\.brave\.com)$/;
  var SOCIAL = /(^|\.)(facebook\.com|fb\.com|instagram\.com|linkedin\.com|lnkd\.in|t\.co|x\.com|twitter\.com|youtube\.com|tiktok\.com|pinterest\.[a-z.]+|reddit\.com|weibo\.com|zhihu\.com|xiaohongshu\.com|douyin\.com|bilibili\.com|mp\.weixin\.qq\.com|vk\.com|whatsapp\.com)$/;
  var B2B = /(^|\.)(alibaba\.com|made-in-china\.com|globalsources\.com|tradeindia\.com|indiamart\.com|ec21\.com|dhgate\.com|1688\.com|tradekey\.com)$/;
  var MAIL = /(^|\.)(mail\.google\.com|outlook\.live\.com|outlook\.office\.com|mail\.yahoo\.com|mail\.qq\.com|mail\.163\.com|exmail\.qq\.com)$/;
  var SOCIAL_SRC = /^(facebook|fb|instagram|ig|linkedin|twitter|x|tiktok|youtube|pinterest|reddit|weibo|wechat|zhihu|xiaohongshu|meta)$/;
  function srcHost(s) { return String(s || '').toLowerCase().replace(/^https?:\/\//, '').split('/')[0]; }
  function channel(utm, click, ref) {
    var m = (utm.medium || '').toLowerCase(), s = (utm.source || '').toLowerCase(), sh_ = srcHost(s);
    if (click) {
      if (/^(gclid|wbraid|gbraid|msclkid|yclid)$/.test(click.type)) return 'paid_search';
      if (click.type === 'ttclid' || click.type === 'li_fat_id' || click.type === 'twclid') return 'paid_social';
      if (click.type === 'fbclid') return /paid|cpc|cpm|ads?$/.test(m) ? 'paid_social' : 'organic_social'; // fbclid 单独出现不算付费
    }
    if (m) {
      if (/^(cpc|ppc|paid_?search|sem|paidsearch)$/.test(m)) return SOCIAL_SRC.test(s) ? 'paid_social' : 'paid_search';
      if (/^(paid_?social|social_?paid|paidsocial|social-paid)$/.test(m)) return 'paid_social';
      if (/^(social|social-network|social-media|sm|social_?organic|organic_?social)$/.test(m)) return 'organic_social';
      if (/^(email|e-mail|e_mail|newsletter|edm|sales)$/.test(m)) return 'email';
      if (/^organic$/.test(m)) return 'organic_search';
      if (/^referral$/.test(m)) return 'referral';
      if (/^(display|banner|cpm|affiliate|paid|cpv|video)$/.test(m)) return 'paid_other';
      if (/^(qr|offline|print|expo|event)$/.test(m)) return 'offline';
      return 'unassigned';
    }
    if (s) {
      if (AI.test(sh_) || /^(chatgpt|openai|perplexity|gemini|copilot|claude|deepseek|kimi|doubao)/.test(s)) return 'ai_search';
      if (SEARCH.test(sh_) || /^(google|bing|baidu|yandex|duckduckgo)$/.test(s)) return 'organic_search';
      if (SOCIAL.test(sh_) || SOCIAL_SRC.test(s)) return 'organic_social';
      return 'unassigned';
    }
    if (!ref) return 'direct';
    if (AI.test(ref)) return 'ai_search';
    if (MAIL.test(ref)) return 'email';
    if (SEARCH.test(ref)) return 'organic_search';
    if (SOCIAL.test(ref)) return 'organic_social';
    if (B2B.test(ref)) return 'b2b_platform';
    return 'referral';
  }

  // ---------- 访客、会话、触点 ----------
  var cs, vid, sess, ft, tp;
  function referrerHost() {
    try { var h = new URL(document.referrer).hostname.toLowerCase(); return h; } catch (e) { return ''; }
  }
  function isInternal(h) { return h && h.replace(/^www\./, '') === HOST; }
  function readUrl() {
    var q = new URLSearchParams(location.search), utm = {}, click = null;
    ['source', 'medium', 'campaign', 'term', 'content'].forEach(function (k) {
      var v = q.get('utm_' + k); if (v) utm[k] = scrub(v, 256);
    });
    if (cs.ads) CLICK_IDS.some(function (k) {
      var v = q.get(k); if (v && /^[A-Za-z0-9_\-.~]{1,512}$/.test(v)) { click = { type: k, value: v }; return true; } return false;
    });
    var pt = q.get('hd_pt');
    return { utm: utm, click: click, pt: pt && /^[A-Za-z0-9_\-]{1,64}$/.test(pt) ? pt : null };
  }
  function makeTouch(now, u, ref) {
    var t = {
      touchpoint_id: uuid(), touch_time: sh(now), touch_seq: 0,
      channel_group: channel(u.utm, u.click, ref), landing_path: cleanPath(location.pathname), device_type: device()
    };
    ['source', 'medium', 'campaign', 'term', 'content'].forEach(function (k) { if (u.utm[k]) t[k] = u.utm[k]; });
    if (!t.source && ref) t.source = ref;
    if (ref) t.referrer_host = ref;
    if (u.click) { t.click_id_type = u.click.type; t.click_id_value = u.click.value; }
    if (u.pt) t.post_track_code = u.pt;
    return t;
  }
  function identity() {
    var now = Date.now();
    vid = getCookie('_hd_vid');
    var had = /^[0-9a-f-]{36}$/.test(vid || '');
    if (!had) vid = uuid();
    // 老装法：每次重写，365 天。有 auto：395 天；服务器会续写的站（vidServer），已经有了就不重写
    // （脚本写的 Cookie 在 Safari 上最多留 7 天，重写会把服务器写的那一份换短）
    if (!C.auto) setCookie('_hd_vid', vid, Y365);
    else if (!had || !C.vidServer) setCookie('_hd_vid', vid, D395);

    var ref = referrerHost(); if (isInternal(ref)) ref = '';
    var u = readUrl(), hasCampaign = !!(u.utm.source || u.utm.medium || u.click || u.pt);
    var s = jget('_hd_sid');
    var expired = !s || !s.id || now - s.last > SESSION_IDLE || s.day !== shDay(now);
    tp = (lsGet('hd_tp') || []).filter(function (t) { return now - Date.parse(t.touch_time) <= D90; });
    var newTouch = expired || hasCampaign || (ref && !isInternal(ref) && expired);
    if (expired) s = { id: uuid(), last: now, day: shDay(now) };
    s.last = now; s.g = s.g | 0; sess = s;
    setCookie('_hd_sid', JSON.stringify(s), SESSION_IDLE);

    ft = jget('_hd_ft');
    if (newTouch) {
      var t = makeTouch(now, u, ref);
      var last = tp[tp.length - 1];
      // 同一会话里同一来源重复落地，不算新触点
      if (!(last && !expired && last.channel_group === t.channel_group && last.source === t.source && last.campaign === t.campaign)) {
        t.touch_seq = last ? last.touch_seq + 1 : 0;
        tp.push(t); if (tp.length > 20) tp = tp.slice(-20);
        lsSet('hd_tp', tp);
      }
      if (!ft || !ft.time) { // 首次触点写入后永不覆盖
        ft = { time: t.touch_time, channel_group: t.channel_group, landing_path: t.landing_path, device: t.device_type };
        ['source', 'medium', 'campaign', 'term', 'content', 'referrer_host'].forEach(function (k) { if (t[k]) ft[k] = t[k]; });
        if (C.auto && t.click_id_type) ft.click_id_type = t.click_id_type; // 只记类型，不记编号的值
        setCookie('_hd_ft', JSON.stringify(ft), Y365);
      }
    }
  }
  function attribution(full) {
    var a = {};
    if (ft) {
      ['time', 'source', 'medium', 'campaign', 'term', 'content', 'channel_group', 'landing_path', 'referrer_host'].forEach(function (k) { if (ft[k] != null) a['ft_' + k] = ft[k]; });
      if (ft.device) a.ft_device = ft.device;
    }
    var lt = tp[tp.length - 1];
    if (lt) {
      a.lt_time = lt.touch_time; a.lt_channel_group = lt.channel_group;
      ['source', 'medium', 'campaign', 'term', 'content', 'landing_path', 'referrer_host'].forEach(function (k) { if (lt[k] != null) a['lt_' + k] = lt[k]; });
      if (lt.post_track_code) a.post_track_code = lt.post_track_code;
    }
    if (cs.ads) {
      for (var i = tp.length - 1; i >= 0; i--) if (tp[i].click_id_type && !a[tp[i].click_id_type]) a[tp[i].click_id_type] = tp[i].click_id_value;
      if (C.auto) {
        if (lt && lt.click_id_type) a.lt_click_id_type = lt.click_id_type;
        if (ft && ft.click_id_type) a.ft_click_id_type = ft.click_id_type;
      }
    }
    if (full && tp.length) a.touch_path = tp.map(function (t) {
      var c = {}; for (var k in t) if (k !== 'device_type' && (cs.ads || (k !== 'click_id_type' && k !== 'click_id_value'))) c[k] = t[k];
      return c;
    });
    return a;
  }

  // ---------- 事件发送 ----------
  var queue = [], timer = null;
  // 按路径规则取第一个匹配的值；都不匹配用默认值。写坏的规则跳过
  function fromRules(rules, p, dflt) {
    rules = rules || [];
    for (var i = 0; i < rules.length; i++) {
      try { if (new RegExp(rules[i][0]).test(p)) return rules[i][1]; } catch (e) {}
    }
    return dflt;
  }
  // 多语言前缀：第一段是配置里的语言前缀（不分大小写）时，返回去掉前缀的路径和这种语言；服务器端是同一个算法
  function langSplit(p) {
    var L = C.langPrefixes, m = L && p.match(/^\/([A-Za-z-]+)(?=\/|$)/), k = m && m[1].toLowerCase();
    if (k && Object.prototype.hasOwnProperty.call(L, k)) return { path: p.slice(m[0].length) || '/', lang: L[k] };
    return { path: p, lang: C.lang };
  }
  // 有 auto 时页面类型的取法：服务器直接给的 → 脚本标签上的标记 → 路径规则 → 默认值。
  // 404 的开关关着时，前两样里的 not_found 不用；换过路径以后前两样说的是刚加载的那一页，先按路径规则取，规则取不到再用服务器给的
  function autoPageType(p) {
    var nf = C.auto.notFound, a = C.pageType, b = TAG_PT, r;
    if (a === 'not_found' && !nf) a = '';
    if (b === 'not_found' && !nf) b = '';
    if (!navigated && (a || b)) return a || b;
    r = fromRules(C.pageTypeRules, p, C.pageTypeDefault);
    return r || (a !== 'not_found' ? a : '') || 'list'; // 都取不到（第一页是 404、又没有路径规则）时按普通页面算，和服务器给不出类型时一样
  }
  var pageNow = null; // 给上一页补发离开页面时，临时指回上一页
  // 服务器给了页面类型就用它；没给时按配置里的路径规则推断
  function page() {
    if (pageNow) return pageNow;
    var full = cleanPath(location.pathname), s = langSplit(full);
    return {
      page_path: full, page_type: C.auto ? autoPageType(s.path) : C.pageType || fromRules(C.pageTypeRules, s.path, C.pageTypeDefault),
      content_group: fromRules(C.contentGroupRules, s.path, C.contentGroup), page_language: s.lang
    };
  }
  function track(name, props, custom) {
    if (!cs || !cs.analytics) return;
    var e = {
      event_id: uuid(), event_name: name, event_time: sh(), visitor_id: vid, session_id: sess.id,
      device_type: device(), browser: browserFamily(), os: osFamily(), consent_analytics: true, consent_ads: !!cs.ads,
      has_pointer: !!(sess.g & 1), has_key: !!(sess.g & 2), has_touch: !!(sess.g & 4), webdriver: navigator.webdriver === true,
      page: page(), attribution: attribution(false), properties: props || {}
    };
    var ga = gaClientId(); if (ga) e.ga_client_id = ga;
    var lg = visitorLang(); if (lg) e.visitor_language = lg;
    if (internal) e.is_internal = true;
    if (custom) e.custom = custom; // 自定义事件：tag = 页面标注
    queue.push(e);
    if (queue.length >= 10) flush(); else if (!timer) timer = setTimeout(flush, 1500);
  }
  function post(batch, beacon) {
    // 每次要发时才看能不能带 ip 标记：等着重发的时候，访客可能点了"拒绝"
    function make() { return JSON.stringify(ipOk() ? { events: batch, ip: 1 } : { events: batch }); }
    var body = make(), cred = C.auto ? 'same-origin' : 'omit'; // 老装法不带 Cookie
    if (beacon && navigator.sendBeacon) {
      return navigator.sendBeacon(C.endpoint, new Blob([body], { type: 'application/json' }));
    }
    return fetch(C.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: body.length < 60000, credentials: cred })
      .then(function (r) {
        if (C.auto) sweep(); // 应答可能带着续写的访客 Cookie；访客这时已经点了"拒绝"的话，马上删掉
        if (r.status >= 500 || r.status === 429) throw new Error(r.status);
      })
      .catch(function () { // 短时重试同一批（同一 event_id，服务端按 ID 去重）
        setTimeout(function () {
          fetch(C.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: make(), credentials: cred }).then(function () { if (C.auto) sweep(); }).catch(function () {});
        }, 5000);
      });
  }
  function flush(beacon) {
    clearTimeout(timer); timer = null;
    while (queue.length) post(queue.splice(0, 20), beacon);
  }

  // ---------- 真人信号：这次访问有没有鼠标、键盘、触摸动作。只记"有没有"，不记动作内容 ----------
  // 记在会话 Cookie 里（g：1 鼠标，2 键盘，4 触摸），同一次访问换页后仍然算数。
  var SIG = { mousemove: 1, mousedown: 1, wheel: 1, keydown: 2, touchstart: 4 };
  function bindSignals() {
    Object.keys(SIG).forEach(function (n) {
      var h = function (e) {
        if (e.isTrusted === false) return; // 页面脚本自己派发的事件不算
        removeEventListener(n, h, true);
        sess.g |= SIG[n];
        // 只在 Cookie 里还是这次访问时才写回：别的标签页可能已经开了新的访问，不能把它盖掉
        var c = jget('_hd_sid');
        if (c && c.id === sess.id) { c.g = (c.g | 0) | sess.g; setCookie('_hd_sid', JSON.stringify(c), SESSION_IDLE); }
      };
      addEventListener(n, h, { capture: true, passive: true });
    });
  }

  // ---------- 离开页面：页面第一次切到后台或关闭时发一次 ----------
  // time_on_page 是到那一刻为止页面在前台的秒数；scroll_depth 是最深滚到哪一档，没滚过记 0。
  var READ_SEC = 30; // "读完"的停留门槛。30 秒
  var shownAt = 0, shownMs = 0, depth = 0, scrolled = false, scrollAt = 0, left = false;
  function measureScroll() {
    var d = document.documentElement, b = document.body || d;
    var h = Math.max(d.scrollHeight, b.scrollHeight), seen = (window.pageYOffset || d.scrollTop || 0) + (window.innerHeight || d.clientHeight);
    var pct = h > 0 ? seen / h * 100 : 0, lv = pct >= 90 ? 90 : pct >= 75 ? 75 : pct >= 50 ? 50 : pct >= 25 ? 25 : 0;
    if (lv > depth) depth = lv;
  }
  function bindLeave() {
    if (document.visibilityState !== 'hidden') shownAt = Date.now();
    addEventListener('scroll', function () {
      var n = Date.now(); scrolled = true;
      if (n - scrollAt >= 200) { scrollAt = n; measureScroll(); }
    }, { passive: true });
  }
  function leave() {
    if (!started || left) return;
    left = true;
    if (C.auto && !C.auto.leave) return;
    if (shownAt) shownMs += Date.now() - shownAt;
    if (scrolled) measureScroll();
    var sec = Math.max(0, Math.min(86400, Math.round(shownMs / 1000)));
    track('page_leave', { time_on_page: sec, scroll_depth: depth, read_complete: depth === 90 && sec >= READ_SEC });
  }
  addEventListener('pagehide', function () { leave(); flush(true); });
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { leave(); flush(true); }
    else if (started && !left) shownAt = Date.now(); // 页面是在后台打开的：切到前台才开始计时
  });

  // ---------- 单页应用换网址（只在有 auto 时启用）----------
  // 只有路径变了才补记（只是查询参数或 # 变了不算：筛选、翻页不该算新的一页）。补记之前先给上一页发一次离开页面，再把计时清零重来。
  // 访问编号、来源都不动。包 pushState / replaceState 时保留原函数的 this 和返回值，自己的部分出错自己吞掉。
  function bindHistory() {
    var lastPath = location.pathname, lastPage = page();
    function changed() {
      if (location.pathname === lastPath) return;
      pageNow = lastPage;
      try { leave(); } finally { pageNow = null; }
      lastPath = location.pathname; navigated = true; gtmN = 0; copied = {};
      left = false; shownMs = 0; depth = 0; scrolled = false; scrollAt = 0;
      shownAt = document.visibilityState !== 'hidden' ? Date.now() : 0;
      // 访问还在继续：把访问 Cookie 的有效期往后推（只在 Cookie 里还是这次访问时才写，别的标签页可能已经开了新的访问）
      var c = jget('_hd_sid');
      if (c && c.id === sess.id) { c.last = Date.now(); c.g = (c.g | 0) | sess.g; setCookie('_hd_sid', JSON.stringify(c), SESSION_IDLE); }
      lastPage = page();
      track('page_view', {});
    }
    ['pushState', 'replaceState'].forEach(function (k) {
      var orig = history[k];
      if (typeof orig !== 'function') return;
      history[k] = function () {
        var r = orig.apply(this, arguments);
        try { changed(); } catch (e) {}
        return r;
      };
    });
    addEventListener('popstate', function () { try { changed(); } catch (e) {} });
  }

  // ---------- 触发 ----------
  function position(el) {
    var rules = C.positionRules || [];
    for (var i = 0; i < rules.length; i++) {
      try { if (el.closest(rules[i][0])) return rules[i][1]; } catch (e) {}
    }
    if (el.closest('header,[role=banner],.wp-block-template-part[class*=header]')) return 'header';
    if (el.closest('footer,[role=contentinfo]')) return 'page_footer';
    if (el.closest('aside,[role=complementary]')) return 'sidebar';
    return 'page_content';
  }
  function bindClicks() {
    document.addEventListener('click', function (e) {
      if (!e.target.closest) return;
      var el = e.target.closest('a,button');
      if (el && /^tel:/i.test(el.getAttribute('href') || '')) { track('phone_click', { contact_position: position(el) }); return; }
      // 咨询按钮不一定是链接或按钮（官网文章里的旧按钮是带 onclick 的普通元素）：点到的链接/按钮本身不是咨询按钮时，再往外找
      if (C.ctaSelector && !(el && el.matches(C.ctaSelector))) el = e.target.closest(C.ctaSelector);
      if (C.ctaSelector && el) {
        track('cta_click', {
          cta_label: scrub(el.getAttribute('data-hd-cta') || el.textContent, 128) || 'cta',
          cta_position: position(el), cta_destination: (el.href || location.href).split(/[?#]/)[0]
        });
      }
    }, true);
  }

  // ---------- 自动采集的点击：只在配置里有 auto 时启用，没有时走上面的 bindClicks ----------
  // 一次点击按固定的顺序看，认到一种就停，最多记一个事件：
  //   页面标注 → 电话 → 邮箱 → WhatsApp → 咨询按钮（规则先于文字）→ 文件下载 → 站外点击
  // 电话、邮箱、WhatsApp 的链接，对应的开关关着时什么都不记，也不往后落到"站外点击"（WhatsApp 链接的路径就是号码）。
  // 只读不拦：不调 preventDefault / stopPropagation，自己出错自己吞掉。号码、邮箱地址、查询参数都不进事件。
  var STD_EVENTS = ' page_view page_leave phone_click wechat_qr_view cta_click inquiry_open form_start search_site chat_start chat_message' +
    ' outbound_click file_download email_click whatsapp_click contact_copy generate_lead lead_received qualify_lead lead_rejected' +
    ' sales_accepted close_convert_lead video_play video_complete form_error web_vitals js_error ';
  var TAG_STD = { cta_click: 'cta', whatsapp_click: 'whatsapp', email_click: 'email', phone_click: 'phone', inquiry_open: '' }; // 页面标注里能写的标准事件 → 管它的开关
  var TAG_SKIP = ' event cta form wechat consent-open accept reject '; // 这几个 data-hd-* 另有用处，不算自定义事件的参数
  function cut(s, n) { return Array.from ? Array.from(s).slice(0, n).join('') : s.slice(0, n); } // 按字符截，不把一个表情截成两半
  function linkUrl(a) { try { var u = new URL(a.href); return /^https?:$/.test(u.protocol) ? u : null; } catch (e) { return null; } }
  function bare(h) { return String(h || '').toLowerCase().replace(/^www\./, ''); }
  function decPath(p) { try { return decodeURIComponent(p); } catch (e) { return p; } }
  function isWa(u) { var h = bare(u.hostname); return h === 'wa.me' || h === 'whatsapp.com' || /\.whatsapp\.com$/.test(h); } // api.、web.、chat.whatsapp.com 都算
  // 自定义事件的名字不能把号码带进来：一段只有数字和下划线的字里有 7 个以上数字（如 call_86_138_0000_0000），就不记。服务器上是同一条
  function numName(s) { var m = s.match(/[0-9_]+/g) || [], i; for (i = 0; i < m.length; i++) if (m[i].replace(/_/g, '').length >= 7) return true; return false; }
  // 自定义事件的参数里，键一看就是个人信息的（称呼、账号、联系方式、令牌、哈希），整项不取。服务器上是同一条（HUDAN_PII_KEY）
  var PII_KEY = /e_?mail|phone|mobile|whatsapp|wechat|passw|pwd|token|secret|(first|last|full|user|customer|contact|buyer|nick|real|sur|given|family)_?name|(^|_)(tel|qq|addr|address|uid|user_?id|client_?id|ip|md5|sha\d*|hash|hashed)(_|$)/;
  // 咨询按钮点了以后去哪：不带查询参数；WhatsApp 的链接不取（路径就是号码），电话、邮箱的链接本来就不是网址，都用当前页
  function ctaDest(el) {
    var u = el.href ? linkUrl(el) : null;
    return (u && !isWa(u) ? u.href : location.href).split(/[?#]/)[0];
  }
  function ctaProps(el, how) {
    return { cta_label: scrub(el.getAttribute('data-hd-cta') || el.textContent, 128) || 'cta', cta_position: position(el), cta_destination: ctaDest(el), cta_match: how };
  }
  // 规则认的咨询按钮：配置里原有的选择器，或后台配的规则。两条分开试，写坏的那条跳过
  function ctaByRule(t) {
    var s = [C.ctaSelector, C.ctaRule], i, el;
    for (i = 0; i < s.length; i++) {
      if (s[i]) { try { el = t.closest(s[i]); if (el) return el; } catch (e) {} }
    }
    return null;
  }
  // 按文字猜的咨询按钮：只看链接、按钮和 role=button 的元素；同意弹窗里的、询盘表单里的提交按钮不算（后者会记成开始填表和询盘）。
  // 文字里含配置的任何一个词就算；去往本站"联系"页面的链接也算。
  function ctaByText(t) {
    var el = t.closest('a,button,[role=button]'), W = C.ctaWords || [], i, inForm = false;
    if (!el || el.closest('[data-hd-accept],[data-hd-reject],[data-hd-consent-open]') || (banner && banner.contains(el))) return null;
    if (el.tagName === 'BUTTON' && el.type === 'submit') { try { inForm = !!el.closest(FORM_SEL); } catch (e) {} }
    if (inForm) return null;
    var txt = scrub(el.textContent, 128).toLowerCase();
    for (i = 0; i < W.length; i++) if (W[i] && txt.indexOf(W[i]) >= 0) return el;
    var u = el.tagName === 'A' && el.href ? linkUrl(el) : null;
    return u && bare(u.hostname) === HOST && /contact|lianxi|联系/i.test(decPath(u.pathname)) ? el : null;
  }
  // 自定义事件的参数：这个元素上的 data-hd-<键>，键里的 - 换成 _，按出现的顺序最多取 10 个，值截到 100 个字符；空的、像邮箱或电话的不取
  function tagProps(el) {
    var o = {}, n = 0, at = el.attributes, i, k, v;
    for (i = 0; i < at.length && n < 10; i++) {
      if (at[i].name.indexOf('data-hd-') !== 0) continue;
      k = at[i].name.slice(8);
      if (TAG_SKIP.indexOf(' ' + k + ' ') >= 0) continue;
      k = k.replace(/-/g, '_');
      if (!/^[a-z][a-z0-9_]{0,39}$/.test(k) || PII_KEY.test(k)) continue;
      v = String(at[i].value).replace(/\s+/g, ' ').trim();
      if (!v || scrub(v, 1e5) !== v) continue;
      o[k] = cut(v, 100); n++;
    }
    return o;
  }
  var tagWarned = false;
  // 页面标注（data-hd-event="名字"）。返回 true = 这次点击到此为止；false = 当没写，接着往下看
  function tagged(el, A) {
    var name = (el.getAttribute('data-hd-event') || '').trim();
    if (Object.prototype.hasOwnProperty.call(TAG_STD, name)) {
      if (name === 'cta_click') { if (!A.cta) return false; track(name, ctaProps(el, 'tag')); return true; }
      if (!TAG_STD[name] || A[TAG_STD[name]]) track(name, { contact_position: position(el) });
      return true;
    }
    if (STD_EVENTS.indexOf(' ' + name + ' ') >= 0) return false; // 别的标准事件名（如 generate_lead 只能由服务器产生）：这个标注不起作用
    if (/^[a-z0-9_]{1,40}$/.test(name) && !numName(name)) { track(name, tagProps(el), 'tag'); return true; }
    if (!tagWarned && window.console && console.warn) {
      tagWarned = true;
      console.warn('[hudan] data-hd-event 的名字只能用小写字母、数字、下划线，最长 40 个字符：' + name.slice(0, 60));
    }
    return false;
  }
  function autoClick(e) {
    var t = e.target, A = C.auto;
    if (e.isTrusted === false || !t || !t.closest) return; // 页面脚本自己派发的点击不算
    var tag = t.closest('[data-hd-event]');
    if (tag && tagged(tag, A)) return;
    var a = t.closest('a[href]'), href = a ? a.getAttribute('href') || '' : '', u = a ? linkUrl(a) : null, el;
    if (/^\s*tel:/i.test(href)) { if (A.phone) track('phone_click', { contact_position: position(a) }); return; }
    if (/^\s*mailto:/i.test(href)) { if (A.email) track('email_click', { contact_position: position(a) }); return; }
    if (/^\s*whatsapp:/i.test(href) || (u && isWa(u))) { if (A.whatsapp) track('whatsapp_click', { contact_position: position(a) }); return; }
    if (A.cta) {
      el = ctaByRule(t);
      // 模板里用 data-hd-cta 标好的按钮算"标注"认的，后台规则选中的算"规则"认的
      if (el) { track('cta_click', ctaProps(el, el.hasAttribute('data-hd-cta') ? 'tag' : 'rule')); return; }
      el = A.ctaGuess ? ctaByText(t) : null;
      if (el) { track('cta_click', ctaProps(el, 'text')); return; }
    }
    if (!u) return;
    var path = decPath(u.pathname), file = path.slice(path.lastIndexOf('/') + 1), m = /\.([A-Za-z0-9]{1,8})$/.exec(file);
    var host = u.hostname.toLowerCase(), off = bare(host) !== HOST && /^[a-z0-9.\-]{1,253}$/.test(host), fp;
    if (A.download && m && (C.downloadExt || []).indexOf(m[1].toLowerCase()) >= 0) {
      fp = { file_name: scrub(file, 128), file_extension: m[1].toLowerCase(), link_position: position(a) };
      if (off) fp.outbound_domain = host; // 站外的文件：带上是哪个站
      track('file_download', fp);
      return;
    }
    if (A.outbound && off) {
      track('outbound_click', { outbound_domain: host, outbound_path: scrub(path, 512) || '/', link_position: position(a) });
    }
  }
  function bindAuto() {
    document.addEventListener('click', function (e) { try { autoClick(e); } catch (x) {} }, true);
    // 复制联系方式：选中的文字去掉首尾空格后，整段就是一个邮箱或一个电话才算；只记是哪一种，内容不记；同一页同一种只记一次
    if (C.auto.copy) document.addEventListener('copy', function (e) {
      try {
        if (e.isTrusted === false) return;
        var s = String(window.getSelection ? getSelection() : '').trim(), k = null;
        if (s.length <= 254 && /^[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}$/i.test(s)) k = 'email';
        else if (s.length <= 25 && /^\+?\d[\d\s\-().]{6,}\d$/.test(s)) k = 'phone';
        if (!k || copied[k]) return;
        copied[k] = true;
        track('contact_copy', { contact_type: k });
      } catch (x) {}
    }, true);
  }
  function bindWechat() {
    if (!C.wechatSelector || !('IntersectionObserver' in window)) return;
    var els = document.querySelectorAll(C.wechatSelector); if (!els.length) return;
    var seen = false;
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (x) {
        if (x.isIntersecting && !seen) { seen = true; track('wechat_qr_view', { contact_position: position(x.target) }); io.disconnect(); }
      });
    }, { threshold: 0.5 });
    els.forEach(function (el) { io.observe(el); });
  }
  var FORM_SEL = C.formSelector || 'form.contact-form, .wp-block-jetpack-contact-form form, form.jetpack-contact-form, form.wpcf7-form, form.wpforms-form';
  function formId() { return C.formId || 'jetpack:' + (C.postId || 'unknown'); }
  // 迅睿新装的站（formIdBy 是 action）：表单编号按每张表单自己的来取，和服务器给询盘事件的编号是同一个写法（xunrui:<表名，小写>）。
  // 先看 data-hd-form="<表名>"，再看提交地址里的 s=form&c=<表名>；都取不到用配置里的那一个
  function formIdOf(f) {
    if (C.auto && C.formIdBy === 'action') {
      var n = f.getAttribute('data-hd-form') || '', act = f.getAttribute('action') || '', m;
      if (!n && /[?&]s=form(&|$)/i.test(act) && (m = /[?&]c=([^&#]+)/i.exec(act))) n = m[1];
      if (/^[A-Za-z0-9_]{1,40}$/.test(n)) return 'xunrui:' + n.toLowerCase();
    }
    // WordPress 的 Contact Form 7、WPForms：和服务器给询盘的编号是同一个写法（includes/forms.php）
    if (!C.formId && f.classList.contains('wpcf7-form')) { var h = f.querySelector('input[name="_wpcf7"]'); if (h && /^\d+$/.test(h.value)) return 'cf7:' + h.value; }
    if (!C.formId && f.classList.contains('wpforms-form') && /^\d+$/.test(f.getAttribute('data-formid') || '')) return 'wpforms:' + f.getAttribute('data-formid');
    return formId();
  }
  // 表单位置：配置了按表单 name 的映射就查映射（用 getAttribute，免得被名叫 name 的输入框顶掉），查不到再按所在区域判断
  function formLocation(form) {
    var m = C.formLocationMap, n = form.getAttribute('name');
    return m && n && Object.prototype.hasOwnProperty.call(m, n) ? m[n] : position(form);
  }
  function ctxValue(form) {
    var c;
    if (!cs || !cs.analytics) c = { consent_analytics: false, consent_ads: false };
    else c = {
      consent_analytics: true, consent_ads: !!cs.ads, visitor_id: vid, session_id: sess.id,
      device_type: device(), browser: browserFamily(), os: osFamily(), visitor_language: visitorLang(),
      form_location: formLocation(form), attribution: attribution(true)
    };
    if (internal) c.is_internal = true;
    return JSON.stringify(c);
  }
  // 这张表单是不是提交到本站的。hd_ctx 里有访客编号、访问编号和来源，只能进本站的表单：
  // 提交到别的网站的表单（订阅框、支付表单）即使被选择器选中，也不往里放、不算"开始填表"。本站带不带 www 都算本站。
  function ownSite(form) {
    try { return new URL(form.getAttribute('action') || location.href, location.href).hostname.replace(/^www\./, '') === HOST; } catch (e) { return false; }
  }
  function putCtx(form) {
    if (!ownSite(form)) return;
    var i = form.querySelector('input[name="' + C.ctxField + '"]');
    if (!i) { i = document.createElement('input'); i.type = 'hidden'; i.name = C.ctxField; form.appendChild(i); }
    i.value = ctxValue(form);
  }
  function bindForms() {
    var started = {};
    document.addEventListener('focusin', function (e) {
      var f = e.target.closest && e.target.closest(FORM_SEL); if (f) putCtx(f);
    }, true);
    // 访客真的在表单里输入了内容才记"开始填写"（0.3.3 起）。弹窗打开时光标自动落进输入框、只是点了一下，都不算。
    // 同一页上位置不同的几张表单（按 name 映射时）各记一次。
    document.addEventListener('input', function (e) {
      var el = e.target;
      if (e.isTrusted === false || !el || el.type === 'hidden' || !el.value) return;
      var f = el.closest && el.closest(FORM_SEL); if (!f || !ownSite(f)) return;
      var k = formIdOf(f), loc = formLocation(f), sk = C.formLocationMap ? k + '|' + loc : k;
      if (started[sk]) return; started[sk] = true;
      putCtx(f);
      if (C.auto && !C.auto.formStart) return; // 开始填表的开关关着：来源快照照写，事件不发
      track('form_start', { form_id: k, form_location: loc });
    }, true);
    // 提交那一刻再写一次，保证快照是最新的
    document.addEventListener('submit', function (e) { var f = e.target.closest && e.target.closest(FORM_SEL); if (f) putCtx(f); }, true);
    // 有的表单不走 submit 事件（点按钮后用脚本序列化再提交，如迅睿）：在表单里点任何地方时也先写一次，赶在按钮自己的处理之前
    document.addEventListener('click', function (e) { var f = e.target.closest && e.target.closest(FORM_SEL); if (f) putCtx(f); }, true);
  }
  function searchEvent() {
    var n = C.searchResults, key = 's';
    if (C.auto) {
      if (!C.auto.search) return;
      // 服务器没有直接给结果数时，看脚本标签上的标记；搜索词从网址里它指的那个参数取
      if ((n === null || n === undefined) && TAG_SR) { n = Math.min(+TAG_SR, 1000000); key = TAG_SK; }
    }
    if (n === null || n === undefined) return;
    var term = key ? new URLSearchParams(location.search).get(key) : null;
    var p = { search_results: +n || 0 };
    if (term) { var t = scrub(term, 128); if (t) p.search_term = t; }
    track('search_site', p);
  }

  // ---------- 同时记录 GTM 自定义事件（只在 auto.gtm 开着时启用；关着时连 window.dataLayer 有没有都不看）----------
  // 网站推给 dataLayer 的 {event: '名字', …} 记成自定义事件（custom: 'gtm'）。只读不改：推进来的东西原样交给原来的 push，返回值不变，自己出错自己吞掉。
  // 名字先规范化：转小写，其他字符换成下划线，截到 40。gtm. 开头的、规范化以后和标准事件重名的、一个字母数字都没有的不记。
  // 参数只取文字、数字、布尔值（键同样规范化），最多 10 个，值截到 100 个字符；空的、像邮箱或电话的不取。
  // 每个页面最多记 20 条（单页应用换了路径从头数）。
  var gtmN = 0;
  function gtmKey(s) { return String(s).trim().toLowerCase().replace(/[^a-z0-9_]/g, '_').slice(0, 40); }
  function gtmEvent(o) {
    if (gtmN >= 20 || !cs || !cs.analytics || Object.prototype.toString.call(o) !== '[object Object]') return;
    var raw = o.event, has = Object.prototype.hasOwnProperty, p = {}, n = 0, name, k, key, v;
    if (typeof raw !== 'string' || /^\s*gtm\./i.test(raw)) return;
    name = raw.replace(/\s+/g, ' ').trim();
    if (scrub(name, 1e5) !== name) return; // 名字里带着邮箱或电话（比如拼出来的 'lead_' + 邮箱）：不记
    name = gtmKey(raw);
    if (!/[a-z0-9]/.test(name) || numName(name) || STD_EVENTS.indexOf(' ' + name + ' ') >= 0) return;
    for (k in o) {
      if (n >= 10) break;
      if (!has.call(o, k) || k === 'event' || /^gtm\./i.test(k)) continue;
      v = o[k];
      if (typeof v === 'number' ? !isFinite(v) : typeof v !== 'string' && typeof v !== 'boolean') continue; // 嵌套的对象、数组、函数、null 不取
      key = gtmKey(k);
      if (!/^[a-z]/.test(key) || PII_KEY.test(key) || has.call(p, key)) continue;
      v = String(v).replace(/\s+/g, ' ').trim();
      if (!v || scrub(v, 1e5) !== v) continue;
      p[key] = cut(v, 100); n++;
    }
    gtmN++;
    track(name, p, 'gtm');
  }
  // replay = 把已经在 dataLayer 里的也看一遍（页面一加载就推的事件不该漏）。访客后来才点"同意"时不回看：那些是同意之前发生的。
  // 页面上还没有 dataLayer 时先建一个空的（GTM 自己的装法是 window.dataLayer = window.dataLayer || []，晚加载时会接着用这一个）。
  function bindGtm(replay) {
    var dl = window.dataLayer, orig, i, n;
    if (dl === undefined || dl === null) dl = window.dataLayer = [];
    if (typeof dl.push !== 'function') return;
    if (replay) for (i = 0, n = dl.length >>> 0; i < n; i++) { try { gtmEvent(dl[i]); } catch (e) {} }
    orig = dl.push;
    dl.push = function () {
      var r = orig.apply(this, arguments), j;
      for (j = 0; j < arguments.length; j++) { try { gtmEvent(arguments[j]); } catch (e) {} }
      return r;
    };
  }

  var started = false;
  // late = 访客刚点了"同意"才启动（不是页面一加载就启动）
  function start(late) {
    cs = consentState(); if (!cs.analytics || started) return;
    started = true;
    identity();
    track('page_view', {});
    bindSignals(); bindLeave();
    if (C.auto) { bindAuto(); bindHistory(); if (C.auto.gtm) bindGtm(!late); } else bindClicks();
    bindWechat(); searchEvent();
  }

  function boot() {
    cs = consentState();
    // 访客没同意追踪，访客 Cookie 却还在（服务器的应答比"拒绝"晚到，把它写了回来）：删掉
    if (C.auto && !cs.analytics && getCookie('_hd_vid')) delCookie('_hd_vid');
    readInternal();
    bindForms(); // 拒绝追踪时也要写入"未同意"的快照，表单询盘照常入账
    if (!NO_UI) {
      addSettingsLink();
      var d = decision();
      if (!cs.decided || (C.ip && d && d.a && !(d.v >= 2))) showBanner(); // 以前看着"不保存 IP"点过同意的，重新问一次
    }
    if (cs.analytics) start();
    // 页面一加载完就先给每张表单写一份快照：有的站点提交时最后一步是脚本调原生 form.submit()（不触发 submit 事件，
    // 如官网的验证码脚本），也可能完全不经过点击和聚焦；之后聚焦、点击、提交时还会各刷新一次。
    try { Array.prototype.forEach.call(document.querySelectorAll(FORM_SEL), putCtx); } catch (e) {}
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
