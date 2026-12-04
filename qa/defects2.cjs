// Second defect sweep: permissions in real sessions, bad input at the edges, double submits, prints.
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8161';
const OUT = process.env.OUT || '/downloads/qa27';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const session = async (u, p) => {
    const ctx = await b.createBrowserContext();
    const page = await ctx.newPage();
    await page.setViewport({ width: 1366, height: 768 });
    await page.goto(BASE, { waitUntil: 'networkidle2' });
    await page.type('#loginForm input[name=u]', u);
    await page.type('#loginForm input[name=p]', p);
    await page.click('#loginForm button');
    await page.waitForSelector('.stat', { timeout: 20000 });
    return page;
  };

  // ---------- 1. permissions, each in its own clean session
  const perms = [];
  for (const [u, p, label] of [['cash', 'cash1234', 'كاشير'], ['pharma', 'pharma1234', 'صيدلي']]) {
    const page = await session(u, p);
    const r = await page.evaluate(async () => {
      const t = async (name, fn) => { try { const v = await fn(); return name + ' = ALLOWED ' + JSON.stringify(v).slice(0, 60); } catch (e) { return name + ' = blocked ' + (e.status || '') + ' ' + e.message.slice(0, 50); } };
      return [
        await t('user_save', () => api('user_save', { username: 'hack' + Date.now(), full_name: 'hack', password: 'hack12345', role: 'admin' })),
        await t('settings_save', () => api('settings_save', { near_expiry_days: 90 })),
        await t('destroy_save', () => api('destroy_save', { reason: 'expired', lines: [] })),
        await t('drug_save', () => api('drug_save', { id: 0, name_en: 'TEST DRUG X', price: '1.00' })),
        await t('customer_save', () => api('customer_save', { name: 'عميل ' + Date.now(), phone: '', credit_limit: 0 })),
        await t('supplier_pay', () => api('supplier_pay', { id: 1, amount: '1.00' })),
        await t('backup_now', () => api('backup_now')),
        await t('users list', () => api('users')),
        await t('cost in drug row', async () => { const x = await api('drugs', { q: 'PANADOL', limit: 1 }); return Object.keys(x.rows[0] || {}).filter((k) => /cost/.test(k)); }),
        await t('delete prescription', () => api('prescription_delete', { id: 99999 })),
      ];
    });
    perms.push({ role: label, r });
    await page.close();
  }
  const anon = await b.createBrowserContext().then((c) => c.newPage());
  await anon.goto(BASE, { waitUntil: 'domcontentloaded' });
  const anonStatus = await anon.evaluate(async () => (await fetch('/api/dashboard', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })).status);

  // ---------- 2. edge probes as admin
  const admin = await session('admin', 'test1234');
  const edges = await admin.evaluate(async () => {
    const R = [];
    const probe = async (name, expect, fn) => { try { R.push({ name, expect, got: 'OK', data: await fn() }); } catch (e) { R.push({ name, expect, got: 'ERR ' + (e.status || '') + ' ' + e.message.slice(0, 80) }); } };
    const find = async (q) => (await api('drugs', { q, limit: 5 })).rows;
    const pan = (await find('PANADOL'))[0];

    await probe('customer name 300 chars', '422 or trimmed to 128', async () => { const c = await api('customer_save', { name: 'ا'.repeat(300), phone: '', credit_limit: 0 }); return { stored: (await api('customer_get', { id: c.id })).name.length }; });
    await probe('drug name 300 chars', '422 or trimmed', async () => { const d = await api('drug_save', { id: 0, name_en: 'X'.repeat(300), price: '5.00' }); return { stored: (await api('drug_get', { id: d.id })).name_en.length }; });
    await probe('drug negative price', 'refused', () => api('drug_save', { id: 0, name_en: 'NEG PRICE', price: '-5.00' }));
    await probe('drug price 1e9', 'refused or sane', async () => { const d = await api('drug_save', { id: 0, name_en: 'HUGE PRICE', price: '9999999.00' }); return { price: (await api('drug_get', { id: d.id })).price }; });
    await probe('sale with no lines', 'refused', () => api('sale_save', { lines: [], discount_pct: 0 }));
    await probe('sale of drug with no stock', 'refused', async () => { const d = (await find('ZEROSTOCKNODRUG'))[0] || (await api('drug_save', { id: 0, name_en: 'NO STOCK DRUG', price: '10.00' })); return api('sale_save', { lines: [{ drug_id: d.id, qty: 1 }], discount_pct: 0 }); });
    await probe('sale with negative discount', 'refused', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: -20 }));
    await probe('sale with discount 100', 'refused or 0 total', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 100 }));
    await probe('credit sale over the limit', 'refused', async () => { const c = await api('customer_save', { name: 'عميل آجل ' + Date.now(), phone: '', credit_limit: 0 }); return api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 0, customer_id: c.id, credit: true }); });
    await probe('return more than sold (correct keys)', 'refused', async () => {
      const last = (await api('sales', { limit: 1 })).rows[0];
      const s = await api('sale_get', { id: last.id });
      const line = s.lines[0];
      return api('return_customer', { sale_id: last.id, lines: [{ sale_line_id: line.id, qty: 999 }] });
    });
    await probe('return of an already fully returned line', 'refused', async () => {
      const last = (await api('sales', { limit: 1 })).rows[0];
      const s = await api('sale_get', { id: last.id });
      const line = s.lines[0];
      const q = Math.abs(line.qty);
      await api('return_customer', { sale_id: last.id, lines: [{ sale_line_id: line.id, qty: q }] });
      return api('return_customer', { sale_id: last.id, lines: [{ sale_line_id: line.id, qty: 1 }] });
    });
    await probe('duplicate barcode on a second drug', 'refused or allowed', async () => {
      const d1 = await api('drug_save', { id: 0, name_en: 'BARCODE A ' + Date.now(), price: '5.00', barcode: '6221000000011' });
      const d2 = await api('drug_save', { id: 0, name_en: 'BARCODE B ' + Date.now(), price: '5.00', barcode: '6221000000011' });
      const hit = await api('drug_barcode', { barcode: '6221000000011' });
      return { d1: d1.id, d2: d2.id, lookup_returns: hit.name_en || hit.id };
    });
    await probe('user duplicate username', 'refused', () => api('user_save', { username: 'admin', full_name: 'x', password: 'x12345678', role: 'pharmacist' }));
    await probe('demote the last admin', 'refused', async () => { const me = (await api('users')).rows.find((u) => u.username === 'admin'); return api('user_save', { id: me.id, username: 'admin', full_name: 'admin', role: 'cashier' }); });
    await probe('change password with wrong old one', 'refused', () => api('change_password', { old: 'wrong', new: 'newpass123' }));
    await probe('shift close with nothing', 'refused', () => api('shift_close', {}));
    await probe('statement of a customer that does not exist', '404', () => api('customer_statement', { id: 999999 }));
    await probe('tax invoice math 14%', 'base + tax = total', async () => {
      const s = await api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 0 });
      return api('tax_invoice', { id: s.id, vat_pct: 14, tax_id: '123-456-789' });
    });
    await probe('count apply with a wild difference', 'recorded with reason', async () => {
      const st = await api('stock', { limit: 1 });
      const row = st.rows[0];
      return api('count_apply', { lines: [{ batch_id: row.batch_id, new_qty: 100000, reason: 'جرد تجريبي' }] });
    });
    await probe('backup now', 'file created', () => api('backup_now'));
    return R;
  });

  // ---------- 3. UI: double submit, past expiry purchase, fractional qty, long customer name
  await admin.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'sell'); t.click(); });
  await sleep(900);
  const before = await admin.evaluate(() => api('sales', { limit: 100 }).then((r) => r.rows.length));
  await admin.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
  await sleep(900);
  await admin.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(700);
  const qtyStep = await admin.evaluate(() => { const i = document.querySelector('#cart input[type=number]'); return i ? i.getAttribute('step') : 'no qty input'; });
  await admin.evaluate(() => { const b = document.getElementById('saveSale'); b.click(); b.click(); });
  await sleep(2500);
  const after = await admin.evaluate(() => api('sales', { limit: 100 }).then((r) => r.rows.length));
  const toast = await admin.evaluate(() => document.getElementById('toast').textContent);
  await admin.screenshot({ path: OUT + '/ui-double-click.png' });

  // fractional quantity straight into the cart input
  await admin.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'sell'); t.click(); });
  await sleep(900);
  await admin.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
  await sleep(900);
  await admin.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(700);
  const frac = await admin.evaluate(async () => {
    const i = document.querySelector('#cart input[type=number]');
    if (!i) return 'no qty input';
    i.value = '1.5'; i.dispatchEvent(new Event('change'));
    await new Promise((r) => setTimeout(r, 500));
    const cart = JSON.parse(JSON.stringify(S.cart || []));
    return { cartQty: cart[0] && cart[0].qty, totals: (document.getElementById('totals') || {}).innerText };
  });
  await admin.screenshot({ path: OUT + '/ui-fractional-qty.png' });

  // purchase with a past expiry, through the UI
  await admin.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'buy'); t.click(); });
  await sleep(900);
  const pastExpiry = await admin.evaluate(async () => {
    document.getElementById('sup').value = 'مورد تجربة';
    const q = document.getElementById('bq'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input'));
    await new Promise((r) => setTimeout(r, 900));
    const r0 = document.querySelector('#bres .r'); if (r0) r0.click();
    await new Promise((r) => setTimeout(r, 700));
    const rows = document.querySelectorAll('#blines tbody tr');
    const last = rows[rows.length - 1];
    const ins = last.querySelectorAll('input');
    ins[0].value = '5'; ins[0].dispatchEvent(new Event('change'));
    ins[2].value = '2025-01'; ins[2].dispatchEvent(new Event('change'));
    ins[3].value = '5.00'; ins[3].dispatchEvent(new Event('change'));
    document.getElementById('bsave').click();
    await new Promise((r) => setTimeout(r, 2000));
    return document.getElementById('toast').textContent;
  });
  await admin.screenshot({ path: OUT + '/ui-past-expiry.png' });

  console.log(JSON.stringify({ perms, anonStatus, edges, ui: { salesBefore: before, salesAfter: after, doubleClickToast: toast, qtyStep, frac, pastExpiry } }, null, 0));
  await b.close();
})();
