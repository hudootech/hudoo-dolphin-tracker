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
var MANAGE = HB.manage || '';
var NONCE = HB.nonce || '';
var LEAD = HB.lead || '';

var SHARE = HB.share === true;
var SKEY = '';
if (SHARE) { var mk = /(?:^|&)k=([0-9a-f]{64})(?:&|$)/.exec(location.hash.slice(1)); SKEY = mk ? mk[1] : ''; }
var SHARE_TABS = ['channel', 'source', 'campaign', 'utm', 'click', 'links'];

function hdrs(extra) {
  var o = { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, k;
  if (NONCE) o['X-WP-Nonce'] = NONCE;
  if (SKEY) o['X-Hudan-Share'] = SKEY;
  for (k in (extra || {})) o[k] = extra[k];
  return o;
}


var $ = function (id) { return document.getElementById(id); };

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

var sh = function (t) { return new Date((t + 8 * 3600) * 1000).toISOString(); };
var tm = function (t) { return sh(t).slice(5, 16).replace('T', ' '); };
var hms = function (t) { return sh(t).slice(11, 19); };
var dur = function (x) { x = Math.round(x); var m = Math.floor(x / 60); return m ? m + ' min ' + (x % 60) + ' s' : x + ' s'; };
var SMALL = 30, NONE = '(none)';
var small = function () { return h('span', { 'class': 'tag', title: 'Fewer than ' + SMALL + ' in the denominator, so treat this ratio as a rough guide' }, 'Low sample'); };
var na = function (txt) { return h('span', { 'class': 'na' }, txt || 'Not tracked'); };


var CH = { seo: 'Organic search', sem: 'Paid search', ai_assistant: 'AI assistants', social_paid: 'Paid social', social_organic: 'Organic social', b2b_platform: 'B2B platforms', email: 'Email', referral: 'Referral',
  direct: 'Direct', paid_other: 'Other paid', offline: 'Offline', unassigned: 'Unassigned', unknown: 'No source info' };
var EV = { page_view: 'Page view', page_leave: 'Page leave', cta_click: 'Inquiry button click', form_start: 'Form start', generate_lead: 'Inquiry submit', outbound_click: 'Outbound link click', file_download: 'File download', contact_copy: 'Contact copy', search_site: 'Site search',
  whatsapp_click: 'WhatsApp click', email_click: 'Email click', phone_click: 'Phone click', chat_start: 'Live chat opened', chat_message: 'Live chat first message', inquiry_open: 'Inquiry popup opened', video_play: 'Video play', video_complete: 'Video complete', wechat_qr_view: 'WeChat QR view' };
var DEV = { desktop: 'Desktop', mobile: 'Mobile', tablet: 'Tablet' };
var BR = { chrome: 'Chrome', safari: 'Safari', edge: 'Edge', firefox: 'Firefox', opera: 'Opera', samsung: 'Samsung Browser', wechat: 'WeChat in-app', other: 'Other' };
var OSN = { windows: 'Windows', macos: 'macOS', ios: 'iOS', android: 'Android', linux: 'Linux', chromeos: 'ChromeOS', other: 'Other' };
var regionName = null;
try { regionName = new Intl.DisplayNames(['en'], { type: 'region' }); } catch (e) {}
var DIMS = { channel: 'Channel', ref: 'Source', campaign: 'Campaign', page: 'Pages viewed', entry: 'Entry page', exit: 'Exit page', country: 'Country', device: 'Device', browser: 'Browser', os: 'OS', event: 'Events triggered', vid: 'Visitors' };

function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
function evName(n) { return own(EV, n) ? EV[n] : n; }
function labelOf(dim, v) {
  if (v === NONE) return 'Not tracked';
  if (dim === 'channel') return CH[v] || v;
  if (dim === 'country') { try { return regionName && /^[A-Z]{2}$/.test(v) ? regionName.of(v) : v; } catch (e) { return v; } }
  if (dim === 'device') return DEV[v] || v;
  if (dim === 'browser') return BR[v] || v;
  if (dim === 'os') return OSN[v] || v;
  if (dim === 'event') return evName(v);
  if (dim === 'vid') return 'ID ' + String(v).slice(0, 8);
  return v;
}



var RANGES = [['7', 'Last 7 days'], ['14', 'Last 14 days'], ['30', 'Last 30 days'], ['tw', 'This week'], ['lw', 'Last week'], ['tm', 'This month'], ['lm', 'Last month'], ['all', 'All'], ['custom', 'Custom']];
var GRANS = [['day', 'Day', 'Daily'], ['week', 'Week', 'Weekly'], ['month', 'Month', 'Monthly']];
var WHOS = [['ext', 'External humans'], ['real', 'Incl. internal'], ['all', 'All'], ['bot', 'Bot traffic only']];
var S = { view: HB.view === 'manage' && MANAGE ? 'manage' : 'overview', range: '30', from: '', to: '', who: 'ext', f: {}, tab: { source: 'channel', page: 'page', device: 'device' }, table: false, main: 'visitors', gran: 'day', more: {}, open: null, stab: 'channel', lgrade: null, lopen: null };
var D = null;
var BODY = null;
var V = null;
var DET = {};

var STABS = [['channel', 'Channel'], ['source', 'Source'], ['campaign', 'Campaign'], ['utm', 'UTM details'], ['click', 'Click IDs'], ['pending', 'To classify'], ['generator', 'Link builder'], ['links', 'Saved links'], ['rules', 'Channel rules']];
if (SHARE) STABS = STABS.filter(function (t) { return SHARE_TABS.indexOf(t[0]) >= 0; });
var SRC = {}, SMODE = null, SPENDING = null, SBUSY = false;



var OP = { confirm: null, msg: '', busy: false };
var G = { scene: '', source: '', medium: '', path: '/', campaign: '', content: '', term: '', note: '', out: null, msg: '', busy: false, copied: '' };


var GRADES = [['pending', 'Pending', 'Not reviewed yet'], ['uql', 'UQL (invalid)', 'Content is not relevant to the business'], ['aql', 'AQL', 'Content is relevant to the business'], ['mql', 'MQL', 'Marketing confirmed there is a contact person and contact details'],
  ['sql', 'SQL', 'Sales confirmed it can be followed up directly'], ['won', 'Won', 'Deal closed']];
var GNAME = {};
GRADES.forEach(function (g) { GNAME[g[0]] = g[1]; });
var L = null, LDET = {}, LE = { grade: '', note: '', msg: '', ok: false, busy: false };
var LEADS_PAGE = 50;
var EVD = null;
var dirty = { overview: true, visits: true, leads: true, events: true };
var PAGE_SIZE = 20;
var PANEL_CAP = 100;
var renders = 0, seq = 0, loading = false, timer = null, gone = false;
var AFTER = [];


var M = { items: null, probe: null, set: null, draft: {}, msg: '', busy: false, saved: null, done: false, opt: null, odraft: {}, omsg: '', obusy: false,
  share: null, surl: '', sconfirm: null, sbusy: false, smsg: '', copied: false };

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
function gate(msg) {
  gone = true;
  if (timer) clearTimeout(timer);
  fill(document.body, [h('div', { 'class': 'gate' }, msg)]);
}

function whenParts() {
  var r = S.range === 'custom' ? [S.from, S.to] : calRange(S.range), p = ['who=' + encodeURIComponent(S.who), 'range=' + (r ? 'custom' : encodeURIComponent(S.range))];
  if (r) p.push('from=' + r[0], 'to=' + r[1]);
  return p;
}

function common() {
  var p = whenParts(), d;
  for (d in S.f) p.push('f_' + d + '=' + encodeURIComponent(S.f[d]));
  return p;
}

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
    if (r.status === 403 || (r.redirected && !r.body)) return gate(SHARE ? 'This share link has been revoked. Ask the person who sent it to you for a new link.' : 'Please log in to the site admin first');
    if (r.status !== 200 || !r.body || r.body.ok !== true || !r.body.data) {

      return fail(r.body && typeof r.body.msg === 'string' && r.body.msg ? r.body.msg : 'Data is temporarily unavailable (' + (r.body && r.body.code ? r.body.code : r.status) + '). Try refreshing in a moment.');
    }
    $('err').textContent = '';
    $('updated').textContent = 'Updated ' + hms(Date.now() / 1000).slice(0, 5);
    done(r.body.data, r.body);
    if (r.body.catching_up || r.body.recalculating) timer = setTimeout(function () {
      dirty.overview = dirty.visits = true;
      SRC = {}; BKEY = null;
      if (S.view === 'visits' && V) fetchVisits(Math.max(PAGE_SIZE, V.rows.length)); else load();
    }, 3000);
  }).catch(function () {
    if (mine !== seq || gone) return;
    loading = false;
    fail('Cannot reach the site, so the data was not loaded. Check your network and refresh.');
  });
}

function load() {
  if (S.view === 'manage') return loadManage();
  if (S.view === 'visits') return fetchVisits(PAGE_SIZE);
  if (S.view === 'sources') return loadSources();
  if (S.view === 'events') return request(['q=events'].concat(whenParts()), function (data) { EVD = data; dirty.events = false; render(); });
  if (S.view === 'leads') return fetchLeads(L ? Math.max(LEADS_PAGE, L.rows.length) : LEADS_PAGE);
  var g = S.gran;
  request(['q=overview'].concat(common(), g === 'day' ? [] : ['gran=' + g]), function (data, body) { BODY = body; D = data; D.gran = g; dirty.overview = false; render(); });
}

function loadSources() {
  var t = S.stab, when = whenParts();
  var parts = t === 'rules' ? ['q=rules'] : t === 'links' || t === 'generator' ? ['q=links'].concat(when) : ['q=sources', 'tab=' + t].concat(when);
  request(parts, function (data, body) {
    SRC[t] = data;
    SMODE = data.mode || SMODE;
    if (typeof data.pending === 'number') SPENDING = data.pending;
    SBUSY = !!body.recalculating;
    render();
  });
}

function afterRow(r) { return ['after_start=' + r.start, 'after_id=' + encodeURIComponent(r.id)]; }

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

function loadMore() {
  request(['q=visits'].concat(common(), ['limit=' + PAGE_SIZE], afterRow(V.rows[V.rows.length - 1])), function (data) {
    var have = {};
    V.rows.forEach(function (r) { have[r.id] = true; });
    V = { total: data.total, rows: V.rows.concat(data.rows.filter(function (r) { return !have[r.id]; })) };
    render();
  });
}

function openVisit(id) {
  if (S.open === id) { S.open = null; return render(); }
  S.open = id;
  if (DET[id]) return render();
  request(['q=visit', 'id=' + encodeURIComponent(id)], function (data) { DET[id] = data; render(); });
}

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
  if (SHARE) return;
  if (S.f[dim] === k) delete S.f[dim]; else S.f[dim] = k;
  changed();
}



function mcall(method, q, body) {
  var opt = { method: method, headers: hdrs(body ? { 'Content-Type': 'application/json' } : null), credentials: 'same-origin', cache: 'no-store' };
  if (body) opt.body = JSON.stringify(body);
  return fetch(MANAGE + (MANAGE.indexOf('?') < 0 ? '?' : '&') + 'q=' + q, opt).then(function (r) {
    return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) {} return { status: r.status, redirected: r.redirected, body: j }; });
  });
}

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
      if (rs[i].status === 403 || (rs[i].redirected && !rs[i].body)) return gate('Please log in to the site admin first');
      if (!bad && (rs[i].status !== 200 || !rs[i].body || rs[i].body.ok !== true || !rs[i].body.data)) bad = rs[i];
    }

    if (bad) return fail(bad.body && typeof bad.body.msg === 'string' && bad.body.msg ? bad.body.msg : 'Health check and settings are temporarily unavailable (' + (bad.body && bad.body.code ? bad.body.code : bad.status) + '). Try refreshing in a moment.');
    $('err').textContent = '';
    M.items = rs[0].body.data.items;
    M.probe = rs[0].body.data.probe || {};
    M.set = rs[1].body.data;
    M.opt = rs[2].body.data;
    M.share = rs[3].status === 200 && rs[3].body && rs[3].body.data ? rs[3].body.data : null;
    M.surl = ''; M.sconfirm = null; M.smsg = '';
    M.draft = {};
    render();
    clientChecks(mine);
  }).catch(function () {
    if (mine !== seq || gone) return;
    loading = false;
    fail('Cannot reach the site, so health check and settings were not loaded. Check your network and refresh.');
  });
}

function frontInfo() {
  var o = { href: '', same: false };
  try { var u = new URL((M.probe || {}).front || '/', location.href); o.href = u.href; o.same = u.host === location.host; } catch (e) {}
  return o;
}
function marked() { return /(?:^|; )_hd_internal=1(?:;|$)/.test(document.cookie); }


function markInternal(on) {
  var f = frontInfo();
  if (!f.same) { window.open(f.href + '?hd_internal=' + (on ? '1' : '0'), '_blank', 'noopener'); return; }
  document.cookie = on ? '_hd_internal=1; Max-Age=31536000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '') : '_hd_internal=; Max-Age=0; Path=/';
  loadManage();
}
function internalButtons() {
  var f = frontInfo(), btn = function (id, label, on) { return h('button', { id: id, 'class': 'btn', type: 'button', onclick: function () { markInternal(on); } }, label); };
  if (!f.same) return h('div', { 'class': 'hc-act' }, btn('internal-toggle', 'Mark this device as internal', true), btn('internal-untoggle', 'Remove mark', false));
  return h('div', { 'class': 'hc-act' }, marked() ? btn('internal-toggle', 'Remove mark', false) : btn('internal-toggle', 'Mark this device as internal', true));
}
function setItem(id, state, text, fix) {
  (M.items || []).forEach(function (it) { if (it.id === id) { it.state = state; it.text = text; it.fix = fix || ''; } });
}

