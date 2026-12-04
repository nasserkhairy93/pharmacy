/* Pharmacy app: one page, no framework. Talks to /api/{action}. */
'use strict';

let CSRF = document.querySelector('meta[name=csrf-token]').content;
const S = { user: null, tab: 'home', cart: [], buy: { lines: [] }, settings: {}, unit: 'b' };

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const money = (cents) => (Number(cents || 0) / 100).toFixed(2);
const num = (v) => (v === null || v === undefined || v === '' ? '—' : String(v));

function toast(msg, kind) {
  const t = $('toast');
  t.textContent = msg;
  t.className = 'show' + (kind ? ' ' + kind : '');
  clearTimeout(t._tm);
  t._tm = setTimeout(() => { t.className = ''; }, 2600);
}

async function api(action, body) {
  const r = await fetch('/api/' + action, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
    body: JSON.stringify(body || {}),
  });
  const j = await r.json().catch(() => ({}));
  if (r.status === 419) { CSRF = ''; throw new Error('انتهت الجلسة، أعد تحميل الصفحة'); }
  if (!r.ok) { const e = new Error(j.error || ('HTTP ' + r.status)); e.status = r.status; throw e; }
  return j;
}

async function run(fn) {
  try { return await fn(); } catch (e) { toast(e.message, 'bad'); }
}

function modal(html) { $('mbox').innerHTML = html; $('modal').classList.add('open'); }
function closeModal() { $('modal').classList.remove('open'); }
$('modal').addEventListener('click', (e) => { if (e.target.id === 'modal') closeModal(); });

const ROLES = { admin: 'مدير', pharmacist: 'صيدلي', cashier: 'كاشير' };
const can = (perm) => {
  const r = S.user && S.user.role;
  const map = {
    sell: ['admin', 'pharmacist', 'cashier'], return_customer: ['admin', 'pharmacist', 'cashier'],
    return_supplier: ['admin', 'pharmacist'], purchase: ['admin', 'pharmacist'], drugs_edit: ['admin', 'pharmacist'],
    adjust: ['admin', 'pharmacist'], reports: ['admin', 'pharmacist'], users: ['admin'],
    costs: ['admin', 'pharmacist'], price_edit: ['admin', 'pharmacist'],
    customers_edit: ['admin', 'pharmacist'],
    suppliers_edit: ['admin', 'pharmacist'],
  };
  return (map[perm] || []).includes(r);
};
const isAdmin = () => !!(S.user && S.user.role === 'admin');
/* The admin's discount limit from the settings; an admin may go up to 100. */
const discountCap = () => (isAdmin() ? 100 : Number((S.settings || {}).max_discount_pct ?? 10));

/* ------------------------------------------------------------------ login */

function loginView() {
  $('app').innerHTML = `
  <div class="card login">
    <h1>💊 الصيدلية</h1>
    <div class="sub">نظام إدارة الصيدلية</div>
    <form id="loginForm">
      <label>اسم المستخدم</label><input name="u" autocomplete="username" required>
      <label>كلمة المرور</label><input name="p" type="password" autocomplete="current-password" required>
      <div class="err" id="loginErr"></div>
      <button class="b pri" style="width:100%;margin-top:8px">دخول</button>
    </form>
    <div id="firstRun" hidden></div>
  </div>`;
  // a brand new machine: the app made an admin password, and this is the only time it is shown
  api('first-run').then((r) => {
    const c = r && r.credentials;
    if (!c) return;
    const box = $('firstRun');
    if (!box) return;
    box.hidden = false;
    box.innerHTML = `<div class="card" style="margin-top:14px;background:#fdf8e6">
      <div style="font-weight:700;margin-bottom:6px">أول تشغيل: دي بيانات الدخول</div>
      <div>اسم المستخدم: <b>${esc(c.username)}</b></div>
      <div>كلمة المرور: <b dir="ltr" style="font-family:monospace">${esc(c.password)}</b></div>
      <div class="sub" style="margin-top:6px">اكتبها في الخانات فوق، وبعد ما تدخل غيّرها من "حسابي". مش هتظهر تاني.</div>
    </div>`;
  }).catch(() => {});
  $('loginForm').onsubmit = async (e) => {
    e.preventDefault();
    const f = e.target;
    try {
      const r = await api('login', { username: f.u.value, password: f.p.value });
      if (r.csrf) { CSRF = r.csrf; document.querySelector('meta[name=csrf-token]').content = r.csrf; }
      S.user = r.user; S.settings = r.settings || {};
      boot();
    } catch (err) {
      $('loginErr').textContent = err.message === 'Wrong username or password' ? 'اسم المستخدم أو كلمة المرور غلط' : err.message;
    }
  };
}

/* ------------------------------------------------------------------- shell */

const TABS = [
  ['home', 'الرئيسية', null],
  ['sell', 'بيع', 'sell'],
  ['buy', 'شراء من مورد', 'purchase'],
  ['returns', 'مرتجعات', 'return_customer'],
  ['stock', 'المخزون', null],
  ['count', 'الجرد', 'adjust'],
  ['destroy', 'الإتلاف', 'adjust'],
  ['alerts', 'التنبيهات', null],
  ['drugs', 'الأصناف', null],
  ['barcode', 'الباركود', 'drugs_edit'],
  ['customers', 'العملاء', null],
  ['suppliers', 'الموردين', 'purchase'],
  ['reports', 'التقارير', 'reports'],
  ['shift', 'الوردية', 'sell'],
  ['users', 'المستخدمين', 'users'],
  ['settings', 'الإعدادات', 'users'],
];

function shell() {
  const tabs = TABS.filter(([, , perm]) => !perm || can(perm));
  $('app').innerHTML = `
    <header class="top">
      <h1>💊 ${esc((S.settings || {}).pharmacy_name || 'الصيدلية')}</h1>
      <div class="row">
        <span class="who">${esc(S.user.full_name || S.user.username)} · ${ROLES[S.user.role] || S.user.role}</span>
        <button id="btnAcct">حسابي</button>
        <button id="btnOut">خروج</button>
      </div>
    </header>
    <nav class="tabs" id="tabs">${tabs.map(([k, l]) => `<button data-tab="${k}" class="${S.tab === k ? 'on' : ''}">${l}</button>`).join('')}</nav>
    <main id="main"></main>`;
  $('tabs').onclick = (e) => {
    const b = e.target.closest('button[data-tab]');
    if (b) {
      S.tab = b.dataset.tab;
      shell();
      api('settings').then((x) => { S.settings = x || S.settings; }).catch(() => {});
    }
  };
  $('btnOut').onclick = async () => { await fetch('/api/logout', { method: 'POST', headers: { 'X-CSRF-TOKEN': CSRF } }); S.user = null; loginView(); };
  $('btnAcct').onclick = accountDlg;
  renderTab();
}

function renderTab() {
  const map = { home: homeView, sell: sellView, buy: buyView, returns: returnsView, stock: stockView, count: countView, barcode: barcodeView, customers: customersView, suppliers: suppliersView, alerts: alertsView,
    drugs: drugsView, reports: reportsView, shift: shiftView, users: usersView, settings: settingsView, destroy: destroyView };
  (map[S.tab] || homeView)();
}

function accountDlg() {
  modal(`<h3 style="margin-top:0">حسابي</h3>
    <div class="muted">${esc(S.user.username)} · ${ROLES[S.user.role] || S.user.role}</div>
    <label>كلمة المرور الحالية</label><input id="cp0" type="password" autocomplete="current-password">
    <label>كلمة المرور الجديدة (8 أحرف على الأقل)</label><input id="cp1" type="password" autocomplete="new-password">
    <div class="row" style="margin-top:12px">
      <button class="b pri" id="cpGo">تغيير كلمة المرور</button>
      <button class="b" onclick="closeModal()">إغلاق</button>
    </div>`);
  $('cpGo').onclick = () => run(async () => {
    await api('change_password', { current: $('cp0').value, password: $('cp1').value });
    closeModal(); toast('تم تغيير كلمة المرور', 'ok');
  });
}

/* -------------------------------------------------------------------- home */

async function homeView() {
  const d = await run(() => api('dashboard'));
  if (!d) return;
  const t = d.today;
  const profitCard = d.can_see_cost
    ? `<div class="stat"><div class="k">ربح اليوم</div><div class="v ok">${money(t.profit)}</div></div>` : '';
  $('main').innerHTML = `
    <div class="grid cols-4" style="margin-bottom:12px">
      <div class="stat"><div class="k">مبيعات اليوم</div><div class="v">${money(t.revenue)}</div></div>
      ${profitCard}
      <div class="stat"><div class="k">فواتير اليوم</div><div class="v">${t.invoices}</div></div>
      <div class="stat"><div class="k">منتهي الصلاحية</div><div class="v ${d.counts.expired ? 'bad' : ''}">${d.counts.expired}</div></div>
      <div class="stat"><div class="k">قريب ينتهي</div><div class="v ${d.counts.near_expiry ? 'warn' : ''}">${d.counts.near_expiry}</div></div>
      <div class="stat"><div class="k">أصناف ناقصة</div><div class="v ${d.counts.low_stock ? 'warn' : ''}">${d.counts.low_stock}</div></div>
    </div>
    <div class="card">
      <h2>آخر الفواتير</h2>
      <table><thead><tr><th>رقم</th><th>الوقت</th><th>العميل</th><th class="num">الصافي</th><th></th></tr></thead><tbody>
        ${d.recent.map((s) => `<tr><td>${esc(s.ref)}</td><td>${esc((s.at || '').slice(11, 16))}</td><td>${esc(s.customer || '—')}</td>
          <td class="num">${money(s.net)}</td><td><button class="sm" onclick="openSale(${s.id})">تفاصيل</button></td></tr>`).join('')
        || `<tr><td colspan="5" class="muted">لا توجد فواتير بعد. ابدأ بتسجيل فاتورة شراء من مورد.</td></tr>`}
      </tbody></table>
    </div>
    <div class="card small muted">الكتالوج: ${d.drugs.toLocaleString('en-US')} صنف · تنبيه الصلاحية قبل ${d.settings.near_expiry_days} يوم</div>`;
}

/* -------------------------------------------------------------------- sell */

async function sellView() {
  S.cart = S.cart || [];
  S.saleCustomer = null;
  S.saleKey = null;
  S.patient = S.patient || { pregnant: false, allergies: '' };
  $('main').innerHTML = `
    <div class="pos">
      <div class="card">
        <h2>فاتورة بيع جديدة</h2>
        <label>الصنف (اسم عربي أو إنجليزي أو باركود)</label>
        <div class="inline">
          <div style="flex:1 1 240px"><input id="q" placeholder="ابحث بالاسم أو امسح الباركود" autocomplete="off"></div>
          <div style="flex:0 0 110px"><label>الوحدة</label>
            <select id="unit"><option value="b">علبة</option><option value="s">شريط</option></select></div>
          <div style="flex:0 0 auto"><button class="b" id="scanBtn" title="مسح باركود بالكاميرا">📷 مسح</button></div>
        </div>
        <div class="results" id="results" style="margin-top:8px"></div>
      </div>
      <div class="card">
        <div class="row"><h2 style="margin:0">الفاتورة</h2><span class="spacer"></span><span class="muted small" id="cartCount"></span></div>
        <div id="recent" class="row" style="gap:6px;flex-wrap:wrap;margin:4px 0 8px"></div>
        <div id="cart"></div>
        <label>العميل (اختياري)</label>
        <input id="cust" placeholder="اكتب اسم العميل أو تليفونه" autocomplete="off">
        <div id="custResults" class="results" style="margin-top:6px"></div>
        <div id="custPick" class="small" style="margin-top:6px"></div>
        <div class="row" style="margin-top:8px;gap:10px;align-items:flex-end">
          <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="checkbox" id="preg" style="width:auto"> مريضة حامل</label>
          <div style="flex:1 1 200px"><label>حساسية معروفة</label><input id="allergy" placeholder="مثال: بنسلين" autocomplete="off"></div>
        </div>
        <div id="rxwarn" style="margin-top:8px"></div>
        <div class="row" style="margin-top:8px;align-items:flex-end">
          <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="checkbox" id="credit" style="width:auto"> بيع بالآجل</label>
          <span class="spacer"></span>
          <div style="max-width:130px"><label>نقاط تُستخدم</label><input id="pts" type="number" min="0" value="0"></div>
        </div>
        <div class="inline" style="margin-top:8px">
          <div><label>خصم %${isAdmin() ? '' : ' (أقصى ' + discountCap() + '%)'}</label><input id="disc" type="number" min="0" max="${discountCap()}" step="0.5" value="0"></div>
          <div><button class="b ok" id="saveSale" style="width:100%">حفظ الفاتورة</button></div>
        </div>
        <div class="row" style="margin-top:8px">
          <button class="b" id="holdGo">تعليق الفاتورة</button>
          <button class="b" id="holdsGo">المعلّقة <span id="holdCount" class="chip"></span></button>
        </div>
        <div class="muted small" style="margin-top:8px">F2 بحث · Enter أول نتيجة · F4 تعليق · F9 حفظ الفاتورة · Esc تفريغ البحث</div>
        <div id="totals" style="margin-top:10px"></div>
      </div>
    </div>`;
  $('q').oninput = debounce(async () => {
    const q = $('q').value.trim();
    if (q.length < 1) { $('results').innerHTML = ''; return; }
    const r = await run(() => api('drugs', { q, limit: 12 }));
    if (!r) return;
    $('results').innerHTML = r.rows.length ? r.rows.map((d) => `
      <div class="r" onclick="addToCart(${d.id})">
        <b>${esc(d.name_en)}</b>
        <span class="muted small">${esc(d.name_ar)}</span>
        <span class="spacer"></span>
        ${Number(d.controlled) === 1 ? '<span class="chip bad">رقابة</span> ' : ''}
        ${d.qty !== null && d.qty !== undefined ? `<span class="chip ${d.qty > 0 ? '' : 'bad'}">متاح ${d.qty}</span> ` : ''}
        <span class="chip">${money(d.price)}</span>
      </div>`).join('') : `<div class="r muted">مفيش نتائج</div>`;
  }, 220);
  $('unit').value = S.unit;
  $('unit').onchange = () => { S.unit = $('unit').value; };
  $('scanBtn').onclick = () => scanFlow((d) => { addToCart(d.id); return true; });
  $('saveSale').onclick = saveSale;
  if ($('preg')) {
    $('preg').checked = !!S.patient.pregnant;
    $('preg').onchange = () => { S.patient.pregnant = $('preg').checked; checkInteractions(); };
  }
  if ($('allergy')) {
    $('allergy').value = S.patient.allergies || '';
    $('allergy').oninput = debounce(() => { S.patient.allergies = $('allergy').value.trim(); checkInteractions(); }, 300);
  }
  const showCust = () => {
    const c = S.saleCustomer;
    $('custPick').innerHTML = c
      ? `<span class="chip">${esc(c.name)}${c.phone ? ' · ' + esc(c.phone) : ''}</span>
         ${c.balance ? `<span class="chip bad">عليه ${money(c.balance)}</span>` : ''}
         ${c.points ? `<span class="chip">${c.points} نقطة</span>` : ''}
         ${c.credit_limit ? `<span class="muted small">حد الآجل ${money(c.credit_limit)}</span>` : '<span class="muted small">مفيش آجل</span>'}
         <button class="sm" onclick="pickCustomer(null)">تغيير</button>`
      : '<span class="muted small">مفيش عميل على الفاتورة (بيع نقدي).</span>';
  };
  window.showCust = showCust;
  window.pickCustomer = (c) => {
    S.saleCustomer = c;
    // the customer's own allergy and pregnancy come onto the invoice without retyping
    if (c) S.patient = { pregnant: !!c.pregnant, allergies: c.allergies || '' };
    if ($('allergy')) $('allergy').value = (S.patient && S.patient.allergies) || '';
    if ($('preg')) $('preg').checked = !!(S.patient && S.patient.pregnant);
    $('cust').value = c ? c.name : '';
    $('custResults').innerHTML = '';
    if (!c && $('credit')) $('credit').checked = false;
    showCust();
    renderCart();
    if (c) checkInteractions();
  };
  showCust();
  $('cust').oninput = debounce(async () => {
    const q = $('cust').value.trim();
    if (q.length < 2 || S.saleCustomer) { $('custResults').innerHTML = ''; return; }
    const r = await run(() => api('customers', { q, limit: 6 }));
    if (!r) return;
    $('custResults').innerHTML = r.rows.length ? r.rows.map((c) => `
      <div class="r" data-id="${c.id}"><b>${esc(c.name)}</b> <span class="muted small">${esc(c.phone)}</span>
        <span class="spacer"></span>${c.balance ? `<span class="chip bad">${money(c.balance)}</span>` : ''}
        <span class="muted small">${c.points} نقطة</span></div>`).join('')
      : '<div class="r muted">مفيش عميل بالاسم ده — تقدر تضيفه من تبويب العملاء</div>';
    Array.from(document.querySelectorAll('#custResults .r')).forEach((el) => {
      const c = r.rows.find((x) => x.id === Number(el.dataset.id));
      if (c) el.onclick = () => window.pickCustomer(c);
    });
  }, 220);
  $('credit').onchange = () => {
    if ($('credit').checked && !S.saleCustomer) { toast('الآجل محتاج عميل محدد', 'warn'); $('credit').checked = false; }
    renderCart();
  };
  $('pts').oninput = renderCart;
  $('holdGo').onclick = holdInvoice;
  $('holdsGo').onclick = holdsDlg;
  loadRecent();
  loadHoldCount();
  $('disc').oninput = () => {
    if (Number($('disc').value || 0) > discountCap()) toast('أقصى خصم مسموح ' + discountCap() + '%', 'warn');
    renderCart();
  };
  // the keyboard: a cashier works without the mouse
  document.onkeydown = (e) => {
    if (S.tab !== 'sell') return;
    // A scanner types wherever the cursor is. With nothing focused the code used to vanish: take it
    // into the search box instead, so the scan is never lost without a word.
    if (!e.ctrlKey && !e.altKey && !e.metaKey && e.key.length === 1 && document.activeElement === document.body
        && !document.getElementById('modal').classList.contains('open') && $('q')) {
      // focus only: the character that is already on its way lands in the box by itself
      $('q').focus();
      return;
    }
    if (e.key === 'F2') { e.preventDefault(); if ($('q')) $('q').focus(); }
    else if (e.key === 'F4') { e.preventDefault(); holdInvoice(); }
    else if (e.key === 'F9') { e.preventDefault(); saveSale(); }
    else if (e.key === 'Escape') { if ($('q')) { $('q').value = ''; $('results').innerHTML = ''; } }
    else if (e.key === 'Enter' && document.activeElement && document.activeElement.id === 'q') {
      e.preventDefault();
      const first = document.querySelector('#results .r');
      if (first) first.click();
    }
  };
  renderCart();
}

function debounce(fn, ms) { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; }

async function addToCart(drugId) {
  const d = await run(() => api('drug_get', { id: drugId }));
  if (!d) return;
  if (Number(d.controlled) === 1 && S.user.role === 'cashier') {
    toast('الصنف ده دواء خاضع للرقابة: بيتباع من الصيدلي بس', 'bad');
    return;
  }
  const spb = Number(d.strips_per_box) || 1;
  const byStrip = S.unit === 's' && spb > 1;
  const price = byStrip ? Math.round(d.price / spb) : d.price;
  const line = S.cart.find((l) => l.drug_id === d.id && l.price === price);
  if (line) line.qty++;
  else S.cart.push({ drug_id: d.id, name: d.name_en, name_ar: d.name_ar, qty: 1, price,
    spb, controlled: Number(d.controlled) === 1, unit: byStrip ? 'شريط' : (spb > 1 ? 'علبة' : '') });
  if (S.unit === 's' && spb <= 1) toast('الصنف ده بيتحسب علبة (مفيش شرائط مسجلة)', 'warn');
  $('q').value = ''; $('results').innerHTML = '';
  renderCart();
  $('q').focus();
}

