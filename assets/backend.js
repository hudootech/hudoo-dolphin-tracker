/* 二维码生成。只做字节模式、纠错等级 M（脏了、破了 15% 左右还读得出），版本 1 到 40 里自动选放得下的最小的那个。
   不依赖任何外面的东西。打包时并进 backend.html。
   HDQR.make(文字, 掩码)  返回 { size 边长几格, version 版本, mask 用的掩码, get(x, y) 这一格是不是黑的 }；文字超过 2331 个字节放不下，返回 null。
                          掩码不给就自己挑（0 到 7 里花纹最均匀的），给了是测试用的。
   HDQR.draw(canvas, 文字, 每格几个像素, 四周留白几格)  画到 canvas 上；画成了返回 true，放不下返回 false。
   做法照二维码标准（ISO/IEC 18004）。 */
(function (root) {
  'use strict';
  // 纠错等级 M 下，各版本每块的纠错码字数、分成几块（标准里的表）
  var ECC = [10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
  var BLOCKS = [1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49];

  // 一个版本里能放数据和纠错的格子数（去掉定位角、定位线、校正图形、格式和版本信息）
  function rawModules(v) {
    var r = (16 * v + 128) * v + 64, n;
    if (v >= 2) { n = Math.floor(v / 7) + 2; r -= (25 * n - 10) * n - 55; if (v >= 7) r -= 36; }
    return r;
  }
  function dataCodewords(v) { return Math.floor(rawModules(v) / 8) - ECC[v - 1] * BLOCKS[v - 1]; }
  // 文字 → UTF-8 字节。文字里有不成对的代理字符时返回 null
  function utf8(s) {
    var e, out = [], i;
    try { e = unescape(encodeURIComponent(String(s))); } catch (x) { return null; }
    for (i = 0; i < e.length; i++) out.push(e.charCodeAt(i));
    return out;
  }
  // 纠错码（里德-所罗门码，GF(256)，本原多项式 0x11D）
  function mul(x, y) { var z = 0, i; for (i = 7; i >= 0; i--) { z = (z << 1) ^ ((z >>> 7) * 0x11D); z ^= ((y >>> i) & 1) * x; } return z; }
  function divisor(deg) {
    var r = [], i, j, rt = 1;
    for (i = 0; i < deg - 1; i++) r.push(0);
    r.push(1);
    for (i = 0; i < deg; i++) {
      for (j = 0; j < r.length; j++) { r[j] = mul(r[j], rt); if (j + 1 < r.length) r[j] ^= r[j + 1]; }
      rt = mul(rt, 2);
    }
    return r;
  }
  function remainder(data, div) {
    var r = div.map(function () { return 0; });
    data.forEach(function (b) { var f = b ^ r.shift(); r.push(0); div.forEach(function (c, i) { r[i] ^= mul(c, f); }); });
    return r;
  }
  // 校正图形的中心坐标
  function alignAt(v) {
    if (v === 1) return [];
    var n = Math.floor(v / 7) + 2, step = v === 32 ? 26 : Math.ceil((v * 4 + 4) / (n * 2 - 2)) * 2, out = [6], pos;
    for (pos = 17 + 4 * v - 7; out.length < n; pos -= step) out.splice(1, 0, pos);
    return out;
  }
  // 掩码：哪些格子要反色
  var MASK = [
    function (x, y) { return (x + y) % 2 === 0; }, function (x, y) { return y % 2 === 0; }, function (x, y) { return x % 3 === 0; }, function (x, y) { return (x + y) % 3 === 0; },
    function (x, y) { return (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; }, function (x, y) { return x * y % 2 + x * y % 3 === 0; },
    function (x, y) { return (x * y % 2 + x * y % 3) % 2 === 0; }, function (x, y) { return ((x + y) % 2 + x * y % 3) % 2 === 0; }
  ];

  function make(text, forced) {
    var bytes = utf8(text), v, cc, i, j;
    if (!bytes) return null;
    for (v = 1; v <= 40; v++) { cc = v < 10 ? 8 : 16; if (4 + cc + bytes.length * 8 <= dataCodewords(v) * 8) break; }
    if (v > 40) return null;

    // 1. 数据：模式（字节）、长度、内容、结束符，补满
    var bits = [], push = function (val, n) { for (var k = n - 1; k >= 0; k--) bits.push((val >>> k) & 1); };
    push(4, 4); push(bytes.length, cc);
    bytes.forEach(function (b) { push(b, 8); });
    var cap = dataCodewords(v) * 8, pad;
    push(0, Math.min(4, cap - bits.length));
    push(0, (8 - bits.length % 8) % 8);
    for (pad = 0xEC; bits.length < cap; pad ^= 0xEC ^ 0x11) push(pad, 8);
    var cw = [];
    for (i = 0; i < bits.length; i += 8) cw.push(bits[i] << 7 | bits[i + 1] << 6 | bits[i + 2] << 5 | bits[i + 3] << 4 | bits[i + 4] << 3 | bits[i + 5] << 2 | bits[i + 6] << 1 | bits[i + 7]);

    // 2. 分块、算纠错码、交错着排
    var nb = BLOCKS[v - 1], el = ECC[v - 1], total = Math.floor(rawModules(v) / 8), nShort = nb - total % nb, shortLen = Math.floor(total / nb);
    var blocks = [], k = 0, div = divisor(el), dat, all = [];
    for (i = 0; i < nb; i++) {
      dat = cw.slice(k, k + shortLen - el + (i < nShort ? 0 : 1));
      k += dat.length;
      var ecc = remainder(dat, div);
      if (i < nShort) dat.push(0);   // 短的块补一个占位，好让各块一样长；下面交错时跳过它
      blocks.push(dat.concat(ecc));
    }
    for (i = 0; i < blocks[0].length; i++) for (j = 0; j < nb; j++) if (i !== shortLen - el || j >= nShort) all.push(blocks[j][i]);

    // 3. 画固定的图形
    var n = 17 + 4 * v, M = new Uint8Array(n * n), F = new Uint8Array(n * n);   // M 这一格黑不黑；F 这一格是不是固定图形（不放数据、不做掩码）
    var setF = function (x, y, dark) { M[y * n + x] = dark ? 1 : 0; F[y * n + x] = 1; };
    for (i = 0; i < n; i++) { setF(6, i, i % 2 === 0); setF(i, 6, i % 2 === 0); }
    [[3, 3], [n - 4, 3], [3, n - 4]].forEach(function (c) {
      for (var dy = -4; dy <= 4; dy++) for (var dx = -4; dx <= 4; dx++) {
        var d = Math.max(Math.abs(dx), Math.abs(dy)), x = c[0] + dx, y = c[1] + dy;
        if (x >= 0 && x < n && y >= 0 && y < n) setF(x, y, d !== 2 && d !== 4);
      }
    });
    var al = alignAt(v);
    al.forEach(function (ax, a) {
      al.forEach(function (ay, b) {
        if ((a === 0 && b === 0) || (a === 0 && b === al.length - 1) || (a === al.length - 1 && b === 0)) return;   // 三个定位角上不画
        for (var dy = -2; dy <= 2; dy++) for (var dx = -2; dx <= 2; dx++) setF(ax + dx, ay + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
      });
    });
    // 格式信息（纠错等级 M 的两位是 00，后面三位是掩码号，再加 10 位校验），两处各放一份
    var format = function (mask) {
      var rem = mask, t;
      for (t = 0; t < 10; t++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
      var b = (mask << 10 | rem) ^ 0x5412, bit = function (q) { return ((b >>> q) & 1) === 1; };
      for (t = 0; t <= 5; t++) setF(8, t, bit(t));
      setF(8, 7, bit(6)); setF(8, 8, bit(7)); setF(7, 8, bit(8));
      for (t = 9; t < 15; t++) setF(14 - t, 8, bit(t));
      for (t = 0; t < 8; t++) setF(n - 1 - t, 8, bit(t));
      for (t = 8; t < 15; t++) setF(8, n - 15 + t, bit(t));
      setF(8, n - 8, true);
    };
    format(0);
    if (v >= 7) {   // 版本信息（6 位版本号加 12 位校验），两处各放一份
      var rem = v;
      for (i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1F25);
      var vb = v << 12 | rem;
      for (i = 0; i < 18; i++) { var dark = ((vb >>> i) & 1) === 1, a = n - 11 + i % 3, b2 = Math.floor(i / 3); setF(a, b2, dark); setF(b2, a, dark); }
    }

    // 4. 把码字一位一位放进去：从右下角开始，两列一组，蛇形往上往下
    var idx = 0, right, vert, x, y;
    for (right = n - 1; right >= 1; right -= 2) {
      if (right === 6) right = 5;
      for (vert = 0; vert < n; vert++) {
        for (j = 0; j < 2; j++) {
          x = right - j;
          y = ((right + 1) & 2) === 0 ? n - 1 - vert : vert;
          if (!F[y * n + x] && idx < all.length * 8) { M[y * n + x] = (all[idx >>> 3] >>> (7 - (idx & 7))) & 1; idx++; }
        }
      }
    }

    // 5. 掩码：八种都试一遍，挑花纹最均匀的（扣分最少的）
    var flip = function (mask) { for (var yy = 0; yy < n; yy++) for (var xx = 0; xx < n; xx++) if (!F[yy * n + xx] && MASK[mask](xx, yy)) M[yy * n + xx] ^= 1; };
    var penalty = function () {
      var p = 0, dark = 0, yy, xx, run, col, line, pass, s;
      for (pass = 0; pass < 2; pass++) {   // 横着看一遍、竖着看一遍
        for (yy = 0; yy < n; yy++) {
          run = 0; col = -1; line = '';
          for (xx = 0; xx < n; xx++) {
            s = pass ? M[xx * n + yy] : M[yy * n + xx];
            line += s;
            if (s === col) { run++; if (run === 5) p += 3; else if (run > 5) p++; } else { col = s; run = 1; }
          }
          // 像定位角的一段（黑白黑黑黑白黑，一边有四个白格）
          for (xx = line.indexOf('10111010000'); xx >= 0; xx = line.indexOf('10111010000', xx + 1)) p += 40;
          for (xx = line.indexOf('00001011101'); xx >= 0; xx = line.indexOf('00001011101', xx + 1)) p += 40;
        }
      }
      for (yy = 0; yy < n - 1; yy++) for (xx = 0; xx < n - 1; xx++) {   // 2×2 同色的方块
        s = M[yy * n + xx];
        if (s === M[yy * n + xx + 1] && s === M[(yy + 1) * n + xx] && s === M[(yy + 1) * n + xx + 1]) p += 3;
      }
      for (xx = 0; xx < n * n; xx++) dark += M[xx];
      return p + (Math.ceil(Math.abs(dark * 20 - n * n * 10) / (n * n)) - 1) * 10;   // 黑白格的比例离一半越远扣得越多
    };
    var best = forced, low = Infinity, m, pen;
    if (!(best >= 0 && best <= 7)) {
      for (m = 0; m < 8; m++) { flip(m); format(m); pen = penalty(); if (pen < low) { low = pen; best = m; } flip(m); }
    }
    flip(best);
    format(best);
    return { size: n, version: v, mask: best, get: function (gx, gy) { return gx >= 0 && gy >= 0 && gx < n && gy < n && M[gy * n + gx] === 1; } };
  }

  function draw(canvas, text, scale, quiet) {
    var q = make(text), s = scale || 8, z = quiet == null ? 4 : quiet, x, y;
    if (!q) return false;
    canvas.width = canvas.height = (q.size + z * 2) * s;
    var c = canvas.getContext('2d');
    c.fillStyle = '#ffffff';
    c.fillRect(0, 0, canvas.width, canvas.height);
    c.fillStyle = '#000000';
    for (y = 0; y < q.size; y++) for (x = 0; x < q.size; x++) if (q.get(x, y)) c.fillRect((x + z) * s, (y + z) * s, s, s);
    return true;
  }

  root.HDQR = { make: make, draw: draw };
})(window);

;

(function () {
'use strict';
var HB = window.HD_BACKEND || {};
var API = HB.api || '';
var MANAGE = HB.manage || '';   // "体检与设置"的接口；没有就不显示这一栏
var NONCE = HB.nonce || '';     // 只有 WordPress 给
var LEAD = HB.lead || '';       // 标询盘分级的接口；没有就只能看
// 分享页（不登录、只读，见 share.php）：密钥在网址 # 后面的 k=，用请求头交给分享的数据接口。没有密钥的页面什么都拿不到
var SHARE = HB.share === true;
var SKEY = '';
if (SHARE) { var mk = /(?:^|&)k=([0-9a-f]{64})(?:&|$)/.exec(location.hash.slice(1)); SKEY = mk ? mk[1] : ''; }
var SHARE_TABS = ['channel', 'source', 'campaign', 'utm', 'click', 'links'];   // 分享页的"来源归因"能看的标签
// 每个请求都带的请求头。X-Requested-With 只有页面自己的脚本带得上，接口不理不带它的请求
function hdrs(extra) {
  var o = { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, k;
  if (NONCE) o['X-WP-Nonce'] = NONCE;
  if (SKEY) o['X-Hudan-Share'] = SKEY;
  for (k in (extra || {})) o[k] = extra[k];
  return o;
}

// ============================================================ 小工具（照搬看板）
var $ = function (id) { return document.getElementById(id); };
// 建一个元素。子内容一律当文字（文本节点）或已经建好的元素放进去，从不解析 HTML。
function h(tag, attrs) {
  var n = document.createElement(tag), k, v, i;
  for (k in (attrs || {})) {
    v = attrs[k];
    if (v == null || v === false) continue;
    if (k === 'class') n.className = v; else if (k === 'style') n.style.cssText = v; else if (k.slice(0, 2) === 'on') n.addEventListener(k.slice(2), v); else n.setAttribute(k, v === true ? '' : v);
  }
  var add = function (c) { if (c == null || c === false) return; if (Array.isArray(c)) c.forEach(add); else n.appendChild(typeof c === 'object' ? c : document.createTextNode(String(c))); };
  for (i = 2; i < arguments.length; i++) add(arguments[i]);
  return n;
}
var NS = 'http://www.w3.org/2000/svg';
function s(tag, attrs, parent, text) { var n = document.createElementNS(NS, tag), k; for (k in attrs) n.setAttribute(k, attrs[k]); if (text != null) n.textContent = text; if (parent) parent.appendChild(n); return n; }
function fill(node, kids) { node.textContent = ''; var add = function (k) { if (Array.isArray(k)) k.forEach(add); else if (k) node.appendChild(k); }; add(kids); return node; }
var fmt = function (n) { return Math.round(n).toLocaleString('en-US'); };
var pct = function (a, b, d) { return b > 0 ? (a / b * 100).toFixed(d == null ? 1 : d) + '%' : '—'; };
// 秒数 → 上海时间。tm 是"月-日 时:分"，hms 是"时:分:秒"
var sh = function (t) { return new Date((t + 8 * 3600) * 1000).toISOString(); };
var tm = function (t) { return sh(t).slice(5, 16).replace('T', ' '); };
var hms = function (t) { return sh(t).slice(11, 19); };
var dur = function (x) { x = Math.round(x); var m = Math.floor(x / 60); return m ? m + ' 分 ' + (x % 60) + ' 秒' : x + ' 秒'; };
var SMALL = 30, NONE = '(none)';
var small = function () { return h('span', { 'class': 'tag', title: '分母少于 ' + SMALL + '，这个比例只能当参考' }, '样本少'); };
var na = function (txt) { return h('span', { 'class': 'na' }, txt || '未采集'); };

// ============================================================ 名称
var CH = { seo: '自然搜索', sem: '付费搜索', ai_assistant: 'AI 助手', social_paid: '社媒付费', social_organic: '社媒自然', b2b_platform: 'B2B 平台', email: '邮件', referral: '外站引荐',
  direct: '直接访问', paid_other: '其他付费', offline: '线下', unassigned: '未归类', unknown: '没有来源信息' };
var EV = { page_view: '打开页面', page_leave: '离开页面', cta_click: '点咨询按钮', form_start: '开始填表', generate_lead: '提交询盘', outbound_click: '点站外链接', file_download: '下载文件', contact_copy: '复制联系方式', search_site: '站内搜索',
  whatsapp_click: '点 WhatsApp', email_click: '点邮箱', phone_click: '点电话', chat_start: '打开在线客服', chat_message: '客服首条消息', inquiry_open: '打开询盘弹窗', video_play: '播放视频', video_complete: '播完视频', wechat_qr_view: '看微信二维码' };
var DEV = { desktop: '电脑', mobile: '手机', tablet: '平板' };
var BR = { chrome: 'Chrome', safari: 'Safari', edge: 'Edge', firefox: 'Firefox', opera: 'Opera', samsung: '三星浏览器', wechat: '微信内置', other: '其他' };
var OSN = { windows: 'Windows', macos: 'macOS', ios: 'iOS', android: 'Android', linux: 'Linux', chromeos: 'ChromeOS', other: '其他' };
var regionName = null;
try { regionName = new Intl.DisplayNames(['zh-CN'], { type: 'region' }); } catch (e) {}
var DIMS = { channel: '渠道', ref: '来源', campaign: '广告系列', page: '看过页面', entry: '入口页', exit: '退出页', country: '国家', device: '设备', browser: '浏览器', os: '系统', event: '做过事件', vid: '访客' };
// 事件的中文名。自定义事件的名字是站点自己起的，可能恰好和对象自带的属性同名（如 constructor），所以只认 EV 自己的键
function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
function evName(n) { return own(EV, n) ? EV[n] : n; }
function labelOf(dim, v) {
  if (v === NONE) return '未采集';
  if (dim === 'channel') return CH[v] || v;
  if (dim === 'country') { try { return regionName && /^[A-Z]{2}$/.test(v) ? regionName.of(v) : v; } catch (e) { return v; } }
  if (dim === 'device') return DEV[v] || v;
  if (dim === 'browser') return BR[v] || v;
  if (dim === 'os') return OSN[v] || v;
  if (dim === 'event') return evName(v);
  if (dim === 'vid') return '编号 ' + String(v).slice(0, 8);
  return v;
}

// ============================================================ 状态
// 本周、上周、本月、上月：页面按上海时间的今天算出起止日期，按自定义日期向接口要。自定义：自己选起止日期。分享页没有这五项
var RANGES = [['7', '最近 7 天'], ['14', '最近 14 天'], ['30', '最近 30 天'], ['tw', '本周'], ['lw', '上周'], ['tm', '本月'], ['lm', '上月'], ['all', '全部'], ['custom', '自定义']];
var GRANS = [['day', '按天', '每天'], ['week', '按周', '每周'], ['month', '按月', '每月']];   // 走势图一格是多久
var WHOS = [['ext', '外部真人'], ['real', '含自己人'], ['all', '全部'], ['bot', '只看机器']];
var S = { view: HB.view === 'manage' && MANAGE ? 'manage' : 'overview', range: '30', from: '', to: '', who: 'ext', f: {}, tab: { source: 'channel', page: 'page', device: 'device' }, table: false, main: 'visitors', gran: 'day', more: {}, open: null, stab: 'channel', lgrade: null, lopen: null };
var D = null;          // 概览：最近一次接口应答的 data
var BODY = null;       // 概览：最近一次接口应答
var V = null;          // 访客轨迹：{ total, rows }，rows 是已经取回来的那些访问
var DET = {};          // 访问编号 => 这次访问的明细（取过的留着）
// 来源归因：九个标签。SRC 是"标签 => 最近一次取回来的 data"（时间、访客变了就清空）；SMODE 这个站的渠道现在由谁判；SPENDING 待归类有几组；SBUSY 渠道是不是正在重算
var STABS = [['channel', '渠道'], ['source', '来源'], ['campaign', '广告系列'], ['utm', 'UTM 明细'], ['click', '点击编号'], ['pending', '待归类'], ['generator', '链接生成器'], ['links', '链接台账'], ['rules', '渠道规则']];
if (SHARE) STABS = STABS.filter(function (t) { return SHARE_TABS.indexOf(t[0]) >= 0; });
var SRC = {}, SMODE = null, SPENDING = null, SBUSY = false;
// 这个栏目里的操作（都要有"体检与设置"的接口，没有就只能看）。
// OP：confirm 是等用户点"确定"的那件事 { text 说明, extra 另外要画的东西, ok 点确定时做什么 }；msg 是没做成时的话；busy 是正在向接口发请求
// G：链接生成器表单里填的东西；out 是刚生成的那条链接（接口的应答）；msg 是填得不对时的话
var OP = { confirm: null, msg: '', busy: false };
var G = { scene: '', source: '', medium: '', path: '/', campaign: '', content: '', term: '', note: '', out: null, msg: '', busy: false, copied: '' };
// 询盘：L 是列表 { total, grades, rows }；LDET 是"询盘编号 => 详情"（取过的留着）；LE 是点开的那条正在改的分级和备注
// 分级：每一级 [代号, 名字, 一句说明]
var GRADES = [['pending', '待判断', '还没有人判断过'], ['uql', 'UQL（无效）', '内容和业务不相关'], ['aql', 'AQL', '内容和业务相关'], ['mql', 'MQL', '市场部确认有联系人、有联系方式'],
  ['sql', 'SQL', '销售跟进后确认可以直接跟进'], ['won', '成交', '已经成交']];
var GNAME = {};
GRADES.forEach(function (g) { GNAME[g[0]] = g[1]; });
var L = null, LDET = {}, LE = { grade: '', note: '', msg: '', ok: false, busy: false };
var LEADS_PAGE = 50;
var EVD = null;   // 事件与转化：最近一次取回来的 data
var dirty = { overview: true, visits: true, leads: true, events: true };   // 筛选变了以后，哪一页的数据要重新取
var PAGE_SIZE = 20;
var PANEL_CAP = 100;    // 来源、页面、事件这些面板，接口最多给这么多行
var renders = 0, seq = 0, loading = false, timer = null, gone = false;
var AFTER = [];        // 要等节点放进页面、量到宽度之后才能画的图
// 体检与设置：items 体检的 7 项，probe 浏览器里检查要用的地址，set 接口给的设置，draft 页面上改了还没存的，done 这一栏画完没有（含浏览器里查的三项）
// 自动采集：opt 接口给的采集选项，odraft 页面上改了还没存的，omsg、obusy 同上面的 msg、busy
var M = { items: null, probe: null, set: null, draft: {}, msg: '', busy: false, saved: null, done: false, opt: null, odraft: {}, omsg: '', obusy: false,
  share: null, surl: '', sconfirm: null, sbusy: false, smsg: '', copied: false };   // 分享链接卡片：share 有没有、什么时候生成；surl 刚生成的网址（只显示这一次）；sconfirm 等确认的是 rotate 还是 revoke

function setCheck() {
  document.documentElement.dataset.check = JSON.stringify({ view: S.view, who: S.who, range: D ? D.range.mode : S.range, f: S.f, stats: D ? D.stats : null, online: D ? D.online : null,
    catching_up: BODY ? !!BODY.catching_up : null, visits: V ? { total: V.total, shown: V.rows.length, open: S.open } : null, renders: renders, loading: loading,
    share: MANAGE ? { exists: M.share ? M.share.exists : null, busy: M.sbusy, shown: !!M.surl } : null,
    manage: MANAGE ? { items: (M.items || []).map(function (it) { return { id: it.id, state: it.state }; }), saved: M.saved, done: M.done } : null,
    sources: S.view === 'sources' ? { tab: S.stab, mode: SMODE, pending: SPENDING, rows: SRC[S.stab] && SRC[S.stab].rows ? SRC[S.stab].rows.length : null, busy: SBUSY,
      op: { confirm: !!OP.confirm, busy: OP.busy || G.busy, msg: OP.msg }, gen: G.out ? G.out.url : null } : null,
    events: S.view === 'events' && EVD ? { events: EVD.events.length, funnel: EVD.funnel.map(function (f) { return f.visitors; }), pages: (EVD.lead_pages || []).length } : null,
    leads: S.view === 'leads' ? { total: L ? L.total : null, shown: L ? L.rows.length : null, open: S.lopen, grade: S.lgrade, busy: LE.busy, msg: LE.msg } : null });
}
function gate(msg) {      // 整页只剩一句话
  gone = true;
  if (timer) clearTimeout(timer);
  fill(document.body, [h('div', { 'class': 'gate' }, msg)]);
}
// 看谁、时间范围：每个栏目的请求都带。自定义时多带起止两个日期
function whenParts() {
  var r = S.range === 'custom' ? [S.from, S.to] : calRange(S.range), p = ['who=' + encodeURIComponent(S.who), 'range=' + (r ? 'custom' : encodeURIComponent(S.range))];
  if (r) p.push('from=' + r[0], 'to=' + r[1]);
  return p;
}
// 两页共用的条件：看谁、时间范围、筛选
function common() {
  var p = whenParts(), d;
  for (d in S.f) p.push('f_' + d + '=' + encodeURIComponent(S.f[d]));
  return p;
}
// 向数据接口要一次数据。成功时调 done(data, 整个应答)。后发的请求会让先发的作废。
function request(parts, done) {
  if (gone) return;
  var mine = ++seq;
  if (timer) { clearTimeout(timer); timer = null; }
  loading = true;
  $('view').setAttribute('aria-busy', 'true');
  setCheck();
  fetch(API + (API.indexOf('?') < 0 ? '?' : '&') + parts.join('&'), { headers: hdrs(), credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
    return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) {} return { status: r.status, redirected: r.redirected, body: j }; });
  }).then(function (r) {
    if (mine !== seq || gone) return;
    loading = false;
    if (r.status === 403 || (r.redirected && !r.body)) return gate(SHARE ? '这个分享链接已经作废。请向发给你的人要一条新的链接。' : '请先登录网站后台');
    if (r.status !== 200 || !r.body || r.body.ok !== true || !r.body.data) {
      // 迅睿自己的提示（比如角色没有权限）是 {code:0,msg:"…"}：把它的话原样告诉用户
      return fail(r.body && typeof r.body.msg === 'string' && r.body.msg ? r.body.msg : '数据暂时取不到（' + (r.body && r.body.code ? r.body.code : r.status) + '），过一会儿再刷新。');
    }
    $('err').textContent = '';
    $('updated').textContent = '更新于 ' + hms(Date.now() / 1000).slice(0, 5);
    done(r.body.data, r.body);
    if (r.body.catching_up || r.body.recalculating) timer = setTimeout(function () {   // 历史数据还没补完、渠道还在重算：过 3 秒再要一次
      dirty.overview = dirty.visits = true;
      SRC = {}; BKEY = null;
      if (S.view === 'visits' && V) fetchVisits(Math.max(PAGE_SIZE, V.rows.length)); else load();   // 访客轨迹：已经展开到多少行就取多少行，不缩回去
    }, 3000);
  }).catch(function () {
    if (mine !== seq || gone) return;
    loading = false;
    fail('连不上网站，数据没取到。检查网络后刷新。');
  });
}
// 取当前这一页的数据
function load() {
  if (S.view === 'manage') return loadManage();
  if (S.view === 'visits') return fetchVisits(PAGE_SIZE);
  if (S.view === 'sources') return loadSources();
  if (S.view === 'events') return request(['q=events'].concat(whenParts()), function (data) { EVD = data; dirty.events = false; render(); });
  if (S.view === 'leads') return fetchLeads(L ? Math.max(LEADS_PAGE, L.rows.length) : LEADS_PAGE);
  var g = S.gran;   // 按周、按月：请接口另算一份（一段里不重复的访客数，不能用各天的数相加）。D.gran 记下这份数据是按什么要的
  request(['q=overview'].concat(common(), g === 'day' ? [] : ['gran=' + g]), function (data, body) { BODY = body; D = data; D.gran = g; dirty.overview = false; render(); });
}
// 来源归因：取当前这个标签的数据。六个数据标签和链接台账服从时间、访客两个筛选（概览里点出来的那些筛选不管）；渠道规则、链接生成器不分时间
function loadSources() {
  var t = S.stab, when = whenParts();
  var parts = t === 'rules' ? ['q=rules'] : t === 'links' || t === 'generator' ? ['q=links'].concat(when) : ['q=sources', 'tab=' + t].concat(when);   // 生成器要的场景表和台账是同一个接口给的
  request(parts, function (data, body) {
    SRC[t] = data;
    SMODE = data.mode || SMODE;
    if (typeof data.pending === 'number') SPENDING = data.pending;
    SBUSY = !!body.recalculating;
    render();
  });
}
// "从这一行后面接着取"的参数。不用"从第几行起"：两次取数之间有访问进出列表时，那样会重复或者漏行
function afterRow(r) { return ['after_start=' + r.start, 'after_id=' + encodeURIComponent(r.id)]; }
// 访客轨迹：从头取 target 行（接口一次最多给 200 行，不够就接着取）
function fetchVisits(target) {
  var rows = [];
  (function next() {
    var parts = ['q=visits'].concat(common(), ['limit=' + Math.min(200, target - rows.length)], rows.length ? afterRow(rows[rows.length - 1]) : []);
    request(parts, function (data) {
      rows = rows.concat(data.rows);
      if (data.rows.length && rows.length < target && rows.length < data.total) return next();
      V = { total: data.total, rows: rows };
      dirty.visits = false;
      render();
    });
  })();
}
// 访客轨迹：再取下一批，接在后面
function loadMore() {
  request(['q=visits'].concat(common(), ['limit=' + PAGE_SIZE], afterRow(V.rows[V.rows.length - 1])), function (data) {
    var have = {};
    V.rows.forEach(function (r) { have[r.id] = true; });
    V = { total: data.total, rows: V.rows.concat(data.rows.filter(function (r) { return !have[r.id]; })) };
    render();
  });
}
// 点开或收起一次访问
function openVisit(id) {
  if (S.open === id) { S.open = null; return render(); }
  S.open = id;
  if (DET[id]) return render();
  request(['q=visit', 'id=' + encodeURIComponent(id)], function (data) { DET[id] = data; render(); });
}
// 看谁、时间、筛选变了：两页的数据都要重新取
function changed() {
  dirty.overview = dirty.visits = dirty.leads = dirty.events = true;
  S.open = null;
  DET = {};
  S.lopen = null;
  LDET = {};
  SRC = {};
  load();
}
function go(view) {
  S.view = view;
  if (view === 'manage') return loadManage();
  if (view === 'sources') { if (SRC[S.stab]) render(); else load(); return; }
  if (view === 'leads') { if (dirty.leads || !L) load(); else render(); return; }
  if (view === 'events') { if (dirty.events || !EVD) load(); else render(); return; }
  if (dirty[view] || (view === 'visits' ? !V : !D)) load(); else render();
}
function fail(msg) {
  $('err').textContent = msg;
  $('view').removeAttribute('aria-busy');
  renders++;
  setCheck();
}
function toggle(dim, k) {
  if (SHARE) return;   // 分享页只能选时间和看谁，不能按行筛选
  if (S.f[dim] === k) delete S.f[dim]; else S.f[dim] = k;
  changed();
}

// ============================================================ 体检与设置
// 向"体检与设置"的接口发一次请求。返回 Promise：{ status, redirected, body }
function mcall(method, q, body) {
  var opt = { method: method, headers: hdrs(body ? { 'Content-Type': 'application/json' } : null), credentials: 'same-origin', cache: 'no-store' };
  if (body) opt.body = JSON.stringify(body);
  return fetch(MANAGE + (MANAGE.indexOf('?') < 0 ? '?' : '&') + 'q=' + q, opt).then(function (r) {
    return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) {} return { status: r.status, redirected: r.redirected, body: j }; });
  });
}
// 取体检和设置，画出来，再做浏览器里查的那三项
function loadManage() {
  if (gone) return;
  var mine = ++seq;
  if (timer) { clearTimeout(timer); timer = null; }
  M.done = false;
  loading = true;
  $('view').setAttribute('aria-busy', 'true');
  chrome();
  setCheck();
  Promise.all([mcall('GET', 'health'), mcall('GET', 'settings'), mcall('GET', 'options'), mcall('GET', 'share')]).then(function (rs) {
    if (mine !== seq || gone) return;
    loading = false;
    var bad = null, i;
    for (i = 0; i < 3; i++) {
      if (rs[i].status === 403 || (rs[i].redirected && !rs[i].body)) return gate('请先登录网站后台');
      if (!bad && (rs[i].status !== 200 || !rs[i].body || rs[i].body.ok !== true || !rs[i].body.data)) bad = rs[i];
    }
    // 迅睿自己的提示（比如角色没有权限）是 {code:0,msg:"…"}：把它的话原样告诉用户
    if (bad) return fail(bad.body && typeof bad.body.msg === 'string' && bad.body.msg ? bad.body.msg : '体检和设置暂时取不到（' + (bad.body && bad.body.code ? bad.body.code : bad.status) + '），过一会儿再刷新。');
    $('err').textContent = '';
    M.items = rs[0].body.data.items;
    M.probe = rs[0].body.data.probe || {};
    M.set = rs[1].body.data;
    M.opt = rs[2].body.data;
    M.share = rs[3].status === 200 && rs[3].body && rs[3].body.data ? rs[3].body.data : null;   // 取不到（网站上的插件还是旧版）就不显示分享链接的卡片
    M.surl = ''; M.sconfirm = null; M.smsg = '';
    M.draft = {};
    render();
    clientChecks(mine);
  }).catch(function () {
    if (mine !== seq || gone) return;
    loading = false;
    fail('连不上网站，体检和设置没取到。检查网络后刷新。');
  });
}
// 前台首页的地址，和它是不是跟后台同一个主机
function frontInfo() {
  var o = { href: '', same: false };
  try { var u = new URL((M.probe || {}).front || '/', location.href); o.href = u.href; o.same = u.host === location.host; } catch (e) {}
  return o;
}
function marked() { return /(?:^|; )_hd_internal=1(?:;|$)/.test(document.cookie); }
// 把这台设备标为自己人，或取消。前台和后台同一个主机：直接写、删 _hd_internal 这个 Cookie（写法和采集脚本一样，一年），再重新检查。
// 不是同一个主机：这里写的 Cookie 前台读不到，新开一个窗口打开带 ?hd_internal=1（取消是 =0）的首页，让采集脚本自己写
function markInternal(on) {
  var f = frontInfo();
  if (!f.same) { window.open(f.href + '?hd_internal=' + (on ? '1' : '0'), '_blank', 'noopener'); return; }
  document.cookie = on ? '_hd_internal=1; Max-Age=31536000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '') : '_hd_internal=; Max-Age=0; Path=/';
  loadManage();
}
function internalButtons() {
  var f = frontInfo(), btn = function (id, label, on) { return h('button', { id: id, 'class': 'btn', type: 'button', onclick: function () { markInternal(on); } }, label); };
  if (!f.same) return h('div', { 'class': 'hc-act' }, btn('internal-toggle', '把这台设备标为自己人', true), btn('internal-untoggle', '取消标记', false));
  return h('div', { 'class': 'hc-act' }, marked() ? btn('internal-toggle', '取消标记', false) : btn('internal-toggle', '把这台设备标为自己人', true));
}
function setItem(id, state, text, fix) {
  (M.items || []).forEach(function (it) { if (it.id === id) { it.state = state; it.text = text; it.fix = fix || ''; } });
}
// 服务器判断不了、要在浏览器里查的三项：页头里有没有采集脚本、收集接口通不通、这台设备是不是自己人
function clientChecks(mine) {
  var p = M.probe, jobs = [];
  var off = M.items.some(function (it) { return it.id === 'collect' && it.state !== 'ok'; });
  // 1. 取一次首页，看里面有没有采集脚本
  jobs.push(fetch(p.front || '/', { credentials: 'omit', cache: 'no-store' }).then(function (r) {
    return r.text().then(function (t) { return { ok: r.ok, t: t }; });
  }).then(function (r) {
    if (!r.ok) return setItem('head', 'warn', '首页打不开，没法检查', '');
    if ((p.markers || []).some(function (mk) { return r.t.indexOf(mk) >= 0; })) setItem('head', 'ok', '页头里有采集脚本', '');
    else if (off) setItem('head', 'warn', '采集关着，页头里没有采集脚本是正常的', '');
    else setItem('head', 'bad', '首页的页头里没有采集脚本', '如果网站开了静态页面或页面缓存，到后台重新生成（清一次缓存），再点重新检查');
  }).catch(function () { setItem('head', 'warn', '首页打不开，没法检查', ''); }));
  // 2. 向收集接口发一个空批次。它在限流和写库之前就会被退回，不留任何数据；能收到"空批次"这个回答，就说明接口是通的
  jobs.push(fetch(p.endpoint || '/', { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: '{"events":[]}', credentials: 'omit', cache: 'no-store' }).then(function (r) { return r.text(); }).then(function (t) {
    var j = null, code;
    try { j = JSON.parse(t); } catch (e) {}
    code = j && typeof j.code === 'string' ? j.code : '';
    if (t.indexOf('CSRF') >= 0) setItem('endpoint', 'bad', '收集接口被站点的跨站验证挡住了', '把插件升到最新版；仍然不行就到插件的支持论坛提问');
    else if (code === 'bad_batch') setItem('endpoint', 'ok', '收集接口是通的', '');
    else if (code === 'collect_off') setItem('endpoint', 'warn', '采集已关闭', '');
    else if (code === 'origin_not_allowed') setItem('endpoint', 'bad', '收集接口不认这个域名', '用访客访问的那个域名打开后台再检查');
    else if (code === 'not_configured') setItem('endpoint', 'bad', '插件还没有配置好，收集接口不收事件', '');
    else setItem('endpoint', 'bad', '收集接口被缓存或安全插件挡住了', '把收集接口的地址加进它们的放行名单');
  }).catch(function () { setItem('endpoint', 'bad', '收集接口连不上', '检查网络后点重新检查'); }));
  // 3. 这台设备算不算自己人。两种算法：
  //    服务器说"登录后台自动算自己人开着，并且认出了这个浏览器登录着后台"（internal_auto），而且前台和后台是同一个主机（登录 Cookie 才带得过去）；
  //    或者这台设备标过（采集脚本认的是 _hd_internal 这个 Cookie）
  var fr = frontInfo();
  if (M.opt && M.opt.internal_auto === true && fr.same) setItem('internal', 'ok', '你登录着后台，这个浏览器的访问自动算自己人。要看自己的访问，到概览把“访客”选成“全部”', '');
  else if (marked()) setItem('internal', 'ok', '这台设备已标为自己人，你的访问不计入外部访客', '');
  else setItem('internal', 'warn', '这台设备没有标为自己人，你自己的访问会算进访客', '打开一次 ' + fr.href + '?hd_internal=1');
  var finish = function () { if (mine !== seq || gone) return; M.done = true; render(); };
  Promise.all(jobs).then(finish, finish);
}
// 保存页面上改过的设置。只发改了的那几项
function saveSettings() {
  if (M.busy || !M.set) return;
  var changes = {}, n = 0, k;
  for (k in M.draft) if (M.draft[k] !== M.set.values[k]) { changes[k] = M.draft[k]; n++; }
  if (!n) { M.msg = '没有改动'; return render(); }
  M.busy = true;
  M.done = false;   // 保存期间这一栏不算画完；存成了会重新取一遍体检，没存成在下面标回来
  M.msg = '正在保存…';
  render();
  mcall('POST', 'settings', { settings: changes }).then(function (r) {
    M.busy = false;
    if (r.status === 200 && r.body && r.body.ok === true) { M.msg = '已保存'; M.saved = true; return loadManage(); }
    M.draft = {};   // 没存成：控件退回原来的值
    M.saved = false;
    M.done = true;
    // bad_origin：服务器没认出这次保存是从本站后台发出的。多半是用了别的域名或 IP 打开后台，或者前面的反向代理没把网站地址传给后面
    M.msg = r.body && r.body.code === 'bad_origin' ? '没有保存：网站没认出这次保存是从本站后台发出的。请用网站自己的域名打开后台再试；还不行，把这句话发到插件的支持论坛（bad_origin）'
      : r.status === 403 ? '没有权限，没有保存' : r.status === 422 ? '有的值不对，没有保存' : r.status === 409 ? '这个站用的是配置文件，没有保存'
      : (r.body && typeof r.body.msg === 'string' && r.body.msg ? '没有保存：' + r.body.msg : '没有保存（' + (r.body && r.body.code ? r.body.code : r.status) + '）');
    render();
  }).catch(function () { M.busy = false; M.draft = {}; M.saved = false; M.done = true; M.msg = '连不上网站，没有保存'; render(); });
}
// 保存页面上改过的采集选项。只发改了的那几项；和上面的设置各存各的
function saveOptions() {
  if (M.obusy || !M.opt) return;
  var changes = {}, n = 0, k;
  for (k in M.odraft) if (M.odraft[k] !== M.opt.values[k]) { changes[k] = M.odraft[k]; n++; }
  if (!n) { M.omsg = '没有改动'; return render(); }
  M.obusy = true;
  M.done = false;
  M.omsg = '正在保存…';
  render();
  mcall('POST', 'options', { options: changes }).then(function (r) {
    M.obusy = false;
    M.odraft = {};   // 存成了：下面重新取一遍；没存成：控件退回原来的值
    if (r.status === 200 && r.body && r.body.ok === true) { M.omsg = '已保存'; return loadManage(); }
    M.done = true;
    var bad = [];
    if (r.status === 422 && r.body && r.body.errors) OPT_ROWS.concat(OPT_TEXT).forEach(function (row) { if (own(r.body.errors, row[0])) bad.push('“' + row[1] + '”'); });
    M.omsg = r.body && r.body.code === 'bad_origin' ? '没有保存：网站没认出这次保存是从本站后台发出的。请用网站自己的域名打开后台再试；还不行，把这句话发到插件的支持论坛（bad_origin）'
      : r.status === 403 ? '没有权限，没有保存' : r.status === 422 ? (bad.length ? bad.join('、') + '填得不对，没有保存' : '有的值不对，没有保存') : r.status === 409 ? '这个站用的是配置文件，没有保存'
      : (r.body && typeof r.body.msg === 'string' && r.body.msg ? '没有保存：' + r.body.msg : '没有保存（' + (r.body && r.body.code ? r.body.code : r.status) + '）');
    render();
  }).catch(function () { M.obusy = false; M.odraft = {}; M.done = true; M.omsg = '连不上网站，没有保存'; render(); });
}
var OPT_ROWS = [
  ['ev_leave', '离开页面（停留时长、滚动深度）'], ['ev_404', '404 页面'], ['ev_outbound', '站外点击'], ['ev_download', '文件下载'], ['ev_email', '点邮箱'], ['ev_phone', '点电话'],
  ['ev_whatsapp', '点 WhatsApp'], ['ev_cta', '点咨询按钮'], ['cta_guess', '按文字猜咨询按钮（会认错，见下面的词）'], ['ev_copy', '复制联系方式'], ['ev_form_start', '开始填表'],
  ['ev_search', '站内搜索'], ['gtm_events', '同时记录 GTM 自定义事件'], ['internal_admin', '登录后台自动算自己人']
];
var OPT_TEXT = [
  ['download_ext', '算作文件的扩展名'], ['cta_selector', '咨询按钮的选择器'], ['cta_words', '按文字猜用的词']
];
function optionsCard() {
  if (!M.opt) return null;
  if (M.opt.source === 'file') return h('div', { 'class': 'card' }, h('h2', null, '自动采集'), h('p', { id: 'options-file', 'class': 'hint' }, '这个站用的是配置文件（老装法），在这里改不了。要改，请找装这个插件的人。'));
  var vals = M.opt.values || {}, can = M.opt.editable || {};
  var touch = function (k, v) { M.odraft[k] = v; M.omsg = ''; var m = $('opt-msg'); if (m) m.textContent = ''; };
  var cur = function (k) { return M.odraft[k] != null ? M.odraft[k] : (vals[k] == null ? '' : vals[k]); };
  var rows = OPT_ROWS.filter(function (r) { return own(can, r[0]); }).map(function (r) {
    var id = 'opt-' + r[0], v = cur(r[0]);
    var sel = h('select', { id: id, onchange: function (e) { touch(r[0], e.target.value); } },
      ['on', 'off'].map(function (x) { var op = h('option', { value: x }, x === 'on' ? '打开' : '关闭'); if (x === v) op.selected = true; return op; }));
    sel.value = v;
    return h('div', { 'class': 'row' }, h('label', { 'for': id }, r[1]), sel);
  });
  var texts = OPT_TEXT.filter(function (r) { return own(can, r[0]); }).map(function (r) {
    var id = 'opt-' + r[0], inp = h('input', { id: id, type: 'text', autocomplete: 'off', spellcheck: 'false', oninput: function (e) { touch(r[0], e.target.value); } });
    inp.value = cur(r[0]);
    return h('div', { 'class': 'row txt' }, h('label', { 'for': id }, r[1]), inp);
  });
  var form = h('form', { id: 'options', onsubmit: function (e) { e.preventDefault(); saveOptions(); } }, rows, texts,
    h('p', { 'class': 'hint' }, '扩展名用小写字母和数字，英文逗号分开，如 pdf,docx,zip。选择器可以不填；填了以后，被它选中的元素点一下算一次“点咨询按钮”。词用逗号分开，按钮或链接的文字里含其中一个就算咨询按钮。改完以后，访客的浏览器最多一小时后用上新的设置。'),
    h('div', { style: 'margin-top:12px' }, h('button', { id: 'opt-save', 'class': 'btn', type: 'button', disabled: M.obusy, onclick: saveOptions }, '保存'), h('span', { id: 'opt-msg', role: 'status' }, M.omsg)));
  return h('div', { 'class': 'card' }, h('h2', null, '自动采集'), h('p', { 'class': 'hint' }, '下面这些动作，采集脚本会自动记。不想记哪一样，在这里关掉。'), form);
}
var HC_NAME = { collect: '采集开关', events: '收到事件', forms: '询盘表单', head: '页头脚本', endpoint: '收集接口', internal: '自己人', source: '设置存放' };
var HC_STATE = { ok: '正常', warn: '留意', bad: '有问题', client: '检查中…' };
var SET_ROWS = [
  ['collect', 'set-collect', '采集', { on: '打开', off: '关闭' }],
  ['consent_ui', 'set-consent-ui', '同意方式', { none: '不显示弹窗，按地区决定', banner: '显示弹窗，由访客选' }],
  ['consent_eu', 'set-consent-eu', '欧洲访客', { grant: '默认采集', deny: '默认不采集' }],
  ['consent_other', 'set-consent-other', '其他地区的访客', { grant: '默认采集', deny: '默认不采集' }],
  ['visitor_ip', 'set-visitor-ip', '记录访客 IP 和城市', { on: '记录，保存 90 天', off: '不记录' }]
];
// ---------- 分享链接：每个站一条；网址只在生成那一刻显示一次 ----------
function shareDo(q) {
  M.sbusy = true; M.smsg = ''; M.sconfirm = null; M.copied = false;
  render();
  mcall('POST', q, {}).then(function (r) {
    M.sbusy = false;
    if (r.status === 200 && r.body && r.body.ok === true) { M.share = r.body.data; M.surl = r.body.url || ''; }
    else M.smsg = '没有做成：' + opError(r);
    render();
  }).catch(function () { M.sbusy = false; M.smsg = '连不上网站，没有做成'; render(); });
}
function copyShare() {
  var el = $('share-url'), done = function () { M.copied = true; render(); };
  try { navigator.clipboard.writeText(M.surl).then(done, function () { el.select(); document.execCommand('copy'); done(); }); }
  catch (e) { el.select(); try { document.execCommand('copy'); done(); } catch (e2) {} }
}
var SHARE_ASK = { rotate: '换一条新的以后，旧的链接会马上失效，已经发出去的旧链接都打不开了。确定吗？', revoke: '作废以后，这个链接马上打不开，看过的人也看不了了。确定吗？' };
function shareCard() {
  var st = M.share;
  if (!st) return null;
  var lock = M.sbusy;
  return h('div', { 'class': 'card', id: 'share-card' }, h('h2', null, '分享链接'),
    h('p', { 'class': 'hint' }, '给不登录后台的人看数据用。拿到这条网址的人都能看，不用登录，所以只发给该看的人。'),
    h('p', { 'class': 'hint' }, '他能看"概览"、"来源归因"、"事件与转化"三个栏目，其中的询盘数、转化率看得到。他只能选时间和访客类型，不能筛选。'),
    h('p', { 'class': 'hint' }, '他看不到访客轨迹、询盘、体检与设置，也就是看不到任何一位访客的记录。'),
    h('p', { 'class': 'hint' }, '每个站只有一条，可以随时作废。'),
    M.surl ? h('div', null, h('p', null, '分享链接已生成。这个网址只显示这一次，请现在复制保存：'),
      h('div', { 'class': 'row2' }, h('input', { id: 'share-url', type: 'text', readonly: true, value: M.surl, 'aria-label': '分享链接', onfocus: function (e) { e.target.select(); } }),
        h('button', { id: 'share-copy', 'class': 'btn', type: 'button', onclick: copyShare }, M.copied ? '已复制' : '复制')),
      h('p', { 'class': 'hint' }, '发给别人时整条复制，#k= 后面那一段少了就打不开。')) : null,
    st.exists ? [!M.surl ? h('p', { id: 'share-state' }, '已有分享链接（' + tm(st.created_at) + ' 生成）。网址只在生成时显示过一次，找不到了就换一条新的。') : null,
      h('div', { 'class': 'row2' }, h('button', { id: 'share-rotate', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { M.sconfirm = 'rotate'; render(); } }, '换一条新的'),
        h('button', { id: 'share-revoke', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { M.sconfirm = 'revoke'; render(); } }, '作废'))]
      : [h('p', { id: 'share-state' }, '还没有分享链接。'),
        h('button', { id: 'share-new', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { shareDo('share_new'); } }, lock ? '正在生成…' : '生成分享链接')],
    M.sconfirm ? h('div', { 'class': 'note', id: 'share-confirm', role: 'alertdialog' }, h('p', null, SHARE_ASK[M.sconfirm]),
      h('div', { 'class': 'hc-act' }, h('button', { id: 'share-confirm-ok', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { shareDo(M.sconfirm === 'rotate' ? 'share_new' : 'share_revoke'); } }, '确定'),
        h('button', { id: 'share-confirm-cancel', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { M.sconfirm = null; render(); } }, '取消'))) : null,
    M.smsg ? h('p', { id: 'share-msg', role: 'alert', style: 'color:var(--status-error)' }, M.smsg) : null);
}
function manageView() {
  var health = h('div', { 'class': 'card' },
    h('div', { 'class': 'hd' }, h('h2', null, '体检'), h('button', { id: 'health-again', 'class': 'btn', type: 'button', onclick: loadManage }, '重新检查')),
    h('p', { 'class': 'hint' }, '装好以后在这里看采集通不通。哪一项不正常，下面写着处理办法。'),
    h('section', { id: 'health-list' }, (M.items || []).map(function (it) {
      return h('div', { 'class': 'hc', 'data-id': it.id, 'data-state': it.state },
        h('span', { 'class': 'hc-state' }, HC_STATE[it.state] || it.state), h('span', { 'class': 'hc-name' }, HC_NAME[it.id] || it.id),
        h('div', { 'class': 'hc-body' }, h('div', { 'class': 'hc-text' }, it.text), h('div', { 'class': 'hc-fix' }, it.fix || null), it.id === 'internal' && it.state !== 'client' ? internalButtons() : null));
    })));
  var page = function (a, b) { return [h('div', { 'class': 'mg' }, health, shareCard(), a, b ? h('div', { 'class': 'full' }, b) : null)]; };
  if (!M.set) return page();
  if (M.set.source === 'file') {
    return page(h('div', { 'class': 'card' }, h('h2', null, '设置'), h('p', { id: 'settings-file', 'class': 'hint' }, '这个站用的是配置文件（老装法），在这里改不了。要改设置，请找装这个插件的人。')), optionsCard());
  }
  var vals = M.set.values || {}, can = M.set.editable || {};
  var rows = SET_ROWS.filter(function (r) { return can[r[0]]; }).map(function (r) {
    var cur = M.draft[r[0]] != null ? M.draft[r[0]] : vals[r[0]];
    var sel = h('select', { id: r[1], 'aria-label': r[2], onchange: function (e) { M.draft[r[0]] = e.target.value; M.msg = ''; var m = $('set-msg'); if (m) m.textContent = ''; } },
      can[r[0]].map(function (v) { var op = h('option', { value: v }, r[3][v] || v); if (v === cur) op.selected = true; return op; }));
    sel.value = cur;
    return h('div', { 'class': 'row' }, h('label', { 'for': r[1] }, r[2]), sel);
  });
  var form = h('form', { id: 'settings', onsubmit: function (e) { e.preventDefault(); saveSettings(); } }, rows,
    h('div', { 'class': 'row' }, h('span', null, '站点编号'), h('span', { 'class': 'ro' }, vals.site_id || '—')),
    h('p', { 'class': 'hint' }, '"按地区决定"靠访客浏览器的时区判断是不是欧洲，不靠 IP。选"显示弹窗"时，弹窗上的文字跟着网站的语言，中文或英文。'),
    h('p', { 'class': 'hint' }, '打开"记录访客 IP 和城市"之前，先在网站的隐私政策里写明。不同意统计的访客、没点同意的欧洲访客不记。IP 只有登录后台的人能看，分享链接看不到。'),
    h('div', { style: 'margin-top:12px' }, h('button', { id: 'set-save', 'class': 'btn', type: 'button', disabled: M.busy, onclick: saveSettings }, '保存'), h('span', { id: 'set-msg', role: 'status' }, M.msg)));
  return page(h('div', { 'class': 'card' }, h('h2', null, '设置'), form), optionsCard());
}

// ============================================================ 悬停提示
var tip = $('tip');
function showTip(ev, title, rows) {
  fill(tip, [h('div', { 'class': 't' }, title)].concat(rows.map(function (r) { return h('div', { 'class': 'r' }, h('span', null, r[2] ? h('i', { style: 'background:' + r[2] }) : null, r[0]), h('b', null, r[1])); })));
  tip.style.display = 'block';
  var box = ev.target.getBoundingClientRect(), x = ev.clientX != null ? ev.clientX : box.left, y = ev.clientY != null ? ev.clientY : box.top;
  tip.style.left = Math.max(8, Math.min(x + 14, innerWidth - tip.offsetWidth - 8)) + 'px';
  tip.style.top = Math.max(8, Math.min(y + 14, innerHeight - tip.offsetHeight - 8)) + 'px';
}
function hideTip() { tip.style.display = 'none'; }
function hover(node, title, rows, onEnter, onLeave) {
  var on = function (ev) { if (onEnter) onEnter(); showTip(ev, title, rows); }, off = function () { if (onLeave) onLeave(); hideTip(); };
  node.addEventListener('mousemove', on); node.addEventListener('focus', on); node.addEventListener('mouseleave', off); node.addEventListener('blur', off);
}

// ============================================================ 核心指标：五个主要的、四个次要的。数字都是接口给的；上期、AQL、MQL 来自 q=board，晚一步到，到了只换这一块
var delta = function (txt, good) { return h('span', { 'class': good == null ? 'flat' : good ? 'up' : 'down' }, txt); };
// 个数和上期比：上期不到 30 时写差几个，不写百分比
function cmpNum(cur, prev) {
  var d = cur - prev;
  return [delta(d === 0 ? '持平' : (d > 0 ? '+' : '−') + (prev < SMALL ? fmt(Math.abs(d)) : (Math.abs(d) / prev * 100).toFixed(1) + '%'), d === 0 ? null : d > 0), '上期 ' + fmt(prev)];
}
// 比率和上期比：写差几个百分点；两边有一边分母不到 30 就只写上期是多少。upGood 升高是不是好事
function cmpRate(a, b, pa, pb, digits, upGood) {
  if (!pb) return ['上期 —'];
  var d = b ? a / b * 100 - pa / pb * 100 : 0, t = Math.abs(d).toFixed(digits);
  return [b >= SMALL && pb >= SMALL ? delta(Number(t) === 0 ? '持平' : (d > 0 ? '+' : '−') + t + ' 点', Number(t) === 0 ? null : (d > 0) === upGood) : null, '上期 ' + pct(pa, pb, digits)];
}
// 这一级和更后面的几级一共几条（MQL 也是 AQL，成交也是 SQL）
function gsum(g, from) { var on = false, n = 0; GRADES.forEach(function (x) { if (x[0] === from) on = true; if (on) n += g[x[0]] || 0; }); return n; }
function kpis() {
  var st = D.stats, bd = boardNow(), pv = bd && bd.prev, ps = pv ? pv.stats : null, filtered = Object.keys(S.f).length > 0, r = shownRange();
  var cell = function (id, label, value, isNa, cmp, main, hint) {
    return h(main ? 'button' : 'div', { 'class': 'k', type: main ? 'button' : null, 'aria-pressed': main ? String(S.main === main) : null, title: hint || (main ? '点一下，图上画' + label : null), onclick: main ? function () { S.main = main; render(); } : null },
      h('div', { 'class': 'l' }, label), h('div', { 'class': 'v' + (isNa ? ' na' : ''), id: id }, value), h('div', { 'class': 'p' }, cmp || null));
  };
  // 比率：分母是 0 时显示一条横线；分母不到 30 时后面标“样本少”
  var ratio = function (a, b, digits) { return b > 0 ? [pct(a, b, digits), b < SMALL ? small() : null] : '—'; };
  var grade = function (id, label, g, hint) {
    var no = filtered || !bd;
    return cell(id, label, no ? '—' : fmt(gsum(bd.grades, g)), no, no || !pv ? null : cmpNum(gsum(bd.grades, g), gsum(pv.grades, g)), null, filtered ? '分级不跟着筛选走，去掉筛选再看' : hint);
  };
  var notes = [r ? r[0] + ' – ' + r[1] : null, pv ? '上期 ' + pv.d0 + ' – ' + pv.d1 : bd ? '没有上期可比' : null, r && r[1] >= dayOf(Date.now() / 1000) ? '今天还没过完' : null, BODY.catching_up ? '历史数据还在整理' : null];
  return h('section', { id: 'kpi', 'class': SHARE || (bd && !pv) ? 'np' : null, 'aria-label': '核心指标' },   // np：没有上期，不留那一行
    h('div', { 'class': 'mhead' }, h('h2', null, (filtered ? '筛选后的' : '') + '核心指标'), h('span', null, notes.filter(Boolean).join(' · '))),
    h('div', { 'class': 'kpi' + (SHARE ? ' k3' : '') },
      cell('st-visitors', '访客', fmt(st.visitors), false, ps && cmpNum(st.visitors, ps.visitors), 'visitors'),
      cell('st-pv', '浏览量', fmt(st.pv), false, ps && cmpNum(st.pv, ps.pv), 'pv'),
      cell('st-leads', '询盘', fmt(st.leads), false, ps && cmpNum(st.leads, ps.leads)),
      SHARE ? null : [grade('st-aql', 'AQL', 'aql', '内容和业务相关的询盘，MQL、SQL、成交也算在里面'), grade('st-mql', 'MQL', 'mql', '市场部确认过的询盘，SQL、成交也算在里面')]),
    h('div', { 'class': 'kpi2' },
      cell('st-sessions', '访问', fmt(st.sessions), false, ps && cmpNum(st.sessions, ps.sessions)),
      cell('st-bounce', '跳出率', ratio(st.bounce, st.sessions, 0), false, ps && cmpRate(st.bounce, st.sessions, ps.bounce, ps.sessions, 0, false)),
      cell('st-dur', '平均时长', st.avg_dur == null ? '未采集' : dur(st.avg_dur), st.avg_dur == null, ps && ps.avg_dur != null ? '上期 ' + dur(ps.avg_dur) : null),
      cell('st-conv', '转化率', ratio(st.leads, st.visitors, 1), false, ps && cmpRate(st.leads, st.visitors, ps.leads, ps.visitors, 1, true))));
}

// ============================================================ 走势图：一条平滑的线（访客，或者点了指标换成浏览量），上期是虚线；询盘是底下的细柱，数直接写在柱子上（不用双纵轴）
function niceTicks(max, want) {
  if (max <= 0) return [0, 1];
  var raw = max / want, p = Math.pow(10, Math.floor(Math.log10(raw))), m = raw / p, step = Math.max(1, (m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10) * p), out = [], v;
  for (v = 0; v < max + step - 1e-9; v += step) out.push(v);
  return out;
}
// 过每个点的平滑曲线（保单调：两点之间不会鼓出去，也不会掉到 0 以下）。p 是 [[x, y], …]
function smooth(p) {
  var n = p.length, r = function (v) { return Math.round(v * 10) / 10; }, dx = [], m = [], t = [], i, d;
  if (n < 3) return 'M' + p.map(function (q) { return r(q[0]) + ' ' + r(q[1]); }).join('L');
  for (i = 0; i < n - 1; i++) { dx[i] = p[i + 1][0] - p[i][0]; m[i] = (p[i + 1][1] - p[i][1]) / dx[i]; }
  t[0] = m[0]; t[n - 1] = m[n - 2];
  for (i = 1; i < n - 1; i++) t[i] = m[i - 1] * m[i] <= 0 ? 0 : 3 * (dx[i - 1] + dx[i]) / ((2 * dx[i] + dx[i - 1]) / m[i - 1] + (dx[i] + 2 * dx[i - 1]) / m[i]);
  d = 'M' + r(p[0][0]) + ' ' + r(p[0][1]);
  for (i = 0; i < n - 1; i++) d += 'C' + r(p[i][0] + dx[i] / 3) + ' ' + r(p[i][1] + t[i] * dx[i] / 3) + ' ' + r(p[i + 1][0] - dx[i] / 3) + ' ' + r(p[i + 1][1] - t[i + 1] * dx[i] / 3) + ' ' + r(p[i + 1][0]) + ' ' + r(p[i + 1][1]);
  return d;
}
function trendCard() {
  // 一格是一天、一周还是一个月。按周、按月的数据还没取回来时（D.gran 对不上）先照按天的画
  var g = S.gran !== 'day' && D.gran === S.gran && D.trend ? S.gran : 'day', title = GRANS.filter(function (x) { return x[0] === g; })[0][2] + '的访客、浏览量和询盘';
  var rows = g === 'day' ? D.days.map(function (r) { return { from: r.day, to: r.day, visitors: r.visitors, pv: r.pv, leads: r.leads }; }) : D.trend;
  var key = S.main, kname = key === 'pv' ? '浏览量' : '访客', bd = boardNow(), old = g === 'day' && bd && bd.prev && bd.prev.days.length === rows.length ? bd.prev.days : null;
  var nameOf = function (r) {
    var n = Math.round((Date.parse(r.to) - Date.parse(r.from)) / 864e5) + 1;
    return g === 'day' ? r.from : g === 'week' ? r.from.slice(5) + ' – ' + r.to.slice(5) + '（' + n + ' 天）' : Number(r.from.slice(0, 4)) + ' 年 ' + Number(r.from.slice(5, 7)) + ' 月（' + n + ' 天）';
  };
  var pick = function (k) { S.gran = k; if (k === 'day' || D.gran === k) render(); else { dirty.overview = true; load(); } };
  var head = h('div', { 'class': 'chead' }, h('h2', null, title),
    h('div', { 'class': 'legend' }, h('span', null, h('i', { 'class': 'ln sw-1' }), kname), old ? h('span', null, h('i', { 'class': 'ln sw-2' }), '上期' + kname) : null, h('span', null, h('i', { 'class': 'sw-3' }), '询盘')),
    h('div', { 'class': 'tabs', role: 'tablist', id: 'gran', 'aria-label': '走势图一格是多久' }, GRANS.map(function (x) { return h('button', { type: 'button', role: 'tab', 'aria-selected': String(S.gran === x[0]), 'data-g': x[0], onclick: function () { pick(x[0]); } }, x[1]); })),
    h('button', { 'class': 'btn', type: 'button', onclick: function () { S.table = !S.table; render(); } }, S.table ? '看图' : '看表格'));
  if (!rows.some(function (r) { return r.visitors || r.pv || r.leads; })) return h('section', { id: 'trend' }, head, h('div', { 'class': 'empty' }, '这段时间没有数据'));
  if (S.table) return h('section', { id: 'trend' }, head, h('table', null, h('thead', null, h('tr', null, h('th', null, g === 'day' ? '日期' : '起止日期'), h('th', { 'class': 'num' }, '访客'), h('th', { 'class': 'num' }, '浏览量'), h('th', { 'class': 'num' }, '询盘'))),
    h('tbody', null, rows.map(function (r) { return h('tr', null, h('td', null, g === 'day' ? r.from : r.from + ' – ' + r.to), h('td', { 'class': 'num' }, fmt(r.visitors)), h('td', { 'class': 'num' }, fmt(r.pv)), h('td', { 'class': 'num' }, fmt(r.leads))); }))));
  var holder = h('div', { 'class': 'plot' });
  AFTER.push(function () {
    var W = Math.max(280, holder.clientWidth), mL = 40, mR = 8, mT = 12, pH = 200, aH = 24, H = mT + pH + aH, n = rows.length, y0 = mT + pH;
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, height: H, role: 'img', 'aria-label': title + '。点"看表格"可以看每一格的数字' }, holder);
    var most = Math.max.apply(null, rows.map(function (r) { return r[key]; }).concat(old ? old.map(function (r) { return r[key]; }) : []));
    var tk = niceTicks(most, 4), top = tk[tk.length - 1], y = function (v) { return mT + pH * (1 - v / top); };
    tk.forEach(function (v, i) { s('line', { x1: mL, x2: W - mR, y1: y(v), y2: y(v), 'class': i ? 'tr-grid' : 'tr-axis' }, svg); s('text', { x: mL - 8, y: y(v) + 4, 'text-anchor': 'end' }, svg, fmt(v)); });
    var slot = (W - mL - mR) / n, X = function (i) { return mL + i * slot + slot / 2; }, maxLead = Math.max.apply(null, rows.map(function (r) { return r.leads; }).concat([1]));
    var bw = Math.max(2, Math.min(18, slot * 0.5)), every = Math.max(1, Math.ceil((g === 'month' ? 64 : 48) / slot)), p1 = rows.map(function (r, i) { return [X(i), y(r[key])]; });
    rows.forEach(function (r, i) {
      var bh = r.leads / maxLead * pH * 0.28;   // 询盘柱最高只占图的三成不到，和左边的刻度没有关系
      if (r.leads) s('rect', { 'class': 'tr-lead', x: X(i) - bw / 2, y: y0 - bh, width: bw, height: bh, rx: 2 }, svg);
      if (r.leads && slot >= 16) s('text', { x: X(i), y: y0 - bh - 4, 'text-anchor': 'middle' }, svg, fmt(r.leads));
      if ((n - 1 - i) % every === 0) s('text', { x: i === n - 1 && slot < 40 ? W - mR : X(i), y: H - 6, 'text-anchor': i === n - 1 && slot < 40 ? 'end' : 'middle' }, svg, g === 'month' ? r.from.slice(0, 7) : r.from.slice(5));
    });
    if (n > 1) {
      var grad = s('linearGradient', { id: 'tr-g', x1: 0, y1: 0, x2: 0, y2: 1 }, s('defs', {}, svg));
      s('stop', { offset: 0, 'class': 'tr-g0' }, grad); s('stop', { offset: 1, 'class': 'tr-g1' }, grad);
      if (old) s('path', { 'class': 'tr-prev', d: smooth(old.map(function (r, i) { return [X(i), y(r[key])]; })) }, svg);
      s('path', { d: smooth(p1) + 'L' + p1[n - 1][0] + ' ' + y0 + 'L' + p1[0][0] + ' ' + y0 + 'Z', fill: 'url(#tr-g)' }, svg);
      s('path', { 'class': 'tr-l tr-l1', d: smooth(p1) }, svg);
    }
    s('circle', { 'class': 'tr-d1', cx: p1[n - 1][0], cy: p1[n - 1][1], r: 4 }, svg);
    var cross = s('line', { 'class': 'tr-cross', y1: mT, y2: y0, visibility: 'hidden' }, svg), dot = s('circle', { 'class': 'tr-d1', r: 5, visibility: 'hidden' }, svg), marks = [cross, dot];
    rows.forEach(function (r, i) {
      var name = nameOf(r), hit = s('rect', { x: mL + i * slot, y: mT, width: slot, height: pH, fill: 'transparent', tabindex: 0, 'data-from': r.from, 'data-to': r.to, 'aria-label': name + ' 访客 ' + r.visitors + '，浏览量 ' + r.pv + '，询盘 ' + r.leads }, svg);
      hover(hit, name, [['访客', fmt(r.visitors), key === 'visitors' ? 'var(--series-1)' : null], ['浏览量', fmt(r.pv), key === 'pv' ? 'var(--series-1)' : null], ['询盘', fmt(r.leads), 'var(--series-3)']]
        .concat(old ? [['上期' + kname + '（' + old[i].day.slice(5) + '）', fmt(old[i][key]), 'var(--series-2)']] : []), function () {
        cross.setAttribute('x1', X(i)); cross.setAttribute('x2', X(i)); dot.setAttribute('cx', X(i)); dot.setAttribute('cy', p1[i][1]);
        marks.forEach(function (el) { el.setAttribute('visibility', 'visible'); });
      }, function () { marks.forEach(function (el) { el.setAttribute('visibility', 'hidden'); }); });
    });
  });
  return h('section', { id: 'trend' }, head, holder);
}