function clientChecks(mine) {
  var p = M.probe, jobs = [];
  var off = M.items.some(function (it) { return it.id === 'collect' && it.state !== 'ok'; });

  jobs.push(fetch(p.front || '/', { credentials: 'omit', cache: 'no-store' }).then(function (r) {
    return r.text().then(function (t) { return { ok: r.ok, t: t }; });
  }).then(function (r) {
    if (!r.ok) return setItem('head', 'warn', 'The home page cannot be opened, so it cannot be checked', '');
    if ((p.markers || []).some(function (mk) { return r.t.indexOf(mk) >= 0; })) setItem('head', 'ok', 'The tracking script is in the page head', '');
    else if (off) setItem('head', 'warn', 'Tracking is off, so having no tracking script in the page head is normal', '');
    else setItem('head', 'bad', 'The home page head has no tracking script', 'If the site uses static pages or page caching, regenerate them in the admin (clear the cache once), then click Check again');
  }).catch(function () { setItem('head', 'warn', 'The home page cannot be opened, so it cannot be checked', ''); }));

  jobs.push(fetch(p.endpoint || '/', { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: '{"events":[]}', credentials: 'omit', cache: 'no-store' }).then(function (r) { return r.text(); }).then(function (t) {
    var j = null, code;
    try { j = JSON.parse(t); } catch (e) {}
    code = j && typeof j.code === 'string' ? j.code : '';
    if (t.indexOf('CSRF') >= 0) setItem('endpoint', 'bad', 'The collection endpoint is blocked by the cross-site check of the site', 'Update the plugin to the latest version; if it still fails, ask in the plugin support forum');
    else if (code === 'bad_batch') setItem('endpoint', 'ok', 'The collection endpoint is reachable', '');
    else if (code === 'collect_off') setItem('endpoint', 'warn', 'Tracking is turned off', '');
    else if (code === 'origin_not_allowed') setItem('endpoint', 'bad', 'The collection endpoint does not accept this domain', 'Open the admin through the same domain visitors use, then check again');
    else if (code === 'not_configured') setItem('endpoint', 'bad', 'The plugin is not configured yet, so the collection endpoint does not accept events', '');
    else setItem('endpoint', 'bad', 'The collection endpoint is blocked by a cache or security plugin', 'Add the collection endpoint address to their allowlist');
  }).catch(function () { setItem('endpoint', 'bad', 'The collection endpoint cannot be reached', 'Check your network, then click Check again'); }));



  var fr = frontInfo();
  if (M.opt && M.opt.internal_auto === true && fr.same) setItem('internal', 'ok', 'You are logged in to the admin, so visits from this browser are counted as internal automatically. To see your own visits, go to Overview and set Visitors to All', '');
  else if (marked()) setItem('internal', 'ok', 'This device is marked as internal; your visits are not counted as external visitors', '');
  else setItem('internal', 'warn', 'This device is not marked as internal, so your own visits are counted as visitors', 'Open once: ' + fr.href + '?hd_internal=1');
  var finish = function () { if (mine !== seq || gone) return; M.done = true; render(); };
  Promise.all(jobs).then(finish, finish);
}

function saveSettings() {
  if (M.busy || !M.set) return;
  var changes = {}, n = 0, k;
  for (k in M.draft) if (M.draft[k] !== M.set.values[k]) { changes[k] = M.draft[k]; n++; }
  if (!n) { M.msg = 'No changes'; return render(); }
  M.busy = true;
  M.done = false;
  M.msg = 'Saving...';
  render();
  mcall('POST', 'settings', { settings: changes }).then(function (r) {
    M.busy = false;
    if (r.status === 200 && r.body && r.body.ok === true) { M.msg = 'Saved'; M.saved = true; return loadManage(); }
    M.draft = {};
    M.saved = false;
    M.done = true;

    M.msg = r.body && r.body.code === 'bad_origin' ? 'Not saved: the site could not tell that this save came from its own admin. Open the admin with the site domain and try again; if it still fails, ask in the plugin support forum and include this message (bad_origin)'
      : r.status === 403 ? 'No permission, not saved' : r.status === 422 ? 'Some values are invalid, not saved' : r.status === 409 ? 'This site uses a config file, not saved'
      : (r.body && typeof r.body.msg === 'string' && r.body.msg ? 'Not saved: ' + r.body.msg : 'Not saved (' + (r.body && r.body.code ? r.body.code : r.status) + ')');
    render();
  }).catch(function () { M.busy = false; M.draft = {}; M.saved = false; M.done = true; M.msg = 'Cannot reach the site, not saved'; render(); });
}

function saveOptions() {
  if (M.obusy || !M.opt) return;
  var changes = {}, n = 0, k;
  for (k in M.odraft) if (M.odraft[k] !== M.opt.values[k]) { changes[k] = M.odraft[k]; n++; }
  if (!n) { M.omsg = 'No changes'; return render(); }
  M.obusy = true;
  M.done = false;
  M.omsg = 'Saving...';
  render();
  mcall('POST', 'options', { options: changes }).then(function (r) {
    M.obusy = false;
    M.odraft = {};
    if (r.status === 200 && r.body && r.body.ok === true) { M.omsg = 'Saved'; return loadManage(); }
    M.done = true;
    var bad = [];
    if (r.status === 422 && r.body && r.body.errors) OPT_ROWS.concat(OPT_TEXT).forEach(function (row) { if (own(r.body.errors, row[0])) bad.push('“' + row[1] + '”'); });
    M.omsg = r.body && r.body.code === 'bad_origin' ? 'Not saved: the site could not tell that this save came from its own admin. Open the admin with the site domain and try again; if it still fails, ask in the plugin support forum and include this message (bad_origin)'
      : r.status === 403 ? 'No permission, not saved' : r.status === 422 ? (bad.length ? bad.join(', ') + ': invalid, not saved' : 'Some values are invalid, not saved') : r.status === 409 ? 'This site uses a config file, not saved'
      : (r.body && typeof r.body.msg === 'string' && r.body.msg ? 'Not saved: ' + r.body.msg : 'Not saved (' + (r.body && r.body.code ? r.body.code : r.status) + ')');
    render();
  }).catch(function () { M.obusy = false; M.odraft = {}; M.done = true; M.omsg = 'Cannot reach the site, not saved'; render(); });
}
var OPT_ROWS = [
  ['ev_leave', 'Page leave (time on page, scroll depth)'], ['ev_404', '404 pages'], ['ev_outbound', 'Outbound clicks'], ['ev_download', 'File downloads'], ['ev_email', 'Email click'], ['ev_phone', 'Phone click'],
  ['ev_whatsapp', 'WhatsApp click'], ['ev_cta', 'Inquiry button click'], ['cta_guess', 'Guess inquiry buttons by text (may be wrong, see the words below)'], ['ev_copy', 'Contact copy'], ['ev_form_start', 'Form start'],
  ['ev_search', 'Site search'], ['gtm_events', 'Also record GTM custom events'], ['internal_admin', 'Count logged-in admins as internal automatically']
];
var OPT_TEXT = [
  ['download_ext', 'Extensions counted as files'], ['cta_selector', 'Inquiry button selector'], ['cta_words', 'Words used for text guessing']
];
function optionsCard() {
  if (!M.opt) return null;
  if (M.opt.source === 'file') return h('div', { 'class': 'card' }, h('h2', null, 'Auto tracking'), h('p', { id: 'options-file', 'class': 'hint' }, 'This site uses a config file (old install method), so it cannot be changed here. To change it, ask in the plugin support forum.'));
  var vals = M.opt.values || {}, can = M.opt.editable || {};
  var touch = function (k, v) { M.odraft[k] = v; M.omsg = ''; var m = $('opt-msg'); if (m) m.textContent = ''; };
  var cur = function (k) { return M.odraft[k] != null ? M.odraft[k] : (vals[k] == null ? '' : vals[k]); };
  var rows = OPT_ROWS.filter(function (r) { return own(can, r[0]); }).map(function (r) {
    var id = 'opt-' + r[0], v = cur(r[0]);
    var sel = h('select', { id: id, onchange: function (e) { touch(r[0], e.target.value); } },
      ['on', 'off'].map(function (x) { var op = h('option', { value: x }, x === 'on' ? 'On' : 'Off'); if (x === v) op.selected = true; return op; }));
    sel.value = v;
    return h('div', { 'class': 'row' }, h('label', { 'for': id }, r[1]), sel);
  });
  var texts = OPT_TEXT.filter(function (r) { return own(can, r[0]); }).map(function (r) {
    var id = 'opt-' + r[0], inp = h('input', { id: id, type: 'text', autocomplete: 'off', spellcheck: 'false', oninput: function (e) { touch(r[0], e.target.value); } });
    inp.value = cur(r[0]);
    return h('div', { 'class': 'row txt' }, h('label', { 'for': id }, r[1]), inp);
  });
  var form = h('form', { id: 'options', onsubmit: function (e) { e.preventDefault(); saveOptions(); } }, rows, texts,
    h('p', { 'class': 'hint' }, 'Extensions use lowercase letters and digits, separated by commas, such as pdf,docx,zip. The selector is optional; if you set one, each click on an element it matches counts as one Inquiry button click. Words are separated by commas; a button or link whose text contains any of them counts as an inquiry button. Visitor browsers pick up the new settings within one hour at most.'),
    h('div', { style: 'margin-top:12px' }, h('button', { id: 'opt-save', 'class': 'btn', type: 'button', disabled: M.obusy, onclick: saveOptions }, 'Save'), h('span', { id: 'opt-msg', role: 'status' }, M.omsg)));
  return h('div', { 'class': 'card' }, h('h2', null, 'Auto tracking'), h('p', { 'class': 'hint' }, 'The tracking script records the actions below automatically. Choose Off for any action you do not want recorded.'), form);
}
var HC_NAME = { collect: 'Tracking switch', events: 'Events received', forms: 'Inquiry form', head: 'Head script', endpoint: 'Collection endpoint', internal: 'Internal', source: 'Settings store' };
var HC_STATE = { ok: 'OK', warn: 'Notice', bad: 'Problem', client: 'Checking' };
var SET_ROWS = [
  ['collect', 'set-collect', 'Tracking', { on: 'On', off: 'Off' }],
  ['consent_ui', 'set-consent-ui', 'Consent mode', { none: 'No banner, decided by region', banner: 'Show banner, visitor chooses' }],
  ['consent_eu', 'set-consent-eu', 'European visitors', { grant: 'Track by default', deny: 'Do not track by default' }],
  ['consent_other', 'set-consent-other', 'Visitors from other regions', { grant: 'Track by default', deny: 'Do not track by default' }],
  ['visitor_ip', 'set-visitor-ip', 'Record visitor IP and city', { on: 'Record, keep 90 days', off: 'Do not record' }]
];

