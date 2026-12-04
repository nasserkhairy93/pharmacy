// Defect hunt against the real running app with the real 25k catalog. Report only, no fixes.
//   BASE=http://127.0.0.1:8161 OUT=/downloads/qa27 node qa/defects.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8161';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const login = async (u, p) => {
    const page = await b.newPage();
    await page.setViewport({ width: 1366, height: 768 });
    await page.goto(BASE, { waitUntil: 'networkidle2' });
    await page.type('#loginForm input[name=u]', u);
    await page.type('#loginForm input[name=p]', p);
    await page.click('#loginForm button');
    await page.waitForSelector('.stat', { timeout: 20000 });
    return page;
  };
  const admin = await login('admin', 'test1234');

  const out = await admin.evaluate(async () => {
    const R = [];
    const probe = async (name, expect, fn) => {
      const t0 = performance.now();
      try { const r = await fn(); R.push({ name, expect, got: 'OK', ms: Math.round(performance.now() - t0), data: r }); }
      catch (e) { R.push({ name, expect, got: 'ERR ' + (e.status || '') + ' ' + e.message, ms: Math.round(performance.now() - t0) }); }
    };
    const find = async (q) => (await api('drugs', { q, limit: 5 })).rows;
    const buy = (id, qty, expiry, cost) => api('purchase_save', { supplier: 'مورد حقيقي', supplier_invoice_no: 'INV' + Math.floor(Math.random() * 1e6),
      invoice_date: '2026-12-04', lines: [{ drug_id: id, qty, batch_no: 'B' + Math.floor(Math.random() * 1e6), expiry, cost }] });

    // users for the role probes
    for (const [u, role] of [['pharma', 'pharmacist'], ['cash', 'cashier']]) {
      try { await api('user_save', { username: u, full_name: u, password: u + '1234', role }); } catch (e) {}
    }

    const aug = (await find('AUGMENTIN'))[0];
    const pan = (await find('PANADOL'))[0];
    const mar = (await find('MAREVAN'))[0];
    const bru = (await find('BRUFEN'))[0];
    R.push({ name: 'catalog hits', expect: 'real drugs', got: 'OK', data: [aug && aug.name_en, pan && pan.name_en, mar && mar.name_en, bru && bru.name_en] });
    if (pan) await buy(pan.id, 40, '2028-06', '3.00');
    if (aug.id) await buy(aug.id, 20, '2027-09', '60.00');
    if (mar) await buy(mar.id, 10, '2028-01', '40.00');
    if (bru) await buy(bru.id, 10, '2028-01', '15.00');

    // ---- money and quantity guards
    await probe('sell qty 999 (over stock)', 'refused 4xx', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 999 }], discount_pct: 0 }));
    await probe('sell qty 0', 'refused 4xx', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 0 }], discount_pct: 0 }));
    await probe('sell qty -5', 'refused 4xx', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: -5 }], discount_pct: 0 }));
    await probe('sell qty 1.5 (fraction)', 'refused or rounded', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 1.5 }], discount_pct: 0 }));
    await probe('sell price 0 override', 'refused or ignored', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 1, price: 0 }], discount_pct: 0 }));
    await probe('discount 90% as admin', 'refused or capped', () => api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 90 }));

    // ---- expired stock
    const exp = (await find('DICLOFENAC'))[0];
    if (exp) {
      try { await buy(exp.id, 5, '2025-01', '10.00'); R.push({ name: 'purchase with past expiry 2025-01', expect: 'warned or refused', got: 'OK accepted', data: 'batch added' }); }
      catch (e) { R.push({ name: 'purchase with past expiry 2025-01', expect: 'warned or refused', got: 'ERR ' + (e.status || '') + ' ' + e.message }); }
      await probe('sell from expired-only drug', 'refused (never sell expired)', () => api('sale_save', { lines: [{ drug_id: exp.id, qty: 1 }], discount_pct: 0 }));
    }
    await probe('purchase qty 0', 'refused', () => buy(pan.id, 0, '2028-01', '3.00'));
    await probe('purchase qty -3', 'refused', () => buy(pan.id, -3, '2028-01', '3.00'));
    await probe('purchase cost 0', 'refused', () => buy(pan.id, 1, '2028-01', '0'));

    // ---- stock adjustment
    await probe('adjust stock to -50', 'refused', () => api('adjust', { drug_id: pan.id, qty: -50, reason: 'اختبار' }));
    await probe('adjust without reason', 'refused', () => api('adjust', { drug_id: pan.id, qty: 1, reason: '' }));

    // ---- destruction over the shelf
    const cand = await api('destroy_candidates');
    if (exp && cand.rows.length) {
      const line = cand.rows[0];
      await probe('destroy more than on hand', 'refused', () => api('destroy_save', { reason: 'expired', witness: 'شاهد', lines: [{ batch_id: line.batch_id || line.id, qty: 9999 }] }));
    }

    // ---- double submit
    const before = (await api('sales', { limit: 1 })).rows.length;
    const body = { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 0 };
    const two = await Promise.allSettled([api('sale_save', body), api('sale_save', body)]);
    R.push({ name: 'double submit same sale (2 parallel)', expect: 'either one invoice or a clear guard',
      got: 'OK', data: two.map((x) => x.status === 'fulfilled' ? 'saved ' + x.value.ref : 'err ' + x.reason.message) });

    // ---- search safety and tolerance
    await probe('search SQL-ish input', 'no error, no rows', async () => ({ rows: (await api('drugs', { q: "' OR 1=1 --", limit: 5 })).rows.length }));
    await probe('search 500 chars', 'no 500', async () => ({ rows: (await api('drugs', { q: 'ب'.repeat(500), limit: 5 })).rows.length }));
    await probe('Arabic typo بنادول', 'finds بانادول', async () => ({ top: (await find('بنادول'))[0]?.name_en || 'none' }));
    await probe('search speed 25k catalog', '<300ms', async () => ({ rows: (await find('amox')) .length }));

    // ---- interactions on the real catalog
    if (mar && bru) await probe('interaction WARFARIN + BRUFEN', 'high bleeding warning', async () => api('interaction_check', { drug_ids: [mar.id, bru.id] }));
    if (aug) await probe('allergy بنسلين + AUGMENTIN', 'allergy warning', async () => api('interaction_check', { drug_ids: [aug.id], allergies: 'بنسلين' }));
    const iso = (await find('ROACCUTANE'))[0] || (await find('ISOTRETINOIN'))[0];
    if (iso) await probe('pregnancy + isotretinoin', 'pregnancy warning', async () => api('interaction_check', { drug_ids: [iso.id], pregnant: 1 }));

    // ---- customers
    await probe('customer name 300 chars', '422 or trimmed', () => api('customer_save', { name: 'ا'.repeat(300), phone: '', credit_limit: 0 }));
    await probe('customer bad phone', '422 Arabic', () => api('customer_save', { name: 'عميل', phone: 'abc', credit_limit: 0 }));
    await probe('customer negative limit', '422', () => api('customer_save', { name: 'عميل', phone: '01000000000', credit_limit: -50 }));

    // ---- returns beyond what was sold
    const last = (await api('sales', { limit: 1 })).rows[0];
    if (last) {
      const s = await api('sale_get', { id: last.id });
      const line = s.lines[0];
      await probe('return more than sold', 'refused', () => api('return_customer', { sale_id: last.id, lines: [{ sale_line_id: line.id, qty: Math.abs(line.qty) + 50 }] }));
    }

    // ---- shift close with no movement is refused only when empty; check the number shape
    await probe('shift_current', 'cash + card expected', async () => { const s = await api('shift_current'); return { cash: s.cash_expected, card: s.card_expected, invoices: s.invoices }; });

    // ---- timings for the slow screens
    for (const [name, fn] of [['dashboard', () => api('dashboard')], ['reports day', () => api('daily', { date: '2026-12-04' })],
      ['stock list', () => api('stock', { limit: 100 })], ['count sheet', () => api('count_sheet', { limit: 300 })]]) {
      const t0 = performance.now(); try { await fn(); } catch (e) {}
      R.push({ name: 'speed ' + name, expect: '<500ms', got: 'OK', ms: Math.round(performance.now() - t0) });
    }
    return R;
  });
  console.log(JSON.stringify(out, null, 0));

  // ---- role permissions through real sessions
  const perms = [];
  for (const [u, p, label] of [['cash', 'cash1234', 'cashier'], ['pharma', 'pharma1234', 'pharmacist']]) {
    const page = await login(u, p);
    const r = await page.evaluate(async () => {
      const t = async (name, fn) => { try { await fn(); return name + ': ALLOWED'; } catch (e) { return name + ': blocked ' + (e.status || '') + ' ' + e.message.slice(0, 40); } };
      return [
        await t('user_save', () => api('user_save', { username: 'x' + Date.now(), full_name: 'x', password: 'x1234567', role: 'admin' })),
        await t('settings_save', () => api('settings_save', { near_expiry_days: 90 })),
        await t('destroy_save', () => api('destroy_save', { reason: 'expired', lines: [] })),
        await t('drug_save', () => api('drug_save', { id: 0, name_en: 'TEST DRUG', price: '1.00' })),
        await t('customer_save', () => api('customer_save', { name: 'عميل ' + Date.now(), phone: '', credit_limit: 0 })),
        await t('supplier_pay', () => api('supplier_pay', { id: 1, amount: '1.00' })),
        await t('backup_now', () => api('backup_now')),
        await t('users list', () => api('users')),
        await t('costs visible on drugs', async () => { const r = await api('drugs', { q: 'PANADOL', limit: 1 }); return JSON.stringify(r.rows[0] || {}).includes('cost'); }),
      ];
    });
    perms.push({ role: label, results: r });
    await page.close();
  }
  // logged out access
  const anon = await b.newPage();
  const anonRes = await anon.evaluate(async () => {
    const r = await fetch('/api/dashboard', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
    return r.status;
  });
  console.log(JSON.stringify({ perms, anonStatus: anonRes }));
  await b.close();
})();