// ============================================================ 概览右栏的数据（q=board）：上期、分级条数、待确认 MQL。主数据到了以后才去要；到了只换自己那几块，不整页重画
// B 是应答，BFOR 是它对应的条件；BKEY 是已经去要过的条件（同样的条件不要第二次）；TODO 待确认清单（不分时间）；QS 是"询盘编号 => 这一行刚做了什么"
var B = null, BFOR = null, BKEY = null, TODO = null, BERR = false, QS = {}, QMAX = 5, SEL = null, HEALTH = null;
function boardNow() { return BFOR === common().join('&') ? B : null; }
function side() {
  if (SHARE || gone || (S.view !== 'overview' && S.view !== 'events' && S.view !== 'leads')) return;
  if (MANAGE && HEALTH === null && S.view === 'overview') {   // 有权看体检的人：体检里“有问题”的也放进"今天要处理"。每次打开页面只要一次
    HEALTH = [];
    mcall('GET', 'health').then(function (r) { if (r.status === 200 && r.body && r.body.data) { HEALTH = r.body.data.items || []; paint(false); } }).catch(function () {});
  }
  var k = common().join('&');
  if (k === BKEY) return;
  BKEY = k;
  fetch(API + (API.indexOf('?') < 0 ? '?' : '&') + 'q=board&' + k, { headers: hdrs(), credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
    if (k !== BKEY) return;
    if (!j || j.ok !== true || !j.data) throw new Error('board');
    var now = j.data.todo, has = {}, kept;
    now.rows.forEach(function (r) { has[r.id] = r; });
    kept = (TODO ? TODO.rows : []).filter(function (r) { return QS[r.id] && (QS[r.id].done || QS[r.id].busy || QS[r.id].msg) && !has[r.id]; });   // 刚点过的留在原位，好撤销
    if (kept.length) now.rows = TODO.rows.filter(function (r) { return has[r.id] || kept.indexOf(r) >= 0; }).map(function (r) { return has[r.id] || r; }).concat(now.rows.filter(function (r) { return !TODO.rows.some(function (o) { return o.id === r.id; }); }));
    B = j.data; BFOR = k; TODO = now; BERR = false;
    paint(!!B.prev);
  }).catch(function () { if (k === BKEY) { BERR = true; paint(false); } });
}
// 只换 q=board 管的那几块。withTrend：上期到了，图也要重画
function paint(withTrend) {
  var put = function (id, make) { var el = $(id), n; if (!el) return; n = make(); if (n) el.parentNode.replaceChild(n, el); };
  var a = document.activeElement, row = a && a.closest ? a.closest('#queue .q') : null, kp = a && a.closest && a.closest('#kpi button') ? a.querySelector('.v').id : null, el;
  if (gone) return;
  badge();
  if (S.view === 'events') return put('funnel-q', qualityCard);
  if (S.view !== 'overview' || !D) return;
  put('kpi', kpis); put('todo', todoCard); put('fnl', funnelCard); put('queue', queueCard);
  if (withTrend && !S.table) { AFTER = []; hideTip(); put('trend', trendCard); AFTER.forEach(function (f) { f(); }); }
  if (row) { el = document.querySelector('#queue .q[data-id="' + row.getAttribute('data-id') + '"] button'); if (el) el.focus(); }
  if (kp) $(kp).closest('button').focus();
}
function badge() { var n = TODO ? TODO.total : 0, el = $('nav-leads'); if (n) { el.setAttribute('data-n', n > 99 ? '99+' : n); el.title = n + ' 条询盘等着确认'; } else { el.removeAttribute('data-n'); el.removeAttribute('title'); } }
function todoCard() {
  var li = [], go1 = function () { S.who = 'ext'; S.range = 'all'; S.lgrade = 'pending'; S.view = 'leads'; changed(); };
  if (TODO && TODO.late) li.push(h('li', { 'class': 'bad' }, h('span', null, fmt(TODO.late) + ' 条询盘超过 24 小时没有确认'), h('button', { 'class': 'link', type: 'button', onclick: go1 }, '去处理')));
  (HEALTH || []).forEach(function (it) {
    if (it.state === 'bad') li.push(h('li', { 'class': 'bad' }, h('span', null, '体检：' + (HC_NAME[it.id] || it.id) + '有问题'), h('button', { 'class': 'link', type: 'button', onclick: function () { go('manage'); } }, '去看')));
  });
  return h('section', { 'class': 'card', id: 'todo' }, h('h2', null, '今天要处理'), li.length ? h('ul', null, li) : h('p', { 'class': 'na' }, TODO ? '现在没有要处理的事' : BERR ? '暂时取不到，刷新再看' : '正在取数据…'));
}
function funnelCard() {
  var bd = boardNow(), v = D.stats.visitors, steps = bd ? [['访客', v], ['询盘', D.stats.leads], ['AQL', gsum(bd.grades, 'aql')], ['MQL', gsum(bd.grades, 'mql')]] : [];
  return h('section', { 'class': 'card', id: 'fnl', hidden: Object.keys(S.f).length > 0 }, h('div', { 'class': 'chead' }, h('h2', null, '转化漏斗'), h('span', { 'class': 'na' }, '访客按人，其余按条')),
    bd ? h('div', { 'class': 'fn' }, steps.map(function (x, i) {
      var up = i ? steps[i - 1][1] : 0;
      return h('div', { 'class': i === 3 ? 'mql' : null }, h('span', { 'class': 'l' }, x[0]), h('b', null, fmt(x[1])), h('span', { 'class': 'b' }, h('i', { style: 'width:' + (up || !i ? Math.min(100, i ? x[1] / up * 100 : v ? 100 : 0) : 0).toFixed(1) + '%' })),
        i ? h('small', { title: '占前一格的比例' + (up < SMALL ? '。前一格不到 ' + SMALL + '，只能当参考' : '') }, pct(x[1], up)) : null);
    })) : h('p', { 'class': 'na' }, BERR ? '暂时取不到，刷新再看' : '正在取数据…'));
}
// 过了多久、还剩多久（提交以后 24 小时内要确认）
function dueText(t) {
  var left = t + 86400 - Date.now() / 1000, x = Math.abs(left), txt = x >= 86400 ? Math.floor(x / 86400) + ' 天' : x >= 3600 ? Math.floor(x / 3600) + ' 小时' : Math.max(1, Math.floor(x / 60)) + ' 分钟';
  return h('span', { 'class': 'chip2' + (left < 0 ? ' late' : '') }, (left < 0 ? '超时 ' : '还剩 ') + txt);
}
function queueCard() {
  var rows = TODO ? TODO.rows : [], rest = rows.length - QMAX;
  return h('section', { 'class': 'card', id: 'queue' },
    h('div', { 'class': 'chead' }, h('h2', null, '待确认 MQL', TODO ? [' ', h('b', null, fmt(TODO.total))] : null), h('span', { 'class': 'na' }, '不分时间，新的在前')),
    rows.length ? rows.slice(0, QMAX).map(function (r) {
      var q = QS[r.id] || {}, href = safeHref(r.record_url), late = r.t + 86400 < Date.now() / 1000;
      return h('div', { 'class': 'q' + (q.done ? ' done' : late ? ' late' : ''), 'data-id': r.id, 'aria-current': SEL === r.id ? 'true' : null },
        h('div', { 'class': 'r1' }, h('span', { 'class': 't', title: r.form || '' }, (r.country ? labelOf('country', r.country) : '国家未知') + ' · ' + (r.form || '表单未知')), r.grade === 'aql' && !q.done ? h('span', { 'class': 'chip2 g-aql' }, 'AQL') : null, q.done ? null : dueText(r.t)),
        h('div', { 'class': 's' }, tm(r.t) + ' · 首次来源：' + (r.first ? ch(r.first.ch || 'unassigned') : '没有记录')),
        q.done ? h('div', { 'class': 'r2', role: 'status' }, q.done === 'mql' ? '已确认为 MQL' : '已标成 UQL（无效）', h('button', { 'class': 'btn btn-quiet', type: 'button', 'data-act': 'undo', disabled: q.busy, onclick: function () { queueMark(r, null); } }, '撤销'))
          : h('div', { 'class': 'r2' }, LEAD ? [h('button', { 'class': 'btn btn-tint', type: 'button', 'data-act': 'mql', disabled: q.busy, onclick: function () { queueMark(r, 'mql'); } }, '确认为 MQL'),
            h('button', { 'class': 'btn btn-quiet', type: 'button', 'data-act': 'uql', disabled: q.busy, title: '标成 UQL（无效）：内容和业务不相关', onclick: function () { queueMark(r, 'uql'); } }, '不是')] : null,
            href ? h('a', { 'class': 'link', href: href, target: '_blank', rel: 'noopener noreferrer', title: '到网站后台看这条询盘的内容和联系方式' }, '看原文') : null),
        q.msg ? h('p', { 'class': 'hint', role: 'alert', style: 'color:var(--status-error)' }, q.msg) : null);
    }) : h('p', { 'class': 'empty' }, TODO ? '没有等着确认的询盘' : BERR ? '暂时取不到，刷新再看' : '正在取数据…'),
    h('div', { 'class': 'foot' }, rest > 0 ? h('button', { 'class': 'link', type: 'button', onclick: function () { QMAX += 5; paint(false); } }, '再看 ' + Math.min(5, rest) + ' 条') : h('button', { 'class': 'link', type: 'button', onclick: function () { go('leads'); } }, '去询盘页')));
}
// 在清单里标一条；grade 是 null 表示撤销，回到原来那一级。
// 先取这条现在的样子：页面可能开了很久，别人改过的备注要留着，别人已经标过的不去改
function queueMark(r, grade) {
  var q = QS[r.id] || {}, end = function (x) { QS[r.id] = x; BKEY = null; paint(false); side(); };
  if (q.busy || (grade && q.done)) return;
  QS[r.id] = { busy: true, done: q.done, was: q.was };
  paint(false);
  fetch(API + (API.indexOf('?') < 0 ? '?' : '&') + 'q=lead&id=' + encodeURIComponent(r.id), { headers: hdrs(), credentials: 'same-origin', cache: 'no-store' }).then(function (x) { return x.json(); }).then(function (j) {
    var d = j && j.ok === true ? j.data : null;
    if (!d) throw new Error('lead');
    if (grade ? d.grade !== 'pending' && d.grade !== 'aql' : d.grade !== q.done) return end({ msg: '没有改：这条已经被标成“' + (GNAME[d.grade] || d.grade) + '”，到询盘页看' });
    return postMark(r.id, grade || q.was, d.note || '').then(function (x) {
      if (!x.ok) return end({ done: q.done, was: q.was, msg: x.msg });
      delete LDET[r.id];
      dirty.leads = true;
      end({ done: grade, was: d.grade });
    });
  }).catch(function () { end({ done: q.done, was: q.was, msg: '没有存上，过一会儿再试' }); });
}