function shareDo(q) {
  M.sbusy = true; M.smsg = ''; M.sconfirm = null; M.copied = false;
  render();
  mcall('POST', q, {}).then(function (r) {
    M.sbusy = false;
    if (r.status === 200 && r.body && r.body.ok === true) { M.share = r.body.data; M.surl = r.body.url || ''; }
    else M.smsg = 'Failed: ' + opError(r);
    render();
  }).catch(function () { M.sbusy = false; M.smsg = 'Cannot reach the site, action failed'; render(); });
}
function copyShare() {
  var el = $('share-url'), done = function () { M.copied = true; render(); };
  try { navigator.clipboard.writeText(M.surl).then(done, function () { el.select(); document.execCommand('copy'); done(); }); }
  catch (e) { el.select(); try { document.execCommand('copy'); done(); } catch (e2) {} }
}
var SHARE_ASK = { rotate: 'After you replace it with a new one, the old link stops working immediately, and every old link already sent out will no longer open. Are you sure?', revoke: 'After you revoke it, this link stops working immediately, and people who have already seen it can no longer view it. Are you sure?' };
function shareCard() {
  var st = M.share;
  if (!st) return null;
  var lock = M.sbusy;
  return h('div', { 'class': 'card', id: 'share-card' }, h('h2', null, 'Share link'),
    h('p', { 'class': 'hint' }, 'For showing data to people who do not log in to the admin. Anyone with this URL can view it without logging in, so only send it to people who should see it.'),
    h('p', { 'class': 'hint' }, 'They can see the Overview, Sources and Events sections, including the inquiry counts and conversion rates. They can only choose the time range and visitor type, and cannot filter.'),
    h('p', { 'class': 'hint' }, 'They cannot see Visitor journeys, Inquiries, or Health & settings, which means they cannot see the record of any individual visitor.'),
    h('p', { 'class': 'hint' }, 'Each site has only one, and you can revoke it at any time.'),
    M.surl ? h('div', null, h('p', null, 'Share link generated. This URL is shown only this once, so copy and save it now:'),
      h('div', { 'class': 'row2' }, h('input', { id: 'share-url', type: 'text', readonly: true, value: M.surl, 'aria-label': 'Share link', onfocus: function (e) { e.target.select(); } }),
        h('button', { id: 'share-copy', 'class': 'btn', type: 'button', onclick: copyShare }, M.copied ? 'Copied' : 'Copy')),
      h('p', { 'class': 'hint' }, 'Copy the whole link when you send it. It will not open if the part after #k= is missing.')) : null,
    st.exists ? [!M.surl ? h('p', { id: 'share-state' }, 'A share link exists (generated ' + tm(st.created_at) + '). The URL was shown only once, when it was generated. If you cannot find it, replace it with a new one.') : null,
      h('div', { 'class': 'row2' }, h('button', { id: 'share-rotate', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { M.sconfirm = 'rotate'; render(); } }, 'Replace with a new one'),
        h('button', { id: 'share-revoke', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { M.sconfirm = 'revoke'; render(); } }, 'Revoke'))]
      : [h('p', { id: 'share-state' }, 'No share link yet.'),
        h('button', { id: 'share-new', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { shareDo('share_new'); } }, lock ? 'Generating...' : 'Generate share link')],
    M.sconfirm ? h('div', { 'class': 'note', id: 'share-confirm', role: 'alertdialog' }, h('p', null, SHARE_ASK[M.sconfirm]),
      h('div', { 'class': 'hc-act' }, h('button', { id: 'share-confirm-ok', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { shareDo(M.sconfirm === 'rotate' ? 'share_new' : 'share_revoke'); } }, 'Confirm'),
        h('button', { id: 'share-confirm-cancel', 'class': 'btn', type: 'button', disabled: lock, onclick: function () { M.sconfirm = null; render(); } }, 'Cancel'))) : null,
    M.smsg ? h('p', { id: 'share-msg', role: 'alert', style: 'color:var(--status-error)' }, M.smsg) : null);
}
function manageView() {
  var health = h('div', { 'class': 'card' },
    h('div', { 'class': 'hd' }, h('h2', null, 'Health check'), h('button', { id: 'health-again', 'class': 'btn', type: 'button', onclick: loadManage }, 'Check again')),
    h('p', { 'class': 'hint' }, 'After installation, check here whether tracking works. If an item is not OK, the fix is written below it.'),
    h('section', { id: 'health-list' }, (M.items || []).map(function (it) {
      return h('div', { 'class': 'hc', 'data-id': it.id, 'data-state': it.state },
        h('span', { 'class': 'hc-state' }, HC_STATE[it.state] || it.state), h('span', { 'class': 'hc-name' }, HC_NAME[it.id] || it.id),
        h('div', { 'class': 'hc-body' }, h('div', { 'class': 'hc-text' }, it.text), h('div', { 'class': 'hc-fix' }, it.fix || null), it.id === 'internal' && it.state !== 'client' ? internalButtons() : null));
    })));
  var page = function (a, b) { return [h('div', { 'class': 'mg' }, health, shareCard(), a, b ? h('div', { 'class': 'full' }, b) : null)]; };
  if (!M.set) return page();
  if (M.set.source === 'file') {
    return page(h('div', { 'class': 'card' }, h('h2', null, 'Settings'), h('p', { id: 'settings-file', 'class': 'hint' }, 'This site uses a config file (old install method), so it cannot be changed here. To change settings, ask in the plugin support forum.')), optionsCard());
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
    h('div', { 'class': 'row' }, h('span', null, 'Site ID'), h('span', { 'class': 'ro' }, vals.site_id || '—')),
    h('p', { 'class': 'hint' }, 'Decided by region: the time zone of the visitor\'s browser tells whether the visitor is in Europe, not the IP. The banner text follows the language of the site: English or Chinese.'),
    h('p', { 'class': 'hint' }, 'Before you turn on Record visitor IP and city (Record, keep 90 days), state it in the privacy policy of the site. Visitors who do not agree to analytics, and European visitors who have not clicked agree, are not recorded. IP addresses can only be seen by people logged in to the admin, not through share links.'),
    h('div', { style: 'margin-top:12px' }, h('button', { id: 'set-save', 'class': 'btn', type: 'button', disabled: M.busy, onclick: saveSettings }, 'Save'), h('span', { id: 'set-msg', role: 'status' }, M.msg)));
  return page(h('div', { 'class': 'card' }, h('h2', null, 'Settings'), form), optionsCard());
}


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


var delta = function (txt, good) { return h('span', { 'class': good == null ? 'flat' : good ? 'up' : 'down' }, txt); };

function cmpNum(cur, prev) {
  var d = cur - prev;
  return [delta(d === 0 ? 'Flat' : (d > 0 ? '+' : '−') + (prev < SMALL ? fmt(Math.abs(d)) : (Math.abs(d) / prev * 100).toFixed(1) + '%'), d === 0 ? null : d > 0), 'Prev. ' + fmt(prev)];
}

function cmpRate(a, b, pa, pb, digits, upGood) {
  if (!pb) return ['Prev. —'];
  var d = b ? a / b * 100 - pa / pb * 100 : 0, t = Math.abs(d).toFixed(digits);
  return [b >= SMALL && pb >= SMALL ? delta(Number(t) === 0 ? 'Flat' : (d > 0 ? '+' : '−') + t + ' pts', Number(t) === 0 ? null : (d > 0) === upGood) : null, 'Prev. ' + pct(pa, pb, digits)];
}

function gsum(g, from) { var on = false, n = 0; GRADES.forEach(function (x) { if (x[0] === from) on = true; if (on) n += g[x[0]] || 0; }); return n; }
function kpis() {
  var st = D.stats, bd = boardNow(), pv = bd && bd.prev, ps = pv ? pv.stats : null, filtered = Object.keys(S.f).length > 0, r = shownRange();
  var cell = function (id, label, value, isNa, cmp, main, hint) {
    return h(main ? 'button' : 'div', { 'class': 'k', type: main ? 'button' : null, 'aria-pressed': main ? String(S.main === main) : null, title: hint || (main ? 'Click to plot ' + label : null), onclick: main ? function () { S.main = main; render(); } : null },
      h('div', { 'class': 'l' }, label), h('div', { 'class': 'v' + (isNa ? ' na' : ''), id: id }, value), h('div', { 'class': 'p' }, cmp || null));
  };

  var ratio = function (a, b, digits) { return b > 0 ? [pct(a, b, digits), b < SMALL ? small() : null] : '—'; };
  var grade = function (id, label, g, hint) {
    var no = filtered || !bd;
    return cell(id, label, no ? '—' : fmt(gsum(bd.grades, g)), no, no || !pv ? null : cmpNum(gsum(bd.grades, g), gsum(pv.grades, g)), null, filtered ? 'Grades do not follow filters; remove the filter to see them' : hint);
  };
  var notes = [r ? r[0] + ' – ' + r[1] : null, pv ? 'Prev. ' + pv.d0 + ' – ' + pv.d1 : bd ? 'No previous period to compare' : null, r && r[1] >= dayOf(Date.now() / 1000) ? 'Today is not over yet' : null, BODY.catching_up ? 'Historical data is still being processed' : null];
  return h('section', { id: 'kpi', 'class': SHARE || (bd && !pv) ? 'np' : null, 'aria-label': 'Key metrics' },
    h('div', { 'class': 'mhead' }, h('h2', null, (filtered ? 'Filtered: ' : '') + 'Key metrics'), h('span', null, notes.filter(Boolean).join(' · '))),
    h('div', { 'class': 'kpi' + (SHARE ? ' k3' : '') },
      cell('st-visitors', 'Visitors', fmt(st.visitors), false, ps && cmpNum(st.visitors, ps.visitors), 'visitors'),
      cell('st-pv', 'Pageviews', fmt(st.pv), false, ps && cmpNum(st.pv, ps.pv), 'pv'),
      cell('st-leads', 'Inquiries', fmt(st.leads), false, ps && cmpNum(st.leads, ps.leads)),
      SHARE ? null : [grade('st-aql', 'AQL', 'aql', 'Inquiries whose content is relevant to the business; MQL, SQL and Won are counted here too'), grade('st-mql', 'MQL', 'mql', 'Inquiries confirmed by marketing; SQL and Won are counted here too')]),
    h('div', { 'class': 'kpi2' },
      cell('st-sessions', 'Visits', fmt(st.sessions), false, ps && cmpNum(st.sessions, ps.sessions)),
      cell('st-bounce', 'Bounce rate', ratio(st.bounce, st.sessions, 0), false, ps && cmpRate(st.bounce, st.sessions, ps.bounce, ps.sessions, 0, false)),
      cell('st-dur', 'Avg. duration', st.avg_dur == null ? 'Not tracked' : dur(st.avg_dur), st.avg_dur == null, ps && ps.avg_dur != null ? 'Prev. ' + dur(ps.avg_dur) : null),
      cell('st-conv', 'Conversion rate', ratio(st.leads, st.visitors, 1), false, ps && cmpRate(st.leads, st.visitors, ps.leads, ps.visitors, 1, true))));
}


function niceTicks(max, want) {
  if (max <= 0) return [0, 1];
  var raw = max / want, p = Math.pow(10, Math.floor(Math.log10(raw))), m = raw / p, step = Math.max(1, (m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10) * p), out = [], v;
  for (v = 0; v < max + step - 1e-9; v += step) out.push(v);
  return out;
}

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

  var g = S.gran !== 'day' && D.gran === S.gran && D.trend ? S.gran : 'day', title = GRANS.filter(function (x) { return x[0] === g; })[0][2] + ' visitors, pageviews and inquiries';
  var rows = g === 'day' ? D.days.map(function (r) { return { from: r.day, to: r.day, visitors: r.visitors, pv: r.pv, leads: r.leads }; }) : D.trend;
  var key = S.main, kname = key === 'pv' ? 'Pageviews' : 'Visitors', bd = boardNow(), old = g === 'day' && bd && bd.prev && bd.prev.days.length === rows.length ? bd.prev.days : null;
  var nameOf = function (r) {
    var n = Math.round((Date.parse(r.to) - Date.parse(r.from)) / 864e5) + 1;
    return g === 'day' ? r.from : g === 'week' ? r.from.slice(5) + ' – ' + r.to.slice(5) + ' (' + n + ' d)' : Number(r.from.slice(0, 4)) + ' / ' + Number(r.from.slice(5, 7)) + ' (' + n + ' d)';
  };
  var pick = function (k) { S.gran = k; if (k === 'day' || D.gran === k) render(); else { dirty.overview = true; load(); } };
  var head = h('div', { 'class': 'chead' }, h('h2', null, title),
    h('div', { 'class': 'legend' }, h('span', null, h('i', { 'class': 'ln sw-1' }), kname), old ? h('span', null, h('i', { 'class': 'ln sw-2' }), 'Previous: ' + kname) : null, h('span', null, h('i', { 'class': 'sw-3' }), 'Inquiries')),
    h('div', { 'class': 'tabs', role: 'tablist', id: 'gran', 'aria-label': 'Trend chart interval' }, GRANS.map(function (x) { return h('button', { type: 'button', role: 'tab', 'aria-selected': String(S.gran === x[0]), 'data-g': x[0], onclick: function () { pick(x[0]); } }, x[1]); })),
    h('button', { 'class': 'btn', type: 'button', onclick: function () { S.table = !S.table; render(); } }, S.table ? 'Show chart' : 'Show table'));
  if (!rows.some(function (r) { return r.visitors || r.pv || r.leads; })) return h('section', { id: 'trend' }, head, h('div', { 'class': 'empty' }, 'No data for this period'));
  if (S.table) return h('section', { id: 'trend' }, head, h('table', null, h('thead', null, h('tr', null, h('th', null, g === 'day' ? 'Date' : 'Date range'), h('th', { 'class': 'num' }, 'Visitors'), h('th', { 'class': 'num' }, 'Pageviews'), h('th', { 'class': 'num' }, 'Inquiries'))),
    h('tbody', null, rows.map(function (r) { return h('tr', null, h('td', null, g === 'day' ? r.from : r.from + ' – ' + r.to), h('td', { 'class': 'num' }, fmt(r.visitors)), h('td', { 'class': 'num' }, fmt(r.pv)), h('td', { 'class': 'num' }, fmt(r.leads))); }))));
  var holder = h('div', { 'class': 'plot' });
  AFTER.push(function () {
    var W = Math.max(280, holder.clientWidth), mL = 40, mR = 8, mT = 12, pH = 200, aH = 24, H = mT + pH + aH, n = rows.length, y0 = mT + pH;
    var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, height: H, role: 'img', 'aria-label': title + '. Click Show table to see the number for each point' }, holder);
    var most = Math.max.apply(null, rows.map(function (r) { return r[key]; }).concat(old ? old.map(function (r) { return r[key]; }) : []));
    var tk = niceTicks(most, 4), top = tk[tk.length - 1], y = function (v) { return mT + pH * (1 - v / top); };
    tk.forEach(function (v, i) { s('line', { x1: mL, x2: W - mR, y1: y(v), y2: y(v), 'class': i ? 'tr-grid' : 'tr-axis' }, svg); s('text', { x: mL - 8, y: y(v) + 4, 'text-anchor': 'end' }, svg, fmt(v)); });
    var slot = (W - mL - mR) / n, X = function (i) { return mL + i * slot + slot / 2; }, maxLead = Math.max.apply(null, rows.map(function (r) { return r.leads; }).concat([1]));
    var bw = Math.max(2, Math.min(18, slot * 0.5)), every = Math.max(1, Math.ceil((g === 'month' ? 64 : 48) / slot)), p1 = rows.map(function (r, i) { return [X(i), y(r[key])]; });
    rows.forEach(function (r, i) {
      var bh = r.leads / maxLead * pH * 0.28;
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
      var name = nameOf(r), hit = s('rect', { x: mL + i * slot, y: mT, width: slot, height: pH, fill: 'transparent', tabindex: 0, 'data-from': r.from, 'data-to': r.to, 'aria-label': name + ' visitors ' + r.visitors + ', pageviews ' + r.pv + ', inquiries ' + r.leads }, svg);
      hover(hit, name, [['Visitors', fmt(r.visitors), key === 'visitors' ? 'var(--series-1)' : null], ['Pageviews', fmt(r.pv), key === 'pv' ? 'var(--series-1)' : null], ['Inquiries', fmt(r.leads), 'var(--series-3)']]
        .concat(old ? [['Previous: ' + kname + ' (' + old[i].day.slice(5) + ')', fmt(old[i][key]), 'var(--series-2)']] : []), function () {
        cross.setAttribute('x1', X(i)); cross.setAttribute('x2', X(i)); dot.setAttribute('cx', X(i)); dot.setAttribute('cy', p1[i][1]);
        marks.forEach(function (el) { el.setAttribute('visibility', 'visible'); });
      }, function () { marks.forEach(function (el) { el.setAttribute('visibility', 'hidden'); }); });
    });
  });
  return h('section', { id: 'trend' }, head, holder);
}



