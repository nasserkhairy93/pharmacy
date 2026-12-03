'use strict';
const API = '/api/v1';
const $ = s => document.querySelector(s);
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const f2 = n => (+n).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const iso = d => d.toISOString().slice(0, 10);
const TY = {purchase:'شراء', sale:'بيع', customer_return:'مرتجع عميل', supplier_return:'مرتجع لمورد', adjustment:'تسوية'};
const ROLES = {admin:'مدير', pharmacist:'صيدلي', cashier:'كاشير'};
let rv = 0; // bumped on every tab change so a slow screen cannot overwrite a newer one
let token = localStorage.getItem('pharmacy.token') || '', me = null, tab = 'dash';
const drugCache = {};

function toast(t, bad) {
  const e = $('#toast'); e.textContent = t; e.className = bad ? 'bad' : ''; e.style.display = 'block';
  clearTimeout(toast.t); toast.t = setTimeout(() => e.style.display = 'none', 3200);
}

async function api(path, opts = {}) {
  const h = {Authorization: 'Bearer ' + token};
  let body;
  if (opts.form) { body = new URLSearchParams(opts.form); }
  else if (opts.json) { body = JSON.stringify(opts.json); h['Content-Type'] = 'application/json'; }
  const r = await fetch(API + path, {method: opts.method || (body ? 'POST' : 'GET'), headers: h, body});
  if (r.status === 401 && path !== '/auth/login') { logout(); throw new Error('انتهت الجلسة، سجّل الدخول تاني'); }
  const data = r.status === 204 ? null : await r.json().catch(() => null);
  if (!r.ok) {
    let msg = data && data.detail;
    if (Array.isArray(msg)) msg = msg.map(x => x.loc.slice(1).join('.') + ': ' + x.msg).join(' | ');
    throw new Error(msg || 'حصل خطأ (' + r.status + ')');
  }
  return data;
}
const run = fn => async (...a) => { try { await fn(...a); } catch (e) { toast(e.message, true); } };

async function drugName(id) {
  if (!drugCache[id]) drugCache[id] = await api('/drugs/' + id);
  return drugCache[id];
}

/* ---------- auth ---------- */
function logout() { token = ''; me = null; localStorage.removeItem('pharmacy.token'); boot(); }
$('#logout').onclick = logout;
$('#loginForm').onsubmit = run(async e => {
  e.preventDefault();
  $('#loginErr').textContent = '';
  try {
    const r = await api('/auth/login', {form: {username: e.target.u.value, password: e.target.p.value}});
    token = r.access_token; localStorage.setItem('pharmacy.token', token);
    await boot();
  } catch (err) { $('#loginErr').textContent = err.message === 'Wrong username or password' ? 'اسم المستخدم أو كلمة المرور غلط' : err.message; }
});

const TABS = [['dash','الرئيسية','cashier'],['sell','بيع','cashier'],['buy','شراء من مورد','pharmacist'],
  ['ret','مرتجعات','cashier'],['stock','المخزون','cashier'],['alert','التنبيهات','cashier'],
  ['drugs','الأصناف','pharmacist'],['users','المستخدمين','admin']];
const RANK = {cashier: 1, pharmacist: 2, admin: 3};
const can = r => RANK[me.role] >= RANK[r];

async function boot() {
  if (!token) { $('#app').hidden = true; $('#login').hidden = false; return; }
  try { me = await api('/auth/me'); } catch (e) { token = ''; $('#login').hidden = false; $('#app').hidden = true; return; }
  $('#login').hidden = true; $('#app').hidden = false;
  $('#who').textContent = (me.full_name || me.username) + ' - ' + ROLES[me.role];
  render();
}
function render() {
  rv++;
  const tabs = TABS.filter(t => can(t[2]));
  if (!tabs.find(t => t[0] === tab)) tab = 'dash';
  $('#nav').innerHTML = tabs.map(t => `<button data-t="${t[0]}" class="${t[0] === tab ? 'on' : ''}">${t[1]}</button>`).join('');
  document.querySelectorAll('#nav button').forEach(b => b.onclick = () => { tab = b.dataset.t; render(); scrollTo(0, 0); });
  run(VIEWS[tab])();
}