// ============================================================ 面板
// o：id、title、dim（点一行按它筛选）、cols = [名称, 主数字, 次要数字…]、rows = [{k, n, x:[次要数字…], lead}]、tabs、total（给"占比"用）
function listPanel(o) {
  var rows = o.rows, secs = o.cols.slice(2), tpl = 'grid-template-columns:minmax(0,1fr) repeat(' + (secs.length + 1) + ',' + (o.wide || 58) + 'px)';
  var max = rows.length ? Math.max(1, rows[0].n) : 1, open = S.more[o.id], lim = o.limit || 8, shown = open ? rows : rows.slice(0, lim), body;
  if (!rows.length) body = h('div', { 'class': 'empty' }, o.empty || '这段时间没有数据');
  else body = [h('div', { 'class': 'lhead', style: tpl }, h('span', null, o.cols[0]), secs.map(function (c) { return h('span', null, c); }), h('span', null, o.cols[1]))].concat(shown.map(function (r) {
    var lab = labelOf(o.dim, r.k), on = S.f[o.dim] === r.k;
    return h(SHARE ? 'div' : 'button', SHARE ? { 'class': 'li row ro', style: tpl, 'data-dim': o.dim, 'data-k': r.k, title: lab }   // 分享页：行只是看的，不能点
      : { type: 'button', 'class': 'li row' + (on ? ' on' : ''), style: tpl, 'data-dim': o.dim, 'data-k': r.k, 'aria-pressed': String(on), title: (on ? '再点一下取消筛选：' : '点一下只看：') + lab, onclick: function () { toggle(o.dim, r.k); } },
      h('span', { 'class': 'cell' }, h('span', { 'class': 'bar', style: 'width:' + (r.n / max * 100).toFixed(1) + '%' }), h('span', { 'class': 'lab' }, lab)),
      secs.map(function (c, i) { return h('span', { 'class': 'm' + (r.lead && i === r.lead - 1 ? ' lead' : '') }, r.x ? r.x[i] : ''); }), h('span', { 'class': 'n' }, fmt(r.n)));
  })).concat(rows.length > lim ? [h('button', { 'class': 'link more', type: 'button', title: rows.length >= PANEL_CAP && !o.env ? '这个面板只列最多的 ' + PANEL_CAP + ' 项，后面还可能有' : null,
    onclick: function () { S.more[o.id] = !open; render(); } }, open ? '收起' : (rows.length >= PANEL_CAP && !o.env ? '显示最多的 ' : '显示全部 ') + rows.length + ' 项')] : []);
  return h('section', { 'class': 'card', id: o.id }, h('div', { 'class': 'ptitle' }, h('h3', null, o.title),
    o.tabs ? h('div', { 'class': 'tabs', role: 'tablist' }, o.tabs.opts.map(function (t) { return h('button', { type: 'button', role: 'tab', 'aria-selected': String(o.tabs.cur === t[0]), onclick: function () { S.tab[o.tabs.key] = t[0]; render(); } }, t[1]); })) : null), o.top || null, body);
}
function sourcePanel() {
  var t = S.tab.source, name = t === 'channel' ? '渠道' : t === 'ref' ? '来源域名' : '广告系列';
  return listPanel({ id: 'p-source', title: '访客从哪里来', dim: t, cols: [name, '访问', '询盘'], empty: '这段时间没有带这一项的访问',
    tabs: { key: 'source', cur: t, opts: [['channel', '渠道'], ['ref', '来源'], ['campaign', '广告系列']] },
    rows: D.panels[t].map(function (r) { return { k: r.k, n: r.sessions, x: [r.leads ? fmt(r.leads) : ''], lead: r.leads ? 1 : 0 }; }) });
}
function pagePanel() {
  var t = S.tab.page, tabs = { key: 'page', cur: t, opts: [['page', '热门'], ['entry', '入口'], ['exit', '退出']] };
  if (t === 'page') return listPanel({ id: 'p-page', title: '访客看了哪些页面', dim: 'page', cols: ['页面', '浏览量', '访客'], tabs: tabs, rows: D.panels.page.map(function (r) { return { k: r.k, n: r.pv, x: [fmt(r.visitors)] }; }) });
  return listPanel({ id: 'p-page', title: '访客看了哪些页面', dim: t, cols: [t === 'entry' ? '入口页（看的第一页）' : '退出页（看的最后一页）', '访问', '占比'], tabs: tabs,
    rows: D.panels[t].map(function (r) { return { k: r.k, n: r.sessions, x: [pct(r.sessions, D.stats.sessions, 0)] }; }) });
}
function envPanel(id, dim, title, tabs) {
  var rows = D.panels[dim].map(function (r) { return { k: r.k, n: r.visitors, x: [pct(r.visitors, D.stats.visitors, 0)] }; }).sort(function (a, b) { return b.n - a.n; });
  return listPanel({ id: id, title: title, dim: dim, cols: [DIMS[dim], '访客', '占比'], tabs: tabs, rows: rows, env: true,
    top: dim === 'device' && rows.length ? h('div', { 'class': 'segbar', 'aria-hidden': 'true' }, rows.map(function (r) { return h('i', { style: 'flex:' + r.n + ';background:var(--seg-' + ({ desktop: 1, mobile: 2 }[r.k] || 3) + ')' }); })) : null });   // 这四个面板接口给得全，不存在"只列前 100"
}
function eventPanel() {
  return listPanel({ id: 'p-event', title: '访客做了什么', dim: 'event', cols: ['事件', '次数', '访客'], limit: 10, rows: D.panels.event.map(function (r) { return { k: r.k, n: r.count, x: [fmt(r.visitors)] }; }) });
}