/* Prescribing warnings for what is on the invoice right now: interactions, repeats, pregnancy, allergy. */
let RXSEQ = 0;
async function checkInteractions() {
  const box = $('rxwarn');
  if (!box) return;
  const ids = S.cart.map((l) => l.drug_id);
  if (!ids.length) { box.innerHTML = ''; return; }
  const seq = ++RXSEQ;
  let r = null;
  try {
    r = await api('interaction_check', { drug_ids: ids, allergies: (S.patient && S.patient.allergies) || '',
      pregnant: S.patient && S.patient.pregnant ? 1 : 0 });
  } catch (e) { return; }
  if (!r || seq !== RXSEQ || !$('rxwarn')) return;
  S.rxWarnings = r.warnings || [];
  if (!r.warnings.length) { box.innerHTML = '<div class="muted small">مفيش تنبيهات على الأصناف اللي في الفاتورة.</div>'; return; }
  const sev = { high: ['bad', 'خطر'], medium: ['warn', 'راجع'], low: ['', 'تنبيه'] };
  box.innerHTML = `<div class="small" style="font-weight:700">تنبيهات قبل الصرف (${r.warnings.length})</div>` + r.warnings.map((w) => {
    const pair = sev[w.severity] || ['', 'تنبيه'];
    return `<div style="border:1px solid var(--line);border-radius:8px;padding:6px;margin-top:6px">
      <span class="chip ${pair[0]}">${pair[1]}</span> <b>${esc(w.drugs.join(' + '))}</b>
      <div class="small" style="margin-top:4px">${esc(w.message)}</div></div>`;
  }).join('');
}

function cartQty(i, delta) {
  const l = S.cart[i];
  l.qty = Math.max(1, l.qty + delta);
  renderCart();
}
function cartSetQty(i, v) {
  const l = S.cart[i];
  if (!l) return;
  l.qty = Math.max(1, Math.floor(Number(v) || 1));
  renderCart();
}
function cartRemove(i) { S.cart.splice(i, 1); renderCart(); }
function cartPrice(i, v) { S.cart[i].price = Math.round(Number(v || 0) * 100); renderCart(); }

const POINT_VALUE_CENTS = 25;   // one point is worth 25 piasters, same as the server

function cartTotals() {
  const gross = S.cart.reduce((a, l) => a + l.price * l.qty, 0);
  const pct = Math.min(discountCap(), Math.max(0, Number($('disc') ? $('disc').value : 0) || 0));
  const net = Math.round(gross * (100 - pct) / 100);
  const points = S.saleCustomer ? Math.max(0, Math.floor(Number($('pts') ? $('pts').value : 0) || 0)) : 0;
  const pointsValue = Math.min(net, points * POINT_VALUE_CENTS);
  return { gross, pct, net, points, pointsValue, due: net - pointsValue };
}

async function loadRecent() {
  const box = $('recent');
  if (!box) return;
  const r = await run(() => api('recent_items', { limit: 10 }));
  if (!r) return;
  box.innerHTML = r.rows.length
    ? `<span class="muted small">آخر الأصناف:</span> ` + r.rows.map((d) =>
        `<button class="sm" onclick="addToCart(${d.id})" title="${esc(d.name_en)}">${esc(d.name_ar || d.name_en)}</button>`).join(' ')
    : '';
}

async function loadHoldCount() {
  const r = await run(() => api('holds'));
  if (!r) return;
  if ($('holdCount')) $('holdCount').textContent = r.rows.length ? String(r.rows.length) : '';
}

function holdInvoice() {
  if (!S.cart.length) return toast('الفاتورة فاضية', 'bad');
  modal(`<h3 style="margin-top:0">تعليق الفاتورة</h3>
    <div class="muted small">الفاتورة هتتحفظ زي ما هي وتقدر ترجّعها بعد ما تخدم العميل اللي بعده.</div>
    <label>اسم أو وصف (اختياري)</label><input id="holdName" placeholder="مثال: أبو محمد - روشتة">
    <div class="row" style="margin-top:12px">
      <button class="b pri" id="holdOk">علّقها</button>
      <button class="b" onclick="closeModal()">إلغاء</button>
    </div>`);
  $('holdOk').onclick = () => run(async () => {
    const r = await api('hold_save', {
      name: $('holdName').value.trim(),
      customer: $('customer') ? $('customer').value.trim() : '',
      lines: S.cart.map((l) => ({ drug_id: l.drug_id, qty: l.qty, price: money(l.price), name: l.name, name_ar: l.name_ar, spb: l.spb, unit: l.unit })),
    });
    closeModal();
    S.cart = [];
    if ($('disc')) $('disc').value = '0';
    if ($('customer')) $('customer').value = '';
    renderCart();
    toast('اتعلقت: ' + r.name, 'ok');
    loadHoldCount();
  });
}