/* ---------- drug picker ---------- */
function picker(box, onPick, ph, scanAdd) {
  box.classList.add('pk');
  box.insertAdjacentHTML('beforeend', `<input placeholder="${ph || 'ابحث بالاسم عربي أو إنجليزي أو المادة الفعالة'}" autocomplete="off"><ul hidden></ul>`);
  const inp = box.querySelector('input'), ul = box.querySelector('ul');
  box.insertAdjacentHTML('beforeend', '<button type="button" class="b s x scanbtn">📷 مسح باركود</button>');
  box.querySelector('.scanbtn').onclick = () => scanFlow(scanAdd || (d => { inp.value = d.name_en; onPick(d); return false; }));
  let seq = 0;
  inp.oninput = run(async () => {
    const q = inp.value.trim(), my = ++seq;
    if (!q) { ul.hidden = true; return; }
    const r = await api('/drugs?limit=25&q=' + encodeURIComponent(q));
    if (my !== seq) return;
    r.forEach(d => drugCache[d.id] = d);
    ul.innerHTML = r.map(d => `<li data-i="${d.id}"><b>${esc(d.name_en)}</b> <span class="muted">${esc(d.name_ar)}</span><small>${esc(d.active_ingredient)} • ${f2(d.price)} ج</small></li>`).join('') || '<li class="muted">مفيش نتائج</li>';
    ul.hidden = false;
    ul.querySelectorAll('li[data-i]').forEach(li => li.onclick = () => { const d = drugCache[li.dataset.i]; ul.hidden = true; inp.value = d.name_en; onPick(d); });
  });
  return inp;
}

/* ---------- barcode scanning ---------- */
/* onDrug(drug) returns true to keep scanning (sell screen), false to close after one scan. */
function scanFlow(onDrug) {
  openScanner(async (code, ui) => {
    let d = null;
    try { d = await api('/drugs/by-barcode/' + encodeURIComponent(code)); } catch (e) { if (!/No drug/.test(e.message)) throw e; }
    if (d) { drugCache[d.id] = d; const more = await onDrug(d); ui.say('✔ ' + d.name_en, false); if (!more) await closeScanner(); return; }
    if (!can('pharmacist')) return ui.say('باركود غير مسجل: ' + code + ' (الصيدلي يقدر يربطه بصنف)', true);
    ui.pause(); ui.say('باركود جديد ' + code + ': اختار الصنف اللي يتربط بيه', true);
    ui.extra.innerHTML = '<div class="pk-wrap"></div><button class="b s x" id="sccancel">تخطي</button>';
    const done = () => { ui.extra.innerHTML = ''; ui.resume(); };
    document.getElementById('sccancel').onclick = () => { done(); ui.say('وجّه الكاميرا على الباركود', false); };
    picker(ui.extra.querySelector('.pk-wrap'), run(async d2 => {
      const r = await api('/drugs/' + d2.id, {method: 'PATCH', json: {barcode: code}});
      drugCache[r.id] = r; done(); ui.say('اتربط: ' + r.name_en, false);
      const more = await onDrug(r); if (!more) await closeScanner();
    }), 'ابحث عن الصنف لربط الباركود');
  }, 'مسح باركود');
}