// ============================================================ 访客轨迹
// 一次访问展开后的内容：左边事件时间线，右边这位访客来过几次
var CTA_HOW = { tag: '模板标的', rule: '规则认的', text: '按文字猜的' };   // 咨询按钮是哪种办法认出来的
// 询盘的一个来源写成一句话：渠道（来源 / 媒介 / 广告系列，什么时候）
function srcText(x) {
  if (!x) return '没有记录';
  var inner = [[x.source, x.medium, x.campaign].filter(Boolean).join(' / '), x.time ? String(x.time).slice(5, 16).replace('T', ' ') : ''].filter(Boolean).join('，');
  return ch(x.ch || 'unassigned') + (inner ? '（' + inner + '）' : '');
}
// 国家 · 城市（城市有才写；新加坡、香港、澳门不重复写）；IP 那一行（没存的没有）
function placeOf(r) { return r.country || r.city ? [r.country ? labelOf('country', r.country) : '', /^(SG|HK|MO)$/.test(r.country) ? '' : r.city || ''].filter(Boolean).join(' · ') : na(); }
function ipLine(d) { return d.ip ? h('p', { 'class': 'hint ip-line', style: 'margin:8px 0' }, 'IP：' + d.ip + (d.city ? '（' + d.city + '）' : '') + '。保存 90 天，只有登录的人能看。') : null; }
function detailView(id) {
  var d = DET[id];
  if (!d) return h('div', { 'class': 'empty' }, '正在取这次访问的明细…');
  var left = h('div', null, d.events.map(function (e) {
    var p = e.props || {}, note = '';
    if (p._custom) {   // 自定义事件：写明来路，再把它自己的参数列出来
      note = p._custom === 'gtm' ? '自定义，来自 GTM' : '自定义';
      var kv = Object.keys(p).filter(function (k) { return k !== '_custom'; }).map(function (k) { return k + '：' + p[k]; });
      if (kv.length) note += ' ' + kv.join('，');
    }
    else if (e.name === 'page_leave') note = '停留 ' + dur(+p.time_on_page || 0) + '，滚到 ' + (p.scroll_depth != null ? p.scroll_depth + '%' : '未知');
    else if (e.name === 'cta_click' && p.cta_label) note = '「' + p.cta_label + '」' + (own(CTA_HOW, String(p.cta_match)) ? '（' + CTA_HOW[p.cta_match] + '）' : '');
    else if (e.name === 'outbound_click') note = String(p.outbound_domain || '') + String(p.outbound_path || '');
    else if (e.name === 'file_download' && p.file_name) note = String(p.file_name) + (p.outbound_domain ? '（' + String(p.outbound_domain) + '）' : '');
    else if (e.name === 'contact_copy') note = p.contact_type === 'email' ? '邮箱' : p.contact_type === 'phone' ? '电话' : '';
    else if ((e.name === 'form_start' || e.name === 'generate_lead') && p.form_id) note = '表单 ' + p.form_id;
    return h('div', { 'class': 'tl' }, h('time', null, hms(e.t)), h('div', null, h('b', null, evName(e.name)), e.path ? [' ', h('span', { 'class': 'p' }, e.path)] : null, note ? [' ', h('span', { 'class': 'note' }, note)] : null));
  }),
    // 渠道和访客的浏览器当时判的不一样时（接口才给 ch_js）：写明现在是什么、原来是什么
    d.ch_js ? h('p', { 'class': 'hint', id: 'visit-ch' }, '渠道：' + ch(d.ch) + (String(d.ch_by).indexOf('rule:') === 0 ? '（原来是' + ch(d.ch_default) + '，按你加的规则改的）' : '（访客的浏览器当时判的是' + ch(d.ch_js) + '）')) : null,
    // 这次访问里的询盘：每条写出三个来源
    (d.leads || []).map(function (l) {
      return h('div', { 'class': 'hint lead-src' }, h('div', null, hms(l.t) + ' 提交的询盘，它的来源：'), h('div', null, '首次来源：' + srcText(l.first)),
        h('div', null, '末次来源：' + srcText(l.last)), h('div', null, '末次非直接来源：' + srcText(l.last_non_direct)));
    }));
  var v = d.visitor, right;
  if (!v.id) right = h('div', { 'class': 'who' }, h('h4', null, '这次访问没有访客编号'), ipLine(d));
  else right = h('div', { 'class': 'who' },
    h('h4', null, '这位访客一共来过 ' + fmt(v.total) + ' 次' + (v.total > v.visits.length ? '（下面是最近 ' + v.visits.length + ' 次）' : '')),
    h('ul', null, v.visits.map(function (x) {
      return h('li', { 'class': x.id === id ? 'cur' : null }, tm(x.start) + ' · ' + labelOf('channel', x.channel) + ' · ' + fmt(x.pv) + ' 页' + (x.leads ? ' · 询盘 ' + fmt(x.leads) : '') + (x.id === id ? '（这一次）' : ''));
    })),
    ipLine(d),
    h('button', { 'class': 'btn', id: 'only-visitor', type: 'button', onclick: function () { toggle('vid', v.id); } }, S.f.vid === v.id ? '取消只看这位访客' : '只看这位访客'),
    h('p', { 'class': 'hint' }, '"一共来过"数的是所有时间、所有访问。只看这位访客时，列表仍按上面选的时间和访客类型筛，行数可能比它少。'));
  return h('div', { 'class': 'dgrid' }, left, right);
}
function visitsView() {
  if (!V) return h('section', { 'class': 'card' }, h('div', { 'class': 'empty' }, '正在取数据…'));
  var head = ['开始时间', '国家', '设备', '来源', '入口页', '页数', '时长', '询盘', '新 / 回访'];
  var body = [];
  V.rows.forEach(function (r) {
    var on = S.open === r.id, from = r.source || r.ref;
    var tr = h('tr', { 'class': 'visit' + (on ? ' on' : ''), 'data-id': r.id, tabindex: 0, 'aria-expanded': String(on), title: on ? '再点一下收起' : '点一下看这次访问做了什么',
      onclick: function () { openVisit(r.id); }, onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openVisit(r.id); } } },
      h('td', null, tm(r.start)), h('td', null, placeOf(r), r.ip ? h('small', null, r.ip) : null), h('td', null, r.device ? labelOf('device', r.device) : na()),
      h('td', null, labelOf('channel', r.channel), from ? h('small', null, from) : null), h('td', { 'class': 'path' }, r.entry || ''), h('td', { 'class': 'num' }, fmt(r.pv)),
      h('td', { 'class': 'num' }, r.leave_s == null ? na() : dur(r.leave_s)), h('td', { 'class': 'num' }, r.leads ? fmt(r.leads) : ''), h('td', null, r.vtype === 'returning' ? '回访' : '首次来访'));
    body.push(tr);
    if (on) body.push(h('tr', { 'class': 'detail' }, h('td', { colspan: head.length }, detailView(r.id))));
  });
  var rest = V.total - V.rows.length;
  return h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, '访问列表'), h('span', { 'class': 'na' }, '共 ' + fmt(V.total) + ' 次访问，新的在前；点一行看这次访问做了什么')),
    V.rows.length ? h('div', { 'class': 'tblwrap' }, h('table', { id: 'visits' }, h('thead', null, h('tr', null, head.map(function (t, i) { return h('th', { 'class': i >= 5 && i <= 7 ? 'num' : null }, t); }))), h('tbody', null, body)))
      : h('div', { 'class': 'empty' }, '这段时间没有访问'),
    rest > 0 ? h('button', { 'class': 'btn', id: 'more', type: 'button', onclick: loadMore }, '再显示 ' + Math.min(PAGE_SIZE, rest) + ' 次（还有 ' + fmt(rest) + ' 次）') : null);
}