var B = null, BFOR = null, BKEY = null, TODO = null, BERR = false, QS = {}, QMAX = 5, SEL = null, HEALTH = null;
function boardNow() { return BFOR === common().join('&') ? B : null; }
function side() {
  if (SHARE || gone || (S.view !== 'overview' && S.view !== 'events' && S.view !== 'leads')) return;
  if (MANAGE && HEALTH === null && S.view === 'overview') {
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
    kept = (TODO ? TODO.rows : []).filter(function (r) { return QS[r.id] && (QS[r.id].done || QS[r.id].busy || QS[r.id].msg) && !has[r.id]; });
    if (kept.length) now.rows = TODO.rows.filter(function (r) { return has[r.id] || kept.indexOf(r) >= 0; }).map(function (r) { return has[r.id] || r; }).concat(now.rows.filter(function (r) { return !TODO.rows.some(function (o) { return o.id === r.id; }); }));
    B = j.data; BFOR = k; TODO = now; BERR = false;
    paint(!!B.prev);
  }).catch(function () { if (k === BKEY) { BERR = true; paint(false); } });
}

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
function badge() { var n = TODO ? TODO.total : 0, el = $('nav-leads'); if (n) { el.setAttribute('data-n', n > 99 ? '99+' : n); el.title = n + ' inquiries waiting for confirmation'; } else { el.removeAttribute('data-n'); el.removeAttribute('title'); } }
function todoCard() {
  var li = [], go1 = function () { S.who = 'ext'; S.range = 'all'; S.lgrade = 'pending'; S.view = 'leads'; changed(); };
  if (TODO && TODO.late) li.push(h('li', { 'class': 'bad' }, h('span', null, fmt(TODO.late) + ' inquiries not confirmed for over 24 hours'), h('button', { 'class': 'link', type: 'button', onclick: go1 }, 'Handle')));
  (HEALTH || []).forEach(function (it) {
    if (it.state === 'bad') li.push(h('li', { 'class': 'bad' }, h('span', null, 'Health check: ' + (HC_NAME[it.id] || it.id) + ' has a problem'), h('button', { 'class': 'link', type: 'button', onclick: function () { go('manage'); } }, 'View')));
  });
  return h('section', { 'class': 'card', id: 'todo' }, h('h2', null, 'To do today'), li.length ? h('ul', null, li) : h('p', { 'class': 'na' }, TODO ? 'Nothing to handle right now' : BERR ? 'Unavailable for now, refresh to retry' : 'Loading data...'));
}
function funnelCard() {
  var bd = boardNow(), v = D.stats.visitors, steps = bd ? [['Visitors', v], ['Inquiries', D.stats.leads], ['AQL', gsum(bd.grades, 'aql')], ['MQL', gsum(bd.grades, 'mql')]] : [];
  return h('section', { 'class': 'card', id: 'fnl', hidden: Object.keys(S.f).length > 0 }, h('div', { 'class': 'chead' }, h('h2', null, 'Conversion funnel'), h('span', { 'class': 'na' }, 'Visitors counted as people, the rest as records')),
    bd ? h('div', { 'class': 'fn' }, steps.map(function (x, i) {
      var up = i ? steps[i - 1][1] : 0;
      return h('div', { 'class': i === 3 ? 'mql' : null }, h('span', { 'class': 'l' }, x[0]), h('b', null, fmt(x[1])), h('span', { 'class': 'b' }, h('i', { style: 'width:' + (up || !i ? Math.min(100, i ? x[1] / up * 100 : v ? 100 : 0) : 0).toFixed(1) + '%' })),
        i ? h('small', { title: 'Share of the previous step' + (up < SMALL ? '. The previous step is under ' + SMALL + ', so treat this as a rough guide' : '') }, pct(x[1], up)) : null);
    })) : h('p', { 'class': 'na' }, BERR ? 'Unavailable for now, refresh to retry' : 'Loading data...'));
}

function dueText(t) {
  var left = t + 86400 - Date.now() / 1000, x = Math.abs(left), txt = x >= 86400 ? Math.floor(x / 86400) + ' d' : x >= 3600 ? Math.floor(x / 3600) + ' h' : Math.max(1, Math.floor(x / 60)) + ' min';
  return h('span', { 'class': 'chip2' + (left < 0 ? ' late' : '') }, (left < 0 ? 'Overdue ' : 'Due in ') + txt);
}
function queueCard() {
  var rows = TODO ? TODO.rows : [], rest = rows.length - QMAX;
  return h('section', { 'class': 'card', id: 'queue' },
    h('div', { 'class': 'chead' }, h('h2', null, 'MQL to confirm', TODO ? [' ', h('b', null, fmt(TODO.total))] : null), h('span', { 'class': 'na' }, 'All time, newest first')),
    rows.length ? rows.slice(0, QMAX).map(function (r) {
      var q = QS[r.id] || {}, href = safeHref(r.record_url), late = r.t + 86400 < Date.now() / 1000;
      return h('div', { 'class': 'q' + (q.done ? ' done' : late ? ' late' : ''), 'data-id': r.id, 'aria-current': SEL === r.id ? 'true' : null },
        h('div', { 'class': 'r1' }, h('span', { 'class': 't', title: r.form || '' }, (r.country ? labelOf('country', r.country) : 'Country unknown') + ' · ' + (r.form || 'Form unknown')), r.grade === 'aql' && !q.done ? h('span', { 'class': 'chip2 g-aql' }, 'AQL') : null, q.done ? null : dueText(r.t)),
        h('div', { 'class': 's' }, tm(r.t) + ' · First source: ' + (r.first ? ch(r.first.ch || 'unassigned') : 'No record')),
        q.done ? h('div', { 'class': 'r2', role: 'status' }, q.done === 'mql' ? 'Confirmed as MQL' : 'Marked as UQL (invalid)', h('button', { 'class': 'btn btn-quiet', type: 'button', 'data-act': 'undo', disabled: q.busy, onclick: function () { queueMark(r, null); } }, 'Undo'))
          : h('div', { 'class': 'r2' }, LEAD ? [h('button', { 'class': 'btn btn-tint', type: 'button', 'data-act': 'mql', disabled: q.busy, onclick: function () { queueMark(r, 'mql'); } }, 'Confirm as MQL'),
            h('button', { 'class': 'btn btn-quiet', type: 'button', 'data-act': 'uql', disabled: q.busy, title: 'Mark as UQL (invalid): content is not relevant to the business', onclick: function () { queueMark(r, 'uql'); } }, 'Not MQL')] : null,
            href ? h('a', { 'class': 'link', href: href, target: '_blank', rel: 'noopener noreferrer', title: 'View the content and contact details of this inquiry in the site admin' }, 'View original') : null),
        q.msg ? h('p', { 'class': 'hint', role: 'alert', style: 'color:var(--status-error)' }, q.msg) : null);
    }) : h('p', { 'class': 'empty' }, TODO ? 'No inquiries waiting for confirmation' : BERR ? 'Unavailable for now, refresh to retry' : 'Loading data...'),
    h('div', { 'class': 'foot' }, rest > 0 ? h('button', { 'class': 'link', type: 'button', onclick: function () { QMAX += 5; paint(false); } }, 'Show next ' + Math.min(5, rest) + ' inquiries') : h('button', { 'class': 'link', type: 'button', onclick: function () { go('leads'); } }, 'Go to Inquiries')));
}


function queueMark(r, grade) {
  var q = QS[r.id] || {}, end = function (x) { QS[r.id] = x; BKEY = null; paint(false); side(); };
  if (q.busy || (grade && q.done)) return;
  QS[r.id] = { busy: true, done: q.done, was: q.was };
  paint(false);
  fetch(API + (API.indexOf('?') < 0 ? '?' : '&') + 'q=lead&id=' + encodeURIComponent(r.id), { headers: hdrs(), credentials: 'same-origin', cache: 'no-store' }).then(function (x) { return x.json(); }).then(function (j) {
    var d = j && j.ok === true ? j.data : null;
    if (!d) throw new Error('lead');
    if (grade ? d.grade !== 'pending' && d.grade !== 'aql' : d.grade !== q.done) return end({ msg: 'No change: this inquiry is already marked as ' + (GNAME[d.grade] || d.grade) + '. See it on the Inquiries page' });
    return postMark(r.id, grade || q.was, d.note || '').then(function (x) {
      if (!x.ok) return end({ done: q.done, was: q.was, msg: x.msg });
      delete LDET[r.id];
      dirty.leads = true;
      end({ done: grade, was: d.grade });
    });
  }).catch(function () { end({ done: q.done, was: q.was, msg: 'Not saved, try again in a moment' }); });
}



function listPanel(o) {
  var rows = o.rows, secs = o.cols.slice(2), tpl = 'grid-template-columns:minmax(0,1fr) repeat(' + (secs.length + 1) + ',' + (o.wide || 58) + 'px)';
  var max = rows.length ? Math.max(1, rows[0].n) : 1, open = S.more[o.id], lim = o.limit || 8, shown = open ? rows : rows.slice(0, lim), body;
  if (!rows.length) body = h('div', { 'class': 'empty' }, o.empty || 'No data for this period');
  else body = [h('div', { 'class': 'lhead', style: tpl }, h('span', null, o.cols[0]), secs.map(function (c) { return h('span', null, c); }), h('span', null, o.cols[1]))].concat(shown.map(function (r) {
    var lab = labelOf(o.dim, r.k), on = S.f[o.dim] === r.k;
    return h(SHARE ? 'div' : 'button', SHARE ? { 'class': 'li row ro', style: tpl, 'data-dim': o.dim, 'data-k': r.k, title: lab }
      : { type: 'button', 'class': 'li row' + (on ? ' on' : ''), style: tpl, 'data-dim': o.dim, 'data-k': r.k, 'aria-pressed': String(on), title: (on ? 'Click again to remove the filter: ' : 'Click to show only: ') + lab, onclick: function () { toggle(o.dim, r.k); } },
      h('span', { 'class': 'cell' }, h('span', { 'class': 'bar', style: 'width:' + (r.n / max * 100).toFixed(1) + '%' }), h('span', { 'class': 'lab' }, lab)),
      secs.map(function (c, i) { return h('span', { 'class': 'm' + (r.lead && i === r.lead - 1 ? ' lead' : '') }, r.x ? r.x[i] : ''); }), h('span', { 'class': 'n' }, fmt(r.n)));
  })).concat(rows.length > lim ? [h('button', { 'class': 'link more', type: 'button', title: rows.length >= PANEL_CAP && !o.env ? 'This panel lists only the top ' + PANEL_CAP + ' items; there may be more' : null,
    onclick: function () { S.more[o.id] = !open; render(); } }, open ? 'Show less' : (rows.length >= PANEL_CAP && !o.env ? 'Show top ' : 'Show all ') + rows.length + ' items')] : []);
  return h('section', { 'class': 'card', id: o.id }, h('div', { 'class': 'ptitle' }, h('h3', null, o.title),
    o.tabs ? h('div', { 'class': 'tabs', role: 'tablist' }, o.tabs.opts.map(function (t) { return h('button', { type: 'button', role: 'tab', 'aria-selected': String(o.tabs.cur === t[0]), onclick: function () { S.tab[o.tabs.key] = t[0]; render(); } }, t[1]); })) : null), o.top || null, body);
}
function sourcePanel() {
  var t = S.tab.source, name = t === 'channel' ? 'Channel' : t === 'ref' ? 'Source domain' : 'Campaign';
  return listPanel({ id: 'p-source', title: 'Where visitors come from', dim: t, cols: [name, 'Visits', 'Inquiries'], empty: 'No visits with this item in this period',
    tabs: { key: 'source', cur: t, opts: [['channel', 'Channel'], ['ref', 'Source'], ['campaign', 'Campaign']] },
    rows: D.panels[t].map(function (r) { return { k: r.k, n: r.sessions, x: [r.leads ? fmt(r.leads) : ''], lead: r.leads ? 1 : 0 }; }) });
}
function pagePanel() {
  var t = S.tab.page, tabs = { key: 'page', cur: t, opts: [['page', 'Top'], ['entry', 'Entry'], ['exit', 'Exit']] };
  if (t === 'page') return listPanel({ id: 'p-page', title: 'Pages visitors viewed', dim: 'page', cols: ['Page', 'Pageviews', 'Visitors'], tabs: tabs, rows: D.panels.page.map(function (r) { return { k: r.k, n: r.pv, x: [fmt(r.visitors)] }; }) });
  return listPanel({ id: 'p-page', title: 'Pages visitors viewed', dim: t, cols: [t === 'entry' ? 'Entry page (first page viewed)' : 'Exit page (last page viewed)', 'Visits', 'Share'], tabs: tabs,
    rows: D.panels[t].map(function (r) { return { k: r.k, n: r.sessions, x: [pct(r.sessions, D.stats.sessions, 0)] }; }) });
}
function envPanel(id, dim, title, tabs) {
  var rows = D.panels[dim].map(function (r) { return { k: r.k, n: r.visitors, x: [pct(r.visitors, D.stats.visitors, 0)] }; }).sort(function (a, b) { return b.n - a.n; });
  return listPanel({ id: id, title: title, dim: dim, cols: [DIMS[dim], 'Visitors', 'Share'], tabs: tabs, rows: rows, env: true,
    top: dim === 'device' && rows.length ? h('div', { 'class': 'segbar', 'aria-hidden': 'true' }, rows.map(function (r) { return h('i', { style: 'flex:' + r.n + ';background:var(--seg-' + ({ desktop: 1, mobile: 2 }[r.k] || 3) + ')' }); })) : null });
}
function eventPanel() {
  return listPanel({ id: 'p-event', title: 'What visitors did', dim: 'event', cols: ['Event', 'Count', 'Visitors'], limit: 10, rows: D.panels.event.map(function (r) { return { k: r.k, n: r.count, x: [fmt(r.visitors)] }; }) });
}