/* ---------- dashboard ---------- */
async function vDash() {
  const my = rv;
  const [al, sales] = await Promise.all([api('/alerts'), api('/sales?limit=10')]);
  let rep = null;
  if (can('pharmacist')) rep = await api('/reports/daily');
  if (my !== rv) return;
  $('#main').innerHTML = '<div class="cards">' +
    (rep ? `<div class="card gr">مبيعات اليوم<b>${f2(rep.revenue)}</b></div><div class="card gr">ربح اليوم<b>${f2(rep.profit)}</b></div><div class="card">فواتير اليوم<b>${rep.invoices}</b></div>` : '') +
    `<div class="card red">منتهي الصلاحية<b>${al.expired.length}</b></div><div class="card or">قربت تنتهي<b>${al.near_expiry.length}</b></div><div class="card or">نواقص<b>${al.low_stock.length}</b></div></div>` +
    `<div class="box"><h2>آخر الفواتير</h2><div class="tw"><table><tr><th>رقم</th><th>التاريخ</th><th>العميل</th><th>الصافي</th></tr>` +
    (sales.map(s => `<tr><td>${esc(s.ref)}</td><td class="num">${esc(s.created_at.slice(0, 16).replace('T', ' '))}</td><td>${esc(s.customer)}</td><td class="num">${f2(s.net_total)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">لا توجد فواتير بعد. ابدأ بتسجيل فاتورة شراء من مورد.</td></tr>') +
    '</table></div></div>';
}

/* ---------- sell ---------- */
let cart = [], cartMeta = {disc: 0, cust: ''}, selDrug = null;
async function vSell() {
  const gross = cart.reduce((a, l) => a + l.qty * l.price, 0), net = gross * (1 - cartMeta.disc / 100);
  $('#main').innerHTML = `<div class="box"><h2>فاتورة بيع جديدة</h2><div class="row"><div id="sp" style="grid-column:span 2"><label>الصنف</label></div>
    <div id="sunitw" style="display:none"><label>الوحدة</label><select id="su"><option value="b">علبة</option><option value="s">شريط</option></select></div>
    <div><label>الكمية</label><input id="sq" type="number" min="1" value="1"></div><div><label>السعر</label><input id="spr" type="number" step="0.01" min="0"></div>
    <div><button class="b" id="sadd">إضافة</button></div></div><div class="muted" id="sinfo"></div></div>
    <div class="box"><h2>الفاتورة</h2>` + (cart.length ? `<div class="tw"><table><tr><th>الصنف</th><th>الكمية</th><th>السعر</th><th>الإجمالي</th><th></th></tr>` +
    cart.map((l, i) => `<tr><td>${esc(l.name)}</td><td class="num">${l.qty}</td><td class="num">${f2(l.price)}</td><td class="num">${f2(l.qty * l.price)}</td><td><button class="b d x" data-r="${i}">حذف</button></td></tr>`).join('') + '</table></div>' +
    `<div class="row" style="margin-top:12px"><div><label>خصم %</label><input id="sd" type="number" min="0" max="100" value="${cartMeta.disc}"></div>
    <div><label>العميل (اختياري)</label><input id="sc" value="${esc(cartMeta.cust)}"></div>
    <div>الصافي: <b id="stot">${f2(net)} ج</b></div><div><button class="b" id="sdone">إتمام البيع</button></div></div>` : '<p class="muted">الفاتورة فاضية.</p>') + '</div><div id="receipt"></div>';
  const addScanned = d => {
    const k = d.strips_per_box > 1 ? d.strips_per_box : 1, pr = k > 1 ? Math.round(+d.price / k * 100) / 100 : +d.price;
    const l = cart.find(x => x.drug_id === d.id && x.price === pr);
    if (l) l.qty += k; else cart.push({drug_id: d.id, name: d.name_en + (k > 1 ? ' (الكمية بالشريط)' : ''), qty: k, price: pr});
    vSell(); return true;
  };
  picker($('#sp'), run(async d => {
    selDrug = d; $('#spr').value = d.price;
    const k = d.strips_per_box > 1 ? d.strips_per_box : 1;
    $('#sunitw').style.display = k > 1 ? '' : 'none'; $('#su').value = 'b';
    $('#su').onchange = () => { $('#spr').value = $('#su').value === 'b' ? d.price : Math.round(+d.price / k * 100) / 100; };
    const b = (await api(`/stock/drugs/${d.id}/batches`)).filter(x => x.qty_on_hand > 0).sort((a, b) => a.expiry < b.expiry ? -1 : 1);
    const ok = b.filter(x => x.expiry >= iso(new Date()));
    $('#sinfo').innerHTML = `الرصيد المتاح للبيع: <b>${ok.reduce((a, x) => a + x.qty_on_hand, 0)}</b> • أقرب صلاحية: ${ok[0] ? ok[0].expiry.slice(0, 7) : '-'} (البيع بنظام الأقدم صلاحية أولاً)`;
  }), null, addScanned);
  $('#sadd').onclick = () => {
    if (!selDrug) return toast('اختار صنف الأول', true);
    let qty = +$('#sq').value, price = +$('#spr').value, name = selDrug.name_en;
    if (!(qty > 0) || !(price >= 0)) return toast('الكمية أو السعر غلط', true);
    const k = selDrug.strips_per_box > 1 ? selDrug.strips_per_box : 1;
    if (k > 1 && $('#su').value === 'b') { qty *= k; price = Math.round(price / k * 100) / 100; }
    if (k > 1) name += ' (الكمية بالشريط)';
    cart.push({drug_id: selDrug.id, name, qty, price}); selDrug = null; vSell();
  };
  document.querySelectorAll('[data-r]').forEach(b => b.onclick = () => { cart.splice(+b.dataset.r, 1); vSell(); });
  if ($('#sd')) {
    $('#sd').oninput = e => { cartMeta.disc = Math.min(100, Math.max(0, +e.target.value || 0)); $('#stot').textContent = f2(gross * (1 - cartMeta.disc / 100)) + ' ج'; };
    $('#sc').oninput = e => cartMeta.cust = e.target.value;
    $('#sdone').onclick = run(async () => {
      const s = await api('/sales', {json: {lines: cart.map(l => ({drug_id: l.drug_id, qty: l.qty, unit_price: l.price})), discount_pct: String(cartMeta.disc), customer: cartMeta.cust}});
      cart = []; cartMeta = {disc: 0, cust: ''};
      await vSell(); toast('تم البيع ' + s.ref + ' - الصافي ' + f2(s.net_total) + ' ج');
      showReceipt(s);
    });
  }
}
async function showReceipt(s) {
  const names = {};
  for (const l of s.lines) names[l.drug_id] = (await drugName(l.drug_id)).name_en;
  const lines = {};
  s.lines.forEach(l => { const k = l.drug_id; lines[k] = lines[k] || {q: 0, p: l.unit_price}; lines[k].q += -l.qty; });
  $('#receipt').innerHTML = `<div class="box"><h2>فاتورة ${esc(s.ref)}</h2><table>` +
    Object.entries(lines).map(([id, l]) => `<tr><td>${esc(names[id])}</td><td class="num">${l.q}</td><td class="num">${f2(l.p)}</td><td class="num">${f2(l.q * l.p)}</td></tr>`).join('') +
    `</table><p>الإجمالي قبل الخصم: ${f2(s.gross_total)} • خصم ${s.discount_pct}% • <b>الصافي: ${f2(s.net_total)} ج</b></p><button class="b s noprint" onclick="print()">طباعة</button></div>`;
}

/* ---------- buy ---------- */
let plines = [], supp = {name: '', inv: '', date: iso(new Date())}, psel = null;
async function vBuy() {
  const total = plines.reduce((a, l) => a + l.qty * l.cost, 0);
  $('#main').innerHTML = `<div class="box"><h2>فاتورة شراء من مورد</h2><div class="row"><div><label>المورد</label><input id="pn" value="${esc(supp.name)}"></div>
    <div><label>رقم فاتورة المورد</label><input id="pi" value="${esc(supp.inv)}"></div><div><label>التاريخ</label><input id="pd" type="date" value="${supp.date}"></div></div>
    <div class="row"><div id="pp" style="grid-column:span 2"><label>الصنف</label></div><div><label>الكمية</label><input id="pq" type="number" min="1"></div>
    <div><label>رقم التشغيلة</label><input id="pb"></div><div><label>الصلاحية</label><input id="pe" type="month"></div>
    <div><label>سعر الشراء</label><input id="pc" type="number" step="0.01" min="0"></div><div><label>سعر البيع</label><input id="ps" type="number" step="0.01" min="0"></div>
    <div><button class="b" id="padd">إضافة</button></div></div></div>
    <div class="box"><h2>أصناف الفاتورة</h2>` + (plines.length ? `<div class="tw"><table><tr><th>الصنف</th><th>كمية</th><th>تشغيلة</th><th>صلاحية</th><th>شراء</th><th>بيع</th><th></th></tr>` +
    plines.map((l, i) => `<tr><td>${esc(l.name)}</td><td class="num">${l.qty}</td><td>${esc(l.batch_no)}</td><td class="num">${l.expiry}</td><td class="num">${f2(l.cost)}</td><td class="num">${l.sell_price == null ? '-' : f2(l.sell_price)}</td><td><button class="b d x" data-r="${i}">حذف</button></td></tr>`).join('') +
    `</table></div><p>إجمالي الفاتورة: <b>${f2(total)} ج</b></p><button class="b" id="pdone">حفظ الفاتورة وإضافة للمخزون</button>` : '<p class="muted">لسه مفيش أصناف.</p>') + '</div>';
  [['pn', 'name'], ['pi', 'inv'], ['pd', 'date']].forEach(([id, k]) => $('#' + id).oninput = e => supp[k] = e.target.value);
  picker($('#pp'), d => { psel = d; $('#ps').value = d.price || ''; });
  $('#padd').onclick = () => {
    if (!psel) return toast('اختار صنف', true);
    const qty = +$('#pq').value, cost = +$('#pc').value, exp = $('#pe').value, sp = $('#ps').value;
    if (!(qty > 0)) return toast('اكتب الكمية', true);
    if (!exp) return toast('اكتب تاريخ الصلاحية', true);
    if (!(cost > 0)) return toast('اكتب سعر الشراء', true);
    plines.push({drug_id: psel.id, name: psel.name_en, qty, batch_no: $('#pb').value.trim() || '-', expiry: exp, cost, sell_price: sp === '' ? null : +sp});
    psel = null; vBuy();
  };
  document.querySelectorAll('[data-r]').forEach(b => b.onclick = () => { plines.splice(+b.dataset.r, 1); vBuy(); });
  if ($('#pdone')) $('#pdone').onclick = run(async () => {
    if (!supp.name.trim()) return toast('اكتب اسم المورد', true);
    const p = await api('/purchases', {json: {supplier: supp.name, supplier_invoice_no: supp.inv, invoice_date: supp.date,
      lines: plines.map(l => ({drug_id: l.drug_id, qty: l.qty, batch_no: l.batch_no, expiry: l.expiry, cost: String(l.cost), sell_price: l.sell_price == null ? null : String(l.sell_price)}))}});
    plines = []; supp.inv = ''; toast('تم حفظ الفاتورة ' + p.ref); vBuy();
  });
}

/* ---------- returns ---------- */
async function vRet() {
  const my = rv;
  const sales = await api('/sales?limit=30');
  if (my !== rv) return;
  $('#main').innerHTML = `<div class="cols"><div class="box"><h2>مرتجع من عميل</h2><p class="muted">اختار الفاتورة:</p>
    <div class="tw"><table>` + sales.map(s => `<tr><td>${esc(s.ref)}</td><td class="num">${esc(s.created_at.slice(0, 10))}</td><td class="num">${f2(s.net_total)}</td><td><button class="b s x" data-s="${s.id}">فتح</button></td></tr>`).join('') +
    `</table></div><div id="sdet"></div></div>` + (can('pharmacist') ? `<div class="box"><h2>مرتجع لمورد (منتهي أو تالف)</h2><div id="sp"><label>الصنف</label></div><div id="bl"></div></div>` : '') + '</div>';
  document.querySelectorAll('[data-s]').forEach(b => b.onclick = run(async () => {
    const s = await api('/sales/' + b.dataset.s);
    const rets = {};
    $('#sdet').innerHTML = `<h2>${esc(s.ref)}</h2><table><tr><th>الصنف</th><th>تشغيلة</th><th>بيع</th><th>إرجاع</th></tr>` +
      (await Promise.all(s.lines.map(async l => `<tr><td>${esc((await drugName(l.drug_id)).name_en)}</td><td class="num">#${l.batch_id}</td><td class="num">${-l.qty}</td>
      <td><input type="number" min="1" max="${-l.qty}" value="1" style="width:70px" id="c${l.id}"> <button class="b s x" data-c="${l.id}">إرجاع</button></td></tr>`))).join('') + '</table><p class="muted">الكمية لا تزيد عن المباع ولا عن اللي اترجع قبل كده.</p>';
    document.querySelectorAll('[data-c]').forEach(x => x.onclick = run(async () => {
      await api('/returns/customer', {json: {sale_movement_id: +x.dataset.c, qty: +$('#c' + x.dataset.c).value}}); toast('تم المرتجع');
    }));
  }));
  if (can('pharmacist')) picker($('#sp'), run(async d => {
    const bs = (await api(`/stock/drugs/${d.id}/batches`)).filter(b => b.qty_on_hand > 0);
    $('#bl').innerHTML = '<table><tr><th>تشغيلة</th><th>صلاحية</th><th>رصيد</th><th>إرجاع</th></tr>' + bs.map(b => `<tr><td>${esc(b.batch_no)}</td><td class="num">${b.expiry.slice(0, 7)}</td><td class="num">${b.qty_on_hand}</td>
      <td><input type="number" min="1" max="${b.qty_on_hand}" value="${b.qty_on_hand}" style="width:70px" id="q${b.id}"> <button class="b s x" data-b="${b.id}">للمورد</button></td></tr>`).join('') + '</table>' +
      '<label>اسم المورد</label><input id="bsup">';
    document.querySelectorAll('[data-b]').forEach(x => x.onclick = run(async () => {
      await api('/returns/supplier', {json: {batch_id: +x.dataset.b, qty: +$('#q' + x.dataset.b).value, supplier: $('#bsup').value}}); toast('تم الإرجاع للمورد'); vRet();
    }));
  }));
}

/* ---------- stock ---------- */
let stockQ = '';
async function vStock() {
  $('#main').innerHTML = `<div class="box"><h2>المخزون (جرد)</h2><input id="qq" placeholder="بحث في المخزون" value="${esc(stockQ)}"><div id="st" class="tw" style="margin-top:10px"></div></div><div id="det"></div>`;
  let seq = 0;
  const load = run(async () => {
    const my = ++seq, rows = await api('/stock?limit=200&q=' + encodeURIComponent(stockQ));
    if (my !== seq) return;
    $('#st').innerHTML = '<table><tr><th>الصنف</th><th>الرصيد</th><th>أقرب صلاحية</th><th>قيمة (تكلفة)</th><th></th></tr>' + (rows.map(r => {
      const d = r.drug, near = r.next_expiry && r.next_expiry <= iso(new Date(Date.now() + 90 * 864e5));
      return `<tr><td><b>${esc(d.name_en)}</b><br><span class="muted">${esc(d.active_ingredient)}</span></td><td class="num">${r.qty}${r.low ? ' <span class="tag t-o">ناقص</span>' : ''}</td>
      <td class="num">${r.next_expiry ? r.next_expiry.slice(0, 7) : '-'}${near ? ' <span class="tag t-o">قريب</span>' : ''}</td><td class="num">${f2(r.cost_value)}</td><td><button class="b s x" data-v="${d.id}">تفاصيل</button></td></tr>`;
    }).join('') || '<tr><td colspan="5" class="muted">المخزون فاضي. سجّل فاتورة شراء.</td></tr>') + '</table>';
    document.querySelectorAll('[data-v]').forEach(b => b.onclick = run(() => detail(+b.dataset.v)));
  });
  $('#qq').oninput = e => { stockQ = e.target.value; load(); };
  load();
}
async function detail(id) {
  const [d, bs, ms] = await Promise.all([drugName(id), api(`/stock/drugs/${id}/batches`), api(`/stock/drugs/${id}/movements`)]);
  let bal = 0;
  $('#det').innerHTML = `<div class="box"><h2>${esc(d.name_en)}</h2><p class="muted">${esc(d.active_ingredient)} • ${esc(d.manufacturer)} • سعر البيع ${f2(d.price)}</p>
    <h2>التشغيلات</h2><div class="tw"><table><tr><th>تشغيلة</th><th>صلاحية</th><th>رصيد</th><th>سعر الشراء</th>${can('pharmacist') ? '<th>جرد (الكمية الفعلية)</th>' : ''}</tr>` +
    bs.map(b => `<tr><td>${esc(b.batch_no)}</td><td class="num">${b.expiry.slice(0, 7)}${b.expiry < iso(new Date()) ? ' <span class="tag t-r">منتهي</span>' : ''}</td><td class="num">${b.qty_on_hand}</td><td class="num">${f2(b.cost_price)}</td>` +
      (can('pharmacist') ? `<td><input type="number" min="0" value="${b.qty_on_hand}" style="width:70px" id="a${b.id}"> <button class="b s x" data-a="${b.id}">تسوية</button></td>` : '') + '</tr>').join('') + '</table></div>' +
    (can('pharmacist') ? '<label>سبب التسوية</label><input id="areason" placeholder="مثال: جرد فعلي">' : '') +
    `<h2 style="margin-top:14px">حركة الصنف</h2><div class="tw"><table><tr><th>التاريخ</th><th>النوع</th><th>رقم</th><th>الطرف</th><th>الكمية</th><th>الرصيد</th></tr>` +
    ms.map(m => { bal += m.qty; return `<tr><td class="num">${m.created_at.slice(0, 10)}</td><td>${TY[m.type]}</td><td>${esc(m.ref)}</td><td>${esc(m.party || m.note)}</td><td class="num ${m.qty > 0 ? 'in' : 'out'}">${m.qty > 0 ? '+' : ''}${m.qty}</td><td class="num">${bal}</td></tr>`; }).join('') + '</table></div></div>';
  document.querySelectorAll('[data-a]').forEach(b => b.onclick = run(async () => {
    await api('/stock/adjustments', {json: {batch_id: +b.dataset.a, new_qty: +$('#a' + b.dataset.a).value, reason: $('#areason').value.trim()}});
    toast('تمت التسوية'); await detail(id); vStockRefresh();
  }));
  $('#det').scrollIntoView({behavior: 'smooth'});
}
const vStockRefresh = () => { const q = $('#qq'); if (q) q.oninput({target: q}); };

/* ---------- alerts ---------- */
let expDays = 90;
async function vAlert() {
  const my = rv;
  const a = await api('/alerts?days=' + expDays);
  const names = {}; await Promise.all([...a.expired, ...a.near_expiry].map(async b => names[b.drug_id] = (await drugName(b.drug_id)).name_en));
  if (my !== rv) return;
  const rows = l => l.map(b => `<tr><td>${esc(names[b.drug_id])}</td><td>${esc(b.batch_no)}</td><td class="num">${b.expiry.slice(0, 7)}</td><td class="num">${b.qty_on_hand}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">لا يوجد</td></tr>';
  $('#main').innerHTML = `<div class="box"><h2><span class="tag t-r">منتهي الصلاحية (${a.expired.length})</span></h2><div class="tw"><table><tr><th>الصنف</th><th>تشغيلة</th><th>صلاحية</th><th>كمية</th></tr>${rows(a.expired)}</table></div></div>
    <div class="box"><h2><span class="tag t-o">قربت تنتهي (${a.near_expiry.length})</span> خلال <select id="ed" style="width:auto;display:inline">${[30, 60, 90, 180].map(d => `<option ${d === expDays ? 'selected' : ''}>${d}</option>`).join('')}</select> يوم</h2>
    <div class="tw"><table><tr><th>الصنف</th><th>تشغيلة</th><th>صلاحية</th><th>كمية</th></tr>${rows(a.near_expiry)}</table></div></div>
    <div class="box"><h2><span class="tag t-o">نواقص (${a.low_stock.length})</span></h2><div class="tw"><table><tr><th>الصنف</th><th>الرصيد</th><th>حد الطلب</th></tr>` +
    (a.low_stock.map(r => `<tr><td>${esc(r.drug.name_en)}</td><td class="num">${r.qty}</td><td class="num">${r.drug.min_stock}</td></tr>`).join('') || '<tr><td colspan="3" class="muted">لا يوجد</td></tr>') + '</table></div></div>';
  $('#ed').onchange = e => { expDays = +e.target.value; vAlert(); };
}

/* ---------- drugs ---------- */
async function vDrugs() {
  $('#main').innerHTML = `<div class="box"><h2>إضافة صنف جديد</h2><div class="row"><div><label>الاسم (إنجليزي)</label><input id="dn"></div><div><label>الاسم (عربي)</label><input id="da"></div>
    <div><label>المادة الفعالة</label><input id="di"></div><div><label>الشركة</label><input id="dm"></div><div><label>سعر البيع</label><input id="dp" type="number" step="0.01" min="0"></div>
    <div><label>حد الطلب</label><input id="dmin" type="number" min="0" value="5"></div><div><button class="b" id="dadd">إضافة</button></div></div></div>
    <div class="box"><h2>تعديل سعر أو حد الطلب</h2><div id="ep"></div><div id="edit"></div></div>`;
  $('#dadd').onclick = run(async () => {
    await api('/drugs', {json: {name_en: $('#dn').value, name_ar: $('#da').value, active_ingredient: $('#di').value, manufacturer: $('#dm').value, price: $('#dp').value || '0', min_stock: +$('#dmin').value}});
    toast('تمت الإضافة'); vDrugs();
  });
  picker($('#ep'), d => {
    $('#edit').innerHTML = `<div class="row" style="margin-top:10px"><div><label>سعر البيع</label><input id="xp" type="number" step="0.01" value="${d.price}"></div><div><label>حد الطلب</label><input id="xm" type="number" value="${d.min_stock}"></div><div><button class="b" id="xs">حفظ</button></div></div>`;
    $('#xs').onclick = run(async () => { const r = await api('/drugs/' + d.id, {method: 'PATCH', json: {price: $('#xp').value, min_stock: +$('#xm').value}}); drugCache[d.id] = r; toast('تم الحفظ'); });
  });
}

/* ---------- users ---------- */
async function vUsers() {
  const my = rv;
  const us = await api('/users');
  if (my !== rv) return;
  $('#main').innerHTML = `<div class="box"><h2>مستخدم جديد</h2><div class="row"><div><label>اسم المستخدم</label><input id="un"></div><div><label>الاسم</label><input id="uf"></div>
    <div><label>كلمة المرور (8 حروف على الأقل)</label><input id="up" type="password"></div><div><label>الصلاحية</label><select id="ur"><option value="cashier">كاشير</option><option value="pharmacist">صيدلي</option><option value="admin">مدير</option></select></div>
    <div><button class="b" id="uadd">إضافة</button></div></div></div><div class="box"><h2>المستخدمين</h2><table><tr><th>الاسم</th><th>المستخدم</th><th>الصلاحية</th></tr>` +
    us.map(u => `<tr><td>${esc(u.full_name)}</td><td>${esc(u.username)}</td><td>${ROLES[u.role]}</td></tr>`).join('') + '</table></div>';
  $('#uadd').onclick = run(async () => { await api('/users', {json: {username: $('#un').value, full_name: $('#uf').value, password: $('#up').value, role: $('#ur').value}}); toast('تمت الإضافة'); vUsers(); });
}

const VIEWS = {dash: vDash, sell: vSell, buy: vBuy, ret: vRet, stock: vStock, alert: vAlert, drugs: vDrugs, users: vUsers};
boot();