// ============================================================ 来源归因
var WHO_JUDGE = { browser: '访客的浏览器', server: '服务器' };
var ch = function (c) { return CH[c] || c; };                       // 渠道的中文名
var val = function (v) { return v === '' || v == null ? na('没有') : v; };   // 来源、媒介这些值：空的写"没有"
var reg = function (r) { return h('td', { 'class': 'reg' }, r.registered ? '✓' : na('没登记')); };
// 一张表。cols = [[表头, 是不是数字列], …]；rows 的每一行是一组单元格的内容（文字或建好的元素）。访客能控制的文字都是当文字放进去的
function srcTable(id, cols, rows, empty) {
  if (!rows.length) return h('div', { 'class': 'empty', id: id }, empty || '这段时间没有数据');
  return h('div', { 'class': 'tblwrap' }, h('table', { id: id }, h('thead', null, h('tr', null, cols.map(function (c) { return h('th', { 'class': c[1] ? 'num' : null }, c[0]); }))),
    h('tbody', null, rows.map(function (cells) { return h('tr', null, cells.map(function (c, i) { return c && c.tagName === 'TD' ? c : h('td', { 'class': cols[i][1] ? 'num' : null }, c); })); }))));
}
// 一条规则的条件写成一句话
function ruleText(r) {
  var p = [];
  if (r.source) p.push('来源是 ' + r.source);
  if (r.medium) p.push('媒介是 ' + r.medium);
  if (r.campaign) p.push('广告系列是 ' + r.campaign);
  return p.join('，');
}
function logText(l) {
  var d = l.detail || {};
  if (l.action === 'mode') return '渠道改成由' + (WHO_JUDGE[d.to] || d.to) + '判（原来是' + (WHO_JUDGE[d.from] || d.from) + '）';
  return (l.action === 'add' ? '加规则：' : l.action === 'delete' ? '删规则：' : l.action + '：') + ruleText(d) + ' → ' + ch(d.ch);
}
// ---------- 操作：向"体检与设置"的接口发请求 ----------
var FIELD = { scene: '场景', path: '落地页', source: '来源', medium: '媒介', campaign: '广告系列', content: '创意', term: '关键词', note: '备注', rule: '这条规则', ch: '渠道', mode: '由谁判', site: '本站的网址' };
var WHY = { required: '没填', too_long: '太长了', invalid_string: '写法不对', invalid_enum: '不在能选的里面', invalid_format: '写法不对（要写成 / 开头的路径，不能有空格）', invalid_host: '不是本站的地址',
  looks_like_contact: '里面有像邮箱或电话的内容（8 位以上连着的数字也算，所以别写完整日期，写到年月，如 202612）', duplicate: '已经有一条条件相同的了' };
// 接口没做成时，给人看的一句话
function opError(r) {
  var b = r.body || {}, k;
  if (b.code === 'invalid' && b.errors) for (k in b.errors) return (FIELD[k] || k) + (WHY[b.errors[k]] || '不对（' + b.errors[k] + '）');
  if (b.code === 'bad_origin') return '网站没认出这次操作是从本站后台发出的。请用网站自己的域名打开后台再试；还不行，把这句话发到插件的支持论坛（bad_origin）';
  if (b.code === 'busy') return '数据还在整理，过一会儿再试';
  if (b.code === 'browser_mode') return '这个站的渠道现在是访客的浏览器判的，要先改成由服务器判';
  if (b.code === 'not_found') return '这条规则已经不在了，刷新一下再看';
  if (r.status === 403) return '没有权限';
  return typeof b.msg === 'string' && b.msg ? b.msg : '（' + (b.code || r.status) + '）';
}
// 发一次请求；成了调 onOk(应答)，没成把原因写在栏目顶上
function mpost(q, body, onOk) {
  OP.busy = true; OP.msg = '';
  render();
  mcall('POST', q, body).then(function (r) {
    OP.busy = false;
    if (r.status === 200 && r.body && r.body.ok === true) return onOk(r.body);
    OP.confirm = null; OP.msg = '没有做成：' + opError(r);
    render();
  }).catch(function () { OP.busy = false; OP.confirm = null; OP.msg = '连不上网站，没有做成'; render(); });
}
// 判法改了（加了、删了规则，换了由谁判）：历史数据要重算，各个标签、概览、访客轨迹的数都要重新取
function afterChange() {
  OP.confirm = null;
  SBUSY = true;
  SRC = {};
  dirty.overview = dirty.visits = true;
  render();
  load();
}
var changed_n = function (d) { return '会改动 ' + fmt(d.sessions) + ' 次访问、' + fmt(d.leads) + ' 条询盘的渠道'; };
// 待归类里"归到…"：按这一组的来源、媒介做一条规则（来源、媒介都没有的才按广告系列）。先看会改动多少，点了确定才加
function ruleOf(r, c) {
  var rule = { ch: c };
  if (r.source || r.medium) { if (r.source) rule.source = r.source; if (r.medium) rule.medium = r.medium; } else rule.campaign = r.campaign;
  return rule;
}
function askRule(r, c) {
  var rule = ruleOf(r, c);
  mpost('rule_preview', { rule: rule }, function (b) {
    OP.confirm = { text: '加一条规则：' + ruleText(rule) + ' → ' + ch(c) + '。' + changed_n(b.data) + '。', ok: function () { mpost('rule_add', { rule: rule }, afterChange); } };
    render();
  });
}
function askDelete(r) {
  mpost('rule_preview', { 'delete': r.id }, function (b) {
    OP.confirm = { text: '删掉这条规则（' + ruleText(r) + ' → ' + ch(r.ch) + '）。' + changed_n(b.data) + '。', ok: function () { mpost('rule_delete', { id: r.id }, afterChange); } };
    render();
  });
}
// 换由谁判：先出对照表
function askMode(to) {
  mpost('channel_preview', { mode: to }, function (b) {
    var d = b.data;
    OP.confirm = { text: '把这个站的渠道改成由' + WHO_JUDGE[to] + '判。' + changed_n(d) + '（这里的数含机器和自己人）。' + (d.sessions > d.diff.length ? '下面只列出其中 ' + fmt(d.diff.length) + ' 次。' : ''),
      extra: function () {
        var rows = Object.keys(d.before).filter(function (k) { return d.before[k] || d.after[k]; }).map(function (k) { return [ch(k), fmt(d.before[k]), fmt(d.after[k])]; });
        return [srcTable('pv-table', [['渠道'], ['改之前', true], ['改之后', true]], rows, '没有访问'),
          d.diff.length ? srcTable('pv-diff', [['哪次访问'], ['入口页'], ['原来的渠道'], ['改成']], d.diff.map(function (x) { return ['编号 ' + String(x.id).slice(0, 8), x.entry || '', ch(x.from), ch(x.to)]; })) : null];
      },
      ok: function () { mpost('channel_mode', { mode: to }, afterChange); } };
    render();
  });
}
// ---------- 链接生成器 ----------
var HINT = { campaign_format: '提示：广告系列建议只用小写字母、数字、下划线（如 eu_seo_leadgen_202612）。这一条照样能用。',
  browser_mode_unassigned: '提示：这个站的渠道现在是访客的浏览器判的，它不认这种媒介，这条链接带来的访问会算进"未归类"。改成由服务器判以后才会归到对的渠道。' };