var CTA_HOW = { tag: 'marked in template', rule: 'matched by rule', text: 'guessed from text' };

function srcText(x) {
  if (!x) return 'No record';
  var inner = [[x.source, x.medium, x.campaign].filter(Boolean).join(' / '), x.time ? String(x.time).slice(5, 16).replace('T', ' ') : ''].filter(Boolean).join(', ');
  return ch(x.ch || 'unassigned') + (inner ? ' (' + inner + ')' : '');
}

function placeOf(r) { return r.country || r.city ? [r.country ? labelOf('country', r.country) : '', /^(SG|HK|MO)$/.test(r.country) ? '' : r.city || ''].filter(Boolean).join(' · ') : na(); }
function ipLine(d) { return d.ip ? h('p', { 'class': 'hint ip-line', style: 'margin:8px 0' }, 'IP: ' + d.ip + (d.city ? ' (' + d.city + ')' : '') + '. Kept for 90 days; only logged-in users can see it.') : null; }
function detailView(id) {
  var d = DET[id];
  if (!d) return h('div', { 'class': 'empty' }, 'Loading details of this visit...');
  var left = h('div', null, d.events.map(function (e) {
    var p = e.props || {}, note = '';
    if (p._custom) {
      note = p._custom === 'gtm' ? 'Custom, from GTM' : 'Custom';
      var kv = Object.keys(p).filter(function (k) { return k !== '_custom'; }).map(function (k) { return k + ': ' + p[k]; });
      if (kv.length) note += ' ' + kv.join(', ');
    }
    else if (e.name === 'page_leave') note = 'Stayed ' + dur(+p.time_on_page || 0) + ', scrolled to ' + (p.scroll_depth != null ? p.scroll_depth + '%' : 'unknown');
    else if (e.name === 'cta_click' && p.cta_label) note = '\'' + p.cta_label + '\'' + (own(CTA_HOW, String(p.cta_match)) ? ' (' + CTA_HOW[p.cta_match] + ')' : '');
    else if (e.name === 'outbound_click') note = String(p.outbound_domain || '') + String(p.outbound_path || '');
    else if (e.name === 'file_download' && p.file_name) note = String(p.file_name) + (p.outbound_domain ? ' (' + String(p.outbound_domain) + ')' : '');
    else if (e.name === 'contact_copy') note = p.contact_type === 'email' ? 'email' : p.contact_type === 'phone' ? 'phone' : '';
    else if ((e.name === 'form_start' || e.name === 'generate_lead') && p.form_id) note = 'form ' + p.form_id;
    return h('div', { 'class': 'tl' }, h('time', null, hms(e.t)), h('div', null, h('b', null, evName(e.name)), e.path ? [' ', h('span', { 'class': 'p' }, e.path)] : null, note ? [' ', h('span', { 'class': 'note' }, note)] : null));
  }),

    d.ch_js ? h('p', { 'class': 'hint', id: 'visit-ch' }, 'Channel: ' + ch(d.ch) + (String(d.ch_by).indexOf('rule:') === 0 ? ' (was ' + ch(d.ch_default) + ', changed by a rule you added)' : ' (the visitor browser judged it as ' + ch(d.ch_js) + ')')) : null,

    (d.leads || []).map(function (l) {
      return h('div', { 'class': 'hint lead-src' }, h('div', null, hms(l.t) + ' inquiry submitted. Its sources:'), h('div', null, 'First source: ' + srcText(l.first)),
        h('div', null, 'Last source: ' + srcText(l.last)), h('div', null, 'Last non-direct source: ' + srcText(l.last_non_direct)));
    }));
  var v = d.visitor, right;
  if (!v.id) right = h('div', { 'class': 'who' }, h('h4', null, 'This visit has no visitor ID'), ipLine(d));
  else right = h('div', { 'class': 'who' },
    h('h4', null, 'Total visits by this visitor: ' + fmt(v.total) + '' + (v.total > v.visits.length ? ' (showing the latest ' + v.visits.length + ')' : '')),
    h('ul', null, v.visits.map(function (x) {
      return h('li', { 'class': x.id === id ? 'cur' : null }, tm(x.start) + ' · ' + labelOf('channel', x.channel) + ' · ' + fmt(x.pv) + ' page(s)' + (x.leads ? ' · Inquiries ' + fmt(x.leads) : '') + (x.id === id ? ' (this visit)' : ''));
    })),
    ipLine(d),
    h('button', { 'class': 'btn', id: 'only-visitor', type: 'button', onclick: function () { toggle('vid', v.id); } }, S.f.vid === v.id ? 'Show all visitors' : 'Only this visitor'),
    h('p', { 'class': 'hint' }, 'Total visits counts all visits across all time. When you filter to this visitor only, the list still follows the time range and visitor type chosen above, so it may show fewer rows than that number.'));
  return h('div', { 'class': 'dgrid' }, left, right);
}
function visitsView() {
  if (!V) return h('section', { 'class': 'card' }, h('div', { 'class': 'empty' }, 'Loading data...'));
  var head = ['Start time', 'Country', 'Device', 'Source', 'Entry page', 'Pages', 'Duration', 'Inquiries', 'New / returning'];
  var body = [];
  V.rows.forEach(function (r) {
    var on = S.open === r.id, from = r.source || r.ref;
    var tr = h('tr', { 'class': 'visit' + (on ? ' on' : ''), 'data-id': r.id, tabindex: 0, 'aria-expanded': String(on), title: on ? 'Click again to collapse' : 'Click to see what this visit did',
      onclick: function () { openVisit(r.id); }, onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openVisit(r.id); } } },
      h('td', null, tm(r.start)), h('td', null, placeOf(r), r.ip ? h('small', null, r.ip) : null), h('td', null, r.device ? labelOf('device', r.device) : na()),
      h('td', null, labelOf('channel', r.channel), from ? h('small', null, from) : null), h('td', { 'class': 'path' }, r.entry || ''), h('td', { 'class': 'num' }, fmt(r.pv)),
      h('td', { 'class': 'num' }, r.leave_s == null ? na() : dur(r.leave_s)), h('td', { 'class': 'num' }, r.leads ? fmt(r.leads) : ''), h('td', null, r.vtype === 'returning' ? 'Returning' : 'New'));
    body.push(tr);
    if (on) body.push(h('tr', { 'class': 'detail' }, h('td', { colspan: head.length }, detailView(r.id))));
  });
  var rest = V.total - V.rows.length;
  return h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, 'Visit list'), h('span', { 'class': 'na' }, 'Total: ' + fmt(V.total) + ', newest first; click a row to see what the visit did')),
    V.rows.length ? h('div', { 'class': 'tblwrap' }, h('table', { id: 'visits' }, h('thead', null, h('tr', null, head.map(function (t, i) { return h('th', { 'class': i >= 5 && i <= 7 ? 'num' : null }, t); }))), h('tbody', null, body)))
      : h('div', { 'class': 'empty' }, 'No visits in this period'),
    rest > 0 ? h('button', { 'class': 'btn', id: 'more', type: 'button', onclick: loadMore }, 'Show ' + Math.min(PAGE_SIZE, rest) + ' more (remaining: ' + fmt(rest) + ')') : null);
}


var WHO_JUDGE = { browser: 'the visitor browser', server: 'the server' };
var ch = function (c) { return CH[c] || c; };
var val = function (v) { return v === '' || v == null ? na('None') : v; };
var reg = function (r) { return h('td', { 'class': 'reg' }, r.registered ? '✓' : na('Not registered')); };

function srcTable(id, cols, rows, empty) {
  if (!rows.length) return h('div', { 'class': 'empty', id: id }, empty || 'No data for this period');
  return h('div', { 'class': 'tblwrap' }, h('table', { id: id }, h('thead', null, h('tr', null, cols.map(function (c) { return h('th', { 'class': c[1] ? 'num' : null }, c[0]); }))),
    h('tbody', null, rows.map(function (cells) { return h('tr', null, cells.map(function (c, i) { return c && c.tagName === 'TD' ? c : h('td', { 'class': cols[i][1] ? 'num' : null }, c); })); }))));
}

function ruleText(r) {
  var p = [];
  if (r.source) p.push('Source = ' + r.source);
  if (r.medium) p.push('Medium = ' + r.medium);
  if (r.campaign) p.push('Campaign = ' + r.campaign);
  return p.join(', ');
}
function logText(l) {
  var d = l.detail || {};
  if (l.action === 'mode') return 'Channel judging changed to ' + (WHO_JUDGE[d.to] || d.to) + ' (was ' + (WHO_JUDGE[d.from] || d.from) + ')';
  return (l.action === 'add' ? 'Rule added: ' : l.action === 'delete' ? 'Rule deleted: ' : l.action + ': ') + ruleText(d) + ' → ' + ch(d.ch);
}

var FIELD = { scene: 'Scenario', path: 'Landing page', source: 'Source', medium: 'Medium', campaign: 'Campaign', content: 'Content', term: 'Keyword', note: 'Note', rule: 'This rule', ch: 'Channel', mode: 'Judged by', site: 'Site URL' };
var WHY = { required: ' is required', too_long: ' is too long', invalid_string: ' is not valid', invalid_enum: ' is not one of the allowed options', invalid_format: ' is not valid (must be a path starting with /, no spaces)', invalid_host: ' is not an address of this site',
  looks_like_contact: ' contains something that looks like an email or phone number (a run of 8 or more digits also counts, so do not write a full date; write year and month, such as 202612)', duplicate: ' already exists with the same conditions' };

function opError(r) {
  var b = r.body || {}, k;
  if (b.code === 'invalid' && b.errors) for (k in b.errors) return (FIELD[k] || k) + (WHY[b.errors[k]] || ' is not valid (' + b.errors[k] + ')');
  if (b.code === 'bad_origin') return 'The site could not tell that this action came from its own admin. Open the admin with the site domain and try again; if it still fails, ask in the plugin support forum and include this message (bad_origin)';
  if (b.code === 'busy') return 'Data is still being processed, try again in a moment';
  if (b.code === 'browser_mode') return 'Channels on this site are currently judged by the visitor browser; switch to server judging first';
  if (b.code === 'not_found') return 'This rule no longer exists, refresh and check again';
  if (r.status === 403) return 'No permission';
  return typeof b.msg === 'string' && b.msg ? b.msg : ' (' + (b.code || r.status) + ')';
}

function mpost(q, body, onOk) {
  OP.busy = true; OP.msg = '';
  render();
  mcall('POST', q, body).then(function (r) {
    OP.busy = false;
    if (r.status === 200 && r.body && r.body.ok === true) return onOk(r.body);
    OP.confirm = null; OP.msg = 'Failed: ' + opError(r);
    render();
  }).catch(function () { OP.busy = false; OP.confirm = null; OP.msg = 'Cannot reach the site, action failed'; render(); });
}

function afterChange() {
  OP.confirm = null;
  SBUSY = true;
  SRC = {};
  dirty.overview = dirty.visits = true;
  render();
  load();
}
var changed_n = function (d) { return 'This changes the channel of ' + fmt(d.sessions) + ' visits and ' + fmt(d.leads) + ' inquiries'; };

function ruleOf(r, c) {
  var rule = { ch: c };
  if (r.source || r.medium) { if (r.source) rule.source = r.source; if (r.medium) rule.medium = r.medium; } else rule.campaign = r.campaign;
  return rule;
}
function askRule(r, c) {
  var rule = ruleOf(r, c);
  mpost('rule_preview', { rule: rule }, function (b) {
    OP.confirm = { text: 'Add a rule: ' + ruleText(rule) + ' → ' + ch(c) + '. ' + changed_n(b.data) + '. ', ok: function () { mpost('rule_add', { rule: rule }, afterChange); } };
    render();
  });
}
function askDelete(r) {
  mpost('rule_preview', { 'delete': r.id }, function (b) {
    OP.confirm = { text: 'Delete this rule (' + ruleText(r) + ' → ' + ch(r.ch) + '). ' + changed_n(b.data) + '. ', ok: function () { mpost('rule_delete', { id: r.id }, afterChange); } };
    render();
  });
}

function askMode(to) {
  mpost('channel_preview', { mode: to }, function (b) {
    var d = b.data;
    OP.confirm = { text: 'Change channel judging on this site to ' + WHO_JUDGE[to] + '. ' + changed_n(d) + ' (these counts include bots and internal visitors). ' + (d.sessions > d.diff.length ? 'Only ' + fmt(d.diff.length) + ' of them are listed below.' : ''),
      extra: function () {
        var rows = Object.keys(d.before).filter(function (k) { return d.before[k] || d.after[k]; }).map(function (k) { return [ch(k), fmt(d.before[k]), fmt(d.after[k])]; });
        return [srcTable('pv-table', [['Channel'], ['Before', true], ['After', true]], rows, 'No visits'),
          d.diff.length ? srcTable('pv-diff', [['Which visit'], ['Entry page'], ['Original channel'], ['Changed to']], d.diff.map(function (x) { return ['ID ' + String(x.id).slice(0, 8), x.entry || '', ch(x.from), ch(x.to)]; })) : null];
      },
      ok: function () { mpost('channel_mode', { mode: to }, afterChange); } };
    render();
  });
}