async function holdsDlg() {
  const r = await run(() => api('holds'));
  if (!r) return;
  modal(`<h3 style="margin-top:0">فواتير معلّقة</h3>
    ${r.rows.length ? `<table><thead><tr><th>الاسم</th><th>الوقت</th><th class="num">الإجمالي</th><th></th></tr></thead><tbody>
      ${r.rows.map((h) => `<tr><td>${esc(h.name)}${h.customer ? `<br><small class="muted">${esc(h.customer)}</small>` : ''}</td>
        <td class="small">${esc((h.at || '').slice(11, 16))}</td><td class="num">${money(h.total)}</td>
        <td><button class="sm" onclick="takeHold(${h.id})">رجّعها</button> <button class="sm" onclick="dropHold(${h.id})">✕</button></td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">مفيش فواتير معلّقة.</div>'}
    <div class="row" style="margin-top:12px"><button class="b" onclick="closeModal()">إغلاق</button></div>`);
}

function takeHold(id) {
  run(async () => {
    if (S.cart.length && !confirm('في فاتورة شغالة، نستبدلها باللي هترجّعها؟')) return;
    const h = await api('hold_take', { id });
    S.cart = h.lines.map((l) => ({ drug_id: l.drug_id, qty: l.qty, price: l.price, name: l.name, name_ar: l.name_ar, spb: l.spb, unit: l.unit }));
    if ($('customer')) $('customer').value = h.customer || '';
    closeModal();
    renderCart();
    loadHoldCount();
    toast('رجعت: ' + h.name, 'ok');
  });
}

function dropHold(id) {
  run(async () => {
    await api('hold_delete', { id });
    closeModal();
    holdsDlg();
    loadHoldCount();
  });
}

function renderCart() {
  const box = $('cart');
  if (!box) return;
  if (!S.cart.length) { box.innerHTML = `<div class="muted" style="padding:12px 0">الفاتورة فاضية</div>`; $('totals').innerHTML = ''; $('cartCount').textContent = ''; return; }
  box.innerHTML = `<table class="cart"><thead><tr><th>الصنف</th><th>الكمية</th><th>السعر</th><th class="num">الإجمالي</th><th></th></tr></thead><tbody>
    ${S.cart.map((l, i) => `<tr>
      <td>${esc(l.name)}${l.name_ar ? `<br><small class="muted">${esc(l.name_ar)}</small>` : ''}${l.controlled ? ' <small class="chip bad">رقابة</small>' : ''}${l.unit ? `<br><small class="chip">${esc(l.unit)}${l.unit === 'علبة' && l.spb > 1 ? ' · ' + l.spb + ' شريط' : ''}</small>` : ''}</td>
      <td class="qty"><button class="sm" onclick="cartQty(${i},-1)">−</button>
        <input style="width:52px;padding:2px;text-align:center" type="number" min="1" step="1" value="${l.qty}" onchange="cartSetQty(${i},this.value)">
        <button class="sm" onclick="cartQty(${i},1)">+</button></td>
      <td>${can('price_edit')
        ? `<input style="width:90px;padding:4px" value="${money(l.price)}" onchange="cartPrice(${i},this.value)">`
        : `<span class="num">${money(l.price)}</span>`}</td>
      <td class="num">${money(l.price * l.qty)}</td>
      <td><button class="sm" onclick="cartRemove(${i})">✕</button></td></tr>`).join('')}
  </tbody></table>`;
  const t = cartTotals();
  $('totals').innerHTML = `
    <div class="totals"><span class="muted">الإجمالي قبل الخصم</span><span>${money(t.gross)}</span></div>
    <div class="totals"><span class="muted">خصم ${t.pct}%</span><span>−${money(t.gross - t.net)}</span></div>
    ${t.pointsValue ? `<div class="totals"><span class="muted">${t.points} نقطة</span><span>−${money(t.pointsValue)}</span></div>` : ''}
    <div class="totals grand"><span>الصافي</span><span>${money(t.due)}</span></div>
    ${$('credit') && $('credit').checked ? '<div class="totals"><span class="chip bad">آجل</span><span>' + money(t.due) + '</span></div>' : ''}
    ${$('credit') && $('credit').checked ? '' : `<div style="margin-top:8px">
      <div class="row" style="gap:6px">
        ${[['cash', 'كاش'], ['card', 'كارت'], ['mixed', 'ميكس']].map(([k, ar]) => `<button class="b ${(S.payMethod || 'cash') === k ? 'pri' : ''}" data-pay="${k}" style="flex:1">${ar}</button>`).join('')}
      </div>
      ${(S.payMethod || 'cash') === 'mixed' ? `<div class="row" style="margin-top:6px"><label style="margin:0">المبلغ على الكارت</label>
        <input id="cardAmt" inputmode="decimal" value="${S.cardAmount || money(t.due)}" style="max-width:110px">
        <span class="muted small">والباقي كاش ${money(Math.max(0, t.due - money(S.cardAmount || 0)))}</span></div>` : ''}
    </div>`}`;
  $('cartCount').textContent = S.cart.reduce((a, l) => a + l.qty, 0) + ' وحدة';
  document.querySelectorAll('#totals button[data-pay]').forEach((b) => {
    b.onclick = () => { S.payMethod = b.dataset.pay; if (b.dataset.pay === 'mixed' && !S.cardAmount) S.cardAmount = money(t.due); renderCart(); };
  });
  if ($('cardAmt')) $('cardAmt').oninput = (e) => { S.cardAmount = e.target.value; }
  if ($('rxwarn')) checkInteractions();
}

/* One key per checkout attempt: a second click carries the same key, so the server keeps one invoice. */
function saleRequestKey() {
  if (!S.saleKey) S.saleKey = 'sk' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  return S.saleKey;
}

async function saveSale() {
  if (S.savingSale) return;
  if (!S.cart.length) return toast('الفاتورة فاضية', 'bad');
  S.savingSale = true;
  const btn = $('saveSale');
  if (btn) { btn.disabled = true; btn.textContent = 'بيتحفظ...'; }
  const t = cartTotals();
  const sale = await run(() => api('sale_save', {
    request_key: saleRequestKey(),
    lines: S.cart.map((l) => ({ drug_id: l.drug_id, qty: l.qty, unit_price: money(l.price),
      unit: l.unit === 'علبة' ? 'b' : (l.unit === 'شريط' ? 's' : '') })),
    discount_pct: t.pct,
    customer_id: S.saleCustomer ? S.saleCustomer.id : 0,
    credit: !!($('credit') && $('credit').checked),
    pay_method: S.payMethod || 'cash',
    card_amount: S.payMethod === 'mixed' ? (S.cardAmount || 0) : 0,
    points_redeem: t.points,
    allergies: (S.patient && S.patient.allergies) || '',
    pregnant: S.patient && S.patient.pregnant ? 1 : 0,
  }));
  S.savingSale = false;
  if (btn) { btn.disabled = false; btn.textContent = 'حفظ الفاتورة'; }
  if (!sale) return;
  S.saleKey = null;
  S.cart = [];
  S.saleCustomer = null;
  if ($('pts')) $('pts').value = 0;
  if ($('credit')) $('credit').checked = false;
  S.payMethod = 'cash';
  S.cardAmount = '';
  if ($('cust')) $('cust').value = '';
  if (window.showCust) window.showCust();
  renderCart();
  toast('تم حفظ الفاتورة ' + sale.ref, 'ok');
  printSale(sale);
  openSale(sale.id);
}

/* The pharmacy's own head and foot on every printed slip, from the settings screen. */
const printHead = (big = true) => {
  const s = S.settings || {};
  const out = [`<div style="text-align:center;font-weight:700;font-size:${big ? 15 : 14}px">${esc(s.pharmacy_name || 'الصيدلية')}</div>`];
  if (s.pharmacy_address) out.push(`<div style="text-align:center;font-size:10px">${esc(s.pharmacy_address)}</div>`);
  if (s.pharmacy_phone) out.push(`<div style="text-align:center;font-size:10px;direction:ltr">${esc(s.pharmacy_phone)}</div>`);
  return out.join('');
};
const printFoot = () => {
  const f = (S.settings || {}).receipt_footer;
  return f ? `<div style="text-align:center;margin-top:6px">${esc(f)}</div>` : '';
};

/* Paper size follows what we print: a receipt, a label, or a report. */
function setPrintPage(size, margin) {
  let s = document.getElementById('pagecss');
  if (!s) { s = document.createElement('style'); s.id = 'pagecss'; document.head.appendChild(s); }
  s.textContent = `@page { size: ${size}; margin: ${margin}mm; }`;
}

/* Print the slip in #print on paper exactly the size of the slip, so the roll is not wasted. */
function doPrint(widthMm, heightMm) {
  const el = document.getElementById('print');
  if (widthMm) {
    const was = el.style.display;
    el.style.display = 'block';
    el.style.position = 'absolute';
    el.style.left = '-10000px';
    el.style.top = '0';
    const mm = heightMm ? Math.ceil(heightMm) : Math.ceil(el.getBoundingClientRect().height * 25.4 / 96) + 2;
    el.style.display = was;
    el.style.position = '';
    el.style.left = '';
    el.style.top = '';
    // No page margin: the slip is already the width of the paper, padding included.
    setPrintPage(`${widthMm}mm ${Math.max(30, mm)}mm`, 0);
  } else {
    setPrintPage('A4', 10);
  }
  setTimeout(() => window.print(), 80);
}

function printSale(sale) {
  const rows = sale.lines.map((l) => `<tr><td>${esc(l.name_en)}</td><td>${l.qty_sold}${l.unit ? ' ' + esc(l.unit) : ''}</td><td>${money(l.unit_price)}</td><td>${money(l.amount)}</td></tr>`).join('');
  $('print').innerHTML = `<div style="width:80mm;font-family:Tahoma;font-size:12px;padding:2mm">
    ${printHead()}
    <div style="text-align:center">${esc(sale.ref)} · ${esc(sale.at)}</div>
    <div style="text-align:center">${esc(sale.customer || '')}</div>
    <hr>
    <table style="width:100%;font-size:11px"><thead><tr><th>الصنف</th><th>كمية</th><th>سعر</th><th>إجمالي</th></tr></thead><tbody>${rows}</tbody></table>
    <hr>
    <div style="display:flex;justify-content:space-between"><span>قبل الخصم</span><span>${money(sale.gross)}</span></div>
    ${sale.discount_pct ? `<div style="display:flex;justify-content:space-between"><span>خصم ${sale.discount_pct}%</span><span>−${money(sale.gross - sale.net)}</span></div>` : ''}
    ${sale.points_cents ? `<div style="display:flex;justify-content:space-between"><span>نقاط مستخدمة</span><span>−${money(sale.points_cents)}</span></div>` : ''}
    <div style="display:flex;justify-content:space-between;font-weight:700;font-size:14px;margin-top:4px"><span>الإجمالي</span><span>${money(sale.net)}</span></div>
    ${sale.credit_cents ? `<div style="display:flex;justify-content:space-between;font-weight:700"><span>آجل (على الحساب)</span><span>${money(sale.credit_cents)}</span></div>` : ''}
    ${sale.pay && sale.pay.card > 0 ? `<div style="display:flex;justify-content:space-between"><span>كارت</span><span>${money(sale.pay.card)}</span></div>` : ''}
    ${sale.pay && sale.pay.card > 0 && sale.pay.cash > 0 ? `<div style="display:flex;justify-content:space-between"><span>كاش</span><span>${money(sale.pay.cash)}</span></div>` : ''}
    ${sale.pay && sale.pay.card > 0 ? '<div style="text-align:center;font-size:11px">مدفوع بالكارت</div>' : ''}
    ${printFoot()}
  </div>`;
  doPrint(80);
}

/* A tax invoice for the customers who need one: the buyer's number, then the paper. */
async function taxDlg(saleId) {
  const t = await run(() => api('tax_invoice', { id: saleId }));
  if (!t) return;
  const missing = !t.seller.tax_id;
  modal(`<h3 style="margin-top:0">فاتورة ضريبية · ${esc(t.ref)}</h3>
    <div class="muted small">الإجمالي ${money(t.net)} ج.م${t.vat_pct ? ` · الضريبة ${t.vat_pct}% = ${money(t.vat)} ج.م` : ' · معفاة من ضريبة القيمة المضافة'}.</div>
    ${missing ? '<div class="muted small" style="color:var(--bad)">الرقم الضريبي للصيدلية مش متسجل. ضيفه من الإعدادات قبل ما تسلم الفاتورة.</div>' : `<div class="muted small">الرقم الضريبي للصيدلية: <span dir="ltr">${esc(t.seller.tax_id)}</span></div>`}
    <label>الرقم الضريبي للعميل (لو شركة)</label>
    <input id="btx" maxlength="30" dir="ltr" value="${esc(t.buyer_tax_id || '')}" placeholder="سيبه فاضي لو عميل عادي">
    <div class="row" style="margin-top:12px"><button class="b pri" id="btxGo">حفظ وطباعة</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('btxGo').onclick = () => run(async () => {
    const r = await api('sale_tax_save', { sale_id: saleId, buyer_tax_id: $('btx').value.trim() });
    const full = await api('tax_invoice', { id: saleId });
    full.buyer_tax_id = r.buyer_tax_id;
    closeModal();
    printTaxInvoice(full);
  });
}

function printTaxInvoice(t) {
  const lines = t.lines.map((l, i) => `<tr><td>${i + 1}</td>
    <td>${esc(l.name_en)}${l.name_ar ? `<br><small>${esc(l.name_ar)}</small>` : ''}</td>
    <td class="num">${l.qty_sold}${l.unit ? ' ' + esc(l.unit) : ''}</td><td class="num">${money(l.unit_price)}</td>
    <td class="num">${money(l.amount)}</td></tr>`).join('');
  $('print').innerHTML = `<div style="width:190mm;font-family:Tahoma;font-size:12px">
    ${printHead()}
    ${t.seller.tax_id || t.seller.commercial_register ? `<div style="text-align:center;font-size:10px">${t.seller.tax_id ? 'الرقم الضريبي: <span dir="ltr">' + esc(t.seller.tax_id) + '</span>' : ''}${t.seller.tax_id && t.seller.commercial_register ? ' · ' : ''}${t.seller.commercial_register ? 'السجل التجاري: <span dir="ltr">' + esc(t.seller.commercial_register) + '</span>' : ''}</div>` : ''}
    <div style="text-align:center;font-size:16px;font-weight:700;margin:6px 0">فاتورة ضريبية</div>
    <table style="width:100%;font-size:12px;margin-bottom:6px"><tr>
      <td>رقم الفاتورة: <b>${esc(t.ref)}</b></td>
      <td>التاريخ: <b>${esc(String(t.at).slice(0, 10))}</b></td>
      <td>الوقت: <b>${esc(String(t.at).slice(11, 16))}</b></td></tr>
      <tr><td>العميل: <b>${esc(t.customer || 'عميل نقدي')}</b></td>
      <td colspan="2">الرقم الضريبي للعميل: <b dir="ltr">${esc(t.buyer_tax_id || '—')}</b></td></tr></table>
    <table style="width:100%;font-size:12px" border="1" cellspacing="0" cellpadding="4">
      <thead><tr><th>م</th><th>الصنف</th><th>الكمية</th><th>سعر الوحدة</th><th>الإجمالي</th></tr></thead>
      <tbody>${lines}</tbody></table>
    <table style="width:100%;font-size:12px;margin-top:6px">
      ${t.discount ? `<tr><td>الإجمالي قبل الخصم</td><td class="num">${money(t.gross)}</td></tr>
        <tr><td>الخصم</td><td class="num">−${money(t.discount)}</td></tr>` : ''}
      <tr><td>الوعاء الضريبي</td><td class="num">${money(t.subtotal)}</td></tr>
      <tr><td>${t.vat_pct ? 'ضريبة القيمة المضافة (' + t.vat_pct + '%)' : 'ضريبة القيمة المضافة'}</td>
        <td class="num">${t.vat_pct ? money(t.vat) : 'معفاة'}</td></tr>
      <tr><td style="font-weight:700;font-size:14px">الإجمالي المستحق</td>
        <td class="num" style="font-weight:700;font-size:14px">${money(t.net)} ج.م</td></tr></table>
    <div style="margin-top:8px;font-size:10px">الأسعار المعروضة هي ما دفعه العميل، والضريبة موضّحة كجزء منه.
      ${t.vat_pct ? '' : 'أصناف الأدوية معفاة من ضريبة القيمة المضافة.'}</div>
    ${(S.settings || {}).receipt_footer ? `<div style="text-align:center;margin-top:10px">${esc(S.settings.receipt_footer)}</div>` : ''}
  </div>`;
  doPrint();
}

function printReturn(r) {
  $('print').innerHTML = `<div style="width:80mm;font-family:Tahoma;font-size:12px;padding:2mm">
    ${printHead()}
    <div style="text-align:center;font-weight:700">مرتجع</div>
    <div style="text-align:center">${esc(r.ref)}</div>
    <div style="text-align:center">${esc(r.at)}</div>
    ${r.sale_ref ? `<div style="text-align:center">فاتورة: ${esc(r.sale_ref)}</div>` : ''}
    ${r.customer ? `<div style="text-align:center">${esc(r.customer)}</div>` : ''}
    <hr>
    <table style="width:100%;font-size:11px"><thead><tr><th>الصنف</th><th>كمية</th><th>سعر</th><th>إجمالي</th></tr></thead><tbody>
      <tr><td>${esc(r.name_en)}</td><td>${r.qty}</td><td>${money(r.unit_price)}</td><td>${money(r.total)}</td></tr>
    </tbody></table>
    <hr>
    <div style="display:flex;justify-content:space-between;font-weight:700;font-size:14px"><span>قيمة المرتجع</span><span>${money(r.total)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>طريقة الرد</span><span>${r.refund === 'credit' ? 'رصيد على الحساب' : 'نقدي'}</span></div>
    ${r.refund === 'credit' && r.balance !== null && r.balance !== undefined ? `<div style="display:flex;justify-content:space-between"><span>الباقي عليه بعد المرتجع</span><span>${money(r.balance)}</span></div>` : ''}
    <div style="text-align:center;margin-top:4px">الكمية رجعت للمخزون</div>
    ${printFoot()}
  </div>`;
  doPrint(80);
}

async function openSale(id) {
  const s = await run(() => api('sale_get', { id }));
  if (!s) return;
  modal(`<h3 style="margin-top:0">فاتورة ${esc(s.ref)}</h3>
    <div class="muted small"><span dir="ltr">${esc(s.at)}</span> · ${esc(s.cashier || '')} · ${esc(s.customer || 'بدون عميل')}</div>
    <table style="margin-top:8px"><thead><tr><th>الصنف</th><th>الصلاحية</th><th>الكمية</th><th class="num">السعر</th><th class="num">الإجمالي</th><th></th></tr></thead><tbody>
      ${s.lines.map((l) => `<tr><td>${esc(l.name_en)}</td><td>${esc(l.expiry || '')}</td><td>${l.qty_sold}${l.unit ? ' ' + esc(l.unit) : ''}</td>
        <td class="num">${money(l.unit_price)}</td><td class="num">${money(l.amount)}</td>
        <td>${can('return_customer') && (s.returnable[l.id] > 0) ? `<button class="sm" onclick="returnLine(${l.id},${s.returnable[l.id]},${s.customer_id && s.credit_cents > 0 ? 1 : 0})">مرتجع (${s.returnable[l.id]})</button>` : ''}
          <button class="sm" onclick="doseDlg(${s.id},${l.drug_id},'${esc(l.name_en).replace(/'/g, '')}')">إرشادات</button></td></tr>`).join('')}
    </tbody></table>
    <div class="row" style="margin-top:10px"><span class="spacer"></span><b>الصافي: ${money(s.net)}</b></div>
    <div style="margin-top:12px;border-top:1px solid var(--line);padding-top:10px">
      <div class="row"><b class="small">صورة الروشتة</b><span class="spacer"></span>
        <button class="b" id="rxUp">📷 ضيف صورة</button>
        <input type="file" id="rxFile" accept="image/*" capture="environment" style="display:none"></div>
      <div id="rxShot" style="margin-top:8px">${(s.prescriptions || []).length ? '' : '<div class="muted small">مفيش صورة على الفاتورة دي. تقدر تصور الروشتة بالموبايل أو تختار صورة من الجهاز.</div>'}</div>
    </div>
    <div style="margin-top:12px;border-top:1px solid var(--line);padding-top:10px">
      <div class="row"><b class="small">ملصقات الجرعة</b><span class="spacer"></span>
        ${(s.labels || []).length ? '<button class="b pri" id="dosePrint">طباعة الملصقات</button>' : ''}</div>
      <div id="doseBox" style="margin-top:8px">${(s.labels || []).length ? '' : '<div class="muted small">اضغط "إرشادات" جنب أي صنف، واكتب الجرعة، والملصق هيتطبع على العلبة.</div>'}</div>
    </div>
    <div class="row" style="margin-top:12px"><button class="b" onclick="printSale(${JSON.stringify(s).replace(/"/g, '&quot;')})">طباعة</button>
      <button class="b" onclick="taxDlg(${s.id})">فاتورة ضريبية</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إغلاق</button></div>`);
  $('mbox').classList.add('wide');
  const shots = s.prescriptions || [];
  if (shots.length) {
    $('rxShot').innerHTML = shots.map((x) => `<div style="display:inline-block;margin:4px 8px 4px 0;text-align:center;vertical-align:top">
      <img src="${esc(x.url)}" alt="روشتة" style="max-height:190px;max-width:230px;border:1px solid var(--line);border-radius:6px;cursor:pointer" onclick="printRx('${esc(x.url)}')">
      <div class="small muted">${esc((x.at || '').slice(0, 16))} · ${esc(x.by || '')}</div>
      <button class="sm" onclick="printRx('${esc(x.url)}')">طباعة</button>
      <button class="sm" onclick="deleteRx(${x.id},${s.id})">حذف</button></div>`).join('');
  }
  const labels = s.labels || [];
  if (labels.length) {
    $('doseBox').innerHTML = `<table><thead><tr><th>الصنف</th><th>الإرشادات</th><th></th></tr></thead><tbody>
      ${labels.map((l) => `<tr><td>${esc(l.name_en)}</td><td class="small">${esc(doseText(l))}</td>
        <td><button class="sm" onclick="doseDlg(${s.id},${l.drug_id},'${esc(l.name_en).replace(/'/g, '')}')">تعديل</button>
        <button class="sm" onclick="deleteDose(${l.id},${s.id})">حذف</button></td></tr>`).join('')}
    </tbody></table>`;
    $('dosePrint').onclick = () => printDoseLabels(labels, s);
  }
  $('rxUp').onclick = () => $('rxFile').click();
  $('rxFile').onchange = () => run(async () => {
    const f = $('rxFile').files[0];
    if (!f) return;
    await uploadRx(s.id, f);
    toast('اتحفظت صورة الروشتة', 'ok');
    openSale(s.id);
  });
}

/* 2026-12-04 -> 4 ديسمبر 2026, so the date cannot be read the wrong way round. */
function arDate(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
  if (!m) return iso || '';
  const months = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
  return Number(m[3]) + ' ' + months[Number(m[2]) - 1] + ' ' + m[1];
}

/* The Arabic line that goes on the box: "قرص · 3 مرات يومياً · بعد الأكل · لمدة 7 أيام". */
function doseText(l) {
  const times = Number(l.times) || 0;
  const when = times === 1 ? 'مرة يومياً' : times === 2 ? 'مرتين يومياً' : (times ? times + ' مرات يومياً' : '');
  const parts = [l.dose, when, l.timing].filter(Boolean);
  let out = parts.join(' · ');
  const d = Number(l.days) || 0;
  if (d === 1) out += ' · لمدة يوم';
  else if (d === 2) out += ' · لمدة يومين';
  else if (d >= 3 && d <= 10) out += ' · لمدة ' + d + ' أيام';
  else if (d > 10) out += ' · لمدة ' + d + ' يوم';
  if (l.note) out += ' · ' + l.note;
  return out || 'من غير إرشادات';
}

async function doseDlg(saleId, drugId, name) {
  const all = await api('dose_get', { sale_id: saleId });
  const cur = (all.rows || []).find((x) => Number(x.drug_id) === Number(drugId)) || { dose: '', times: 3, timing: 'بعد الأكل', days: 0, note: '' };
  // the units follow the drug's form: a syrup is measured in millilitres, a tablet in tablets
  const opts = await api('dose_units', { drug_id: drugId }).catch(() => null);
  const doses = (opts && opts.units && opts.units.length) ? opts.units : ['قرص', 'كبسولة', '5 مل', '10 مل'];
  const curDose = doses.includes(cur.dose) ? cur.dose : ((opts && opts.default) || doses[0]);
  const timings = ['بعد الأكل', 'قبل الأكل', 'مع الأكل', 'على الريق', 'قبل النوم'];
  modal(`<h3 style="margin-top:0">إرشادات ${esc(name)}</h3>
    <div class="muted small">دي اللي بتطبع على الملصق اللي بيلزق على العلبة، بالعربي${opts && opts.form ? ' · الشكل الدوائي: ' + esc(formAr(opts.form)) : ''}.</div>
    <label>الجرعة في المرة</label>
    <select id="dsDose">${doses.map((x) => `<option ${curDose === x ? 'selected' : ''}>${x}</option>`).join('')}</select>
    <label>عدد المرات في اليوم</label>
    <select id="dsTimes">${[1, 2, 3, 4].map((n) => `<option value="${n}" ${Number(cur.times) === n ? 'selected' : ''}>${n}</option>`).join('')}</select>
    <label>إمتى</label>
    <select id="dsWhen">${timings.map((x) => `<option ${cur.timing === x ? 'selected' : ''}>${x}</option>`).join('')}</select>
    <label>لمدة كام يوم (اكتب 0 لو مستمر)</label>
    <input id="dsDays" type="number" min="0" max="365" value="${Number(cur.days) || 0}">
    <label>ملاحظة (اختياري)</label>
    <input id="dsNote" maxlength="80" value="${esc(cur.note || '')}" placeholder="مثال: للالتهاب">
    <div class="row" style="margin-top:12px"><button class="b pri" id="dsGo">حفظ وطباعة</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('dsGo').onclick = () => run(async () => {
    const r = await api('dose_save', { sale_id: saleId, drug_id: drugId, dose: $('dsDose').value, times: $('dsTimes').value,
      timing: $('dsWhen').value, days: $('dsDays').value, note: $('dsNote').value });
    closeModal(); toast('اتحفظت الإرشادات', 'ok');
    openSale(saleId);
    const mine = (r.rows || []).filter((x) => Number(x.drug_id) === Number(drugId));
    if (mine.length) printDoseLabels(mine, r.sale || {});
  });
}

async function deleteDose(id, saleId) {
  if (!confirm('تحذف إرشادات الصنف ده؟')) return;
  await run(async () => {
    await api('dose_delete', { id });
    toast('اتحذفت', 'ok');
    openSale(saleId);
  });
}

/* One 50mm sticker per item, on the sticker printer. */
function printDoseLabels(labels, sale) {
  const shop = esc((S.settings || {}).pharmacy_name || 'الصيدلية');
  const patient = esc((sale && sale.customer) || '');
  const when = sale && sale.at ? arDate(String(sale.at).slice(0, 10)) : '';
  $('print').innerHTML = labels.map((l) => `<div style="width:50mm;height:30mm;overflow:hidden;box-sizing:border-box;font-family:Tahoma;padding:1.5mm;text-align:center;page-break-after:always">
    <div style="font-size:8px">${shop}</div>
    <div style="font-size:10px;font-weight:700;line-height:1.2">${esc(l.name_en)}</div>
    ${l.name_ar ? `<div style="font-size:9px">${esc(l.name_ar)}</div>` : ''}
    <div style="font-size:10px;font-weight:700;margin:1mm 0;line-height:1.3">${esc(doseText(l))}</div>
    <div style="font-size:8px">${patient}${patient && when ? ' · ' : ''}${when}</div>
  </div>`).join('');
  doPrint(50, 30);
}

/* The prescription photo goes up as a file, not as JSON. */
async function uploadRx(saleId, file) {
  const fd = new FormData();
  fd.append('sale_id', String(saleId));
  fd.append('photo', file);
  const r = await fetch('/api/prescription', { method: 'POST', headers: { 'X-CSRF-TOKEN': CSRF }, body: fd });
  let j = {};
  try { j = await r.json(); } catch (e) {}
  if (!r.ok) throw new Error(j.error || 'فشل رفع الصورة');
  return j;
}

async function deleteRx(id, saleId) {
  if (!confirm('تحذف صورة الروشتة من الفاتورة؟')) return;
  await run(async () => {
    await api('prescription_delete', { id });
    toast('اتحذفت', 'ok');
    openSale(saleId);
  });
}

/* The prescription on paper, one page, as big as it fits. */
function printRx(url) {
  $('print').innerHTML = `<div style="width:190mm;font-family:Tahoma">
    <div style="text-align:center;font-weight:700;font-size:14px">${esc((S.settings || {}).pharmacy_name || 'الصيدلية')} · صورة الروشتة</div>
    <img src="${esc(url)}" alt="روشتة" style="max-width:100%;display:block;margin:4mm auto"></div>`;
  const img = $('print').querySelector('img');
  const go = () => doPrint(0);
  if (!img || img.complete) setTimeout(go, 80);
  else img.onload = () => setTimeout(go, 80);
}

function returnLine(moveId, max, onAccount) {
  modal(`<h3 style="margin-top:0">مرتجع عميل</h3>
    <div class="muted small">المتاح للإرجاع: ${max}</div>
    <label>الكمية</label><input id="rtq" type="number" min="1" max="${max}" value="${max}">
    <label>المبلغ يرجع إزاي</label>
    <select id="rref">
      <option value="cash" ${onAccount ? '' : 'selected'}>نقدي للعميل</option>
      <option value="credit" ${onAccount ? 'selected' : ''}>رصيد يقلل اللي عليه${onAccount ? '' : ' (الفاتورة مش آجل)'}</option>
    </select>
    <div class="muted small" style="margin-top:6px">${onAccount
      ? 'الفاتورة دي كانت آجل، فالأصل إن المبلغ يتخصم من حساب العميل.'
      : 'الفاتورة دي اتدفعت كاش، فالمبلغ بيرجع للعميل نقدي.'}</div>
    <div class="row" style="margin-top:12px"><button class="b pri" id="rGo">تسجيل المرتجع</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('rGo').onclick = () => run(async () => {
    const r = await api('return_customer', { sale_movement_id: moveId, qty: Number($('rtq').value), refund: $('rref').value });
    closeModal(); toast('تم المرتجع ' + r.ref, 'ok'); printReturn(r); renderTab();
  });
}

/* --------------------------------------------------------------------- buy */

async function buyView() {
  S.buy = { lines: [] };
  $('main').innerHTML = `
    <div class="card">
      <h2>فاتورة شراء من مورد</h2>
      <div class="inline">
        <div><label>المورد</label><input id="sup" list="supList" placeholder="اسم المورد"><datalist id="supList"></datalist></div>
        <div><label>رقم فاتورة المورد</label><input id="invNo"></div>
        <div><label>التاريخ</label><input id="invDate" type="date"></div>
      </div>
      <label style="margin-top:12px">أضف صنف (ابحث بالاسم أو الباركود)</label>
      <div class="inline"><div style="flex:1 1 240px"><input id="bq" placeholder="بحث..." autocomplete="off"></div>
        <div style="flex:0 0 auto"><button class="b" id="bscan" title="مسح باركود بالكاميرا">📷 مسح</button></div></div>
      <div class="results" id="bres" style="margin-top:8px"></div>
      <div id="blines" style="margin-top:12px"></div>
      <div class="row" style="margin-top:12px">
        ${isAdmin() ? '<label style="display:flex;gap:6px;align-items:center;margin:0" title="للتشغيلات القديمة أو الجرد بأثر رجعي"><input type="checkbox" id="bOld" style="width:auto"> سماح بصلاحية قديمة (بأثر رجعي)</label>' : ''}
        <span class="spacer"></span><b id="btotal">0.00</b><button class="b pri" id="bsave">حفظ فاتورة الشراء</button></div>
    </div>
    <div class="card"><h2>آخر فواتير الشراء</h2><div id="plist" class="muted">...</div></div>`;
  $('invDate').value = new Date().toISOString().slice(0, 10);
  api('suppliers').then((r) => { $('supList').innerHTML = r.rows.map((s) => `<option value="${esc(s.name)}">`).join(''); }).catch(() => {});
  $('bq').oninput = debounce(async () => {
    const q = $('bq').value.trim();
    if (!q) { $('bres').innerHTML = ''; return; }
    const r = await run(() => api('drugs', { q, limit: 10 }));
    if (!r) return;
    $('bres').innerHTML = r.rows.map((d) => `<div class="r" onclick="addBuyLine(${d.id})"><b>${esc(d.name_en)}</b><span class="muted small">${esc(d.name_ar)}</span><span class="spacer"></span><span class="chip">${money(d.price)}</span></div>`).join('') || `<div class="r muted">مفيش نتائج</div>`;
  }, 220);
  $('bscan').onclick = () => scanFlow((d) => { addBuyLine(d.id); return true; });
  $('bsave').onclick = savePurchase;
  renderBuyLines();
  const p = await run(() => api('purchases', { limit: 10 }));
  if (p) $('plist').innerHTML = p.rows.length ? `<table><thead><tr><th>رقم</th><th>المورد</th><th>فاتورة المورد</th><th>التاريخ</th><th class="num">الإجمالي</th></tr></thead><tbody>
    ${p.rows.map((r) => `<tr><td>${esc(r.ref)}</td><td>${esc(r.supplier || '')}</td><td>${esc(r.supplier_invoice_no || '')}</td><td>${esc(r.invoice_date)}</td><td class="num">${money(r.total)}</td></tr>`).join('')}</tbody></table>` : 'لا توجد فواتير شراء بعد.';
}

async function addBuyLine(drugId) {
  const d = await run(() => api('drug_get', { id: drugId }));
  if (!d) return;
  S.buy.lines.push({ drug_id: d.id, name: d.name_en, qty: 1, batch_no: '-', expiry: '', cost: '', sell_price: money(d.price),
    spb: Number(d.strips_per_box) || 1 });
  $('bq').value = ''; $('bres').innerHTML = '';
  renderBuyLines();
}

/** A month before this one: the app refuses it, so the row says so before the save. */
function expiryPast(v) {
  const m = /^(\d{4})-(\d{2})/.exec(String(v || ''));
  if (!m) return false;
  const now = new Date();
  return Number(m[1]) * 100 + Number(m[2]) < now.getFullYear() * 100 + (now.getMonth() + 1);
}

function buyLineField(i, key, value) {
  S.buy.lines[i][key] = value;
  if (key === 'qty' || key === 'cost') renderBuyTotal();
  // the red "عدّت" belongs on the row the moment the month is typed, not after the save
  if (key === 'expiry') renderBuyLines();
}

function buyLineRemove(i) { S.buy.lines.splice(i, 1); renderBuyLines(); }

function renderBuyTotal() {
  const total = S.buy.lines.reduce((a, l) => a + (Number(l.cost) || 0) * 100 * (Number(l.qty) || 0), 0);
  const el = $('btotal');
  if (el) el.textContent = 'إجمالي التكلفة: ' + money(total);
}

function renderBuyLines() {
  const box = $('blines');
  if (!box) return;
  if (!S.buy.lines.length) { box.innerHTML = '<div class="muted">مفيش أصناف في الفاتورة</div>'; renderBuyTotal(); return; }
  box.innerHTML = `<table><thead><tr><th>الصنف</th><th>الكمية (شريط/وحدة)</th><th>رقم التشغيلة</th><th>الصلاحية (شهر/سنة)</th><th>سعر الشريط/الوحدة</th><th>سعر البيع</th><th></th></tr></thead><tbody>
    ${S.buy.lines.map((l, i) => `<tr>
      <td>${esc(l.name)}</td>
      <td><input style="width:80px;padding:4px" type="number" min="1" value="${l.qty}" onchange="buyLineField(${i},'qty',this.value)">
        ${l.spb > 1 ? `<div class="small muted">${Number(l.qty) || 0} شريط = ${((Number(l.qty) || 0) / l.spb).toFixed(2)} علبة</div>` : ''}</td>
      <td><input style="width:110px;padding:4px" value="${esc(l.batch_no)}" onchange="buyLineField(${i},'batch_no',this.value)"></td>
      <td><input style="width:110px;padding:4px${expiryPast(l.expiry) ? ';border-color:#b91c1c;background:#fff1f1' : ''}" placeholder="2027-06" value="${esc(l.expiry)}" onchange="buyLineField(${i},'expiry',this.value)">${expiryPast(l.expiry) ? '<div class="small" style="color:#b91c1c">عدّت</div>' : ''}</td>
      <td><input style="width:100px;padding:4px" type="number" step="0.01" value="${esc(l.cost)}" onchange="buyLineField(${i},'cost',this.value)"></td>
      <td><input style="width:100px;padding:4px" type="number" step="0.01" value="${esc(l.sell_price)}" onchange="buyLineField(${i},'sell_price',this.value)"></td>
      <td><button class="sm" onclick="buyLineRemove(${i})">✕</button></td></tr>`).join('')}
  </tbody></table>`;
  renderBuyTotal();
}

async function savePurchase() {
  const lines = S.buy.lines;
  if (!lines.length) return toast('أضف صنف واحد على الأقل', 'bad');
  for (const l of lines) {
    if (!l.expiry) return toast('الصلاحية مطلوبة للصنف ' + l.name, 'bad');
    if (!Number(l.cost)) return toast('سعر التكلفة مطلوب للصنف ' + l.name, 'bad');
  }
  const r = await run(() => api('purchase_save', {
    allow_expired: !!($('bOld') && $('bOld').checked),
    supplier: $('sup').value.trim(),
    supplier_invoice_no: $('invNo').value.trim(),
    invoice_date: $('invDate').value,
    lines: lines.map((l) => ({ drug_id: l.drug_id, qty: Number(l.qty), batch_no: l.batch_no, expiry: l.expiry, cost: l.cost, sell_price: l.sell_price || null })),
  }));
  if (!r) return;
  toast('تم حفظ فاتورة الشراء ' + r.ref, 'ok');
  buyView();
}

/* ----------------------------------------------------------------- returns */

async function returnsView() {
  $('main').innerHTML = `
    <div class="grid cols-2">
      <div class="card">
        <h2>مرتجع عميل</h2>
        <div class="muted small">ابحث برقم الفاتورة، وافتح الفاتورة لاختيار الصنف الراجع.</div>
        <label>رقم الفاتورة أو اسم العميل</label>
        <input id="rq" placeholder="S-0001" autocomplete="off">
        <div id="rres" style="margin-top:10px"></div>
      </div>
      <div class="card">
        <h2>مرتجع للمورد</h2>
        <div class="muted small">اختر الصنف ثم التشغيلة والكمية الراجعة للمورد.</div>
        <label>الصنف</label>
        <input id="sq" placeholder="بحث..." autocomplete="off">
        <div class="results" id="sres" style="margin-top:8px"></div>
        <div id="sbatches" style="margin-top:10px"></div>
      </div>
    </div>`;
  $('rq').oninput = debounce(async () => {
    const q = $('rq').value.trim();
    if (!q) { $('rres').innerHTML = ''; return; }
    const r = await run(() => api('sales', { q, limit: 12 }));
    if (!r) return;
    $('rres').innerHTML = r.rows.map((s) => `<div class="r" style="cursor:pointer" onclick="openSale(${s.id})">
      <b>${esc(s.ref)}</b><span class="muted small">${esc(s.at)}</span><span class="spacer"></span><span class="chip">${money(s.net)}</span></div>`).join('') || `<div class="muted">مفيش فواتير</div>`;
  }, 250);
  if (!can('return_supplier')) { $('sq').disabled = true; $('sres').innerHTML = '<div class="muted small">مش مسموح لدورك</div>'; return; }
  $('sq').oninput = debounce(async () => {
    const q = $('sq').value.trim();
    if (!q) { $('sres').innerHTML = ''; return; }
    const r = await run(() => api('drugs', { q, limit: 10 }));
    if (!r) return;
    $('sres').innerHTML = r.rows.map((d) => `<div class="r" onclick="supplierBatches(${d.id})"><b>${esc(d.name_en)}</b><span class="spacer"></span><span class="muted small">${esc(d.name_ar)}</span></div>`).join('') || `<div class="r muted">مفيش نتائج</div>`;
  }, 220);
}

async function supplierBatches(drugId) {
  const r = await run(() => api('batches', { drug_id: drugId }));
  if (!r) return;
  $('sbatches').innerHTML = `<table><thead><tr><th>التشغيلة</th><th>الصلاحية</th><th>المتاح</th><th></th></tr></thead><tbody>
    ${r.rows.map((b) => `<tr><td>${esc(b.batch_no)}</td><td>${esc(b.expiry)}${b.expired ? ' <span class="chip bad">منتهي</span>' : ''}</td><td>${b.qty_on_hand}</td>
      <td><button class="sm" onclick="supplierReturnDlg(${b.id},${b.qty_on_hand},'${esc(b.expiry)}')">إرجاع</button></td></tr>`).join('') || '<tr><td colspan="4" class="muted">مفيش تشغيلات</td></tr>'}
  </tbody></table>`;
}

function supplierReturnDlg(batchId, max, expiry) {
  modal(`<h3 style="margin-top:0">مرتجع للمورد</h3>
    <div class="muted small">الصلاحية ${esc(expiry)} · المتاح ${max}</div>
    <label>الكمية</label><input id="srq" type="number" min="1" max="${max}" value="${max}">
    <label>المورد (اختياري)</label><input id="srsup">
    <label>ملاحظة</label><input id="srnote">
    <div class="row" style="margin-top:12px"><button class="b pri" id="srGo">تسجيل</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('srGo').onclick = () => run(async () => {
    const r = await api('return_supplier', { batch_id: batchId, qty: Number($('srq').value), supplier: $('srsup').value.trim(), note: $('srnote').value.trim() });
    closeModal(); toast('تم المرتجع ' + r.ref, 'ok'); renderTab();
  });
}

/* ------------------------------------------------------------------- stock */

async function stockView() {
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">المخزون</h2><span class="spacer"></span><input id="stq" placeholder="بحث في المخزون" style="max-width:320px"></div>
      <div id="strows" style="margin-top:10px" class="muted">...</div>
    </div>
    <div class="card" id="detail" style="display:none"></div>`;
  const load = async () => {
    const r = await run(() => api('stock', { q: $('stq').value.trim(), limit: 200 }));
    if (!r) return;
    const withCost = !!(r.rows[0] && 'cost_value' in r.rows[0]);
    $('strows').innerHTML = r.rows.length ? `<table><thead><tr><th>الصنف</th><th class="num">الرصيد</th><th class="num">الحد الأدنى</th><th>أقرب صلاحية</th>${withCost ? '<th class="num">قيمة التكلفة</th>' : ''}<th></th></tr></thead><tbody>
      ${r.rows.map((x) => `<tr><td>${esc(x.drug.name_en)}<br><small class="muted">${esc(x.drug.name_ar)}</small></td>
        <td class="num">${x.qty}${x.low ? ' <span class="chip warn">ناقص</span>' : ''}</td>
        <td class="num">${can('drugs_edit') ? `<input class="msk" data-drug="${x.drug.id}" type="number" min="0" max="100000" value="${x.drug.min_stock}" style="max-width:80px">` : x.drug.min_stock}</td>
        <td>${esc(num(x.next_expiry))}${x.expired ? ' <span class="chip bad">منتهي</span>' : (x.expired_or_near ? ' <span class="chip warn">قريب منتهي</span>' : '')}</td>
        ${withCost ? `<td class="num">${money(x.cost_value)}</td>` : ''}
        <td><button class="sm" onclick="drugStock(${x.drug.id})">تفاصيل</button></td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">المخزون فاضي. سجّل فاتورة شراء.</div>';
    bindMinStock(load);
  };
  $('stq').oninput = debounce(load, 250);
  load();
}

async function drugStock(drugId) {
  const [b, m] = await Promise.all([run(() => api('batches', { drug_id: drugId })), run(() => api('movements', { drug_id: drugId }))]);
  if (!b || !m) return;
  const withCost = !!(b.rows[0] && 'cost_price' in b.rows[0]);
  $('detail').style.display = 'block';
  $('detail').innerHTML = `<h2>التشغيلات</h2>
    <table><thead><tr><th>التشغيلة</th><th>الصلاحية</th><th class="num">المتاح</th>${withCost ? '<th class="num">التكلفة</th>' : ''}<th></th></tr></thead><tbody>
    ${b.rows.map((x) => `<tr><td>${esc(x.batch_no)}</td><td>${esc(x.expiry)}${x.expired ? ' <span class="chip bad">منتهي</span>' : ''}</td>
      <td class="num">${x.qty_on_hand}</td>${withCost ? `<td class="num">${money(x.cost_price)}</td>` : ''}
      <td>${can('adjust') ? `<button class="sm" onclick="adjustDlg(${x.id},${x.qty_on_hand})">جرد</button>` : ''}</td></tr>`).join('') || `<tr><td colspan="${withCost ? 5 : 4}" class="muted">لا توجد تشغيلات</td></tr>`}
    </tbody></table>
    <h2 style="margin-top:14px">حركة الصنف</h2>
    <table><thead><tr><th>الوقت</th><th>النوع</th><th class="num">الكمية</th><th>المرجع</th><th>ملاحظة</th></tr></thead><tbody>
    ${m.rows.map((x) => `<tr><td>${esc(x.at)}</td><td>${typeName(x.type)}</td><td class="num">${x.qty}</td><td>${esc(x.ref)}</td><td>${esc(x.note)}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">لا توجد حركة</td></tr>'}
    </tbody></table>`;
}

const typeName = (t) => ({ purchase: 'شراء', sale: 'بيع', customer_return: 'مرتجع عميل', supplier_return: 'مرتجع مورد', adjustment: 'تسوية جرد', destroy: 'إتلاف' }[t] || t);

const FORM_AR = { tab: 'أقراص', cap: 'كبسول', syrup: 'شراب', susp: 'معلق', inj: 'حقن', amp: 'أمبول', vial: 'فيال',
  supp: 'لبوس', cream: 'كريم', oint: 'مرهم', gel: 'جل', drops: 'قطرة', spray: 'سبراي', sachet: 'أكياس', lotion: 'لوشن',
  sol: 'محلول', shampoo: 'شامبو', mouthwash: 'غسول فم', powder: 'بودرة', inhaler: 'بخاخة', patch: 'لاصقة', soap: 'صابون' };
const formAr = (k) => FORM_AR[k] || k || '';

/* The form, pack and strength read from the item name, when the shop has filled them in. */
function drugMeta(d) {
  const bits = [];
  if (d.form) bits.push(formAr(d.form));
  if (d.pack_size) bits.push(`${d.pack_size} ${d.pack_unit || ''}`.trim());
  if (d.strength) bits.push(d.strength);
  return bits.length ? `<br><small class="muted">${bits.map(esc).join(' · ')}</small>` : '';
}

/* The lowest shelf level, set from the row itself. Below it the item shows up as short. */
function bindMinStock(after) {
  document.querySelectorAll('.msk').forEach((el) => {
    el.onchange = () => run(async () => {
      const r = await api('min_stock_save', { drug_id: Number(el.dataset.drug), min_stock: Number(el.value) });
      toast(r.old === r.min_stock ? 'الحد الأدنى زي ما هو' : 'الحد الأدنى بقى ' + r.min_stock, 'ok');
      if (after) after();
    });
  });
}

function adjustDlg(batchId, current) {
  modal(`<h3 style="margin-top:0">تسوية جرد</h3>
    <div class="muted small">الرصيد الحالي: ${current}</div>
    <label>الرصيد الفعلي بعد الجرد</label><input id="aq" type="number" min="0" value="${current}">
    <label>السبب (مطلوب)</label><input id="ar">
    <div class="row" style="margin-top:12px"><button class="b pri" id="aGo">حفظ التسوية</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('aGo').onclick = () => run(async () => {
    const r = await api('adjust', { batch_id: batchId, new_qty: Number($('aq').value), reason: $('ar').value.trim() });
    closeModal(); toast(r.changed ? 'تم تسجيل التسوية' : 'لا يوجد فرق', 'ok'); renderTab();
  });
}

/* ------------------------------------------------------------------ alerts */

async function alertsView() {
  await renderAlerts();
  const ord = await run(() => api('reorder'));
  if (ord) {
    $('main').insertAdjacentHTML('beforeend', reorderCard(ord.rows, ord));
    const btn = $('ordPrint');
    if (btn) btn.onclick = () => printReorder(pickedOrder(), ord);
    bindMinStock(alertsView);
  }
}

function printReorder(rows, meta) {
  const groups = {};
  rows.forEach((x) => { const k = x.supplier || 'من غير مورد محدد'; (groups[k] = groups[k] || []).push(x); });
  const withCost = rows.length > 0 && 'cost' in rows[0];
  const total = rows.reduce((n, x) => n + (x.est_cost || 0), 0);
  const block = (name, list) => `<h3 style="margin:10px 0 4px">المورد: ${esc(name)}</h3>
    <table style="width:100%;font-size:12px" border="1" cellspacing="0" cellpadding="4">
      <thead><tr><th>م</th><th>الصنف</th><th>الكمية</th>${withCost ? '<th>سعر التكلفة (تقديري)</th><th>الإجمالي</th>' : ''}</tr></thead><tbody>
      ${list.map((x, i) => `<tr><td>${i + 1}</td><td>${esc(x.name_en)}${x.name_ar ? `<br><small>${esc(x.name_ar)}</small>` : ''}</td>
        <td>${x.suggest}</td>${withCost ? `<td>${money(x.cost || 0)}</td><td>${money(x.est_cost || 0)}</td>` : ''}</tr>`).join('')}
    </tbody></table>`;
  $('print').innerHTML = `<div style="width:190mm;font-family:Tahoma;font-size:12px">
    ${printHead()}
    <div style="text-align:center;font-size:16px;font-weight:700;margin:6px 0">طلب شراء</div>
    <div style="text-align:center">${esc(arDate(new Date().toISOString().slice(0, 10)))} · ${rows.length} صنف</div>
    ${Object.entries(groups).map(([name, list]) => block(name, list)).join('')}
    ${withCost ? `<div style="margin-top:8px;text-align:left;font-weight:700">إجمالي تقديري: ${money(total)} ج.م</div>` : ''}
    <div style="margin-top:6px;font-size:11px">الكميات مقترحة من مبيعات آخر ${(meta && meta.window_days) || 30} يوم على أساس تغطية ${(meta && meta.cover_days) || 14} يوم.
      ${withCost ? 'سعر التكلفة من آخر فاتورة شراء، والرقم تقديري لحد ما تيجي الفاتورة الفعلية.' : ''}</div>
    <table style="width:100%;font-size:12px;margin-top:22px"><tr>
      <td style="text-align:center;padding-top:16px">توقيع الصيدلي<br><br>_______________</td>
      <td style="text-align:center;padding-top:16px">استلم المورد<br><br>_______________</td></tr></table>
  </div>`;
  doPrint();
}

/* Only the rows still ticked go on the paper, so a big suggestion can be ordered in pieces. */
function pickedOrder() {
  return Array.from(document.querySelectorAll('.ordc')).filter((x) => x.checked).map((x) => JSON.parse(x.dataset.row));
}

/* ---------------------------------------------------------------- barcodes */

let BC = { drug: null, csv: '' };

async function barcodeView() {
  BC = { drug: null, csv: '' };
  $('main').innerHTML = `
    <div class="card">
      <h2>تسجيل باركود</h2>
      <div class="muted small">امسح الباركود في الخانة الأولى (القارئ بيكتب ويدوس Enter لوحده)، وبعدين اختار الصنف من الخانة التانية، واضغط حفظ.</div>
      <div class="inline" style="margin-top:10px">
        <div style="flex:1 1 220px"><label>الباركود</label><input id="bcCode" placeholder="امسح أو اكتب الباركود" autocomplete="off"></div>
        <div style="flex:2 1 320px"><label>الصنف</label><input id="bcName" placeholder="اكتب اسم الصنف" autocomplete="off"></div>
      </div>
      <div id="bcFound" class="small" style="margin-top:8px"></div>
      <div id="bcResults" class="results" style="margin-top:8px"></div>
      <div id="bcPick" style="margin-top:8px"></div>
      <div class="row" style="margin-top:10px">
        <button class="b pri" id="bcSave">حفظ الباركود على الصنف</button>
        <button class="b" id="bcInternal">باركود داخلي للصنف</button>
        <button class="b" id="bcPrint">طباعة ليبل</button>
      </div>
      <div id="bcLabel" style="margin-top:12px"></div>
    </div>
    <div class="card">
      <h2>استيراد باركود من ملف الموزع</h2>
      <div class="muted small">ملف CSV، كل سطر: الباركود، وبعده اسم الصنف أو رقمه. هنعرضلك اللي هيتطابق قبل أي حفظ.</div>
      <input id="bcFile" type="file" accept=".csv,text/csv" style="margin-top:8px">
      <div class="row" style="margin-top:8px"><button class="b" id="bcPrev">معاينة</button>
        <button class="b pri" id="bcCommit" style="display:none">احفظ المطابق</button></div>
      <div id="bcImport" style="margin-top:10px"></div>
    </div>`;

  const showPick = () => {
    $('bcPick').innerHTML = BC.drug
      ? `<span class="chip">الصنف: ${esc(BC.drug.name_en)}</span>`
      : '<span class="muted small">لسه مختارتش صنف.</span>';
  };
  showPick();

  const look = async () => {
    const code = $('bcCode').value.trim();
    if (!code) { $('bcFound').innerHTML = ''; return; }
    const r = await run(() => api('barcode_lookup', { code }));
    if (!r) return;
    $('bcFound').innerHTML = r.found
      ? `<span class="chip bad">الباركود ده متسجل على: ${esc(r.drug.name_en)}</span>`
      : `<span class="chip ok">الباركود متاح — اختار الصنف وحفظ</span>`;
  };
  $('bcCode').onkeydown = (e) => { if (e.key === 'Enter') { e.preventDefault(); look(); } };
  $('bcCode').onblur = look;

  $('bcName').oninput = debounce(async () => {
    const q = $('bcName').value.trim();
    if (q.length < 2) { $('bcResults').innerHTML = ''; return; }
    const r = await run(() => api('drugs', { q, limit: 8 }));
    if (!r) return;
    $('bcResults').innerHTML = r.rows.length ? r.rows.map((d) => `
      <div class="r" data-id="${d.id}" data-name="${esc(d.name_en)}">
        <b>${esc(d.name_en)}</b> <span class="muted small">${esc(d.name_ar)}</span>
        <span class="spacer"></span><span class="chip">${money(d.price)}</span>
        <span class="muted small">${d.barcode ? esc(d.barcode) : 'مفيش باركود'}</span>
      </div>`).join('') : '<div class="r muted">مفيش نتائج</div>';
    Array.from(document.querySelectorAll('#bcResults .r')).forEach((el) => {
      el.onclick = () => {
        BC.drug = { id: Number(el.dataset.id), name_en: el.dataset.name };
        $('bcName').value = BC.drug.name_en;
        $('bcResults').innerHTML = '';
        showPick();
      };
    });
  }, 220);

  $('bcSave').onclick = () => run(async () => {
    if (!BC.drug) return toast('اختار الصنف الأول', 'warn');
    const code = $('bcCode').value.trim();
    if (!code) return toast('امسح أو اكتب الباركود', 'warn');
    const r = await api('barcode_save', { drug_id: BC.drug.id, code });
    toast('اتحفظ الباركود ' + r.code, 'ok');
    $('bcCode').value = '';
    $('bcFound').innerHTML = '';
    look();
  });

  $('bcInternal').onclick = () => run(async () => {
    if (!BC.drug) return toast('اختار الصنف الأول', 'warn');
    const r = await api('barcode_internal', { drug_id: BC.drug.id });
    $('bcCode').value = r.code;
    toast(r.already ? 'الصنف عنده باركود بالفعل: ' + r.code : 'اتعمل باركود داخلي: ' + r.code, 'ok');
  });

  $('bcPrint').onclick = () => run(async () => {
    if (!BC.drug) return toast('اختار الصنف الأول', 'warn');
    const l = await api('barcode_label', { id: BC.drug.id });
    printLabel(l);
  });

  $('bcFile').onchange = (e) => {
    const f = e.target.files && e.target.files[0];
    if (!f) return;
    const rd = new FileReader();
    rd.onload = () => { BC.csv = String(rd.result || ''); toast('اتقري الملف، دوس معاينة', 'ok'); };
    rd.readAsText(f);
  };

  const preview = async () => {
    if (!BC.csv) return toast('اختار ملف CSV الأول', 'warn');
    const r = await run(() => api('barcode_import_preview', { csv: BC.csv }));
    if (!r) return;
    const names = { ready: 'هيتحفظ', unmatched: 'مش لاقي الصنف', conflict: 'باركود متعارض', duplicate: 'مكرر في الملف' };
    $('bcImport').innerHTML = `<div class="row"><span class="chip">${r.rows} سطر</span>
        <span class="chip ok">هيتحفظ ${r.ready}</span><span class="chip bad">مش لاقي ${r.unmatched}</span>
        <span class="chip warn">متعارض ${r.conflicts}</span></div>
      ${r.sample.length ? `<table style="margin-top:8px"><thead><tr><th>الباركود</th><th>الصنف في الملف</th><th>الصنف عندنا</th><th>الحالة</th></tr></thead><tbody>
        ${r.sample.map((x) => `<tr><td>${esc(x.code)}</td><td class="small">${esc(x.name)}</td>
          <td class="small">${esc(x.drug || '—')}</td><td class="small">${names[x.status] || x.status}</td></tr>`).join('')}
      </tbody></table>` : ''}`;
    $('bcCommit').style.display = r.ready ? 'inline-block' : 'none';
  };
  $('bcPrev').onclick = preview;
  $('bcCommit').onclick = () => run(async () => {
    const r = await api('barcode_import_commit', { csv: BC.csv });
    toast(`اتحفظ ${r.updated} باركود، واتخطى ${r.skipped}`, 'ok');
    preview();
  });
}

/* The label itself: 50mm wide, the price big, the bars drawn from the barcode. */
function labelHtml(l) {
  return `<div style="width:50mm;font-family:Tahoma;padding:1.5mm;text-align:center">
    <div style="font-size:9px;font-weight:700;line-height:1.15">${esc(l.name_en)}</div>
    ${l.name_ar ? `<div style="font-size:9px">${esc(l.name_ar)}</div>` : ''}
    <div style="font-size:17px;font-weight:700;margin:1mm 0">${money(l.price)} ج.م</div>
    <div style="width:100%">${l.svg.replace('<svg', '<svg style="width:100%;height:11mm"')}</div>
    <div style="font-size:9px;letter-spacing:1px">${esc(l.code)}</div>
  </div>`;
}

function printLabel(l) {
  $('print').innerHTML = labelHtml(l);
  const box = $('bcLabel');
  if (box) box.innerHTML = `<div class="muted small">شكل الليبل قبل الطباعة (50 مم):</div>
    <div style="display:inline-block;border:1px dashed #bbb;padding:4px;background:#fff;margin-top:6px">${labelHtml(l)}</div>`;
  doPrint(50);
}

/* --------------------------------------------------------------- suppliers */

async function suppliersView() {
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">الموردين</h2><span class="spacer"></span>
        <input id="sq" placeholder="بحث بالاسم أو التليفون" style="max-width:260px">
        ${can('suppliers_edit') ? '<button class="b pri" onclick="supplierForm()">+ مورد جديد</button>' : ''}</div>
      <div class="muted small" style="margin-top:6px">الرصيد = فواتير الشراء ناقص اللي اتدفع والمرتجعات. أي دفعة سطر جديد في الدفتر، مش تعديل على فاتورة قديمة.</div>
      <div id="srows" style="margin-top:10px" class="muted">...</div>
    </div>`;
  const load = async () => {
    const r = await run(() => api('suppliers', { q: $('sq').value.trim(), limit: 100 }));
    if (!r) return;
    $('srows').innerHTML = r.rows.length ? `<table><thead><tr><th>المورد</th><th>التليفون</th><th class="num">علينا له</th><th class="num">فواتير</th><th>آخر فاتورة</th><th></th></tr></thead><tbody>
      ${r.rows.map((x) => `<tr><td>${esc(x.name)}</td><td class="small">${esc(x.phone || '—')}</td>
        <td class="num">${x.balance > 0 ? `<b style="color:#b00020">${money(x.balance)}</b>` : (x.balance < 0 ? `<span class="muted">دفعة مقدمة ${money(-x.balance)}</span>` : '—')}</td>
        <td class="num">${x.invoices}</td><td class="small">${esc((x.last_invoice || '').slice(0, 10) || '—')}</td>
        <td><button class="sm" onclick="supplierStatementDlg(${x.id})">كشف حساب</button>
          ${can('suppliers_edit') ? `<button class="sm" onclick="supplierPayDlg(${x.id},${x.balance})">دفعة</button>
          <button class="sm" onclick="supplierForm(${x.id})">تعديل</button>` : ''}</td></tr>`).join('')}
      </tbody></table>` : '<div class="muted">مفيش موردين لسه. أول فاتورة شراء بتعمل المورد لوحده.</div>';
  };
  $('sq').oninput = debounce(load, 250);
  load();
}

async function supplierForm(id) {
  const s = id ? (await run(() => api('suppliers', { q: '', limit: 200 })) || { rows: [] }).rows.find((x) => x.id === id)
    : { name: '', phone: '' };
  if (!s) return;
  modal(`<h3 style="margin-top:0">${id ? 'تعديل مورد' : 'مورد جديد'}</h3>
    <label>الاسم</label><input id="sn" value="${esc(s.name)}">
    <label>التليفون</label><input id="sp" value="${esc(s.phone || '')}" inputmode="tel">
    <div class="row" style="margin-top:12px"><button class="b pri" id="sGo">حفظ</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('sGo').onclick = () => run(async () => {
    const r = await api('supplier_save', { id: id || 0, name: $('sn').value.trim(), phone: $('sp').value.trim() });
    closeModal();
    toast('اتحفظ المورد ' + r.name, 'ok');
    suppliersView();
  });
}

function supplierPayDlg(id, balance) {
  modal(`<h3 style="margin-top:0">دفعة للمورد</h3>
    <div class="muted small">${balance > 0 ? `علينا له ${money(balance)} ج.م` : 'مفيش رصيد عليه'}</div>
    <label>المبلغ (جنيه)</label><input id="spAmt" type="number" min="0" step="0.5" value="${balance > 0 ? (balance / 100).toFixed(2) : ''}">
    <label>الطريقة</label>
    <select id="spMethod"><option value="cash">نقدي</option><option value="transfer">تحويل بنكي</option><option value="return">مرتجع بضاعة (خصم من الحساب)</option></select>
    <label>ملاحظة</label><input id="spNote" placeholder="مثال: دفعة فاتورة نوفمبر">
    <div class="row" style="margin-top:12px"><button class="b pri" id="spGo">تسجيل</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('spGo').onclick = () => run(async () => {
    const s = await api('supplier_pay', { supplier_id: id, amount: $('spAmt').value,
      method: $('spMethod').value, note: $('spNote').value.trim() });
    closeModal();
    toast(s.balance > 0 ? 'باقي علينا ' + money(s.balance) + ' ج.م' : 'الحساب اتقفل', 'ok');
    suppliersView();
  });
}

async function supplierStatementDlg(id) {
  const st = await run(() => api('supplier_statement', { id }));
  if (!st) return;
  const kindAr = { invoice: 'فاتورة شراء', payment: 'دفعة', return: 'مرتجع' };
  const methodAr = { cash: 'نقدي', transfer: 'تحويل', return: 'مرتجع', '': '' };
  modal(`<h3 style="margin-top:0">كشف حساب ${esc(st.supplier.name)}</h3>
    <div class="row"><span class="chip ${st.supplier.balance > 0 ? 'bad' : ''}">علينا له ${money(st.supplier.balance)} ج.م</span></div>
    <table style="margin-top:10px"><thead><tr><th>التاريخ</th><th>الحركة</th><th>الطريقة</th><th class="num">المبلغ</th><th>المرجع</th><th>بواسطة</th></tr></thead><tbody>
    ${st.ledger.map((l) => `<tr><td class="small">${esc(l.at)}</td><td>${kindAr[l.kind] || l.kind}</td>
      <td class="small">${esc(methodAr[l.method] || '')}</td>
      <td class="num">${l.amount > 0 ? money(l.amount) : '−' + money(-l.amount)}</td>
      <td class="small">${esc(l.ref || '')}</td><td class="small">${esc(l.by || '')}</td></tr>`).join('') || '<tr><td colspan="6" class="muted">مفيش حركة</td></tr>'}
    </tbody></table>
    <div class="row" style="margin-top:12px"><button class="b" id="ssPrint">طباعة الكشف</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إغلاق</button></div>`);
  $('ssPrint').onclick = () => printSupplierStatement(st, kindAr, methodAr);
}

function printSupplierStatement(st, kindAr, methodAr) {
  const rows = st.ledger.map((l) => `<tr><td>${esc(l.at.slice(0, 10))}</td><td>${kindAr[l.kind] || l.kind}</td>
    <td>${l.amount > 0 ? money(l.amount) : '−' + money(-l.amount)}</td></tr>`).join('');
  $('print').innerHTML = `<div style="width:80mm;font-family:Tahoma;font-size:11px;padding:2mm">
    ${printHead(false)}
    <div style="text-align:center">كشف حساب مورد</div>
    <div style="text-align:center">${esc(st.supplier.name)}${st.supplier.phone ? ' · ' + esc(st.supplier.phone) : ''}</div>
    <hr>
    <table style="width:100%;font-size:10px"><thead><tr><th>التاريخ</th><th>الحركة</th><th>مبلغ</th></tr></thead><tbody>${rows}</tbody></table>
    <hr>
    <div style="display:flex;justify-content:space-between;font-weight:700"><span>الباقي عليه</span><span>${money(st.supplier.balance)}</span></div>
  </div>`;
  doPrint(80);
}

/* ----------------------------------------------------------- destructions */
const DESTROY_REASONS = { expired: 'منتهي الصلاحية', damaged: 'تالف', recall: 'مسحوب من السوق' };

async function destroyView() {
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">إتلاف المخزون</h2><span class="spacer"></span>
        <span id="dvCount" class="chip bad">...</span></div>
      <div class="muted small" style="margin-top:6px">اللي بيطلع من الرف هنا بيتسجّل في مستند مرقّم فيه الكمية والقيمة والسبب واسم اللي عمله والشاهد، وينفع تطبعه وتتحفظ منه نسخة ورقية.</div>
      <div id="dvRows" style="margin-top:10px" class="muted">...</div>
    </div>
    <div class="card">
      <div class="row"><h2 style="margin:0">مستندات الإتلاف</h2><span class="spacer"></span>
        <button class="b" id="dvPrintLast" style="display:none">طباعة آخر مستند</button></div>
      <div id="dvDocs" style="margin-top:10px" class="muted">...</div>
    </div>`;

  let last = null;

  const total = () => {
    const picked = Array.from(document.querySelectorAll('.dvc')).filter((x) => x.checked);
    let qty = 0, value = 0;
    picked.forEach((x) => {
      const q = Number(document.querySelector(`.dvq[data-batch="${x.dataset.batch}"]`).value) || 0;
      qty += q;
      value += q * Number(x.dataset.cost || 0);
    });
    const chip = $('dvCount');
    if (chip) {
      chip.className = 'chip ' + (picked.length ? 'warn' : 'bad');
      chip.textContent = picked.length ? `${picked.length} صنف · ${qty} وحدة · ${money(value)} ج.م` : 'مفيش حاجة متحددة';
    }
  };

  const load = async () => {
    const r = await run(() => api('destroy_candidates'));
    if (!r) return;
    const rows = r.rows || [];
    if (!rows.length) {
      $('dvRows').innerHTML = '<div class="muted">مفيش أي تشغيلة منتهية على الرف دلوقتي. تمام.</div>';
    } else {
      $('dvRows').innerHTML = `<table><thead><tr><th></th><th>الصنف</th><th>التشغيلة</th><th>الصلاحية</th>
          <th class="num">المتاح</th><th class="num">كمية الإتلاف</th><th class="num">القيمة</th></tr></thead><tbody>
        ${rows.map((x) => `<tr>
          <td><input type="checkbox" class="dvc" data-batch="${x.batch_id}" data-cost="${x.value / (x.qty_on_hand || 1)}"></td>
          <td>${esc(x.name_en)}<br><small class="muted">${esc(x.name_ar || '')}</small></td>
          <td>${esc(x.batch_no)}</td><td>${esc(x.expiry)}</td>
          <td class="num">${x.qty_on_hand}</td>
          <td class="num"><input class="dvq" data-batch="${x.batch_id}" type="number" min="0" max="${x.qty_on_hand}" value="${x.qty_on_hand}" style="max-width:90px"></td>
          <td class="num">${money(x.value)}</td></tr>`).join('')}
      </tbody></table>
      <div class="row" style="margin-top:12px">
        <div style="flex:1;min-width:180px"><label>السبب</label>
          <select id="dvReason">${Object.entries(DESTROY_REASONS).map(([k, v]) => `<option value="${k}">${v}</option>`).join('')}</select></div>
        <div style="flex:1;min-width:180px"><label>الشاهد (اللي واقف معاك)</label>
          <input id="dvWitness" placeholder="اسم الشاهد" maxlength="60"></div>
        <div style="flex:2;min-width:220px"><label>ملاحظة على المستند (اختياري)</label>
          <input id="dvNote" placeholder="مثال: إتلاف شهري" maxlength="120"></div>
      </div>
      <div class="row" style="margin-top:10px"><button class="b pri" id="dvGo">إنشاء المستند وطباعته</button>
        <span class="muted small">هيطلع من الرف فوراً ويتسجّل باسمك.</span></div>`;
      document.querySelectorAll('.dvc').forEach((x) => { x.onchange = total; });
      document.querySelectorAll('.dvq').forEach((x) => { x.oninput = total; });
      $('dvGo').onclick = () => run(async () => {
        const lines = Array.from(document.querySelectorAll('.dvc')).filter((x) => x.checked).map((x) => ({
          batch_id: Number(x.dataset.batch),
          qty: Number(document.querySelector(`.dvq[data-batch="${x.dataset.batch}"]`).value) || 0,
        })).filter((l) => l.qty > 0);
        if (!lines.length) return toast('اختار صنف واحد على الأقل', 'warn');
        if (!confirm(`هيتشال ${lines.length} صنف من المخزون ويتسجل مستند إتلاف. تمام؟`)) return;
        const doc = await api('destroy_save', { reason: $('dvReason').value, witness: $('dvWitness').value.trim(),
          note: $('dvNote').value.trim(), lines });
        toast('اتعمل مستند الإتلاف ' + doc.ref, 'ok');
        last = doc;
        printDestroy(doc);
        destroyView();
      });
    }
    total();

    const d = await run(() => api('destroy_list', { limit: 50 }));
    if (!d) return;
    if (!d.rows.length) { $('dvDocs').innerHTML = '<div class="muted">مفيش مستندات إتلاف لسه.</div>'; return; }
    $('dvDocs').innerHTML = `<table><thead><tr><th>المستند</th><th>التاريخ</th><th>السبب</th>
        <th class="num">أصناف</th><th class="num">وحدات</th><th class="num">القيمة</th><th>بواسطة</th><th></th></tr></thead><tbody>
      ${d.rows.map((x) => `<tr><td>${esc(x.ref)}</td><td>${esc(arDate(String(x.at).slice(0, 10)))}</td>
        <td>${esc(DESTROY_REASONS[x.reason] || x.reason)}</td><td class="num">${x.items}</td><td class="num">${x.qty}</td>
        <td class="num">${money(x.value)}</td><td>${esc(x.by)}</td>
        <td><button class="sm" data-doc="${x.id}">عرض وطباعة</button></td></tr>`).join('')}
    </tbody></table>`;
    Array.from(document.querySelectorAll('#dvDocs button[data-doc]')).forEach((b) => {
      b.onclick = () => run(async () => {
        const doc = await api('destroy_get', { id: Number(b.dataset.doc) });
        last = doc;
        printDestroy(doc);
      });
    });
  };

  await load();
}

function printDestroy(doc) {
  const rows = doc.lines.map((l, i) => `<tr><td>${i + 1}</td>
    <td>${esc(l.name_en)}${l.name_ar ? `<br><small>${esc(l.name_ar)}</small>` : ''}</td>
    <td>${esc(l.batch_no)}</td><td>${esc(l.expiry)}</td>
    <td class="num">${l.qty}</td><td class="num">${money(l.cost)}</td><td class="num">${money(l.value)}</td></tr>`).join('');
  $('print').innerHTML = `<div style="width:190mm;font-family:Tahoma;font-size:12px">
    ${printHead()}
    <div style="text-align:center;font-size:16px;font-weight:700;margin:6px 0">مستند إتلاف مخزون</div>
    <table style="width:100%;font-size:12px;margin-bottom:6px"><tr>
      <td>رقم المستند: <b>${esc(doc.ref)}</b></td>
      <td>التاريخ: <b>${esc(arDate(String(doc.at).slice(0, 10)))}</b></td>
      <td>السبب: <b>${esc(DESTROY_REASONS[doc.reason] || doc.reason)}</b></td></tr>
      <tr><td>اللي عمله: <b>${esc(doc.by)}</b></td>
      <td>الشاهد: <b>${esc(doc.witness || '—')}</b></td>
      <td>أصناف: <b>${doc.items}</b> · وحدات: <b>${doc.qty}</b></td></tr></table>
    <table style="width:100%;font-size:12px" border="1" cellspacing="0" cellpadding="4">
      <thead><tr><th>م</th><th>الصنف</th><th>التشغيلة</th><th>الصلاحية</th><th>الكمية</th><th>سعر التكلفة</th><th>القيمة</th></tr></thead>
      <tbody>${rows}</tbody>
      <tfoot><tr><td colspan="6" style="text-align:left;font-weight:700">إجمالي القيمة</td>
        <td class="num" style="font-weight:700">${money(doc.value)} ج.م</td></tr></tfoot></table>
    ${doc.note ? `<div style="margin-top:6px">ملاحظة: ${esc(doc.note)}</div>` : ''}
    <div style="margin-top:8px">تم إخراج الكميات المذكورة من المخزون، واتلافها بطريقة آمنة بعيد عن الأدوية الصالحة.</div>
    <table style="width:100%;font-size:12px;margin-top:26px"><tr>
      <td style="text-align:center;padding-top:18px">توقيع المسؤول<br><br>_______________</td>
      <td style="text-align:center;padding-top:18px">توقيع الشاهد<br><br>_______________</td>
      <td style="text-align:center;padding-top:18px">مدير الصيدلية<br><br>_______________</td></tr></table>
  </div>`;
  doPrint();
}

/* --------------------------------------------------------------- customers */

async function customersView() {
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">العملاء</h2><span class="spacer"></span>
        <input id="cq" placeholder="بحث بالاسم أو التليفون" style="max-width:280px">
        ${can('customers_edit') ? '<button class="b pri" onclick="customerForm()">+ عميل جديد</button>' : ''}</div>
      <div class="muted small" style="margin-top:6px">الآجل والنقاط بيتسجلوا على العميل. حد الآجل بيتحدد من المدير أو الصيدلي بس.</div>
      <div id="crows" style="margin-top:10px" class="muted">...</div>
    </div>`;
  const load = async () => {
    const r = await run(() => api('customers', { q: $('cq').value.trim(), limit: 100 }));
    if (!r) return;
    $('crows').innerHTML = r.rows.length ? `<table><thead><tr><th>العميل</th><th>التليفون</th><th class="num">عليه</th><th class="num">حد الآجل</th><th class="num">نقاط</th><th></th></tr></thead><tbody>
      ${r.rows.map((c) => `<tr><td>${esc(c.name)}</td><td class="small">${esc(c.phone || '—')}</td>
        <td class="num">${c.balance ? `<b style="color:#b00020">${money(c.balance)}</b>` : '—'}</td>
        <td class="num">${c.credit_limit ? money(c.credit_limit) : '—'}</td>
        <td class="num">${c.points}</td>
        <td><button class="sm" onclick="statementDlg(${c.id})">كشف حساب</button>
          ${can('customers_edit') ? `<button class="sm" onclick="payDlg(${c.id},${c.balance})">دفعة</button>
          <button class="sm" onclick="customerForm(${c.id})">تعديل</button>` : ''}</td></tr>`).join('')}
      </tbody></table>` : '<div class="muted">مفيش عملاء لسه. أضف أول عميل من الزرار اللي فوق.</div>';
  };
  $('cq').oninput = debounce(load, 250);
  load();
}

async function customerForm(id) {
  const c = id ? await run(() => api('customer_get', { id })) : { name: '', phone: '', note: '', credit_limit: 0, allergies: '', pregnant: 0 };
  if (!c) return;
  modal(`<h3 style="margin-top:0">${id ? 'تعديل عميل' : 'عميل جديد'}</h3>
    <label>الاسم</label><input id="cn" value="${esc(c.name)}">
    <label>التليفون</label><input id="cp" value="${esc(c.phone)}" inputmode="tel">
    <label>حد الآجل (جنيه، صفر = مفيش آجل)</label><input id="cl" type="number" min="0" step="1" value="${(c.credit_limit / 100).toFixed(0)}">
    <label>حساسية معروفة (بتظهر لوحدها على الفاتورة)</label><input id="calg" value="${esc(c.allergies || '')}" placeholder="مثال: بنسلين">
    <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" id="cpreg" style="width:auto" ${c.pregnant ? 'checked' : ''}> مريضة حامل</label>
    <label>ملاحظة</label><input id="cnote" value="${esc(c.note || '')}">
    ${id && c.balance ? `<div class="muted small" style="margin-top:6px">عليه دلوقتي ${money(c.balance)} ج.م · ${c.points} نقطة</div>` : ''}
    <div class="row" style="margin-top:12px"><button class="b pri" id="cGo">حفظ</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('cGo').onclick = () => run(async () => {
    const r = await api('customer_save', { id: id || 0, name: $('cn').value.trim(), phone: $('cp').value.trim(),
      credit_limit: $('cl').value || 0, note: $('cnote').value.trim(),
      allergies: $('calg').value.trim(), pregnant: $('cpreg').checked ? 1 : 0 });
    closeModal();
    toast('اتحفظ العميل ' + r.name, 'ok');
    customersView();
  });
}

function payDlg(id, balance) {
  modal(`<h3 style="margin-top:0">دفعة من العميل</h3>
    <div class="muted small">عليه ${money(balance)} ج.م</div>
    <label>المبلغ المدفوع (جنيه)</label><input id="paAmt" type="number" min="0" step="0.5" value="${(balance / 100).toFixed(2)}">
    <label>ملاحظة (اختياري)</label><input id="paNote">
    <div class="row" style="margin-top:12px"><button class="b pri" id="paGo">تسجيل الدفعة</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('paGo').onclick = () => run(async () => {
    const c = await api('customer_pay', { customer_id: id, amount: $('paAmt').value, note: $('paNote').value.trim() });
    closeModal();
    toast('باقي عليه ' + money(c.balance) + ' ج.م', 'ok');
    customersView();
  });
}

async function statementDlg(id) {
  const st = await run(() => api('customer_statement', { id }));
  if (!st) return;
  const kindAr = { charge: 'آجل', payment: 'دفعة', points_earn: 'نقاط كسبها', points_redeem: 'نقاط استخدمها' };
  modal(`<h3 style="margin-top:0">كشف حساب ${esc(st.customer.name)}</h3>
    <div class="row"><span class="chip">عليه ${money(st.customer.balance)} ج.م</span>
      <span class="chip">${st.customer.points} نقطة</span>
      ${st.customer.credit_limit ? `<span class="chip">حد ${money(st.customer.credit_limit)}</span>` : ''}</div>
    <table style="margin-top:10px"><thead><tr><th>التاريخ</th><th>الحركة</th><th class="num">المبلغ</th><th class="num">نقاط</th><th>الفاتورة</th><th>بواسطة</th></tr></thead><tbody>
    ${st.ledger.map((l) => `<tr><td class="small">${esc(l.at)}</td><td>${kindAr[l.kind] || l.kind}</td>
      <td class="num">${l.amount ? money(l.amount) : '—'}</td><td class="num">${l.points || '—'}</td>
      <td class="small">${esc(l.ref || '')}</td><td class="small">${esc(l.by || '')}</td></tr>`).join('') || '<tr><td colspan="6" class="muted">مفيش حركة لسه</td></tr>'}
    </tbody></table>
    <div class="row" style="margin-top:12px"><button class="b" id="stPrint">طباعة الكشف</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إغلاق</button></div>`);
  $('stPrint').onclick = () => printStatement(st, kindAr);
}

function printStatement(st, kindAr) {
  const rows = st.ledger.map((l) => `<tr><td>${esc(l.at.slice(0, 10))}</td><td>${kindAr[l.kind] || l.kind}</td>
    <td>${l.amount ? money(l.amount) : '—'}</td><td>${l.points || ''}</td></tr>`).join('');
  $('print').innerHTML = `<div style="width:80mm;font-family:Tahoma;font-size:11px;padding:2mm">
    ${printHead(false)}
    <div style="text-align:center">كشف حساب</div>
    <div style="text-align:center">${esc(st.customer.name)}${st.customer.phone ? ' · ' + esc(st.customer.phone) : ''}</div>
    <hr>
    <table style="width:100%;font-size:10px"><thead><tr><th>التاريخ</th><th>الحركة</th><th>مبلغ</th><th>نقاط</th></tr></thead><tbody>${rows}</tbody></table>
    <hr>
    <div style="display:flex;justify-content:space-between;font-weight:700"><span>الباقي عليه</span><span>${money(st.customer.balance)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>النقاط</span><span>${st.customer.points}</span></div>
  </div>`;
  doPrint(80);
}

/* --------------------------------------------------------------- stocktake */

let COUNT_NOTE = '';

async function countView() {
  COUNT_NOTE = '';
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">ورقة الجرد</h2><span class="spacer"></span>
        <input id="ctq" placeholder="بحث في الأصناف" style="max-width:260px">
        <button class="b" id="ctPrint">طباعة ورقة فاضية</button></div>
      <div class="muted small" style="margin-top:6px">اكتب الكمية اللي عدّيتها قدام كل تشغيلة. اللي تسيبه فاضي مش هيتغيّر، والفرق يتسجّل تسوية جرد باسمك.</div>
      <div id="ctrows" style="margin-top:10px" class="muted">...</div>
    </div>
    <div class="card" id="ctsum" style="display:none"></div>`;

  let rows = [];

  const sum = () => {
    const boxes = Array.from(document.querySelectorAll('.ctc')).filter((x) => x.value !== '');
    let gain = 0, loss = 0, value = 0, diffs = 0;
    boxes.forEach((x) => {
      const d = Number(x.value) - Number(x.dataset.qty);
      if (!Number.isFinite(d) || d === 0) return;
      diffs++;
      value += d * Number(x.dataset.cost || 0);
      if (d > 0) gain += d; else loss -= d;
    });
    const box = $('ctsum');
    if (!boxes.length) { box.style.display = 'none'; box.innerHTML = ''; return; }
    box.style.display = 'block';
    box.innerHTML = `<div class="row"><h2 style="margin:0">نتيجة العدّ</h2><span class="spacer"></span>
        <span class="muted">عدّيت ${boxes.length} تشغيلة · ${diffs} فيها فرق</span></div>
      <div class="row" style="margin-top:8px"><span class="chip warn">زيادة ${gain}</span><span class="chip bad">نقص ${loss}</span>
        <span class="muted">قيمة الفرق ${money(value)} ج.م</span></div>
      <label>ملاحظة على الجرد (اختياري)</label><input id="ctNote" placeholder="مثال: جرد رفّ الأدوية">
      <div class="row" style="margin-top:10px"><button class="b pri" id="ctGo">حفظ الفروق</button>
        <button class="b" id="ctClear">تفريغ العدّ</button></div>`;
    $('ctNote').value = COUNT_NOTE;
    $('ctNote').oninput = (e) => { COUNT_NOTE = e.target.value; };
    $('ctGo').onclick = () => confirmCount(boxes);
    $('ctClear').onclick = () => { document.querySelectorAll('.ctc').forEach((x) => { x.value = ''; }); sum(); };
  };

  const load = async () => {
    const r = await run(() => api('count_sheet', { q: $('ctq').value.trim(), limit: 300 }));
    if (!r) return;
    rows = r.rows;
    const line = (d, b, first) => `<tr>
      <td>${first ? `${esc(d.name_en)}<br><small class="muted">${esc(d.name_ar || '')}</small>` : ''}</td>
      <td>${esc(b.batch_no)}</td><td>${esc(b.expiry)}</td><td class="num">${b.qty_on_hand}</td>
      <td class="num"><input class="ctc" data-batch="${b.id}" data-qty="${b.qty_on_hand}" data-cost="${b.cost_price ?? 0}"
        data-name="${esc(d.name_en)}" data-batchno="${esc(b.batch_no)}" type="number" min="0" inputmode="numeric" style="width:88px"></td></tr>`;
    $('ctrows').innerHTML = rows.length ? `<table><thead><tr><th>الصنف</th><th>التشغيلة</th><th>الصلاحية</th><th class="num">النظام</th><th class="num">العدّ</th></tr></thead><tbody>
      ${rows.map((d) => d.batches.length
        ? d.batches.map((b, i) => line(d, b, i === 0)).join('')
        : `<tr><td>${esc(d.name_en)}<br><small class="muted">${esc(d.name_ar || '')}</small></td><td colspan="2" class="muted">مفيش تشغيلة</td>
             <td class="num">0</td><td class="muted small">سجّله بفاتورة شراء</td></tr>`).join('')}
      </tbody></table>` : '<div class="muted">مفيش أصناف مطابقة.</div>';
    $('ctrows').oninput = sum;
    $('ctPrint').onclick = () => printCount(rows);
    sum();
  };

  $('ctq').oninput = debounce(load, 250);
  load();
}

function confirmCount(boxes) {
  const diffs = boxes.filter((x) => Number(x.value) !== Number(x.dataset.qty));
  if (!diffs.length) { toast('العدّ مطابق للنظام، مفيش فروق', 'ok'); return; }
  modal(`<h3 style="margin-top:0">تأكيد الجرد</h3>
    <div class="muted small">هيتسجّل ${diffs.length} تسوية على المخزون، كل واحدة بحركة جرد باسمك.</div>
    <table style="margin-top:8px"><thead><tr><th>الصنف</th><th>التشغيلة</th><th class="num">النظام</th><th class="num">العدّ</th><th class="num">الفرق</th></tr></thead><tbody>
    ${diffs.slice(0, 20).map((x) => `<tr><td>${esc(x.dataset.name)}</td><td>${esc(x.dataset.batchno)}</td>
      <td class="num">${x.dataset.qty}</td><td class="num">${x.value}</td>
      <td class="num">${Number(x.value) - Number(x.dataset.qty) > 0 ? '+' : ''}${Number(x.value) - Number(x.dataset.qty)}</td></tr>`).join('')}
    </tbody></table>
    ${diffs.length > 20 ? `<div class="muted small">و${diffs.length - 20} سطر كمان</div>` : ''}
    <div class="row" style="margin-top:12px"><button class="b pri" id="ctYes">تأكيد الحفظ</button>
      <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('ctYes').onclick = () => run(async () => {
    const lines = boxes.map((x) => ({ batch_id: Number(x.dataset.batch), counted_qty: Number(x.value) }));
    const r = await api('count_apply', { lines, note: COUNT_NOTE });
    closeModal();
    toast(r.adjusted ? `اتسجّل ${r.adjusted} فرق` : 'مفيش فروق تتسجّل', 'ok');
    countView();
  });
}

function printCount(rows) {
  const lines = [];
  rows.forEach((d) => {
    if (!d.batches.length) {
      lines.push(`<tr><td>${esc(d.name_en)}</td><td>-</td><td class="num">0</td><td></td></tr>`);
    }
    d.batches.forEach((b) => lines.push(`<tr><td>${esc(d.name_en)}</td><td>${esc(b.batch_no)} · ${esc(b.expiry)}</td>
      <td class="num">${b.qty_on_hand}</td><td></td></tr>`));
  });
  $('print').innerHTML = `<div style="font-family:Tahoma;font-size:11px;padding:3mm">
    ${printHead(false)}
    <div style="text-align:center">ورقة جرد · ${new Date().toISOString().slice(0, 10)}</div>
    <div style="text-align:center;font-size:10px">اكتب الكمية الفعلية في الخانة الفاضية</div><hr>
    <table style="width:100%;font-size:10px"><thead><tr><th>الصنف</th><th>التشغيلة · الصلاحية</th><th>النظام</th><th>العدّ</th></tr></thead><tbody>
      ${lines.join('')}</tbody></table></div>`;
  doPrint(80);
}

/* What to order: short items, with a quantity built from the last 30 days of sales. */
function reorderCard(rows, meta) {
  if (!rows.length) return '';
  const withCost = 'cost' in rows[0];
  const total = rows.reduce((n, x) => n + (x.est_cost || 0), 0);
  const cover = (meta && meta.cover_days) || 14;
  const window = (meta && meta.window_days) || 30;
  return `<div class="card"><div class="row"><h2 style="margin:0">اقتراح الطلبية <span class="chip warn">${rows.length}</span></h2>
      <span class="spacer"></span>
      ${withCost ? `<span class="chip">تكلفة تقديرية ${money(total)} ج.م</span>` : ''}
      <button class="b pri" id="ordPrint">طباعة طلب الشراء</button></div>
    <div class="muted small">الكمية المقترحة = مبيعات آخر ${window} يوم على أساس تغطية ${cover} يوم + الحد الأدنى − الموجود.
      علّم على اللي عايز تطلبه فعلًا، والطباعة بتطلع طلب شراء مجمّع بالمورد.</div>
    <table style="margin-top:10px"><thead><tr><th></th><th>الصنف</th><th>المورد</th><th class="num">الموجود</th><th class="num">الحد الأدنى</th>
      <th class="num">اتباع ${window} يوم</th><th class="num">اطلب</th>${withCost ? '<th class="num">تكلفة تقديرية</th>' : ''}</tr></thead><tbody>
    ${rows.slice(0, 60).map((x) => `<tr>
      <td><input type="checkbox" class="ordc" data-row="${esc(JSON.stringify(x))}" checked></td>
      <td>${esc(x.name_en)}<br><small class="muted">${esc(x.name_ar || '')}</small></td>
      <td>${esc(x.supplier || '—')}</td>
      <td class="num">${x.qty}</td><td class="num">${x.min_stock}</td><td class="num">${x.sold}</td>
      <td class="num"><b>${x.suggest}</b></td>${withCost ? `<td class="num">${money(x.est_cost || 0)}</td>` : ''}</tr>`).join('')}
    </tbody></table></div>`;
}

async function renderAlerts() {
  const a = await run(() => api('alerts'));
  if (!a) return;
  const rows = (list, kind) => list.length ? `<table><thead><tr><th>الصنف</th><th>التشغيلة</th><th>الصلاحية</th><th class="num">المتاح</th><th></th></tr></thead><tbody>
    ${list.map((b) => `<tr><td>${esc(b.name_en)}<br><small class="muted">${esc(b.name_ar)}</small></td><td>${esc(b.batch_no)}</td>
      <td>${esc(b.expiry)}</td><td class="num">${b.qty_on_hand}</td>
      <td>${can('return_supplier') ? `<button class="sm" onclick="supplierReturnDlg(${b.id},${b.qty_on_hand},'${esc(b.expiry)}')">إرجاع للمورد</button>` : ''}</td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">لا يوجد</div>';
  $('main').innerHTML = `
    <div class="card"><h2>منتهي الصلاحية <span class="chip bad">${a.expired.length}</span></h2>${rows(a.expired)}</div>
    <div class="card"><h2>قريب ينتهي (${a.days} يوم) <span class="chip warn">${a.near_expiry.length}</span></h2>${rows(a.near_expiry)}</div>
    <div class="card"><h2>أصناف ناقصة <span class="chip warn">${a.low_stock.length}</span></h2>
      ${a.low_stock.length ? `<table><thead><tr><th>الصنف</th><th class="num">الرصيد</th><th class="num">الحد الأدنى</th></tr></thead><tbody>
        ${a.low_stock.map((x) => `<tr><td>${esc(x.drug.name_en)}<br><small class="muted">${esc(x.drug.name_ar)}</small></td><td class="num">${x.qty}</td>
          <td class="num">${can('drugs_edit') ? `<input class="msk" data-drug="${x.drug.id}" type="number" min="0" max="100000" value="${x.drug.min_stock}" style="max-width:80px">` : x.drug.min_stock}</td></tr>`).join('')}
      </tbody></table>` : '<div class="muted">لا يوجد</div>'}
    </div>
    ${a.cover_days ? `<div class="card"><h2>هيخلص خلال ${a.cover_days} يوم <span class="chip warn">${a.low_cover.length}</span></h2>
      <div class="muted small">من اللي اتباع في آخر 30 يوم: الرصيد الحالي يكفي أقل من ${a.cover_days} يوم.</div>
      ${a.low_cover.length ? `<table style="margin-top:8px"><thead><tr><th>الصنف</th><th class="num">الرصيد</th><th class="num">بيتباع/يوم</th><th class="num">يكفي (يوم)</th></tr></thead><tbody>
        ${a.low_cover.map((x) => `<tr><td>${esc(x.drug.name_en)}<br><small class="muted">${esc(x.drug.name_ar)}</small></td><td class="num">${x.qty}</td><td class="num">${x.per_day}</td><td class="num">${x.cover_days}</td></tr>`).join('')}
      </tbody></table>` : '<div class="muted">مفيش حاجة هتخلص في المدة دي</div>'}
    </div>` : ''}`;
}

/* ------------------------------------------------------------------- drugs */

async function drugsView() {
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">الأصناف</h2><span class="spacer"></span>
        ${can('drugs_edit') ? '<button class="b" onclick="deriveDlg()">تعبئة الشكل والحجم</button> <button class="b" onclick="specReviewDlg()">مراجعة المواصفات</button> <button class="b pri" onclick="drugForm()">+ صنف جديد</button>' : ''}</div>
      <input id="dq" placeholder="بحث بالاسم أو المادة الفعالة أو الباركود" style="margin-top:10px" autocomplete="off">
      <div id="drows" style="margin-top:10px" class="muted">...</div>
    </div>`;
  const load = async () => {
    const r = await run(() => api('drugs', { q: $('dq').value.trim(), limit: 50 }));
    if (!r) return;
    $('drows').innerHTML = r.rows.length ? `<table><thead><tr><th>الاسم</th><th>المادة الفعالة</th><th>الشركة</th><th class="num">السعر</th><th>باركود</th><th></th></tr></thead><tbody>
      ${r.rows.map((d) => `<tr><td>${esc(d.name_en)}<br><small class="muted">${esc(d.name_ar)}</small>${drugMeta(d)}</td><td class="small">${esc(d.active_ingredient)}</td>
        <td class="small">${esc(d.manufacturer)}</td><td class="num">${money(d.price)}</td><td class="small">${esc(d.barcode || '—')}</td>
        <td><button class="sm" onclick="altDlg(${d.id})">بدائل</button> ${can('drugs_edit') ? `<button class="sm" onclick="drugForm(${d.id})">تعديل</button>` : ''}</td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">مفيش نتائج</div>';
  };
  $('dq').oninput = debounce(load, 250);
  load();
}

/* Fill dosage form, pack size and strength from the item names, after showing what changes. */
async function deriveDlg() {
  const r = await run(() => api('catalog_review', { limit: 100 }));
  if (!r) return;
  const was = (v) => (v === null || v === undefined || v === '' ? '—' : String(v));
  const cell = (x, f, fmt) => (x.fields.includes(f)
    ? `<b>${fmt(x.after)}</b><br><small class="muted">كان: ${fmt(x.before)}</small>`
    : `<span class="muted">${fmt(x.before)}</span>`);
  const fForm = (o) => (o.dosage_form ? formAr(o.dosage_form) : '—');
  const fPack = (o) => (o.pack_size ? `${o.pack_size} ${o.pack_unit || ''}`.trim() : '—');
  const fStr = (o) => was(o.strength);
  const line = (x) => `<tr><td>${esc(x.name_en)}</td><td class="small">${cell(x, 'dosage_form', fForm)}</td>
    <td class="small">${cell(x, 'pack_size', fPack)}</td><td class="small">${cell(x, 'strength', fStr)}</td></tr>`;
  modal(`<h3 style="margin-top:0">تعبئة الشكل والحجم والتركيز</h3>
    <div class="muted small">بنقرا الشكل (أقراص/شراب/حقن) وحجم العلبة والتركيز من اسم الصنف. دي معاينة بس، مفيش حاجة اتسجلت لسه.</div>
    <div class="row" style="margin-top:10px"><span class="chip">اتفحص ${r.scanned}</span>
      <span class="chip warn">هيتغير ${r.changed}</span>
      <span class="chip">شكل ${r.by_field.dosage_form}</span>
      <span class="chip">حجم ${r.by_field.pack_size}</span>
      <span class="chip">تركيز ${r.by_field.strength}</span>
      <span class="chip bad">الاسم مفيهوش شكل ${r.no_form}</span></div>
    ${r.rows.length ? `<table style="margin-top:10px"><thead><tr><th>الصنف</th><th>الشكل</th><th>العلبة</th><th>التركيز</th></tr></thead><tbody>
      ${r.rows.map(line).join('')}</tbody></table>
      ${r.changed > r.rows.length ? `<div class="muted small">ودي أول ${r.rows.length} من ${r.changed}.</div>` : ''}`
    : '<div class="muted" style="margin-top:10px">كل الأصناف متعبّية، مفيش حاجة تتغير.</div>'}
    <div class="row" style="margin-top:12px">${r.changed ? '<button class="b pri" id="dvGo">طبق على الكل</button>' : ''}
      <span class="spacer"></span><button class="b" onclick="closeModal()">إغلاق</button></div>`);
  if (!r.changed) return;
  $('dvGo').onclick = () => {
    modal(`<h3 style="margin-top:0">تأكيد التعبئة</h3>
      <div class="muted">هيتغير ${r.changed} صنف من ${r.scanned}. المخزون والتشغيلات والفواتير مش هيتلمسوا.</div>
      <div class="row" style="margin-top:12px"><button class="b pri" id="dvYes">أيوه، احفظ</button>
        <span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
    $('dvYes').onclick = () => run(async () => {
      const res = await api('catalog_apply');
      closeModal();
      toast(`اتعبّى ${res.updated} صنف`, 'ok');
      drugsView();
    });
  };
}

const SPEC_AR = { strength: 'التركيز', form: 'الشكل الدوائي', route: 'طريقة الاستخدام', release: 'نوع الإطلاق' };
const ROUTE_AR = { oral: 'فموي', topical: 'موضعي', inhaled: 'استنشاق', injection: 'حقن', eye: 'قطرة عين',
  ear: 'قطرة ودن', nasal: 'أنف', rectal: 'شرجي', vaginal: 'مهبلي' };
const RELEASE_AR = { immediate: 'فوري', extended: 'ممتد', delayed: 'مؤجل', modified: 'معدّل' };

/* Catalogue matches, for the pharmacist to review. Never a substitution: same ingredient alone is not the same medicine. */
async function altDlg(id) {
  const [alts, hist] = await Promise.all([run(() => api('alternatives', { id })), run(() => api('price_history', { id }))]);
  if (!alts || !hist) return;
  const s = alts.source || {};
  const others = alts.others || [];
  const specLine = [s.strength || '—', formAr(s.form) || '—', ROUTE_AR[s.route] || s.route || '—',
    RELEASE_AR[s.release_type] || s.release_type || '—'].join(' · ');
  const why = (alts.missing || []).map((k) => SPEC_AR[k] || k).join('، ');
  const empty = alts.basis === 'no_ingredient' ? 'الصنف ده مش مسجّل له مادة فعالة، فمفيش مطابقة ممكنة.'
    : alts.basis === 'source_not_verified' ? 'مواصفات الصنف نفسه مش مسجّلة ومؤكدة، فمفيش صنف يتعرض كمطابق.'
    : 'مفيش صنف في الكتالوج بنفس المادة الفعالة والمواصفات.';
  modal(`<h3 style="margin-top:0">مطابقات من الكتالوج لمراجعة الصيدلي</h3>
    <div class="small"><span class="chip warn">مش بدائل جاهزة للصرف</span></div>
    <div class="muted small" style="margin-top:6px">أصناف من الكتالوج بنفس المادة الفعالة. مفيش استبدال بضغطة ومفيش إضافة للفاتورة من هنا:
      الصيدلي هو اللي يراجع ويقرر، ونفس المادة الفعالة لوحدها مش معناها إن الدوا واحد.</div>
    <div class="card" style="margin-top:10px;padding:8px">
      <div class="small"><b>${esc(s.name_en || '')}</b> — ${esc(specLine)}</div>
      <div class="small" style="margin-top:4px">${s.verified ? '<span class="chip ok">المواصفات مؤكدة من الصيدلي</span>'
        : `<span class="chip warn">المواصفات مش مؤكدة</span> <span class="muted">${why ? 'ناقص: ' + esc(why) : 'محتاجة تأكيد من الصيدلي'}</span>`}</div>
      ${can('drugs_edit') ? `<button class="sm" style="margin-top:6px" onclick="drugSpecDlg(${id})">تسجيل وتأكيد المواصفات</button>` : ''}
    </div>
    <h4 style="margin:14px 0 0">بنفس المواصفات (${alts.rows.length})</h4>
    <div class="muted small">مطابقة في المادة الفعالة والتركيز والشكل وطريقة الاستخدام ونوع الإطلاق. لسه للمراجعة، مش صرف تلقائي.</div>
    ${alts.rows.length ? `<table style="margin-top:8px"><thead><tr><th>الصنف</th><th>التركيز</th><th>الشكل</th><th>طريقة الاستخدام</th><th>الإطلاق</th><th class="num">السعر</th><th class="num">المتاح</th></tr></thead><tbody>
      ${alts.rows.map((x) => `<tr><td>${esc(x.name_en)}<br><small class="muted">${esc(x.name_ar || '')} ${esc(x.manufacturer || '')}</small></td>
        <td class="small">${esc(x.strength || '—')}</td><td class="small">${esc(formAr(x.form) || '—')}</td>
        <td class="small">${esc(ROUTE_AR[x.route] || x.route || '—')}</td><td class="small">${esc(RELEASE_AR[x.release_type] || x.release_type || '—')}</td>
        <td class="num">${money(x.price)}</td><td class="num">${x.qty}${x.in_stock ? '' : ' <span class="chip warn">مش موجود</span>'}</td></tr>`).join('')}
    </tbody></table>` : `<div class="muted" style="margin-top:8px">${empty}</div>`}
    ${others.length ? `<h4 style="margin:16px 0 0">نفس المادة الفعالة بس مش مطابق (${others.length})</h4>
      <div class="muted small">دي مش بدائل: التركيز أو الشكل أو طريقة الاستخدام أو نوع الإطلاق مختلف، أو المواصفات مش مسجّلة.</div>
      <table style="margin-top:8px"><thead><tr><th>الصنف</th><th>المواصفات</th><th>ليه مش مطابق</th><th class="num">السعر</th></tr></thead><tbody>
      ${others.map((x) => `<tr><td>${esc(x.name_en)}<br><small class="muted">${esc(x.name_ar || '')}</small></td>
        <td class="small">${esc([x.strength || '—', formAr(x.form) || '—', ROUTE_AR[x.route] || x.route || '—', RELEASE_AR[x.release_type] || x.release_type || '—'].join(' · '))}</td>
        <td class="small">${esc((x.differs || []).join('، ') || '—')}</td><td class="num">${money(x.price)}</td></tr>`).join('')}
      </tbody></table>` : ''}
    <h4 style="margin:16px 0 0">تاريخ السعر</h4>
    ${hist.rows.length ? `<table><thead><tr><th>السعر</th><th>الوقت</th><th>ملاحظة</th></tr></thead><tbody>
      ${hist.rows.map((x) => `<tr><td class="num">${money(x.price)}</td><td class="small">${esc(x.at)}</td><td class="small">${esc(x.note || '')}</td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">مفيش تاريخ سعر.</div>'}
    <div class="row" style="margin-top:12px"><button class="b" onclick="closeModal()">إغلاق</button></div>`);
}

/* The drugs on the shelf whose specs nobody confirmed, with what their name suggests. One screen, one confirm. */
async function specReviewDlg() {
  const r = await run(() => api('spec_review', { limit: 60 }));
  if (!r) return;
  const rows = r.rows || [];
  const ready = rows.filter((x) => x.proposal.complete);
  modal(`<h3 style="margin-top:0">مراجعة مواصفات الأصناف المتداولة</h3>
    <div class="muted small">البرنامج بيقترح التركيز والشكل وطريقة الاستخدام ونوع الإطلاق من اسم الصنف. راجعهم وأكّدهم،
      وبعد كده بس الصنف ده يقدر يظهر كمطابق لغيره في شاشة البدائل.</div>
    <div class="row" style="margin-top:8px"><span class="chip">على الرف من غير مواصفات: ${r.total}</span>
      <span class="chip ok">المقترح كامل: ${r.ready}</span><span class="chip warn">ناقص: ${rows.length - ready.length}</span></div>
    ${rows.length ? `<table style="margin-top:10px"><thead><tr><th>الصنف</th><th class="num">المتاح</th><th>المقترح من الاسم</th><th></th></tr></thead><tbody>
      ${rows.map((x) => `<tr><td>${esc(x.name_en)}<br><small class="muted">${esc(x.name_ar || '')}</small></td>
        <td class="num">${x.qty}</td>
        <td class="small">${x.proposal.complete
          ? `${esc(x.proposal.strength)} · ${esc(formAr(x.proposal.form))} · ${esc(ROUTE_AR[x.proposal.route] || x.proposal.route)} · ${esc(RELEASE_AR[x.proposal.release_type] || x.proposal.release_type)}`
          : '<span class="chip warn">الاسم مش واضح، سجّله يدوي</span>'}</td>
        <td>${x.proposal.complete ? `<button class="sm" onclick="drugSpecDlg(${x.id})">تعديل</button>` : ''}</td></tr>`).join('')}
    </tbody></table>` : '<div class="muted" style="margin-top:10px">كل الأصناف اللي على الرف مواصفاتها مؤكدة.</div>'}
    <div class="row" style="margin-top:12px">
      ${ready.length ? `<button class="b pri" id="spAll">أكّد ${ready.length} مقترح</button>` : ''}
      <span class="spacer"></span><button class="b" onclick="closeModal()">إغلاق</button></div>`);
  if ($('spAll')) $('spAll').onclick = () => run(async () => {
    const res = await api('spec_apply', { ids: ready.map((x) => x.id) });
    closeModal();
    toast(`اتأكد ${res.confirmed} صنف` + (res.skipped ? ` · ${res.skipped} محتاج مراجعة يدوية` : ''), 'ok');
    drugsView();
  });
}

/* Record and confirm the four specs. A match can only qualify after a person confirms all four. */
async function drugSpecDlg(id) {
  const d = await run(() => api('drug_get', { id }));
  if (!d) return;
  const opts = (map, cur) => Object.entries(map).map(([k, v]) => `<option value="${k}"${k === (cur || '') ? ' selected' : ''}>${v}</option>`).join('');
  modal(`<h3 style="margin-top:0">مواصفات الصنف</h3>
    <div class="muted small">التركيز والشكل وطريقة الاستخدام ونوع الإطلاق لازم يكونوا مسجّلين ومؤكدين عشان الصنف يتعرض كمطابق لغيره.</div>
    <label>التركيز</label><input id="spS" value="${esc(d.strength || (d.spec_proposal && d.spec_proposal.strength) || '')}" placeholder="مثال: 500mg">
    <label>الشكل الدوائي</label><input id="spF" list="spForms" value="${esc(d.form || (d.spec_proposal && d.spec_proposal.form) || '')}" placeholder="tab / syrup">
    <datalist id="spForms">${Object.keys(FORM_AR).map((k) => `<option value="${k}">${FORM_AR[k]}</option>`).join('')}</datalist>
    <div class="inline"><div><label>طريقة الاستخدام</label><select id="spR"><option value="">—</option>${opts(ROUTE_AR, d.route || (d.spec_proposal && d.spec_proposal.route))}</select></div>
      <div><label>نوع الإطلاق</label><select id="spL"><option value="">—</option>${opts(RELEASE_AR, d.release_type || (d.spec_proposal && d.spec_proposal.release_type))}</select></div></div>
    <label style="margin-top:10px"><input type="checkbox" id="spV" ${d.spec_verified ? 'checked' : ''} style="width:auto"> الصيدلي راجع المواصفات دي ويؤكدها</label>
    <div class="row" style="margin-top:12px"><button class="b pri" id="spGo">حفظ</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('spGo').onclick = () => run(async () => {
    const r = await api('drug_spec_save', { id, strength: $('spS').value, form: $('spF').value,
      route: $('spR').value, release_type: $('spL').value, verified: $('spV').checked ? 1 : 0 });
    closeModal();
    toast(r.verified ? 'المواصفات محفوظة ومؤكدة' : (r.complete ? 'المواصفات محفوظة (مش مؤكدة)' : 'المواصفات محفوظة، ناقص حقول'), r.verified ? 'ok' : 'warn');
    altDlg(id);
  });
}

async function drugForm(id) {
  const d = id ? await run(() => api('drug_get', { id })) : { name_en: '', name_ar: '', active_ingredient: '', manufacturer: '', barcode: '', price: 0, min_stock: 5, strips_per_box: '' };
  if (!d) return;
  modal(`<h3 style="margin-top:0">${id ? 'تعديل صنف' : 'صنف جديد'}</h3>
    <label>الاسم بالإنجليزي</label><input id="dn1" value="${esc(d.name_en)}">
    <label>الاسم بالعربي</label><input id="dn2" value="${esc(d.name_ar)}">
    <label>المادة الفعالة</label><input id="dai" value="${esc(d.active_ingredient)}">
    <label>الشركة</label><input id="dm" value="${esc(d.manufacturer)}">
    <label>الباركود</label><input id="dbc" value="${esc(d.barcode || '')}">
    <div class="inline"><div><label>سعر البيع</label><input id="dp" type="number" step="0.01" value="${money(d.price)}"></div>
      <div><label>الحد الأدنى</label><input id="dms" type="number" value="${d.min_stock}"></div>
      <div><label>شرائط في العلبة</label><input id="dsp" type="number" value="${d.strips_per_box ?? ''}"></div></div>
    <label style="display:flex;gap:6px;align-items:center;margin-top:10px"><input type="checkbox" id="dctl" style="width:auto" ${Number(d.controlled) === 1 ? 'checked' : ''}>
      دواء خاضع للرقابة (مخدر) — بيتباع من الصيدلي بس وكل بيعة بتتسجل</label>
    <div class="row" style="margin-top:12px"><button class="b pri" id="dGo">حفظ</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('dGo').onclick = () => run(async () => {
    await api('drug_save', {
      id: id || 0, name_en: $('dn1').value, name_ar: $('dn2').value, active_ingredient: $('dai').value,
      manufacturer: $('dm').value, barcode: $('dbc').value, price: $('dp').value, min_stock: $('dms').value,
      strips_per_box: $('dsp').value, controlled: $('dctl') && $('dctl').checked ? 1 : 0,
    });
    closeModal(); toast('تم الحفظ', 'ok'); drugsView();
  });
}

/* ------------------------------------------------------------------- users */

async function usersView() {
  const r = await run(() => api('users'));
  if (!r) return;
  const roleKeys = Array.isArray(r.roles) ? r.roles : Object.keys(ROLES);
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">المستخدمين</h2><span class="spacer"></span><button class="b pri" onclick="userForm()">+ مستخدم</button></div>
      <table style="margin-top:10px"><thead><tr><th>اسم المستخدم</th><th>الاسم</th><th>الدور</th><th>الحالة</th><th></th></tr></thead><tbody>
        ${r.rows.map((u) => `<tr><td>${esc(u.username)}</td><td>${esc(u.full_name)}</td><td>${ROLES[u.role] || u.role}</td>
          <td>${u.active ? '<span class="chip ok">مفعّل</span>' : '<span class="chip">موقوف</span>'}</td>
          <td><button class="sm" onclick="userForm(${u.id})">تعديل</button>
            <button class="sm" onclick="userToggle(${u.id},${u.active ? 1 : 0})">${u.active ? 'إيقاف' : 'تفعيل'}</button></td></tr>`).join('')}
      </tbody></table>
    </div>
    <div class="card">
      <h2>الصلاحيات حسب الدور</h2>
      <div class="muted small">دي الصلاحيات المطبّقة فعلاً في البرنامج. المدير هو الوحيد اللي بيدخل شاشة المستخدمين والإعدادات.</div>
      <table style="margin-top:10px"><thead><tr><th>الصلاحية</th>${roleKeys.map((k) => `<th style="text-align:center">${esc(r.roles[k] || k)}</th>`).join('')}</tr></thead><tbody>
        ${Object.entries(r.perms || {}).map(([perm, roles]) => `<tr><td>${esc(PERM_AR[perm] || perm)}</td>
          ${roleKeys.map((k) => `<td style="text-align:center">${roles.includes(k) ? '<span class="chip ok">✓</span>' : '<span class="muted">—</span>'}</td>`).join('')}</tr>`).join('')}
        <tr><td>يشوف التكلفة والربح</td>${roleKeys.map((k) => `<td style="text-align:center">${['admin', 'pharmacist'].includes(k) ? '<span class="chip ok">✓</span>' : '<span class="muted">—</span>'}</td>`).join('')}</tr>
      </tbody></table>
    </div>`;
}

const PERM_AR = { sell: 'بيع', return_customer: 'مرتجع عميل', return_supplier: 'مرتجع للمورد', purchase: 'شراء',
  drugs_edit: 'إضافة وتعديل الأصناف', adjust: 'جرد وتسويات المخزون', reports: 'التقارير', users: 'إدارة المستخدمين والإعدادات',
  customers_edit: 'تعديل العملاء', suppliers_edit: 'تعديل الموردين' };

async function userToggle(id, active) {
  const u = (await api('users')).rows.find((x) => x.id === id);
  if (!u) return;
  await run(async () => {
    await api('user_save', { id: u.id, username: u.username, full_name: u.full_name, role: u.role, password: '', active: active ? 0 : 1 });
    toast(active ? 'اتوقف الحساب' : 'اتفعّل الحساب', 'ok');
    usersView();
  });
}

async function userForm(id) {
  const rows = (await api('users')).rows;
  const u = id ? rows.find((x) => x.id === id) : { username: '', full_name: '', role: 'cashier', active: 1 };
  modal(`<h3 style="margin-top:0">${id ? 'تعديل مستخدم' : 'مستخدم جديد'}</h3>
    <label>اسم المستخدم</label><input id="uu" value="${esc(u.username)}">
    <label>الاسم الكامل</label><input id="uf" value="${esc(u.full_name)}">
    <label>الدور</label><select id="ur">${Object.entries(ROLES).map(([k, v]) => `<option value="${k}" ${u.role === k ? 'selected' : ''}>${v}</option>`).join('')}</select>
    <label>كلمة المرور ${id ? '(اتركها فارغة لعدم التغيير)' : ''}</label><input id="up" type="password" autocomplete="new-password">
    ${id ? `<label><input type="checkbox" id="ua" ${u.active ? 'checked' : ''} style="width:auto"> مفعّل</label>` : ''}
    <div class="row" style="margin-top:12px"><button class="b pri" id="uGo">حفظ</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
  $('uGo').onclick = () => run(async () => {
    await api('user_save', {
      id: id || 0, username: $('uu').value, full_name: $('uf').value, role: $('ur').value,
      password: $('up').value, active: id ? ($('ua').checked ? 1 : 0) : 1,
    });
    closeModal(); toast('تم الحفظ', 'ok'); usersView();
  });
}

/* ---------------------------------------------------------------- reports */

const dayInputs = () => {
  const t = new Date();
  const iso = (d) => d.toISOString().slice(0, 10);
  return { first: iso(new Date(t.getFullYear(), t.getMonth(), 1)), today: iso(t) };
};

async function reportsView() {
  const { first, today } = dayInputs();
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">التقارير</h2><span class="spacer"></span>
        <input id="rf" type="date" value="${first}" style="max-width:170px">
        <input id="rt" type="date" value="${today}" style="max-width:170px">
        <button class="b pri" id="rGo">اعرض</button>
        <button class="b" id="rPrint">طباعة</button>
      </div>
      <div id="rsum" style="margin-top:12px" class="muted">...</div>
    </div>
    <div class="card" id="owedCard"></div>
    <div class="card"><div class="row"><h2 style="margin:0">الأكثر مبيعاً</h2><span class="spacer"></span>
      <button class="sm" id="rByQty">بالكمية</button> <button class="sm" id="rByVal">بالمبلغ</button></div>
      <div id="rtop" style="margin-top:10px" class="muted">...</div></div>
    <div class="card"><h2>يوم بيوم</h2><div id="rdays" class="muted">...</div></div>`;
  S.report = { by: 'qty' };
  (async () => {
    const owed = await run(() => api('report_owed'));
    if (!owed || !$('owedCard')) return;
    $('owedCard').innerHTML = `<h2 style="margin:0">علينا للموردين <span class="chip bad">${money(owed.total)} ج.م</span></h2>
      <div class="muted small">${owed.count} مورد عليهم فلوس. الرقم من دفتر الموردين مباشرة، مش عمود محفوظ.</div>
      ${owed.rows.length ? `<table style="margin-top:8px"><thead><tr><th>المورد</th><th class="num">عليه</th></tr></thead><tbody>
        ${owed.rows.map((x) => `<tr><td>${esc(x.name)}</td><td class="num">${money(x.balance)}</td></tr>`).join('')}</tbody></table>` : ''}`;
  })();
  const load = async () => {
    const from = $('rf').value, to = $('rt').value;
    const [sum, top] = await Promise.all([
      run(() => api('report_sales', { from, to })),
      run(() => api('report_top', { from, to, by: S.report.by, limit: 20 })),
    ]);
    if (!sum || !top) return;
    S.report.sum = sum; S.report.top = top.rows;
    const card = (k, v, cls) => `<div class="stat"><div class="k">${k}</div><div class="v ${cls || ''}">${v}</div></div>`;
    $('rsum').innerHTML = `<div class="grid cols-4">
      ${card('المبيعات', money(sum.revenue))}
      ${'profit' in sum ? card('الربح', money(sum.profit), 'ok') : ''}
      ${'margin_pct' in sum ? card('نسبة الربح', sum.margin_pct + '%') : ''}
      ${card('فواتير', sum.invoices)}
      ${card('وحدات', sum.units)}
      ${card('خصم ممنوح', money(sum.discount))}
      ${card('مرتجعات', money(sum.returns))}
    </div>`;
    $('rtop').innerHTML = top.rows.length ? `<table><thead><tr><th>الصنف</th><th class="num">الكمية</th><th class="num">المبلغ</th>${'profit' in (top.rows[0] || {}) ? '<th class="num">الربح</th>' : ''}</tr></thead><tbody>
      ${top.rows.map((x) => `<tr><td>${esc(x.name_en)}<br><small class="muted">${esc(x.name_ar || '')}</small></td>
        <td class="num">${x.qty}</td><td class="num">${money(x.revenue)}</td>
        ${'profit' in x ? `<td class="num">${money(x.profit)}</td>` : ''}</tr>`).join('')}
    </tbody></table>` : '<div class="muted">مفيش مبيعات في الفترة دي.</div>';
    $('rdays').innerHTML = sum.days.length ? `<table><thead><tr><th>اليوم</th><th class="num">المبيعات</th><th class="num">فواتير</th><th class="num">وحدات</th></tr></thead><tbody>
      ${sum.days.map((d) => `<tr><td>${esc(d.date)}</td><td class="num">${money(d.revenue)}</td><td class="num">${d.invoices}</td><td class="num">${d.units}</td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">مفيش حركة.</div>';
  };
  $('rGo').onclick = load;
  $('rByQty').onclick = () => { S.report.by = 'qty'; load(); };
  $('rByVal').onclick = () => { S.report.by = 'value'; load(); };
  $('rPrint').onclick = () => { if (S.report.sum) printReport(S.report); };
  load();
}

function printReport(r) {
  const s = r.sum;
  const rows = r.top.map((x) => `<tr><td>${esc(x.name_en)}</td><td>${x.qty}</td><td>${money(x.revenue)}</td></tr>`).join('');
  $('print').innerHTML = `<div style="width:80mm;font-family:Tahoma;font-size:12px;padding:2mm">
    ${printHead()}
    <div style="text-align:center">تقرير من ${esc(s.from)} إلى ${esc(s.to)}</div>
    <hr>
    <div style="display:flex;justify-content:space-between"><span>المبيعات</span><span>${money(s.revenue)}</span></div>
    ${'profit' in s ? `<div style="display:flex;justify-content:space-between"><span>الربح</span><span>${money(s.profit)}</span></div>` : ''}
    <div style="display:flex;justify-content:space-between"><span>فواتير</span><span>${s.invoices}</span></div>
    <div style="display:flex;justify-content:space-between"><span>خصم</span><span>${money(s.discount)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>مرتجعات</span><span>${money(s.returns)}</span></div>
    <hr>
    <div style="font-weight:700;margin-bottom:4px">الأكثر مبيعاً</div>
    <table style="width:100%;font-size:11px"><thead><tr><th>الصنف</th><th>كمية</th><th>مبلغ</th></tr></thead><tbody>${rows}</tbody></table>
  </div>`;
  doPrint(0);
}

/* ---------------------------------------------------------------- shift */

async function shiftView() {
  const s = await run(() => api('shift_current'));
  if (!s) return;
  const card = (k, v, cls) => `<div class="stat"><div class="k">${k}</div><div class="v ${cls || ''}">${v}</div></div>`;
  $('main').innerHTML = `
    <div class="card">
      <div class="row"><h2 style="margin:0">الوردية المفتوحة</h2><span class="spacer"></span>
        <span class="muted small">من ${esc(s.from)} · ${s.hours_open} ساعة</span>
        ${s.hours_open > s.max_hours ? `<span class="chip warn">مفتوحة أكتر من ${s.max_hours} ساعة</span>` : ''}
        <button class="b pri" id="shClose">تقفيل الوردية</button></div>
      <div class="grid cols-4" style="margin-top:12px">
        ${card('مبيعات الوردية', money(s.revenue))}
        ${'profit' in s ? card('الربح', money(s.profit), 'ok') : ''}
        ${card('فواتير', s.invoices)}
        ${card('خصم ممنوح', money(s.discount))}
        ${card('مرتجعات', money(s.returns))}
        ${card('على حساب عملاء', money(s.credit))}
        ${card('كاش متوقع في الدرج', money(s.cash_expected))}
        ${card('كارت متوقع', money(s.card_expected))}
      </div>
      <div style="margin-top:12px">${s.list.length ? `<table><thead><tr><th>الفاتورة</th><th>الوقت</th><th class="num">الصافي</th></tr></thead><tbody>
        ${s.list.map((x) => `<tr><td>${esc(x.ref)}</td><td>${esc((x.at || '').slice(11, 16))}</td><td class="num">${money(x.net)}</td></tr>`).join('')}
      </tbody></table>` : '<div class="muted">مفيش فواتير في الوردية دي لسه.</div>'}</div>
    </div>`;
  const closeShift = (payload) => run(async () => {
    const r = await api('shift_close', payload || {});
    closeModal(); toast('اتقفلت الوردية #' + r.id, 'ok');
    printShift(r);
    shiftView();
  });
  $('shClose').onclick = () => {
    if (!s.count_cash) { closeShift({}); return; }
    modal(`<h3 style="margin-top:0">تقفيل الوردية</h3>
      <div class="muted small">عدّ النقدية اللي في الدرج، واقرأ إجمالي الشغل من ماكينة الكارت واكتبه. المتوقع تقديري: كاش ${money(s.cash_expected)} ج.م · كارت ${money(s.card_expected)} ج.م. الفرق بيتسجل ويطبع.</div>
      <label>النقدية المعدودة في الدرج (ج.م)</label><input id="shCash" inputmode="decimal" value="${(s.cash_expected / 100).toFixed(2)}">
      <label>إجمالي ماكينة الكارت (ج.م)</label><input id="shCard" inputmode="decimal" value="${(s.card_expected / 100).toFixed(2)}">
      <div class="muted small">لو الماكينة مش مستخدمة سيبه 0.</div>
      <div class="row" style="margin-top:12px"><button class="b pri" id="shOk">اقفل الوردية</button><span class="spacer"></span><button class="b" onclick="closeModal()">إلغاء</button></div>`);
    $('shOk').onclick = () => closeShift({ counted_cash: $('shCash').value, counted_card: $('shCard').value });
  };
}

function printShift(s) {
  $('print').innerHTML = `<div style="width:80mm;font-family:Tahoma;font-size:12px;padding:2mm">
    ${printHead()}
    <div style="text-align:center">تقفيل وردية ${s.id ? '#' + s.id : ''}</div>
    <div style="text-align:center">${esc(s.from)} → ${esc(s.to)}</div>
    <hr>
    <div style="display:flex;justify-content:space-between"><span>المبيعات</span><span>${money(s.revenue)}</span></div>
    ${'profit' in s ? `<div style="display:flex;justify-content:space-between"><span>الربح</span><span>${money(s.profit)}</span></div>` : ''}
    <div style="display:flex;justify-content:space-between"><span>فواتير</span><span>${s.invoices}</span></div>
    <div style="display:flex;justify-content:space-between"><span>خصم</span><span>${money(s.discount)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>مرتجعات</span><span>${money(s.returns)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>على حساب عملاء</span><span>${money(s.credit)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>كاش متوقع</span><span>${money(s.cash_expected)}</span></div>
    <div style="display:flex;justify-content:space-between"><span>كارت متوقع</span><span>${money(s.card_expected)}</span></div>
    ${s.cash_refunds ? `<div style="display:flex;justify-content:space-between"><span>مرتجع كاش</span><span>−${money(s.cash_refunds)}</span></div>` : ''}
    ${s.counted_cash !== null && s.counted_cash !== undefined ? `<hr>
      <div style="display:flex;justify-content:space-between"><span>الدرج: المعدود</span><span>${money(s.counted_cash)}</span></div>
      <div style="display:flex;justify-content:space-between;font-weight:700"><span>فرق الدرج</span><span dir="ltr">${s.cash_diff === 0 ? 'مطابق' : (s.cash_diff > 0 ? '+' : '−') + money(Math.abs(s.cash_diff))}</span></div>` : ''}
    ${s.counted_card !== null && s.counted_card !== undefined ? `<div style="display:flex;justify-content:space-between"><span>الماكينة: المعدود</span><span>${money(s.counted_card)}</span></div>
      <div style="display:flex;justify-content:space-between;font-weight:700"><span>فرق الماكينة</span><span dir="ltr">${s.card_diff === 0 ? 'مطابق' : (s.card_diff > 0 ? '+' : '−') + money(Math.abs(s.card_diff))}</span></div>` : ''}
    <hr>
    <div style="text-align:center;margin-top:6px">توقيع المستلم: ................</div>
  </div>`;
  doPrint(80);
}

/* ---------------------------------------------------------------- settings */

async function settingsView() {
  const s = await run(() => api('settings'));
  if (!s) return;
  $('main').innerHTML = `
    <div class="grid cols-2" style="align-items:start">
    <div class="card">
      <h2>بيانات الصيدلية</h2>
      <div class="muted small">دي اللي بتطبع في رأس كل فاتورة وإيصال، وفي آخر الفاتورة كمان.</div>
      <label>اسم الصيدلية</label><input id="sname" maxlength="80" value="${esc(s.pharmacy_name)}">
      <label>العنوان</label><input id="saddr" maxlength="160" value="${esc(s.pharmacy_address)}">
      <label>التليفون</label><input id="sphone" maxlength="40" dir="ltr" value="${esc(s.pharmacy_phone)}">
      <label>الرقم الضريبي للصيدلية</label><input id="stax" maxlength="30" dir="ltr" value="${esc(s.tax_id || '')}" placeholder="مثال: 123-456-789">
      <label>السجل التجاري</label><input id="scr" maxlength="30" dir="ltr" value="${esc(s.commercial_register || '')}">
      <label>ضريبة القيمة المضافة (%)</label><input id="svat" type="number" min="0" max="100" value="${esc(s.vat_pct || '0')}">
      <div class="muted small" style="margin-top:6px">الأدوية في مصر معفاة غالبًا، فسيبها 0 لو كده. الأسعار في البرنامج هي اللي العميل بيدفعها، فالضريبة بتتحسب جزء منها مش زيادة عليها، وبتظهر لوحدها في الفاتورة الضريبية.</div>
      <label>نص آخر الفاتورة</label><input id="sfoot" maxlength="200" value="${esc(s.receipt_footer)}">
      <label>توقيت الصيدلية</label>
      <select id="stz">${['Africa/Cairo', 'Africa/Alexandria', 'Asia/Riyadh', 'Asia/Dubai', 'Europe/London', 'UTC']
        .concat([s.timezone]).filter((x, i, a) => a.indexOf(x) === i)
        .map((z) => `<option ${s.timezone === z ? 'selected' : ''}>${z}</option>`).join('')}</select>
      <div class="muted small" style="margin-top:6px">الساعة اللي بتظهر على الفاتورة والملصقات، وحدود اليوم وتقفيل الوردية. البيانات محفوظة بتوقيت UTC زي ما هي، والتحويل بيحصل وقت العرض بس.</div>
      <div class="row" style="margin-top:12px"><button class="b pri" id="sIdGo">حفظ البيانات</button></div>
    </div>
    <div class="card">
      <h2>التنبيهات</h2>
      <label>تنبيه الصلاحية قبل (يوم)</label><input id="sed" type="number" min="1" max="730" value="${esc(s.near_expiry_days)}">
      <label>تنبيه النواقص: كمية تكفي أقل من (يوم)</label><input id="slow" type="number" min="0" max="180" value="${esc(s.low_stock_days)}">
      <div class="muted small" style="margin-top:6px">بنحسبها من اللي اتباع فعلاً في آخر 30 يوم. اكتب 0 لو مش عايز التنبيه ده. اقتراح الطلبية بيستخدم نفس الرقم.</div>
      <label>أقصى نسبة خصم للكاشير والصيدلي (%)</label><input id="sdisc" type="number" min="0" max="100" value="${esc(s.max_discount_pct)}">
      <div class="muted small" style="margin-top:6px">الكاشير ما ينفعش يخصم أكتر من كده، وما ينفعش يغيّر سعر الصنف عن السعر الرسمي. المدير يقدر يعدّي الحد، وبيتسجل في سجل التدقيق.</div>
      <div class="row" style="margin-top:12px"><button class="b pri" id="sGo">حفظ التنبيهات</button></div>
    </div>
    <div class="card">
      <h2>الورديات</h2>
      <label>تنبيه لو الوردية فضلت مفتوحة أكتر من (ساعة)</label><input id="shmax" type="number" min="1" max="48" value="${esc(s.shift_max_hours)}">
      <label><input type="checkbox" id="shcash" ${s.shift_count_cash === '1' ? 'checked' : ''} style="width:auto"> عدّ النقدية في الدرج عند تقفيل الوردية</label>
      <div class="muted small" style="margin-top:6px">المتوقع في الدرج تقديري: مبيعات الوردية ناقص اللي اتحط على حساب عميل. الفرق بينه وبين المعدود بيتسجل ويطبع في إيصال التقفيل.</div>
      <div class="row" style="margin-top:12px"><button class="b pri" id="shGo">حفظ الورديات</button></div>
    </div>
    </div>
    <div class="card" style="max-width:720px">
      <h2>النسخ الاحتياطي</h2>
      <div class="muted small">البرنامج بياخد نسخة من البيانات لوحده أول ما حد يفتحه كل يوم. النسخة ملف واحد سليم بيتفتح ويتفحص قبل ما تتحفظ.</div>
      <div class="row" style="margin-top:10px">
        <button class="b pri" id="bkGo">نسخة احتياطية الآن</button>
        <span class="spacer"></span>
        <span class="muted small" id="bkdir" dir="ltr"></span>
      </div>
      <div id="bkrows" style="margin-top:10px" class="muted small">...</div>
      <div class="muted small" style="margin-top:10px">الاستعادة من سطر الأوامر (والبرنامج مقفول):
        <code dir="ltr">php artisan pharmacy:backups</code> تشوف النسخ، و<code dir="ltr">php artisan pharmacy:restore &lt;file&gt;</code> ترجّع نسخة. البرنامج بيحتفظ بالنسخة القديمة قبل الاستعادة.</div>
    </div>
    <div class="card" style="max-width:720px">
      <h2>مسح الباركود بالموبايل</h2>
      <div id="phonebox" class="muted small">...</div>
    </div>
    <div class="card" style="max-width:720px">
      <h2>استيراد مخزون افتتاحي من Excel</h2>
      <div class="muted small">ضع الملف على جهاز الصيدلية ثم اكتب مساره هنا. المعاينة بتكتب تقرير بالصفوف اللي محتاجة مراجعة من غير ما تستورد حاجة.</div>
      <label>مسار الملف</label><input id="impf" placeholder="C:\\Users\\اسمك\\Downloads\\stock.xlsx" dir="ltr">
      <div class="row" style="margin-top:12px"><button class="b" id="impPrev">معاينة</button><button class="b pri" id="impGo">استيراد</button></div>
      <div id="impout" style="margin-top:10px"></div>
    </div>`;
  const saveSettings = (payload) => run(async () => {
    S.settings = await api('settings_save', payload);
    toast('تم الحفظ', 'ok');
  });
  $('sIdGo').onclick = () => saveSettings({ pharmacy_name: $('sname').value, pharmacy_address: $('saddr').value,
    pharmacy_phone: $('sphone').value, receipt_footer: $('sfoot').value, timezone: $('stz').value,
    tax_id: $('stax').value, commercial_register: $('scr').value, vat_pct: $('svat').value });
  $('sGo').onclick = () => saveSettings({ near_expiry_days: $('sed').value, low_stock_days: $('slow').value,
    max_discount_pct: $('sdisc').value });
  $('shGo').onclick = () => saveSettings({ shift_max_hours: $('shmax').value, shift_count_cash: $('shcash').checked ? 1 : 0 });
  const loadBackups = async () => {
    const r = await run(() => api('backups'));
    if (!r) return;
    $('bkdir').textContent = 'المكان: ' + r.dir;
    $('bkrows').innerHTML = r.rows.length ? `<table><thead><tr><th>النسخة</th><th>الوقت</th><th class="num">الحجم</th></tr></thead><tbody>
      ${r.rows.slice(0, 8).map((x) => `<tr><td>${esc(x.name)}</td><td>${esc(x.at)}</td><td class="num">${(x.bytes / 1048576).toFixed(1)} MB</td></tr>`).join('')}
    </tbody></table>` : '<div class="muted">مفيش نسخ لسه. اضغط نسخة احتياطية الآن.</div>';
  };
  $('bkGo').onclick = () => run(async () => {
    const r = await api('backup_now');
    toast('تمت النسخة: ' + r.name, 'ok');
    loadBackups();
  });
  loadBackups();
  api('phone_info').then((p) => {
    const box = $('phonebox');
    if (!box) return;
    if (!p.url) {
      box.innerHTML = `عشان تستخدم كاميرا التليفون في قراءة الباركود، شغّل البرنامج بالأمر:
        <code>php artisan pharmacy:serve --phone</code><br>وبعدين افتح الرابط اللي هيظهر على التليفون (نفس شبكة الواي فاي).`;
      return;
    }
    box.innerHTML = `<div class="row" style="align-items:flex-start;gap:14px">
      <div id="qr" style="background:#fff;padding:6px;border:1px solid var(--line);border-radius:8px"></div>
      <div>
        <div>افتح الرابط ده على التليفون (نفس شبكة الواي فاي):</div>
        <div style="font-size:16px;font-weight:700;direction:ltr;margin:4px 0">${esc(p.url)}</div>
        <div>${p.alive ? '<span class="chip ok">السيرفر شغال</span>' : '<span class="chip warn">السيرفر مش شغال دلوقتي، شغّله بالأمر pharmacy:serve --phone</span>'}</div>
        <div style="margin-top:6px">المتصفح هيحذّر من الشهادة: Advanced / متقدم ← المتابعة. ده طبيعي.</div>
      </div></div>`;
    try { new QRCode($('qr'), { text: p.url, width: 132, height: 132, correctLevel: QRCode.CorrectLevel.M }); } catch (e) {}
  }).catch(() => {});
  $('impPrev').onclick = () => run(async () => {
    const r = await api('import_preview', { file: $('impf').value.trim() });
    $('impout').innerHTML = `<div class="chip">صفوف: ${r.rows}</div> <div class="chip ok">متطابق: ${r.matched}</div>
      <div class="chip warn">مراجعة: ${r.review}</div> <div class="chip bad">غير موجود: ${r.unmatched}</div>
      <div class="small muted" style="margin-top:6px">التقرير: ${esc(r.report)}</div>`;
  });
  $('impGo').onclick = () => run(async () => {
    const r = await api('import_commit', { file: $('impf').value.trim() });
    toast('تم استيراد ' + r.imported + ' صنف', 'ok');
    $('impout').innerHTML = `<div class="chip ok">تم الاستيراد ${r.imported} · إجمالي ${money(r.total)}</div>`;
  });
}

/* -------------------------------------------------------------------- boot */

async function boot() {
  const me = await fetch('/api/me', { headers: { 'Accept': 'application/json' } });
  if (me.ok) {
    const j = await me.json();
    S.user = j.user; S.settings = j.settings || {};
    shell();
  } else {
    loginView();
  }
}

boot();