function sceneOf(scenes, id) { return scenes.filter(function (x) { return x.id === id; })[0] || scenes[0]; }
function setScene(scenes, id) {
  var sc = sceneOf(scenes, id);
  G.scene = sc.id; G.source = sc.sources.length ? sc.sources[0] : ''; G.medium = sc.medium || ''; G.out = null; G.msg = '';
}
function genGo() {
  if (G.busy) return;
  G.busy = true; G.msg = ''; G.copied = '';
  render();
  mcall('POST', 'link_save', { link: { scene: G.scene, path: G.path, source: G.source, medium: G.medium, campaign: G.campaign, content: G.content, term: G.term, note: G.note } }).then(function (r) {
    G.busy = false;
    if (r.status === 200 && r.body && r.body.ok === true) { G.out = r.body.link; delete SRC.links; delete SRC.campaign; delete SRC.utm; delete SRC.pending; }   // 台账多了一行，"登记"那一列要重新取
    else { G.out = null; G.msg = '没有生成：' + opError(r); }
    render();
  }).catch(function () { G.busy = false; G.out = null; G.msg = '连不上网站，没有生成'; render(); });
}
function copyText(t, id) {
  var done = function () { G.copied = id; render(); setTimeout(function () { if (G.copied === id) { G.copied = ''; if (S.view === 'sources' && S.stab === 'generator') render(); } }, 1500); };
  var old = function () {   // 浏览器不给用剪贴板接口时的老办法
    var ta = h('textarea', { style: 'position:fixed;left:-9999px;top:0' });
    ta.value = t; document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
    done();
  };
  if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(t).then(done, old); else old();
}
function qrDownload(o) {
  var cv = document.createElement('canvas');
  if (!window.HDQR || !window.HDQR.draw(cv, o.url, 8, 4)) { G.msg = '这条链接太长，生成不了二维码'; return render(); }
  var a = h('a', { href: cv.toDataURL('image/png'), download: 'qr-' + (String(o.campaign).toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '') || 'link') + '.png' });
  document.body.appendChild(a); a.click(); document.body.removeChild(a);
}
function genView() {
  var d = SRC.generator;
  if (!MANAGE) return h('p', { 'class': 'hint', id: 'gen-off' }, '按场景生成带 UTM 的链接并登记进链接台账。生成要有管理权限：请从"体检与设置"的入口打开这个页面。');
  if (!d) return h('div', { 'class': 'empty' }, '正在取数据…');
  var scenes = d.scenes || [];
  if (!scenes.length) return h('div', { 'class': 'empty' }, '场景表没取到');
  if (!G.scene) setScene(scenes, scenes[0].id);
  var sc = sceneOf(scenes, G.scene);
  var inp = function (id, key, ph, dis) { var e = h('input', { id: id, type: 'text', autocomplete: 'off', spellcheck: 'false', placeholder: ph || null, disabled: !!dis, oninput: function (ev) { G[key] = ev.target.value; } }); e.value = G[key]; return e; };
  var row = function (id, label, ctl) { return h('div', { 'class': 'row' }, h('label', { 'for': id }, label), ctl); };
  var pickOf = function (id, opts, cur, on) { var e = h('select', { id: id, onchange: function (ev) { on(ev.target.value); } }, opts.map(function (o) { var op = h('option', { value: o[0] }, o[1]); if (o[0] === cur) op.selected = true; return op; })); e.value = cur; return e; };
  var source = sc.sources.length > 1 ? pickOf('gen-source', sc.sources.map(function (x) { return [x, x]; }), G.source, function (v) { G.source = v; }) : inp('gen-source', 'source', sc.source_hint, sc.sources.length === 1);
  var o = G.out, btn = function (id, t) { return h('button', { id: id, 'class': 'btn', type: 'button', onclick: function () { copyText(t, id); } }, G.copied === id ? '已复制' : '复制'); };
  var out = !o ? null : h('div', { id: 'gen-out' }, h('code', { id: 'gen-url' }, o.url),
    h('div', { 'class': 'hc-act' }, btn('gen-copy', o.url), window.HDQR ? h('button', { id: 'gen-qr', 'class': 'btn', type: 'button', onclick: function () { qrDownload(o); } }, '下载二维码') : null),
    o.suffix ? [h('p', { 'class': 'hint' }, '最终到达网址后缀（贴进 Google 广告后台用）：'), h('code', { id: 'gen-suffix' }, o.suffix), btn('gen-suffix-copy', o.suffix)] : null,
    h('p', { id: 'gen-reg', 'class': 'hint' }, o.existed ? '这一组参数早就登记过了：' + (o.who || '（没记下是谁）') + ' ' + tm(o.created_at) + '。台账里没有新增。' : '已登记：' + o.who + ' ' + tm(o.created_at)),
    o.hints && o.hints.length ? h('p', { id: 'gen-hints', 'class': 'hint' }, o.hints.map(function (k) { return HINT[k] || k; }).join(' ')) : null);
  return [h('form', { id: 'gen', onsubmit: function (e) { e.preventDefault(); genGo(); } },
    row('gen-scene', '场景', pickOf('gen-scene', scenes.map(function (x) { return [x.id, x.name]; }), sc.id, function (v) { setScene(scenes, v); render(); })),
    row('gen-source', '来源', source), row('gen-medium', '媒介', inp('gen-medium', 'medium', '如 email、social、cpc', sc.medium != null)),
    row('gen-path', '落地页', inp('gen-path', 'path', '如 /services/seo/')), row('gen-campaign', '广告系列', inp('gen-campaign', 'campaign', '如 eu_seo_leadgen_202612')),
    row('gen-content', '创意', inp('gen-content', 'content', '可以不填，如 video_a')), row('gen-term', '关键词', inp('gen-term', 'term', '可以不填')), row('gen-note', '备注', inp('gen-note', 'note', '可以不填，只存在台账里')),
    h('p', { 'class': 'hint' }, sc.ch ? '这个场景的链接会归到"' + ch(sc.ch) + '"。' : '自定义的链接按渠道规则判。', '广告系列的建议格式：市场_产品或服务_目的_年月。来源、媒介、广告系列里不要写邮箱、电话、完整日期。'),
    h('div', { style: 'margin-top:12px' }, h('button', { id: 'gen-go', 'class': 'btn', type: 'button', disabled: G.busy, onclick: genGo }, '生成'), h('span', { id: 'gen-msg', role: 'status' }, G.msg))), out];
}
function sourcesBody() {
  var t = S.stab, d = SRC[t], N = [['访问', true], ['询盘', true]], lock = SBUSY || OP.busy;
  if (t === 'generator') return genView();
  if (!d) return h('div', { 'class': 'empty' }, '正在取数据…');
  var more = d.more ? h('p', { 'class': 'hint' }, '只列出最多的 ' + d.rows.length + ' 行，后面还有。') : null;
  var nums = function (r) { return [fmt(r.sessions), r.leads ? fmt(r.leads) : '']; };
  if (t === 'channel') return [srcTable('src-table', [['渠道']].concat(N), d.rows.map(function (r) { return [ch(r.ch)].concat(nums(r)); })), more];
  if (t === 'source') return [srcTable('src-table', [['来源'], ['渠道']].concat(N), d.rows.map(function (r) { return [r.source, ch(r.ch)].concat(nums(r)); }), '这段时间没有带来源的访问'),
    h('p', { 'class': 'hint' }, '链接上带了 utm_source 的，来源就是它；没带的，来源是访客从哪个网站点过来的。'), more];
  if (t === 'campaign') return [srcTable('src-table', [['广告系列'], ['来源 / 媒介'], ['渠道']].concat(N, [['登记']]), d.rows.map(function (r) { return [r.campaign, [val(r.source), ' / ', val(r.medium)], ch(r.ch)].concat(nums(r), [reg(r)]); }), '这段时间没有带广告系列的访问'),
    h('p', { 'class': 'hint' }, '"登记"是这一组来源、媒介、广告系列在链接台账里有没有。没登记的，要么是别人手写的链接，要么是拼错了。'), more];
  if (t === 'utm') return [srcTable('src-table', [['来源'], ['媒介'], ['广告系列'], ['创意'], ['关键词'], ['渠道']].concat(N, [['登记']]),
    d.rows.map(function (r) { return [val(r.source), val(r.medium), val(r.campaign), val(r.content), val(r.term), ch(r.ch)].concat(nums(r), [reg(r)]); }), '这段时间没有带 UTM 的访问'), more];
  if (t === 'click') return [srcTable('src-table', [['点击编号'], ['渠道']].concat(N), d.rows.map(function (r) { return [r.click, ch(r.ch)].concat(nums(r)); }), '这段时间没有带广告点击编号的访问'),
    h('p', { 'class': 'hint' }, '点击编号是访客点广告时广告平台加在链接上的（如 gclid 是 Google 广告）。这里只记是哪一种，不存编号本身。它是访客最近 90 天里点广告留下的，不一定是这一次访问点的，所以渠道不一定是付费。'), more];
  if (t === 'pending') {
    if (d.needs_server_mode) return h('p', { 'class': 'hint', id: 'pending-off' }, '待归类列的是"带了 UTM、但对不上任何规则"的访问。这个站的渠道现在是访客的浏览器判的，没有规则可对，所以这里是空的。要用它，先把渠道改成由服务器判。');
    var to = function (r) {   // "归到…"：选一个渠道
      return h('select', { 'class': 'assign act', 'aria-label': '归到', 'data-source': r.source, 'data-medium': r.medium, 'data-campaign': r.campaign, disabled: lock, onchange: function (e) { if (e.target.value) askRule(r, e.target.value); } },
        [h('option', { value: '' }, '归到…')].concat(Object.keys(CH).filter(function (k) { return k !== 'unassigned' && k !== 'unknown'; }).map(function (k) { return h('option', { value: k }, CH[k]); })));
    };
    return [srcTable('src-table', [['来源'], ['媒介'], ['广告系列']].concat(N, [['登记']], MANAGE ? [['归到']] : []), d.rows.map(function (r) { return [val(r.source), val(r.medium), val(r.campaign)].concat(nums(r), [reg(r)], MANAGE ? [to(r)] : []); }), '没有待归类的访问：带了 UTM 的都对上了规则'),
      h('p', { 'class': 'hint' }, '这些访问的链接上带了 UTM，但来源、媒介对不上任何规则，所以算在"未归类"里。常见的原因是拼错了，或者用了我们不认识的媒介。' + (MANAGE ? '在"归到"里选一个渠道，就按这一组的来源、媒介加一条规则，以前的访问跟着重算。' : '')), more];
  }
  if (t === 'links') {
    var scene = {};
    (d.scenes || []).forEach(function (x) { scene[x.id] = x.name; });
    // 分享页的接口不给"谁建的""备注"（可能写着内部人名、客户名）：这两列不画
    return [srcTable('src-table', [['场景'], ['落地页'], ['来源 / 媒介'], ['广告系列'], ['创意'], ['关键词']].concat(N, SHARE ? [['什么时候']] : [['谁建的'], ['什么时候'], ['备注']]),
      d.rows.map(function (r) { return [scene[r.scene] || r.scene, r.path, [r.source, ' / ', r.medium], r.campaign, val(r.content), val(r.term)].concat(nums(r), SHARE ? [tm(r.created_at)] : [val(r.who), tm(r.created_at), r.note]); }), '台账里还没有链接'),
      h('p', { 'class': 'hint' }, '访问和询盘数的是来源、媒介、广告系列三项和这条链接相同的访问（服从上面选的时间和访客）。'), more];
  }
  // 渠道规则
  var off = d.mode !== 'server';
  var del = function (r) { return h('button', { 'class': 'btn del act', type: 'button', 'data-id': r.id, disabled: lock, onclick: function () { askDelete(r); } }, '删除'); };
  return [h('p', { id: 'rules-mode', 'class': 'hint' }, '这个站的渠道现在由' + (WHO_JUDGE[d.mode] || d.mode) + '判。' + (off ? '下面的规则要先改成由服务器判才起作用。' : '一次访问从上往下对，先对上哪一条就归到哪个渠道。')),
    MANAGE ? h('div', { 'class': 'hc-act' }, h('button', { id: 'mode-switch', 'class': 'btn act', type: 'button', disabled: lock, onclick: function () { askMode(off ? 'server' : 'browser'); } }, off ? '改成由服务器判' : '改成由访客的浏览器判'),
      h('span', { 'class': 'hint', style: 'margin:0;align-self:center' }, '点了以后先出对照表，确定了才改。改完历史数据会重算，可以再改回来。')) : null,
    h('h3', null, '自己加的规则'), srcTable('rules-own', [['什么情况'], ['归到'], ['谁加的'], ['什么时候']].concat(MANAGE ? [['']] : []), d.rules.map(function (r) { return [ruleText(r), ch(r.ch), val(r.who), tm(r.created_at)].concat(MANAGE ? [del(r)] : []); }), '还没有自己加的规则'),
    h('h3', null, '默认规则（只能看）'), srcTable('rules-default', [['什么情况'], ['归到']], d.defaults.map(function (r) { return [r.when, ch(r.ch)]; })),
    h('h3', null, '最近的改动'), srcTable('rules-log', [['什么时候'], ['谁'], ['做了什么'], ['改动的访问', true], ['改动的询盘', true]], d.log.map(function (l) { return [tm(l.at), val(l.who), logText(l), fmt(l.changed_sessions), fmt(l.changed_leads)]; }), '还没有改动记录')];
}
function sourcesView() {
  var tabs = h('div', { 'class': 'tabs stabs', role: 'tablist', id: 'src-tabs' }, STABS.map(function (x) {
    return h('button', { type: 'button', role: 'tab', 'data-tab': x[0], 'aria-selected': String(S.stab === x[0]), onclick: function () { S.stab = x[0]; OP.confirm = null; OP.msg = ''; if (SRC[x[0]]) render(); else load(); } },
      x[1] + (x[0] === 'pending' && SPENDING ? ' (' + fmt(SPENDING) + ')' : ''));
  }));
  return [SMODE === 'browser' && !SHARE ? h('p', { 'class': 'note', id: 'src-mode' }, '这个站的渠道现在是访客的浏览器判的。"待归类"和"渠道规则"要先改成由服务器判才起作用。') : null,
    SBUSY ? h('p', { 'class': 'note', id: 'src-busy' }, '渠道正在重算，数字还会变。重算完之前不能再改规则、换由谁判。') : null,
    OP.msg ? h('p', { 'class': 'note', id: 'src-msg', role: 'alert' }, OP.msg) : null,
    OP.confirm ? h('div', { 'class': 'note', id: 'confirm' }, h('p', { id: 'confirm-text' }, OP.confirm.text), OP.confirm.extra ? OP.confirm.extra() : null,
      h('div', { 'class': 'hc-act' }, h('button', { id: 'confirm-ok', 'class': 'btn', type: 'button', disabled: OP.busy, onclick: OP.confirm.ok }, '确定'),
        h('button', { id: 'confirm-cancel', 'class': 'btn', type: 'button', disabled: OP.busy, onclick: function () { OP.confirm = null; render(); } }, '取消'))) : null,
    h('section', { 'class': 'card', id: 'sources' }, tabs, sourcesBody())];
}

// ============================================================ 事件与转化
// 漏斗四格，按人：每一格是"做到这一步或更后面的人"
var FUNNEL = { visit: ['来访', '有任何动作的访客'], contact: ['联系动作', '点咨询按钮、邮箱、电话、WhatsApp，看微信二维码，复制联系方式，打开在线客服或询盘弹窗'],
  form: ['开始填表', '开始填表单（提交了询盘的也算）'], lead: ['询盘', '提交了询盘'] };
function eventsView() {
  if (!EVD) return h('section', { 'class': 'card' }, h('div', { 'class': 'empty' }, '正在取数据…'));
  var f = EVD.funnel, top = f.length ? f[0].visitors : 0;
  var funnel = h('section', { 'class': 'card', id: 'funnel' }, h('div', { 'class': 'chead' }, h('h2', null, '漏斗'), h('span', { 'class': 'na' }, '按人数；每一格是做到这一步或更后面的人')),
    top ? f.map(function (x, i) {
      var prev = i ? f[i - 1].visitors : 0, nm = FUNNEL[x.step] || [x.step, ''];
      return h('div', { 'class': 'fs', 'data-step': x.step, title: nm[1] },
        h('div', null, nm[0]),
        h('div', { 'class': 'bar', role: 'img', 'aria-label': nm[0] + ' ' + x.visitors + ' 人' }, h('i', { style: 'width:' + Math.max(x.visitors ? 1 : 0, Math.round(x.visitors / top * 100)) + '%' })),
        h('div', { 'class': 'num' }, fmt(x.visitors) + ' 人', i ? h('small', null, '占上一格 ' + pct(x.visitors, prev), prev < SMALL ? [' ', small()] : null) : null));
    }) : h('div', { 'class': 'empty' }, '这段时间没有访客'),
    EVD.anon_leads ? h('p', { 'class': 'hint', id: 'funnel-anon' }, '另有 ' + fmt(EVD.anon_leads) + ' 条询盘没有访客编号（访客没有同意追踪），不在漏斗里' + (SHARE ? '。' : '，在"询盘"栏目里看得到。')) : null);
  var events = h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, '各事件'), h('span', { 'class': 'na' }, '次数和人数；人数只数有访客编号的')),
    srcTable('ev-table', [['事件'], ['次数', true], ['人数', true]], EVD.events.map(function (x) { return [evName(x.name), fmt(x.count), fmt(x.visitors)]; }), '这段时间没有事件'));
  if (SHARE) return [funnel, events];   // 分享页不给"询盘前看过的页面"
  var pages = h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, '询盘的人在询盘前看过的页面'), h('span', { 'class': 'na' }, '按人数，前 20 个')),
    srcTable('lead-pages-top', [['页面'], ['人数', true]], EVD.lead_pages.map(function (x) { return [h('td', { 'class': 'path' }, x.path), fmt(x.visitors)]; }), '这段时间没有询盘'),
    h('p', { 'class': 'hint' }, '数的是这段时间里提交过询盘的人，在他最后一次询盘之前看过的页面，不限时间：B2B 的访客常常隔几天才询盘，前几次看的页面也算。'));
  return [h('div', { 'class': 'pair' }, funnel, qualityCard()), h('div', { 'class': 'pair' }, events, pages)];
}
// 询盘质量：这段时间的询盘走到了哪一级。按条数；每一格是到了这一级或更后面的（分级条数来自 q=board）
function qualityCard() {
  var bd = boardNow(), g = bd ? bd.grades : {}, steps = [['询盘', gsum(g, 'pending')], ['AQL', gsum(g, 'aql')], ['MQL', gsum(g, 'mql')], ['SQL', gsum(g, 'sql')]], all = steps[0][1];
  return h('section', { 'class': 'card', id: 'funnel-q' }, h('div', { 'class': 'chead' }, h('h2', null, '询盘质量'), h('span', { 'class': 'na' }, '按条数；每一格是到了这一级或更后面的')),
    bd ? steps.map(function (x, i) {
      var up = i ? steps[i - 1][1] : 0;
      return h('div', { 'class': 'fs' + (i === 2 ? ' mql' : '') }, h('div', null, x[0]), h('div', { 'class': 'bar', role: 'img', 'aria-label': x[0] + ' ' + x[1] + ' 条' }, h('i', { style: 'width:' + (all ? x[1] / all * 100 : 0).toFixed(1) + '%' })),
        h('div', { 'class': 'num' }, fmt(x[1]) + ' 条', i ? h('small', null, '占上一格 ' + pct(x[1], up), up && up < SMALL ? [' ', small()] : null) : null));
    }) : h('div', { 'class': 'empty' }, BERR ? '暂时取不到，刷新再看' : '正在取数据…'));
}