var HINT = { campaign_format: 'Note: use only lowercase letters, digits and underscores in the campaign (such as eu_seo_leadgen_202612). This one still works.',
  browser_mode_unassigned: 'Note: channels on this site are currently judged by the visitor browser, which does not recognize this medium, so visits from this link will be counted as Unassigned. They are only assigned to the right channel after you switch to server judging.' };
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
    if (r.status === 200 && r.body && r.body.ok === true) { G.out = r.body.link; delete SRC.links; delete SRC.campaign; delete SRC.utm; delete SRC.pending; }
    else { G.out = null; G.msg = 'Not generated: ' + opError(r); }
    render();
  }).catch(function () { G.busy = false; G.out = null; G.msg = 'Cannot reach the site, not generated'; render(); });
}
function copyText(t, id) {
  var done = function () { G.copied = id; render(); setTimeout(function () { if (G.copied === id) { G.copied = ''; if (S.view === 'sources' && S.stab === 'generator') render(); } }, 1500); };
  var old = function () {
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
  if (!window.HDQR || !window.HDQR.draw(cv, o.url, 8, 4)) { G.msg = 'This link is too long to make a QR code'; return render(); }
  var a = h('a', { href: cv.toDataURL('image/png'), download: 'qr-' + (String(o.campaign).toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '') || 'link') + '.png' });
  document.body.appendChild(a); a.click(); document.body.removeChild(a);
}
function genView() {
  var d = SRC.generator;
  if (!MANAGE) return h('p', { 'class': 'hint', id: 'gen-off' }, 'Build links with UTM by scenario and register them in Saved links. Building needs admin rights: open this page from the Health & settings entry.');
  if (!d) return h('div', { 'class': 'empty' }, 'Loading data...');
  var scenes = d.scenes || [];
  if (!scenes.length) return h('div', { 'class': 'empty' }, 'Scenario list could not be loaded');
  if (!G.scene) setScene(scenes, scenes[0].id);
  var sc = sceneOf(scenes, G.scene);
  var inp = function (id, key, ph, dis) { var e = h('input', { id: id, type: 'text', autocomplete: 'off', spellcheck: 'false', placeholder: ph || null, disabled: !!dis, oninput: function (ev) { G[key] = ev.target.value; } }); e.value = G[key]; return e; };
  var row = function (id, label, ctl) { return h('div', { 'class': 'row' }, h('label', { 'for': id }, label), ctl); };
  var pickOf = function (id, opts, cur, on) { var e = h('select', { id: id, onchange: function (ev) { on(ev.target.value); } }, opts.map(function (o) { var op = h('option', { value: o[0] }, o[1]); if (o[0] === cur) op.selected = true; return op; })); e.value = cur; return e; };
  var source = sc.sources.length > 1 ? pickOf('gen-source', sc.sources.map(function (x) { return [x, x]; }), G.source, function (v) { G.source = v; }) : inp('gen-source', 'source', sc.source_hint, sc.sources.length === 1);
  var o = G.out, btn = function (id, t) { return h('button', { id: id, 'class': 'btn', type: 'button', onclick: function () { copyText(t, id); } }, G.copied === id ? 'Copied' : 'Copy'); };
  var out = !o ? null : h('div', { id: 'gen-out' }, h('code', { id: 'gen-url' }, o.url),
    h('div', { 'class': 'hc-act' }, btn('gen-copy', o.url), window.HDQR ? h('button', { id: 'gen-qr', 'class': 'btn', type: 'button', onclick: function () { qrDownload(o); } }, 'Download QR code') : null),
    o.suffix ? [h('p', { 'class': 'hint' }, 'Final URL suffix (paste into Google Ads):'), h('code', { id: 'gen-suffix' }, o.suffix), btn('gen-suffix-copy', o.suffix)] : null,
    h('p', { id: 'gen-reg', 'class': 'hint' }, o.existed ? 'This set of parameters was already registered: ' + (o.who || '(who is not recorded)') + ' ' + tm(o.created_at) + '. Nothing new was added to Saved links.' : 'Registered: ' + o.who + ' ' + tm(o.created_at)),
    o.hints && o.hints.length ? h('p', { id: 'gen-hints', 'class': 'hint' }, o.hints.map(function (k) { return HINT[k] || k; }).join(' ')) : null);
  return [h('form', { id: 'gen', onsubmit: function (e) { e.preventDefault(); genGo(); } },
    row('gen-scene', 'Scenario', pickOf('gen-scene', scenes.map(function (x) { return [x.id, x.name]; }), sc.id, function (v) { setScene(scenes, v); render(); })),
    row('gen-source', 'Source', source), row('gen-medium', 'Medium', inp('gen-medium', 'medium', 'e.g. email, social, cpc', sc.medium != null)),
    row('gen-path', 'Landing page', inp('gen-path', 'path', 'e.g. /services/seo/')), row('gen-campaign', 'Campaign', inp('gen-campaign', 'campaign', 'e.g. eu_seo_leadgen_202612')),
    row('gen-content', 'Content', inp('gen-content', 'content', 'Optional, e.g. video_a')), row('gen-term', 'Keyword', inp('gen-term', 'term', 'Optional')), row('gen-note', 'Note', inp('gen-note', 'note', 'Optional, stored in Saved links only')),
    h('p', { 'class': 'hint' }, sc.ch ? 'Links in this scenario are assigned to ' + ch(sc.ch) + '. ' : 'Custom links are classified by the channel rules. ', 'Suggested campaign format: market_product-or-service_goal_yearmonth. Do not put emails, phone numbers or full dates in Source, Medium or Campaign.'),
    h('div', { style: 'margin-top:12px' }, h('button', { id: 'gen-go', 'class': 'btn', type: 'button', disabled: G.busy, onclick: genGo }, 'Generate'), h('span', { id: 'gen-msg', role: 'status' }, G.msg))), out];
}
function sourcesBody() {
  var t = S.stab, d = SRC[t], N = [['Visits', true], ['Inquiries', true]], lock = SBUSY || OP.busy;
  if (t === 'generator') return genView();
  if (!d) return h('div', { 'class': 'empty' }, 'Loading data...');
  var more = d.more ? h('p', { 'class': 'hint' }, 'Only the top ' + d.rows.length + ' rows are listed; there are more.') : null;
  var nums = function (r) { return [fmt(r.sessions), r.leads ? fmt(r.leads) : '']; };
  if (t === 'channel') return [srcTable('src-table', [['Channel']].concat(N), d.rows.map(function (r) { return [ch(r.ch)].concat(nums(r)); })), more];
  if (t === 'source') return [srcTable('src-table', [['Source'], ['Channel']].concat(N), d.rows.map(function (r) { return [r.source, ch(r.ch)].concat(nums(r)); }), 'No visits with a source in this period'),
    h('p', { 'class': 'hint' }, 'If the link has utm_source, that is the source; if not, the source is the website the visitor came from.'), more];
  if (t === 'campaign') return [srcTable('src-table', [['Campaign'], ['Source / medium'], ['Channel']].concat(N, [['Registered']]), d.rows.map(function (r) { return [r.campaign, [val(r.source), ' / ', val(r.medium)], ch(r.ch)].concat(nums(r), [reg(r)]); }), 'No visits with a campaign in this period'),
    h('p', { 'class': 'hint' }, 'Registered shows whether this combination of source, medium and campaign is in Saved links. If it is not registered, it is either a hand-written link or a typo.'), more];
  if (t === 'utm') return [srcTable('src-table', [['Source'], ['Medium'], ['Campaign'], ['Content'], ['Keyword'], ['Channel']].concat(N, [['Registered']]),
    d.rows.map(function (r) { return [val(r.source), val(r.medium), val(r.campaign), val(r.content), val(r.term), ch(r.ch)].concat(nums(r), [reg(r)]); }), 'No visits with UTM in this period'), more];
  if (t === 'click') return [srcTable('src-table', [['Click IDs'], ['Channel']].concat(N), d.rows.map(function (r) { return [r.click, ch(r.ch)].concat(nums(r)); }), 'No visits with an ad click ID in this period'),
    h('p', { 'class': 'hint' }, 'A click ID is added to the link by the ad platform when a visitor clicks an ad (for example gclid is Google Ads). Only the type is recorded here, not the ID itself. It comes from an ad click by the visitor within the last 90 days, which may not be this visit, so the channel is not necessarily paid.'), more];
  if (t === 'pending') {
    if (d.needs_server_mode) return h('p', { 'class': 'hint', id: 'pending-off' }, 'To classify lists visits that carry UTM but match no rule. Channels on this site are currently judged by the visitor browser, so there are no rules to match and this list is empty. To use it, first switch channel judging to the server.');
    var to = function (r) {
      return h('select', { 'class': 'assign act', 'aria-label': 'Assign to', 'data-source': r.source, 'data-medium': r.medium, 'data-campaign': r.campaign, disabled: lock, onchange: function (e) { if (e.target.value) askRule(r, e.target.value); } },
        [h('option', { value: '' }, 'Assign to...')].concat(Object.keys(CH).filter(function (k) { return k !== 'unassigned' && k !== 'unknown'; }).map(function (k) { return h('option', { value: k }, CH[k]); })));
    };
    return [srcTable('src-table', [['Source'], ['Medium'], ['Campaign']].concat(N, [['Registered']], MANAGE ? [['Assign to']] : []), d.rows.map(function (r) { return [val(r.source), val(r.medium), val(r.campaign)].concat(nums(r), [reg(r)], MANAGE ? [to(r)] : []); }), 'No visits to classify: every visit with UTM matched a rule'),
      h('p', { 'class': 'hint' }, 'These visits carry UTM on the link, but the source and medium match no rule, so they are counted as Unassigned. Common causes are a typo or a medium we do not recognize.' + (MANAGE ? ' Choose a channel under Assign to to add a rule for this source and medium; earlier visits are recalculated.' : '')), more];
  }
  if (t === 'links') {
    var scene = {};
    (d.scenes || []).forEach(function (x) { scene[x.id] = x.name; });

    return [srcTable('src-table', [['Scenario'], ['Landing page'], ['Source / medium'], ['Campaign'], ['Content'], ['Keyword']].concat(N, SHARE ? [['When']] : [['Created by'], ['When'], ['Note']]),
      d.rows.map(function (r) { return [scene[r.scene] || r.scene, r.path, [r.source, ' / ', r.medium], r.campaign, val(r.content), val(r.term)].concat(nums(r), SHARE ? [tm(r.created_at)] : [val(r.who), tm(r.created_at), r.note]); }), 'No links in Saved links yet'),
      h('p', { 'class': 'hint' }, 'Visits and inquiries count the visits whose source, medium and campaign are the same as this link (following the time range and visitors chosen above).'), more];
  }

  var off = d.mode !== 'server';
  var del = function (r) { return h('button', { 'class': 'btn del act', type: 'button', 'data-id': r.id, disabled: lock, onclick: function () { askDelete(r); } }, 'Delete'); };
  return [h('p', { id: 'rules-mode', 'class': 'hint' }, 'Channels on this site are currently judged by ' + (WHO_JUDGE[d.mode] || d.mode) + '. ' + (off ? 'The rules below only take effect after you switch to server judging.' : 'Each visit is checked from top to bottom; the first rule that matches decides its channel.')),
    MANAGE ? h('div', { 'class': 'hc-act' }, h('button', { id: 'mode-switch', 'class': 'btn act', type: 'button', disabled: lock, onclick: function () { askMode(off ? 'server' : 'browser'); } }, off ? 'Switch to server judging' : 'Switch to visitor browser judging'),
      h('span', { 'class': 'hint', style: 'margin:0;align-self:center' }, 'A before/after table is shown first, and nothing changes until you confirm. After the change, historical data is recalculated. You can switch back.')) : null,
    h('h3', null, 'Your rules'), srcTable('rules-own', [['Condition'], ['Assign to'], ['Added by'], ['When']].concat(MANAGE ? [['']] : []), d.rules.map(function (r) { return [ruleText(r), ch(r.ch), val(r.who), tm(r.created_at)].concat(MANAGE ? [del(r)] : []); }), 'No rules of your own yet'),
    h('h3', null, 'Default rules (read-only)'), srcTable('rules-default', [['Condition'], ['Assign to']], d.defaults.map(function (r) { return [r.when, ch(r.ch)]; })),
    h('h3', null, 'Recent changes'), srcTable('rules-log', [['When'], ['Who'], ['What was done'], ['Visits changed', true], ['Inquiries changed', true]], d.log.map(function (l) { return [tm(l.at), val(l.who), logText(l), fmt(l.changed_sessions), fmt(l.changed_leads)]; }), 'No changes recorded yet')];
}
function sourcesView() {
  var tabs = h('div', { 'class': 'tabs stabs', role: 'tablist', id: 'src-tabs' }, STABS.map(function (x) {
    return h('button', { type: 'button', role: 'tab', 'data-tab': x[0], 'aria-selected': String(S.stab === x[0]), onclick: function () { S.stab = x[0]; OP.confirm = null; OP.msg = ''; if (SRC[x[0]]) render(); else load(); } },
      x[1] + (x[0] === 'pending' && SPENDING ? ' (' + fmt(SPENDING) + ')' : ''));
  }));
  return [SMODE === 'browser' && !SHARE ? h('p', { 'class': 'note', id: 'src-mode' }, 'Channels on this site are currently judged by the visitor browser. The To classify and Channel rules tabs only take effect after you switch to server judging.') : null,
    SBUSY ? h('p', { 'class': 'note', id: 'src-busy' }, 'Channels are being recalculated and the numbers will still change. Until it finishes, you cannot change rules or switch who judges.') : null,
    OP.msg ? h('p', { 'class': 'note', id: 'src-msg', role: 'alert' }, OP.msg) : null,
    OP.confirm ? h('div', { 'class': 'note', id: 'confirm' }, h('p', { id: 'confirm-text' }, OP.confirm.text), OP.confirm.extra ? OP.confirm.extra() : null,
      h('div', { 'class': 'hc-act' }, h('button', { id: 'confirm-ok', 'class': 'btn', type: 'button', disabled: OP.busy, onclick: OP.confirm.ok }, 'Confirm'),
        h('button', { id: 'confirm-cancel', 'class': 'btn', type: 'button', disabled: OP.busy, onclick: function () { OP.confirm = null; render(); } }, 'Cancel'))) : null,
    h('section', { 'class': 'card', id: 'sources' }, tabs, sourcesBody())];
}



var FUNNEL = { visit: ['Visited', 'Visitors with any activity'], contact: ['Contact action', 'Clicked the inquiry button, email, phone or WhatsApp, viewed the WeChat QR code, copied contact details, or opened live chat or the inquiry popup'],
  form: ['Form start', 'Started filling in a form (including those who submitted an inquiry)'], lead: ['Inquiries', 'Submitted an inquiry'] };
function eventsView() {
  if (!EVD) return h('section', { 'class': 'card' }, h('div', { 'class': 'empty' }, 'Loading data...'));
  var f = EVD.funnel, top = f.length ? f[0].visitors : 0;
  var funnel = h('section', { 'class': 'card', id: 'funnel' }, h('div', { 'class': 'chead' }, h('h2', null, 'Funnel'), h('span', { 'class': 'na' }, 'By visitors; each step counts people who reached this step or a later one')),
    top ? f.map(function (x, i) {
      var prev = i ? f[i - 1].visitors : 0, nm = FUNNEL[x.step] || [x.step, ''];
      return h('div', { 'class': 'fs', 'data-step': x.step, title: nm[1] },
        h('div', null, nm[0]),
        h('div', { 'class': 'bar', role: 'img', 'aria-label': nm[0] + ' ' + x.visitors + ' visitors' }, h('i', { style: 'width:' + Math.max(x.visitors ? 1 : 0, Math.round(x.visitors / top * 100)) + '%' })),
        h('div', { 'class': 'num' }, fmt(x.visitors) + ' visitors', i ? h('small', null, 'Of previous step: ' + pct(x.visitors, prev), prev < SMALL ? [' ', small()] : null) : null));
    }) : h('div', { 'class': 'empty' }, 'No visitors in this period'),
    EVD.anon_leads ? h('p', { 'class': 'hint', id: 'funnel-anon' }, 'Another ' + fmt(EVD.anon_leads) + ' inquiries have no visitor ID (the visitor did not agree to tracking) and are not in the funnel' + (SHARE ? '. ' : '. They can be seen under Inquiries.')) : null);
  var events = h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, 'All events'), h('span', { 'class': 'na' }, 'Counts and visitors; visitors are only counted when there is a visitor ID')),
    srcTable('ev-table', [['Event'], ['Count', true], ['Visitors', true]], EVD.events.map(function (x) { return [evName(x.name), fmt(x.count), fmt(x.visitors)]; }), 'No events in this period'));
  if (SHARE) return [funnel, events];
  var pages = h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, 'Pages viewed by inquirers before they inquired'), h('span', { 'class': 'na' }, 'By visitors, top 20')),
    srcTable('lead-pages-top', [['Page'], ['Visitors', true]], EVD.lead_pages.map(function (x) { return [h('td', { 'class': 'path' }, x.path), fmt(x.visitors)]; }), 'No inquiries in this period'),
    h('p', { 'class': 'hint' }, 'Counts the visitors who submitted an inquiry in this period and the pages they viewed before their last inquiry, with no time limit: B2B visitors often inquire days later, so pages viewed on earlier visits count too.'));
  return [h('div', { 'class': 'pair' }, funnel, qualityCard()), h('div', { 'class': 'pair' }, events, pages)];
}

function qualityCard() {
  var bd = boardNow(), g = bd ? bd.grades : {}, steps = [['Inquiries', gsum(g, 'pending')], ['AQL', gsum(g, 'aql')], ['MQL', gsum(g, 'mql')], ['SQL', gsum(g, 'sql')]], all = steps[0][1];
  return h('section', { 'class': 'card', id: 'funnel-q' }, h('div', { 'class': 'chead' }, h('h2', null, 'Inquiry quality'), h('span', { 'class': 'na' }, 'By number of inquiries; each step counts inquiries that reached this grade or a later one')),
    bd ? steps.map(function (x, i) {
      var up = i ? steps[i - 1][1] : 0;
      return h('div', { 'class': 'fs' + (i === 2 ? ' mql' : '') }, h('div', null, x[0]), h('div', { 'class': 'bar', role: 'img', 'aria-label': x[0] + ' ' + x[1] + ' inquiries' }, h('i', { style: 'width:' + (all ? x[1] / all * 100 : 0).toFixed(1) + '%' })),
        h('div', { 'class': 'num' }, fmt(x[1]) + ' inquiries', i ? h('small', null, 'Of previous step: ' + pct(x[1], up), up && up < SMALL ? [' ', small()] : null) : null));
    }) : h('div', { 'class': 'empty' }, BERR ? 'Unavailable for now, refresh to retry' : 'Loading data...'));
}



function leadParts() {
  var parts = ['q=leads'].concat(whenParts());
  if (S.lgrade) parts.push('grade=' + encodeURIComponent(S.lgrade));
  return parts;
}

function leadJoin(rows, more) {
  var have = {};
  rows.forEach(function (r) { have[r.id] = true; });
  return rows.concat(more.filter(function (r) { return !have[r.id]; }));
}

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

function openLead(id) {
  if (S.lopen === id) { S.lopen = null; return render(); }
  S.lopen = id;
  LE = { grade: '', note: '', msg: '', ok: false, busy: false };
  var take = function (d) { LE.grade = d.grade; LE.note = d.note || ''; };
  if (LDET[id]) { take(LDET[id]); return render(); }
  request(['q=lead', 'id=' + encodeURIComponent(id)], function (data) { LDET[id] = data; if (S.lopen === id) take(data); render(); });
}
var LEAD_WHY = { looks_like_contact: 'Do not put contact details in the note (no email or phone; dates are fine)', too_long: 'The note can be at most 200 characters', invalid_string: 'The note is not valid', invalid_enum: 'The grade is not one of the allowed options' };

function postMark(id, grade, note) {
  return fetch(LEAD + (LEAD.indexOf('?') < 0 ? '?' : '&') + 'q=mark&id=' + encodeURIComponent(id), { method: 'POST', headers: hdrs({ 'Content-Type': 'application/json' }), credentials: 'same-origin', cache: 'no-store', body: JSON.stringify({ grade: grade, note: note }) }).then(function (r) {
    return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) {} return { status: r.status, body: j }; });
  }).then(function (r) {
    var b = r.body || {}, k;
    if (r.status === 200 && b.ok === true && b.mark) return { ok: true, mark: b.mark };
    if (b.code === 'invalid' && b.errors) for (k in b.errors) return { msg: LEAD_WHY[b.errors[k]] || 'Not saved (' + b.errors[k] + ')' };
    if (r.status === 404) return { msg: 'This inquiry no longer exists, refresh and check again' };
    if (b.code === 'bad_origin') return { msg: 'The site could not tell that this action came from its own admin. Open the admin with the site domain and try again (bad_origin)' };
    if (r.status === 403) return { msg: 'Your account has no permission to set grades' };
    return { msg: 'Not saved (' + (b.code || r.status) + '), try again in a moment' };
  }).catch(function () { return { msg: 'Cannot reach the site, not saved' }; });
}
function saveLead(id) {
  LE.busy = true; LE.msg = ''; LE.ok = false;
  render();
  postMark(id, LE.grade, LE.note).then(function (x) {
    var k;
    LE.busy = false;
    if (!x.ok) { LE.msg = x.msg; return render(); }
    if (LDET[id]) for (k in x.mark) LDET[id][k] = x.mark[k];
    LE.note = x.mark.note; LE.msg = 'Saved'; LE.ok = true;
    dirty.overview = true; BKEY = null; delete QS[id];
    fetchLeads(L ? Math.max(LEADS_PAGE, L.rows.length) : LEADS_PAGE);
  });
}

function srcShort(x) {
  if (!x) return na('No record');
  return [ch(x.ch || 'unassigned'), x.source || x.ref ? h('small', null, x.source || x.ref) : null];
}
var days = function (n) { return n == null ? na('Unknown') : n === 0 ? 'Same day' : fmt(n) + ' d'; };

var safeHref = function (u) { return typeof u === 'string' && /^(\?|\/(?!\/)|https?:\/\/)/i.test(u) ? u : null; };
function leadDetail(id) {
  var d = LDET[id];
  if (!d) return h('div', { 'class': 'empty' }, 'Loading details of this inquiry...');
  var href = safeHref(d.record_url);
  var left = h('div', { 'class': 'lead-src' },
    h('div', { 'class': 'hint' }, h('div', null, 'First source: ' + srcText(d.first)), h('div', null, 'Last source: ' + srcText(d.last)), h('div', null, 'Last non-direct source: ' + srcText(d.last_nd))), ipLine(d),
    h('h4', null, 'Source path'),
    d.path && d.path.length ? h('ol', { id: 'lead-path' }, d.path.map(function (x) { return h('li', null, srcText(x)); })) : h('p', { 'class': 'na', id: 'lead-path' }, 'This inquiry has no source path'),
    h('h4', null, 'Pages viewed before the inquiry'),
    d.pages && d.pages.length ? h('ol', { id: 'lead-pages' }, d.pages.map(function (p) { return h('li', null, tm(p.t) + ' ', h('span', { 'class': 'p' }, p.path || '')); })) : h('p', { 'class': 'na', id: 'lead-pages' }, 'No record'),
    href ? [h('a', { id: 'lead-record', 'class': 'btn', href: href, target: '_blank', rel: 'noopener noreferrer' }, 'View contact details in the site admin'),
      h('p', { 'class': 'hint', id: 'lead-record-hint' }, 'Contact details are only in the inquiry records in the site admin and are not shown here. If it will not open, your account has no form permission; contact the site administrator.')]
      : h('p', { 'class': 'hint', id: 'lead-record-none' }, 'Dolphin Tracker does not store contact details. Look for them in your form plugin or in the email it sent you.'));
  var by = h('p', { 'class': 'hint', id: 'lead-mark-by' }, d.who ? 'Last marked by ' + d.who + ' on ' + tm(d.at) + '' : 'Not marked by anyone yet');
  var right;
  if (!LEAD) right = h('div', { 'class': 'lead-mark who' }, h('h4', null, 'Grade: ' + (GNAME[d.grade] || d.grade)), d.note ? h('p', null, 'Note: ' + d.note) : null, by);
  else right = h('div', { 'class': 'lead-mark who' }, h('h4', null, 'Grade this inquiry'),
    h('label', null, 'Grade', h('select', { id: 'lead-grade', disabled: LE.busy, onchange: function (e) { LE.grade = e.target.value; } },
      GRADES.map(function (g) { return h('option', { value: g[0], selected: g[0] === LE.grade }, g[1] + ': ' + g[2]); }))),
    h('label', null, 'Note (optional)', h('input', { id: 'lead-note', type: 'text', maxlength: 200, value: LE.note, disabled: LE.busy, placeholder: 'One sentence, 200 characters at most. No email or phone',
      oninput: function (e) { LE.note = e.target.value; } })),
    h('button', { id: 'lead-save', 'class': 'btn', type: 'button', disabled: LE.busy, onclick: function () { saveLead(id); } }, LE.busy ? 'Saving...' : 'Save'),
    LE.msg ? h('p', { id: 'lead-msg', role: LE.ok ? 'status' : 'alert', style: LE.ok ? 'color:var(--ink-secondary)' : 'color:var(--status-error)' }, LE.msg) : null,
    by);
  return h('div', { 'class': 'dgrid' }, left, right);
}
function leadsView() {
  if (!L) return h('section', { 'class': 'card' }, h('div', { 'class': 'empty' }, 'Loading data...'));
  var head = ['Time', 'Country', 'Form', 'First source', 'Last non-direct source', 'Visit count', 'Days elapsed', 'Grade'];
  var grades = h('div', { id: 'lead-grades', role: 'group', 'aria-label': 'Filter by grade' }, GRADES.map(function (g) {
    return h('button', { type: 'button', 'data-grade': g[0], 'aria-pressed': String(S.lgrade === g[0]), title: g[2] + (S.lgrade === g[0] ? '. Click again to clear' : '. Click to show only this grade'), onclick: function () { pickGrade(g[0]); } },
      g[1] + ' ', h('b', null, fmt(L.grades[g[0]] || 0)));
  }));
  var all = gsum(L.grades, 'pending'), ladder = h('div', { id: 'ladder' }, [['Inquiries', 'pending'], ['AQL', 'aql'], ['MQL', 'mql'], ['SQL', 'sql']].map(function (x) {
    var n = gsum(L.grades, x[1]);
    return h('div', { title: x[1] === 'pending' ? null : 'Reached this grade or a later one' }, x[0], h('b', null, fmt(n)), x[1] === 'pending' ? null : pct(n, all), h('span', { 'class': 'b' }, h('i', { style: 'width:' + (all ? n / all * 100 : 0).toFixed(1) + '%' })));
  }));
  var body = [];
  L.rows.forEach(function (r) {
    var on = S.lopen === r.id;
    body.push(h('tr', { 'class': 'lead' + (on ? ' on' : ''), 'data-id': r.id, tabindex: 0, 'aria-expanded': String(on), title: on ? 'Click again to collapse' : 'Click to see sources and set its grade',
      onclick: function () { openLead(r.id); }, onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openLead(r.id); } } },
      h('td', null, tm(r.t)), h('td', null, placeOf(r)), h('td', { 'class': 'path' }, r.form || na('Unknown')),
      h('td', null, srcShort(r.first)), h('td', null, srcShort(r.last_nd)), h('td', { 'class': 'num' }, fmt(r.visits)), h('td', { 'class': 'num' }, days(r.days)), h('td', null, h('span', { 'class': 'chip2 g-' + r.grade }, GNAME[r.grade] || r.grade))));
    if (on) body.push(h('tr', { 'class': 'detail' }, h('td', { colspan: head.length }, leadDetail(r.id))));
  });
  var rest = L.total - L.rows.length;
  return h('section', { 'class': 'card' }, h('div', { 'class': 'chead' }, h('h2', null, 'Inquiry list'), h('span', { 'class': 'na' }, 'Total: ' + fmt(L.total) + ', newest first; click a row to see sources and set its grade')),
    ladder, grades,
    L.rows.length ? h('div', { 'class': 'tblwrap' }, h('table', { id: 'leads' }, h('thead', null, h('tr', null, head.map(function (t, i) { return h('th', { 'class': i === 5 || i === 6 ? 'num' : null }, t); }))), h('tbody', null, body)))
      : h('div', { 'class': 'empty', id: 'leads' }, S.lgrade ? 'No inquiries at this grade in this period' : 'No inquiries in this period'),
    rest > 0 ? h('button', { 'class': 'btn', id: 'leads-more', type: 'button', onclick: moreLeads }, 'Show ' + Math.min(LEADS_PAGE, rest) + ' more (remaining: ' + fmt(rest) + ')') : null,
    h('p', { 'class': 'hint' }, 'Contact details are not shown here. Open an inquiry and use the View contact details in the site admin button to see them in the inquiry records of the site.'));
}