// ============================================================ 询盘
// 询盘列表的查询条件：服从时间、访客两个筛选和上面点的那一级（概览里点出来的那些筛选不管）
function leadParts() {
  var parts = ['q=leads'].concat(whenParts());
  if (S.lgrade) parts.push('grade=' + encodeURIComponent(S.lgrade));
  return parts;
}
// 把新取回来的一批接到已有的后面：同一条不放两次（两次取数之间有新询盘进来时，后一批会和前一批重几行）
function leadJoin(rows, more) {
  var have = {};
  rows.forEach(function (r) { have[r.id] = true; });
  return rows.concat(more.filter(function (r) { return !have[r.id]; }));
}
// 取询盘列表：从头取 target 行（接口一次最多给 200 行，不够就从第 200 行起接着取）
function fetchLeads(target) {
  var rows = [];
  (function next(offset) {
    request(leadParts().concat(['limit=' + Math.min(200, Math.max(1, target - rows.length)), 'offset=' + offset]), function (data) {
      rows = leadJoin(rows, data.rows);
      if (data.rows.length && rows.length < target && offset + data.rows.length < data.total) return next(offset + data.rows.length);
      L = { total: data.total, grades: data.grades, rows: rows };
      dirty.leads = false;
      render();
    });
  })(0);
}
// 再取下一批，接在后面
function moreLeads() {
  request(leadParts().concat(['limit=' + LEADS_PAGE, 'offset=' + L.rows.length]), function (data) {
    L = { total: data.total, grades: data.grades, rows: leadJoin(L.rows, data.rows) };
    render();
  });
}
function pickGrade(g) {
  S.lgrade = S.lgrade === g ? null : g;
  S.lopen = null;
  fetchLeads(LEADS_PAGE);
}
// 点开或收起一条询盘。点开时把分级和备注放进 LE（还没取到详情时等取到再放）
function openLead(id) {
  if (S.lopen === id) { S.lopen = null; return render(); }
  S.lopen = id;
  LE = { grade: '', note: '', msg: '', ok: false, busy: false };
  var take = function (d) { LE.grade = d.grade; LE.note = d.note || ''; };
  if (LDET[id]) { take(LDET[id]); return render(); }
  request(['q=lead', 'id=' + encodeURIComponent(id)], function (data) { LDET[id] = data; if (S.lopen === id) take(data); render(); });
}
var LEAD_WHY = { looks_like_contact: '备注里不要写联系方式（邮箱、电话都不行；日期可以写）', too_long: '备注最多 200 个字', invalid_string: '备注的写法不对', invalid_enum: '分级不在能选的里面' };
// 给一条询盘标分级。返回 Promise：{ ok, mark, msg }，msg 是没存上时写给人看的原因
function postMark(id, grade, note) {
  return fetch(LEAD + (LEAD.indexOf('?') < 0 ? '?' : '&') + 'q=mark&id=' + encodeURIComponent(id), { method: 'POST', headers: hdrs({ 'Content-Type': 'application/json' }), credentials: 'same-origin', cache: 'no-store', body: JSON.stringify({ grade: grade, note: note }) }).then(function (r) {
    return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) {} return { status: r.status, body: j }; });
  }).then(function (r) {
    var b = r.body || {}, k;
    if (r.status === 200 && b.ok === true && b.mark) return { ok: true, mark: b.mark };
    if (b.code === 'invalid' && b.errors) for (k in b.errors) return { msg: LEAD_WHY[b.errors[k]] || '没有存上（' + b.errors[k] + '）' };
    if (r.status === 404) return { msg: '这条询盘已经不在了，刷新一下再看' };
    if (b.code === 'bad_origin') return { msg: '网站没认出这次操作是从本站后台发出的。请用网站自己的域名打开后台再试（bad_origin）' };
    if (r.status === 403) return { msg: '你的账号没有权限标分级' };
    return { msg: '没有存上（' + (b.code || r.status) + '），过一会儿再试' };
  }).catch(function () { return { msg: '连不上网站，没有存上' }; });
}
function saveLead(id) {
  LE.busy = true; LE.msg = ''; LE.ok = false;
  render();
  postMark(id, LE.grade, LE.note).then(function (x) {
    var k;
    LE.busy = false;
    if (!x.ok) { LE.msg = x.msg; return render(); }
    if (LDET[id]) for (k in x.mark) LDET[id][k] = x.mark[k];
    LE.note = x.mark.note; LE.msg = '已保存'; LE.ok = true;
    dirty.overview = true; BKEY = null; delete QS[id];
    fetchLeads(L ? Math.max(LEADS_PAGE, L.rows.length) : LEADS_PAGE);   // 这一行的分级、顶上的条数都要重新取
  });
}
// 一个来源写短一点：渠道，下面一行小字写来源
function srcShort(x) {
  if (!x) return na('没有记录');
  return [ch(x.ch || 'unassigned'), x.source || x.ref ? h('small', null, x.source || x.ref) : null];
}
var days = function (n) { return n == null ? na('不知道') : n === 0 ? '当天' : fmt(n) + ' 天'; };
// 网站给的"去后台看"的地址：只认本站的相对地址和 http(s) 地址
var safeHref = function (u) { return typeof u === 'string' && /^(\?|\/(?!\/)|https?:\/\/)/i.test(u) ? u : null; };
function leadDetail(id) {
  var d = LDET[id];
  if (!d) return h('div', { 'class': 'empty' }, '正在取这条询盘的明细…');
  var href = safeHref(d.record_url);
  var left = h('div', { 'class': 'lead-src' },
    h('div', { 'class': 'hint' }, h('div', null, '首次来源：' + srcText(d.first)), h('div', null, '末次来源：' + srcText(d.last)), h('div', null, '末次非直接来源：' + srcText(d.last_nd))), ipLine(d),
    h('h4', null, '来源路径'),
    d.path && d.path.length ? h('ol', { id: 'lead-path' }, d.path.map(function (x) { return h('li', null, srcText(x)); })) : h('p', { 'class': 'na', id: 'lead-path' }, '这条询盘没有带来源路径'),
    h('h4', null, '询盘前看过的页面'),
    d.pages && d.pages.length ? h('ol', { id: 'lead-pages' }, d.pages.map(function (p) { return h('li', null, tm(p.t) + ' ', h('span', { 'class': 'p' }, p.path || '')); })) : h('p', { 'class': 'na', id: 'lead-pages' }, '没有记录'),
    href ? [h('a', { id: 'lead-record', 'class': 'btn', href: href, target: '_blank', rel: 'noopener noreferrer' }, '去网站后台看联系方式'),
      h('p', { 'class': 'hint', id: 'lead-record-hint' }, '联系方式只在网站后台的询盘记录里，这里不显示。打不开的话，说明你的账号没有表单权限，请联系网站管理员。')]
      : h('p', { 'class': 'hint', id: 'lead-record-none' }, '海豚探针不存联系方式，请到表单插件或它发给你的邮件里找。'));
  var by = h('p', { 'class': 'hint', id: 'lead-mark-by' }, d.who ? '上次是 ' + d.who + ' 在 ' + tm(d.at) + ' 标的' : '还没有人标过');
  var right;
  if (!LEAD) right = h('div', { 'class': 'lead-mark who' }, h('h4', null, '分级：' + (GNAME[d.grade] || d.grade)), d.note ? h('p', null, '备注：' + d.note) : null, by);
  else right = h('div', { 'class': 'lead-mark who' }, h('h4', null, '给这条询盘分级'),
    h('label', null, '分级', h('select', { id: 'lead-grade', disabled: LE.busy, onchange: function (e) { LE.grade = e.target.value; } },
      GRADES.map(function (g) { return h('option', { value: g[0], selected: g[0] === LE.grade }, g[1] + '：' + g[2]); }))),
    h('label', null, '备注（可以不写）', h('input', { id: 'lead-note', type: 'text', maxlength: 200, value: LE.note, disabled: LE.busy, placeholder: '一句话，最多 200 个字。不要写邮箱、电话',
      oninput: function (e) { LE.note = e.target.value; } })),
    h('button', { id: 'lead-save', 'class': 'btn', type: 'button', disabled: LE.busy, onclick: function () { saveLead(id); } }, LE.busy ? '正在保存…' : '保存'),
    LE.msg ? h('p', { id: 'lead-msg', role: LE.ok ? 'status' : 'alert', style: LE.ok ? 'color:var(--ink-secondary)' : 'color:var(--status-error)' }, LE.msg) : null,
    by);
  return h('div', { 'class': 'dgrid' }, left, right);
}
function leadsView() {
  if (!L) return h('section', { 'class': 'card' }, h('div', { 'class': 'empty' }, '正在取数据…'));
  var head = ['时间', '国家', '表单', '首次来源', '末次非直接来源', '来访次数', '隔了几天', '分级'];
  var grades = h('div', { id: 'lead-grades', role: 'group', 'aria-label': '按分级筛选' }, GRADES.map(function (g) {
    return h('button', { type: 'button', 'data-grade': g[0], 'aria-pressed': String(S.lgrade === g[0]), title: g[2] + (S.lgrade === g[0] ? '。再点一下取消' : '。点一下只看这一级'), onclick: function () { pickGrade(g[0]); } },
      g[1] + ' ', h('b', null, fmt(L.grades[g[0]] || 0)));
  }));
  var all = gsum(L.grades, 'pending'), ladder = h('div', { id: 'ladder' }, [['询盘', 'pending'], ['AQL', 'aql'], ['MQL', 'mql'], ['SQL', 'sql']].map(function (x) {
    var n = gsum(L.grades, x[1]);
    return h('div', { title: x[1] === 'pending' ? null : '到了这一级或更后面的' }, x[0], h('b', null, fmt(n)), x[1] === 'pending' ? null : pct(n, all), h('span', { 'class': 'b' }, h('i', { style: 'width:' + (all ? n / all * 100 : 0).toFixed(1) + '%' })));
  }));
  var body = [];
  L.rows.forEach(function (r) {
    var on = S.lopen === r.id;
    body.push(h('tr', { 'class': 'lead' + (on ? ' on' : ''), 'data-id': r.id, tabindex: 0, 'aria-expanded': String(on), title: on ? '再点一下收起' : '点一下看来源、给它分级',
      onclick: function () { openLead(r.id); }, onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openLead(r.id); } } },
      h('td', null, tm(r.t)), h('td', null, placeOf(r)), h('td', { 'class': 'path' }, r.form || na('不知道')),
      h('td', null, srcShort(r.first)), h('td', null, srcShort(r.last_nd)), h('td', { 'class': 'num' }, fmt(r.visits)), h('td', { 'class': 'num' }, days(r.days)), h('td', null, h('span', { 'class': 'chip2 g-' + r.grade }, GNAME[r.grade] || r.grade))));
    if (on) body.push(h('tr', { 'class': 'detail' }, h('td', { colspan: head.length }, leadDetail(r.id))));
  });
  var rest = L.total - L.rows.length;
  return h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, '询盘列表'), h('span', { 'class': 'na' }, '共 ' + fmt(L.total) + ' 条，新的在前；点一行看来源、给它分级')),
    ladder, grades,
    L.rows.length ? h('div', { 'class': 'tblwrap' }, h('table', { id: 'leads' }, h('thead', null, h('tr', null, head.map(function (t, i) { return h('th', { 'class': i === 5 || i === 6 ? 'num' : null }, t); }))), h('tbody', null, body)))
      : h('div', { 'class': 'empty', id: 'leads' }, S.lgrade ? '这段时间没有这一级的询盘' : '这段时间没有询盘'),
    rest > 0 ? h('button', { 'class': 'btn', id: 'leads-more', type: 'button', onclick: moreLeads }, '再显示 ' + Math.min(LEADS_PAGE, rest) + ' 条（还有 ' + fmt(rest) + ' 条）') : null,
    h('p', { 'class': 'hint' }, '联系方式不在这里显示：点开一条，用"去网站后台看联系方式"到网站自己的询盘记录里看。'));
}