function dayOf(t) { return new Date((t + 8 * 3600) * 1000).toISOString().slice(0, 10); }
function dayAdd(d, n) { return dayOf(Date.parse(d + 'T00:00:00Z') / 1000 + n * 86400); }
function isDay(v) { var t = Date.parse(v + 'T00:00:00Z'); return /^\d{4}-\d{2}-\d{2}$/.test(v) && !isNaN(t) && dayOf(t / 1000) === v; }
function monthAdd(m, n) { return new Date(Date.UTC(Number(m.slice(0, 4)), Number(m.slice(5, 7)) - 1 + n, 1)).toISOString().slice(0, 7); }

function calRange(p) {
  var today = dayOf(Date.now() / 1000), mon = dayAdd(today, -((new Date(today + 'T00:00:00Z').getUTCDay() + 6) % 7)), first = today.slice(0, 8) + '01', prev = dayAdd(first, -1);
  return p === 'tw' ? [mon, today] : p === 'lw' ? [dayAdd(mon, -7), dayAdd(mon, -1)] : p === 'tm' ? [first, today] : p === 'lm' ? [prev.slice(0, 8) + '01', prev] : null;
}

function shownRange() {
  if (S.range === 'custom') return [S.from, S.to];
  var c = calRange(S.range), m = D ? D.meta : null;
  if (c) return c;
  if (!m || !m.max_day) return null;
  return S.range === 'all' ? [m.min_day, m.max_day] : [dayAdd(m.max_day, 1 - Number(S.range)), m.max_day];
}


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
  fill($('f-presets'), [h('div', { 'class': 'dp-title' }, 'Quick select')].concat(RANGES.filter(function (x) { return !SHARE || (x[0] !== 'custom' && !calRange(x[0])); }).map(function (x) {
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
    'MTWTFSS'.split('').forEach(function (w) { cells.push(h('span', { 'class': 'dp-wd', 'aria-hidden': 'true' }, w)); });
    for (i = 0; i < first; i++) cells.push(h('span'));
    for (d = 1; d <= n; d++) {
      day = m + '-' + (d < 10 ? '0' : '') + d;
      off = (lo !== null && day < lo) || day > hi;
      end = day === e[0] || day === e[1];
      cells.push(h('button', { type: 'button', 'class': 'dp-day' + (end ? ' end' : day > e[0] && day < e[1] ? ' in' : ''), 'data-d': day, disabled: off, 'aria-current': day === hi ? 'date' : null, 'aria-pressed': String(end),
        'aria-label': day + (day === hi ? ', today' : '') + (off ? ', not selectable' : '') }, d));
    }
    return h('div', { 'class': 'dp-month' }, h('div', { 'class': 'dp-mname' }, y + ' / ' + (k + 1) + ''), h('div', { 'class': 'dp-grid' }, cells));
  }));
  $('f-prev').disabled = lo !== null && TP.month <= lo.slice(0, 7);
  $('f-next').disabled = list[list.length - 1] >= hi.slice(0, 7);
  $('f-hint').textContent = TP.pick ? 'Click again to pick the end date' : 'Click to pick the start date, click again to pick the end date';
  $('f-sum').textContent = TP.pick ? 'Start date selected: ' + TP.pick : TP.from && TP.to ? TP.from + ' – ' + TP.to + ', ' + (Math.round((Date.parse(TP.to) - Date.parse(TP.from)) / 86400000) + 1) + ' d' : '';
  $('f-apply').disabled = !!TP.pick || !!TP.err || !TP.from || !TP.to;
}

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

function timeTyped(which) {
  var el = $('f-' + which), v = el.value.trim(), lo = timeMin(), hi = dayOf(Date.now() / 1000), other = which === 'from' ? 'to' : 'from', msg = '';
  if (v !== TP[which]) {
    if (!isDay(v)) msg = 'Write the date like ' + hi + '.';
    else if (v > hi || (lo !== null && v < lo)) msg = lo !== null ? 'Choose a date between ' + lo + ' and ' + hi + ' (from the first day with data to today).' : 'The latest date allowed is today (' + hi + '). ';
  }
  if (msg) { TP.err = { which: which, msg: msg }; return timeDraw(); }
  if (TP.err && TP.err.which === which) TP.err = null;
  if (v !== TP[which]) {
    TP[which] = v;
    TP.range = 'custom';
    TP.pick = TP.hover = null;
    if (!TP[other] || TP.from > TP.to) TP[other] = v;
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
  if (SHARE) { $('f-cal').parentNode.removeChild($('f-cal')); return; }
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
  $('f-months').addEventListener('mouseover', function (e) {
    var b = e.target.closest('[data-d]'), x;
    if (!b || b.disabled || !TP.pick || TP.hover === b.getAttribute('data-d')) return;
    TP.hover = b.getAttribute('data-d');
    x = timeEnds();
    Array.prototype.forEach.call($('f-months').querySelectorAll('[data-d]'), function (c) { var d = c.getAttribute('data-d'); c.className = 'dp-day' + (d === x[0] || d === x[1] ? ' end' : d > x[0] && d < x[1] ? ' in' : ''); });
  });
  $('f-months').addEventListener('keydown', function (e) {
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
var TITLES = { overview: 'Overview', visits: 'Visitor journeys', sources: 'Sources', events: 'Events', leads: 'Inquiries', manage: 'Health & settings' };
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

  $('filters').style.display = mg ? 'none' : '';
  $('st-online').style.display = mg || SHARE ? 'none' : '';
  $('health').style.display = mg ? 'none' : '';
  if (mg) timeClose(false);
  timeLabel();
  selectFill($('f-who'), WHOS, S.who);
  $('chips').style.display = S.view === 'sources' || S.view === 'leads' || S.view === 'events' ? 'none' : '';
  fill($('chips'), Object.keys(S.f).map(function (d) {
    return h('button', { 'class': 'chip', type: 'button', title: 'Click to remove this filter', onclick: function () { delete S.f[d]; changed(); } }, h('span', null, DIMS[d] + ': ' + labelOf(d, S.f[d])), '✕');
  }));
  var on = D ? D.online : 0, el = $('st-online');
  el.className = on > 0 ? '' : 'zero';
  fill(el, D ? [h('span', { 'class': 'dot' }), document.createTextNode('Online now '), h('b', null, fmt(on))] : []);
  if (!D) { $('health').textContent = ''; return; }
  $('health').textContent = (BODY.catching_up ? 'Historical data is still being processed and the numbers will still change · ' : '') + 'Bot traffic excluded: ' + fmt(D.bots.events) + ' events · Marked as bots for no activity: ' + fmt(D.bots.idle_sessions) + ' visits · Undecided visits: ' + fmt(D.bots.pending_sessions) + '';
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
      h('div', { 'class': 'pair' }, envPanel('p-country', 'country', 'Country'), envPanel('p-device', S.tab.device, 'Device', { key: 'device', cur: S.tab.device, opts: [['device', 'Device'], ['browser', 'Browser'], ['os', 'OS']] })),
      eventPanel()),
    SHARE ? null : h('div', { 'class': 'stack' }, todoCard(), funnelCard(), queueCard()))]);
  view.removeAttribute('aria-busy');
  AFTER.forEach(function (f) { f(); });
  renders++;
  setCheck();
  side();
}



var THEME = 'light';
try { if (localStorage.getItem('hd_theme') === 'dark') THEME = 'dark'; } catch (e) {}
function themeApply() { document.documentElement.setAttribute('data-theme', THEME); $('theme-text').textContent = THEME === 'dark' ? 'Light' : 'Dark'; }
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
if (SHARE) {
  $('nav-visits').style.display = 'none';
  $('nav-leads').style.display = 'none';
  document.querySelector('.brand small').style.display = 'none';
  document.querySelector('header h1').insertAdjacentElement('afterend', h('span', { id: 'share-tag' }, 'Read-only share'));
  window.addEventListener('hashchange', function () { location.reload(); });
}
if (MANAGE) {
  var mi = s('svg', { 'class': 'icon', viewBox: '0 0 16 16', 'aria-hidden': 'true' });
  s('path', { d: 'M2 8.5h3l1.5-4 3 7.5 1.5-3.5h3' }, mi);
  $('nav-visits').parentNode.appendChild(h('button', { 'class': 'nv', id: 'nav-manage', type: 'button', onclick: function () { go('manage'); } }, mi, 'Health & settings'));
}

var KEYS = true, REPORT = false, FOUND = [], FI = 0;
try { KEYS = localStorage.getItem('hd_keys') !== 'off'; } catch (e) {}
var KEY_LIST = [['1 – 6', 'Switch section'], ['D', 'Toggle light or dark theme'], ['J, K', 'Move the selection down or up in MQL to confirm'], ['Y', 'Confirm the selected one as MQL'], ['N', 'The selected one is not MQL (mark as UQL)'], ['⌘K or Ctrl K', 'Search (always available)']];
function seen(el) { return !!el && el.getClientRects().length > 0; }
function navs() { return Array.prototype.filter.call(document.querySelectorAll('header nav button'), seen); }
function report(on) {
  REPORT = on;
  if (on) document.documentElement.setAttribute('data-report', ''); else document.documentElement.removeAttribute('data-report');
  $('report-off').hidden = !on;
  if (on && (S.view === 'visits' || S.view === 'leads' || S.view === 'manage')) go('overview');
  else if (D && S.view === 'overview') render();
}

function searchAll(text) {
  var t = text.trim().toLowerCase(), out = navs().map(function (b) { return [b.textContent, 'Section', function () { b.click(); }]; });
  STABS.forEach(function (x) { out.push(['Sources: ' + x[1], 'Section', function () { S.stab = x[0]; S.view = 'sources'; if (SRC[x[0]]) render(); else load(); }]); });
  if (S.view !== 'manage') {
    RANGES.forEach(function (x) { if (x[0] !== 'custom') out.push(['Time: ' + x[1], 'Filter', function () { S.range = x[0]; changed(); }]); });
    WHOS.forEach(function (x) { out.push(['Visitors: ' + x[1], 'Filter', function () { S.who = x[0]; changed(); }]); });
  }
  out.push(['Toggle light or dark theme', 'Action', themeFlip], ['Present mode', 'Action', function () { report(true); }], ['Keyboard shortcuts', 'Action', keysOpen]);
  if (t && D) ['channel', 'ref', 'campaign', 'page', 'country', 'device', 'event'].forEach(function (dim) {
    (D.panels[dim] || []).forEach(function (r) { out.push([labelOf(dim, r.k), 'Filter by ' + DIMS[dim].replace(' viewed', '').replace(' triggered', ''), function () { S.view = 'overview'; S.f[dim] = r.k; changed(); }]); });
  });
  return (t ? out.filter(function (x) { return x[0].toLowerCase().indexOf(t) >= 0; }) : out).slice(0, 40);
}
function searchDraw() {
  fill($('search-list'), FOUND.length ? FOUND.map(function (x, i) {
    return h('div', { 'class': 'so', role: 'option', id: 'so-' + i, 'aria-selected': String(i === FI), onclick: function () { searchDo(i); } }, h('span', null, x[0]), h('span', { 'class': 'na' }, x[1]));
  }) : [h('p', { 'class': 'empty', style: 'padding:12px 10px' }, 'Nothing found. You can search sections, actions, and the channels, sources, pages, countries and events of the current period.')]);
  if (FOUND.length) { $('search-in').setAttribute('aria-activedescendant', 'so-' + FI); $('so-' + FI).scrollIntoView({ block: 'nearest' }); } else $('search-in').removeAttribute('aria-activedescendant');
}
function searchOpen() { if (REPORT || document.querySelector('dialog[open]')) return; timeClose(false); $('search-in').value = ''; FOUND = searchAll(''); FI = 0; $('search').showModal(); searchDraw(); $('search-in').focus(); }
function searchDo(i) { var x = FOUND[i]; if (!x) return; $('search').close(); x[2](); }
function keysOpen() { $('keys').showModal(); }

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
  ['search', 'keys'].forEach(function (id) { $(id).addEventListener('mousedown', function (e) { if (e.target === $(id)) $(id).close(); }); });
  document.addEventListener('keydown', onKey);
}
var rz = null;
window.addEventListener('resize', function () { if (rz) clearTimeout(rz); rz = setTimeout(function () { if (D && !gone && S.view === 'overview') render(); }, 150); });
chrome();
setCheck();
if (SHARE && !SKEY) gate('This share link is incomplete. Ask the person who sent it to you for the full link.');
else if (S.view !== 'manage' && !API) fail('The page did not receive the address of the data endpoint.'); else load();
})();