// ============================================================ 筛选条、在线、底部
// 上海时间的日期（YYYY-MM-DD）。t 是秒
function dayOf(t) { return new Date((t + 8 * 3600) * 1000).toISOString().slice(0, 10); }
function dayAdd(d, n) { return dayOf(Date.parse(d + 'T00:00:00Z') / 1000 + n * 86400); }
function isDay(v) { var t = Date.parse(v + 'T00:00:00Z'); return /^\d{4}-\d{2}-\d{2}$/.test(v) && !isNaN(t) && dayOf(t / 1000) === v; }
function monthAdd(m, n) { return new Date(Date.UTC(Number(m.slice(0, 4)), Number(m.slice(5, 7)) - 1 + n, 1)).toISOString().slice(0, 7); }
// 本周（周一到今天）、上周（周一到周日）、本月（1 号到今天）、上月的起止日期；别的选项返回 null
function calRange(p) {
  var today = dayOf(Date.now() / 1000), mon = dayAdd(today, -((new Date(today + 'T00:00:00Z').getUTCDay() + 6) % 7)), first = today.slice(0, 8) + '01', prev = dayAdd(first, -1);
  return p === 'tw' ? [mon, today] : p === 'lw' ? [dayAdd(mon, -7), dayAdd(mon, -1)] : p === 'tm' ? [first, today] : p === 'lm' ? [prev.slice(0, 8) + '01', prev] : null;
}
// 现在看的是哪一段日子 [第一天, 最后一天]；还不知道时是 null。算法和接口一样：最近 N 天从有数据的最后一天往前数
function shownRange() {
  if (S.range === 'custom') return [S.from, S.to];
  var c = calRange(S.range), m = D ? D.meta : null;
  if (c) return c;
  if (!m || !m.max_day) return null;
  return S.range === 'all' ? [m.min_day, m.max_day] : [dayAdd(m.max_day, 1 - Number(S.range)), m.max_day];
}
// ---------- 时间筛选的面板。TP 是面板里正在选、还没生效的：range 选的哪一项，from、to 起止日期，pick 日历上点了第一下的那天，hover 鼠标指着的那天，
// month 日历显示的（第一个）月份，err 手敲出错的那一格和原因
var TP = { range: '30', from: '', to: '', pick: null, hover: null, month: '', err: null };
function timeMin() { return D && D.meta.min_day ? D.meta.min_day : null; }
function timeTwo() { return window.innerWidth >= 760; }
function timeLabel() {
  var r = shownRange(), name = RANGES.filter(function (x) { return x[0] === S.range; })[0];
  $('f-range').value = S.range;
  fill($('f-range-text'), [document.createTextNode(name ? name[1] : ''), r ? h('span', { 'class': 'dp-sub' }, ' ' + r[0] + ' – ' + r[1]) : null]);
}
function timeEnds() {
  if (TP.pick && TP.hover) return TP.pick < TP.hover ? [TP.pick, TP.hover] : [TP.hover, TP.pick];
  return [TP.from, TP.to];
}
function timeDraw() {
  fill($('f-presets'), [h('div', { 'class': 'dp-title' }, '快捷选择')].concat(RANGES.filter(function (x) { return !SHARE || (x[0] !== 'custom' && !calRange(x[0])); }).map(function (x) {
    var ic = s('svg', { 'class': 'dp-i', viewBox: '0 0 16 16', 'aria-hidden': 'true' });
    s('path', { d: 'M3.5 8.5l3 3 6-7' }, ic);
    return [!SHARE && (x[0] === 'tw' || x[0] === 'all') ? h('div', { 'class': 'dp-sep', role: 'separator' }) : null,
      h('button', { type: 'button', 'class': 'dp-opt', role: 'radio', 'aria-checked': String(TP.range === x[0]), 'data-p': x[0] }, h('span', null, x[1]), ic)];
  })));
  if (SHARE) return;
  var lo = timeMin(), hi = dayOf(Date.now() / 1000), e = timeEnds(), list = timeTwo() ? [TP.month, monthAdd(TP.month, 1)] : [TP.month];
  ['from', 'to'].forEach(function (w) {
    var el = $('f-' + w), bad = !!TP.err && TP.err.which === w;
    if (!bad && el.value !== TP[w]) el.value = TP[w];
    el.setAttribute('aria-invalid', String(bad));
  });
  $('f-err').hidden = !TP.err;
  $('f-err-text').textContent = TP.err ? TP.err.msg : '';
  fill($('f-months'), list.map(function (m) {
    var y = Number(m.slice(0, 4)), k = Number(m.slice(5, 7)) - 1, first = (new Date(Date.UTC(y, k, 1)).getUTCDay() + 6) % 7, n = new Date(Date.UTC(y, k + 1, 0)).getUTCDate(), cells = [], i, d, day, off, end;
    '一二三四五六日'.split('').forEach(function (w) { cells.push(h('span', { 'class': 'dp-wd', 'aria-hidden': 'true' }, w)); });
    for (i = 0; i < first; i++) cells.push(h('span'));
    for (d = 1; d <= n; d++) {
      day = m + '-' + (d < 10 ? '0' : '') + d;
      off = (lo !== null && day < lo) || day > hi;
      end = day === e[0] || day === e[1];
      cells.push(h('button', { type: 'button', 'class': 'dp-day' + (end ? ' end' : day > e[0] && day < e[1] ? ' in' : ''), 'data-d': day, disabled: off, 'aria-current': day === hi ? 'date' : null, 'aria-pressed': String(end),
        'aria-label': day + (day === hi ? '，今天' : '') + (off ? '，不能选' : '') }, d));
    }
    return h('div', { 'class': 'dp-month' }, h('div', { 'class': 'dp-mname' }, y + ' 年 ' + (k + 1) + ' 月'), h('div', { 'class': 'dp-grid' }, cells));
  }));
  $('f-prev').disabled = lo !== null && TP.month <= lo.slice(0, 7);
  $('f-next').disabled = list[list.length - 1] >= hi.slice(0, 7);
  $('f-hint').textContent = TP.pick ? '再点一下选结束日期' : '点一下选开始日期，再点一下选结束日期';
  $('f-sum').textContent = TP.pick ? '已选开始日期 ' + TP.pick : TP.from && TP.to ? TP.from + ' – ' + TP.to + '，共 ' + (Math.round((Date.parse(TP.to) - Date.parse(TP.from)) / 86400000) + 1) + ' 天' : '';
  $('f-apply').disabled = !!TP.pick || !!TP.err || !TP.from || !TP.to;
}
// 日历翻到能看见这一天的那一页（看两个月时，结束日期放在右边那个月）
function timeShow(d, right) {
  var m = d.slice(0, 7), last = dayOf(Date.now() / 1000).slice(0, 7);
  if (m === TP.month || (timeTwo() && m === monthAdd(TP.month, 1))) return;
  TP.month = timeTwo() && (right || m >= last) ? monthAdd(m, -1) : m;
}
function timeFocus(d) { var el = $('f-months').querySelector('[data-d="' + d + '"]'); if (el) el.focus(); }
function timeOpen() {
  var r = shownRange(), pop = $('f-pop');
  TP = { range: S.range, from: r ? r[0] : '', to: r ? r[1] : '', pick: null, hover: null, month: '', err: null };
  TP.month = (TP.to || dayOf(Date.now() / 1000)).slice(0, 7);
  if (timeTwo()) TP.month = monthAdd(TP.month, -1);
  timeDraw();
  pop.hidden = false;
  pop.getBoundingClientRect();
  pop.dataset.state = 'open';
  $('f-range').setAttribute('aria-expanded', 'true');
  var cur = $('f-presets').querySelector('[aria-checked="true"]');
  if (cur) cur.focus();
}
function timeClose(focus) {
  var pop = $('f-pop');
  if (pop.dataset.state !== 'open') return;
  pop.dataset.state = 'closing';
  $('f-range').setAttribute('aria-expanded', 'false');
  setTimeout(function () { if (pop.dataset.state === 'closing') { pop.hidden = true; pop.dataset.state = 'closed'; } }, 170);
  if (focus) $('f-range').focus();
}
// 手敲的日期：格式不对、不在能选的范围里，就说明原因、不采用。没改过的不管（"最近 30 天"的起点可以早于有数据的第一天）
function timeTyped(which) {
  var el = $('f-' + which), v = el.value.trim(), lo = timeMin(), hi = dayOf(Date.now() / 1000), other = which === 'from' ? 'to' : 'from', msg = '';
  if (v !== TP[which]) {
    if (!isDay(v)) msg = '日期要写成 ' + hi + ' 这样。';
    else if (v > hi || (lo !== null && v < lo)) msg = lo !== null ? '只能选 ' + lo + ' 到 ' + hi + ' 之间的日期（有数据的第一天到今天）。' : '最晚只能选到今天（' + hi + '）。';
  }
  if (msg) { TP.err = { which: which, msg: msg }; return timeDraw(); }
  if (TP.err && TP.err.which === which) TP.err = null;
  if (v !== TP[which]) {
    TP[which] = v;
    TP.range = 'custom';
    TP.pick = TP.hover = null;
    if (!TP[other] || TP.from > TP.to) TP[other] = v;   // 开始日期不能晚于结束日期：把另一头挪到同一天
    timeShow(v, which === 'to');
  }
  timeDraw();
}
function timeInit() {
  $('f-range').addEventListener('click', function () { if ($('f-pop').dataset.state === 'open') timeClose(false); else timeOpen(); });
  $('f-presets').addEventListener('click', function (e) {
    var b = e.target.closest('[data-p]');
    if (!b) return;
    if (b.getAttribute('data-p') === 'custom') { TP.range = 'custom'; TP.pick = TP.hover = null; timeDraw(); $('f-presets').querySelector('[data-p="custom"]').focus(); return; }
    S.range = b.getAttribute('data-p');
    timeClose(true);
    timeLabel();
    changed();
  });
  $('f-presets').addEventListener('keydown', function (e) {
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    e.preventDefault();
    var items = Array.prototype.slice.call($('f-presets').querySelectorAll('.dp-opt')), i = items.indexOf(document.activeElement);
    items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
  });
  document.addEventListener('mousedown', function (e) { if (!$('f-time').contains(e.target)) timeClose(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && $('f-pop').dataset.state === 'open') timeClose(true); });
  if (SHARE) { $('f-cal').parentNode.removeChild($('f-cal')); return; }   // 分享页只有快捷选项：没有日历，也不能手敲日期
  $('f-months').addEventListener('click', function (e) {
    var b = e.target.closest('[data-d]'), d;
    if (!b || b.disabled) return;
    d = b.getAttribute('data-d');
    TP.range = 'custom';
    TP.err = null;
    if (!TP.pick) { TP.pick = TP.hover = TP.from = TP.to = d; }
    else { TP.from = TP.pick < d ? TP.pick : d; TP.to = TP.pick < d ? d : TP.pick; TP.pick = TP.hover = null; }
    timeDraw();
    timeFocus(d);
  });
  $('f-months').addEventListener('mouseover', function (e) {   // 点了第一下以后，鼠标指到哪天，就先把这一段标出来
    var b = e.target.closest('[data-d]'), x;
    if (!b || b.disabled || !TP.pick || TP.hover === b.getAttribute('data-d')) return;
    TP.hover = b.getAttribute('data-d');
    x = timeEnds();
    Array.prototype.forEach.call($('f-months').querySelectorAll('[data-d]'), function (c) { var d = c.getAttribute('data-d'); c.className = 'dp-day' + (d === x[0] || d === x[1] ? ' end' : d > x[0] && d < x[1] ? ' in' : ''); });
  });
  $('f-months').addEventListener('keydown', function (e) {   // 方向键：左右走一天，上下走一周；走出这一页就翻页
    var step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key], b = e.target.closest('[data-d]'), d, lo = timeMin();
    if (!step || !b) return;
    e.preventDefault();
    d = dayAdd(b.getAttribute('data-d'), step);
    if (d > dayOf(Date.now() / 1000) || (lo !== null && d < lo)) return;
    if (!$('f-months').querySelector('[data-d="' + d + '"]')) { TP.month = monthAdd(TP.month, step < 0 ? -1 : 1); timeDraw(); }
    timeFocus(d);
  });
  $('f-prev').addEventListener('click', function () { TP.month = monthAdd(TP.month, -1); timeDraw(); });
  $('f-next').addEventListener('click', function () { TP.month = monthAdd(TP.month, 1); timeDraw(); });
  ['from', 'to'].forEach(function (which) {
    $('f-' + which).addEventListener('change', function () { timeTyped(which); });
    $('f-' + which).addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); timeTyped(which); } });
  });
  $('f-cancel').addEventListener('click', function () { timeClose(true); });
  $('f-apply').addEventListener('click', function () {
    if ($('f-apply').disabled) return;
    timeClose(true);
    if (TP.range !== 'custom') return;
    S.range = 'custom'; S.from = TP.from; S.to = TP.to;
    timeLabel();
    changed();
  });
}
function selectFill(sel, opts, cur) {
  fill(sel, opts.map(function (o) { var op = h('option', { value: o[0] }, o[1]); if (o[0] === cur) op.selected = true; return op; }));
  sel.value = cur;
}
var TITLES = { overview: '概览', visits: '访客轨迹', sources: '来源归因', events: '事件与转化', leads: '询盘', manage: '体检与设置' };
function chrome() {
  $('page-title').textContent = TITLES[S.view];
  $('updated').style.display = S.view === 'manage' ? 'none' : '';
  $('nav-overview').setAttribute('aria-current', S.view === 'overview' ? 'page' : 'false');
  $('nav-visits').setAttribute('aria-current', S.view === 'visits' ? 'page' : 'false');
  $('nav-sources').setAttribute('aria-current', S.view === 'sources' ? 'page' : 'false');
  $('nav-leads').setAttribute('aria-current', S.view === 'leads' ? 'page' : 'false');
  $('nav-events').setAttribute('aria-current', S.view === 'events' ? 'page' : 'false');
  var mg = S.view === 'manage';
  if ($('nav-manage')) $('nav-manage').setAttribute('aria-current', mg ? 'page' : 'false');
  // 体检与设置不分时间、不分访客：筛选框、当前在线、页脚那行数据说明都收起来
  $('filters').style.display = mg ? 'none' : '';
  $('st-online').style.display = mg || SHARE ? 'none' : '';   // 分享页不显示"当前在线"
  $('health').style.display = mg ? 'none' : '';
  if (mg) timeClose(false);
  timeLabel();
  selectFill($('f-who'), WHOS, S.who);
  $('chips').style.display = S.view === 'sources' || S.view === 'leads' || S.view === 'events' ? 'none' : '';   // 概览里点出来的筛选对"来源归因""事件与转化""询盘"不起作用：先收起来，回到概览、访客轨迹时还在
  fill($('chips'), Object.keys(S.f).map(function (d) {
    return h('button', { 'class': 'chip', type: 'button', title: '点一下去掉这个筛选', onclick: function () { delete S.f[d]; changed(); } }, h('span', null, DIMS[d] + '：' + labelOf(d, S.f[d])), '✕');
  }));
  var on = D ? D.online : 0, el = $('st-online');
  el.className = on > 0 ? '' : 'zero';
  fill(el, D ? [h('span', { 'class': 'dot' }), document.createTextNode('当前在线 '), h('b', null, fmt(on))] : []);
  if (!D) { $('health').textContent = ''; return; }
  $('health').textContent = (BODY.catching_up ? '正在整理历史数据，数字还会变 · ' : '') + '已排除机器流量 ' + fmt(D.bots.events) + ' 条事件 · 没有动作判成机器 ' + fmt(D.bots.idle_sessions) + ' 次访问 · 待定 ' + fmt(D.bots.pending_sessions) + ' 次';
}

function render() {
  AFTER = [];
  hideTip();
  chrome();
  var view = $('view');
  if (S.view === 'manage') fill(view, M.items ? manageView() : []);
  else if (S.view === 'visits') fill(view, [visitsView()]);
  else if (S.view === 'sources') fill(view, sourcesView());
  else if (S.view === 'leads') fill(view, [leadsView()]);
  else if (S.view === 'events') fill(view, eventsView());
  else if (D) fill(view, [h('div', { 'class': 'board' + (SHARE ? ' one' : '') },
    h('div', { 'class': 'stack' }, h('div', { 'class': 'card metrics' }, kpis(), trendCard()), sourcePanel(), pagePanel(),
      h('div', { 'class': 'pair' }, envPanel('p-country', 'country', '国家'), envPanel('p-device', S.tab.device, '设备', { key: 'device', cur: S.tab.device, opts: [['device', '设备'], ['browser', '浏览器'], ['os', '系统']] })),
      eventPanel()),
    SHARE ? null : h('div', { 'class': 'stack' }, todoCard(), funnelCard(), queueCard()))]);
  view.removeAttribute('aria-busy');
  AFTER.forEach(function (f) { f(); });
  renders++;
  setCheck();
  side();
}

// ============================================================ 开始
// 浅色、深色：选了哪个记在这台浏览器里（只记这一项，不含任何访客数据）；没记过就是浅色
var THEME = 'light';
try { if (localStorage.getItem('hd_theme') === 'dark') THEME = 'dark'; } catch (e) {}
function themeApply() { document.documentElement.setAttribute('data-theme', THEME); $('theme-text').textContent = THEME === 'dark' ? '浅色' : '深色'; }
function themeFlip() { THEME = THEME === 'dark' ? 'light' : 'dark'; try { localStorage.setItem('hd_theme', THEME); } catch (e) {} themeApply(); }
$('theme').addEventListener('click', themeFlip);
themeApply();
$('site-name').textContent = location.host;
timeInit();
$('f-who').addEventListener('change', function (e) { S.who = e.target.value; changed(); });
$('nav-overview').addEventListener('click', function () { go('overview'); });
$('nav-visits').addEventListener('click', function () { go('visits'); });
$('nav-sources').addEventListener('click', function () { go('sources'); });
$('nav-leads').addEventListener('click', function () { go('leads'); });
$('nav-events').addEventListener('click', function () { go('events'); });
if (SHARE) {   // 分享页：只有概览、来源归因、事件与转化三个栏目；标明是只读分享；网址 # 后面换了就重新打开
  $('nav-visits').style.display = 'none';
  $('nav-leads').style.display = 'none';
  document.querySelector('.brand small').style.display = 'none';
  document.querySelector('header h1').insertAdjacentElement('afterend', h('span', { id: 'share-tag' }, '只读分享'));
  window.addEventListener('hashchange', function () { location.reload(); });
}
if (MANAGE) {   // 有"体检与设置"的接口才有这一栏
  var mi = s('svg', { 'class': 'icon', viewBox: '0 0 16 16', 'aria-hidden': 'true' });
  s('path', { d: 'M2 8.5h3l1.5-4 3 7.5 1.5-3.5h3' }, mi);
  $('nav-visits').parentNode.appendChild(h('button', { 'class': 'nv', id: 'nav-manage', type: 'button', onclick: function () { go('manage'); } }, mi, '体检与设置'));
}
// ============================================================ 搜索面板、快捷键、汇报模式（分享页都没有）
var KEYS = true, REPORT = false, FOUND = [], FI = 0;
try { KEYS = localStorage.getItem('hd_keys') !== 'off'; } catch (e) {}
var KEY_LIST = [['1 – 6', '换栏目'], ['D', '换浅色、深色'], ['J、K', '在"待确认 MQL"里往下、往上选'], ['Y', '选中的这条确认为 MQL'], ['N', '选中的这条不是（标成 UQL）'], ['⌘K 或 Ctrl K', '搜索（一直能用）']];
function seen(el) { return !!el && el.getClientRects().length > 0; }
function navs() { return Array.prototype.filter.call(document.querySelectorAll('header nav button'), seen); }
function report(on) {
  REPORT = on;
  if (on) document.documentElement.setAttribute('data-report', ''); else document.documentElement.removeAttribute('data-report');
  $('report-off').hidden = !on;
  if (on && (S.view === 'visits' || S.view === 'leads' || S.view === 'manage')) go('overview');
  else if (D && S.view === 'overview') render();   // 宽度变了，图重画一次
}
// 能搜到的东西：[名字, 右边的小字, 点了做什么]。先列栏目和操作，打了字才列数据
function searchAll(text) {
  var t = text.trim().toLowerCase(), out = navs().map(function (b) { return [b.textContent, '栏目', function () { b.click(); }]; });
  STABS.forEach(function (x) { out.push(['来源归因：' + x[1], '栏目', function () { S.stab = x[0]; S.view = 'sources'; if (SRC[x[0]]) render(); else load(); }]); });
  if (S.view !== 'manage') {
    RANGES.forEach(function (x) { if (x[0] !== 'custom') out.push(['时间：' + x[1], '筛选', function () { S.range = x[0]; changed(); }]); });
    WHOS.forEach(function (x) { out.push(['访客：' + x[1], '筛选', function () { S.who = x[0]; changed(); }]); });
  }
  out.push(['换浅色、深色', '操作', themeFlip], ['汇报模式', '操作', function () { report(true); }], ['键盘快捷键', '操作', keysOpen]);
  if (t && D) ['channel', 'ref', 'campaign', 'page', 'country', 'device', 'event'].forEach(function (dim) {
    (D.panels[dim] || []).forEach(function (r) { out.push([labelOf(dim, r.k), '只看这个' + DIMS[dim].replace('看过', '').replace('做过', ''), function () { S.view = 'overview'; S.f[dim] = r.k; changed(); }]); });
  });
  return (t ? out.filter(function (x) { return x[0].toLowerCase().indexOf(t) >= 0; }) : out).slice(0, 40);
}
function searchDraw() {
  fill($('search-list'), FOUND.length ? FOUND.map(function (x, i) {
    return h('div', { 'class': 'so', role: 'option', id: 'so-' + i, 'aria-selected': String(i === FI), onclick: function () { searchDo(i); } }, h('span', null, x[0]), h('span', { 'class': 'na' }, x[1]));
  }) : [h('p', { 'class': 'empty', style: 'padding:12px 10px' }, '没有找到。能搜栏目、操作，和当前这段时间的渠道、来源、网页、国家、事件。')]);
  if (FOUND.length) { $('search-in').setAttribute('aria-activedescendant', 'so-' + FI); $('so-' + FI).scrollIntoView({ block: 'nearest' }); } else $('search-in').removeAttribute('aria-activedescendant');
}
function searchOpen() { if (REPORT || document.querySelector('dialog[open]')) return; timeClose(false); $('search-in').value = ''; FOUND = searchAll(''); FI = 0; $('search').showModal(); searchDraw(); $('search-in').focus(); }
function searchDo(i) { var x = FOUND[i]; if (!x) return; $('search').close(); x[2](); }
function keysOpen() { $('keys').showModal(); }
// 在待确认清单里往下、往上选一条
function queueMove(step) {
  var rows = TODO ? TODO.rows.slice(0, QMAX) : [], i = -1, el;
  if (!rows.length) return;
  rows.forEach(function (r, n) { if (r.id === SEL) i = n; });
  SEL = rows[i < 0 ? 0 : Math.max(0, Math.min(rows.length - 1, i + step))].id;
  paint(false);
  el = document.querySelector('#queue .q[aria-current="true"]');
  if (el) el.scrollIntoView({ block: 'nearest' });
}
function onKey(e) {
  var k = String(e.key || '').toLowerCase(), t = e.target, b, r;
  if (gone || e.defaultPrevented || e.isComposing) return;
  if (k === 'k' && (e.metaKey || e.ctrlKey) && !e.altKey && !e.shiftKey) { e.preventDefault(); return searchOpen(); }
  if (!KEYS || e.metaKey || e.ctrlKey || e.altKey || e.repeat || document.querySelector('dialog[open]') || $('f-pop').dataset.state === 'open') return;
  if (t && t.closest && t.closest('input,select,textarea,[contenteditable]')) return;
  if (/^[1-6]$/.test(k)) { b = document.querySelectorAll('header nav button')[k - 1]; if (seen(b)) b.click(); return; }
  if (k === 'd') return themeFlip();
  if (S.view !== 'overview' || REPORT) return;
  if (k === 'j' || k === 'k') return queueMove(k === 'j' ? 1 : -1);
  if ((k === 'y' || k === 'n') && SEL && LEAD) { r = TODO.rows.filter(function (x) { return x.id === SEL; })[0]; if (r) queueMark(r, k === 'y' ? 'mql' : 'uql'); }
}
if (SHARE) ['open-search', 'report-on', 'open-keys'].forEach(function (id) { $(id).style.display = 'none'; });
else {
  if (!/Mac|iPhone|iPad/.test(navigator.platform)) $('search-key').textContent = 'Ctrl K';
  fill($('keys-list'), KEY_LIST.map(function (x) { return [h('dt', null, h('kbd', null, x[0])), h('dd', null, x[1])]; }));
  $('keys-on').checked = KEYS;
  $('keys-on').addEventListener('change', function () { KEYS = $('keys-on').checked; try { localStorage.setItem('hd_keys', KEYS ? 'on' : 'off'); } catch (e) {} });
  $('keys-close').addEventListener('click', function () { $('keys').close(); });
  $('open-keys').addEventListener('click', keysOpen);
  $('open-search').addEventListener('click', searchOpen);
  $('report-on').addEventListener('click', function () { report(true); });
  $('report-off').addEventListener('click', function () { report(false); });
  $('search-in').addEventListener('input', function () { FOUND = searchAll($('search-in').value); FI = 0; searchDraw(); });
  $('search-in').addEventListener('keydown', function (e) {
    if (e.isComposing) return;
    if (e.key === 'Enter') { e.preventDefault(); searchDo(FI); }
    if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && FOUND.length) { e.preventDefault(); FI = (FI + (e.key === 'ArrowDown' ? 1 : FOUND.length - 1)) % FOUND.length; searchDraw(); }
  });
  ['search', 'keys'].forEach(function (id) { $(id).addEventListener('mousedown', function (e) { if (e.target === $(id)) $(id).close(); }); });   // 点面板外面就关
  document.addEventListener('keydown', onKey);
}
var rz = null;
window.addEventListener('resize', function () { if (rz) clearTimeout(rz); rz = setTimeout(function () { if (D && !gone && S.view === 'overview') render(); }, 150); });
chrome();
setCheck();
if (SHARE && !SKEY) gate('这个分享链接不完整，请向发给你的人要完整的链接。');
else if (S.view !== 'manage' && !API) fail('页面没有拿到数据接口的地址。'); else load();
})();
