// The four fixes, reproduced on the running app with the real catalog.
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8162';
const OUT = process.env.OUT || '/downloads/qa28';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1366, height: 820 });
  const out = {};
  try {
    await p.goto(BASE, { waitUntil: 'networkidle2' });
    await p.type('#loginForm input[name=u]', 'admin');
    await p.type('#loginForm input[name=p]', 'test1234');
    await p.click('#loginForm button');
    await p.waitForSelector('.stat', { timeout: 20000 });

    out.stock = await p.evaluate(async () => {
      const buy = (id, qty) => api('purchase_save', { supplier: 'مورد', supplier_invoice_no: 'INV' + id, invoice_date: '2026-12-04',
        lines: [{ drug_id: id, qty, batch_no: 'B' + id, expiry: '2028-06', cost: '10.00' }] });
      const find = async (q) => (await api('drugs', { q, limit: 5 })).rows[0];
      const declo = await find('DECLOPHEN 50 MG');
      const rhuma = await find('RHUMAQUICK 50 MG');
      const pan = await find('PANADOL');
      for (const d of [declo, rhuma, pan]) if (d) await buy(d.id, 20);
      return { declo: declo && declo.name_en, rhuma: rhuma && rhuma.name_en, pan: pan && pan.name_en };
    });

    const tab = async (k) => { await p.evaluate((t) => { const x = [...document.querySelectorAll('#tabs button')].find((y) => y.dataset.tab === t); if (x) x.click(); }, k); await sleep(1200); };

    // 1. double click on save
    await tab('sell');
    await p.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
    await sleep(1000);
    await p.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
    await sleep(700);
    const before = await p.evaluate(() => api('sales', { limit: 100 }).then((r) => r.rows.length));
    await p.evaluate(() => { const b2 = document.getElementById('saveSale'); b2.click(); b2.click(); });
    await sleep(2500);
    const after = await p.evaluate(() => api('sales', { limit: 100 }).then((r) => r.rows.length));
    out.fix1 = { invoicesBefore: before, invoicesAfter: after, toast: await p.evaluate(() => document.getElementById('toast').textContent),
      stock: await p.evaluate(() => api('stock', { q: 'PANADOL', limit: 1 }).then((r) => r.rows[0] && r.rows[0].qty_on_hand)) };
    await p.screenshot({ path: OUT + '/after1-double-click.png' });

    // 2. purchase with a past expiry
    await tab('buy');
    out.fix2 = await p.evaluate(async () => {
      document.getElementById('sup').value = 'مورد تجربة';
      const q = document.getElementById('bq'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input'));
      await new Promise((r) => setTimeout(r, 1000));
      const r0 = document.querySelector('#bres .r'); if (r0) r0.click();
      await new Promise((r) => setTimeout(r, 800));
      const rows = document.querySelectorAll('#blines tbody tr');
      const ins = rows[rows.length - 1].querySelectorAll('input');
      ins[0].value = '5'; ins[0].dispatchEvent(new Event('change'));
      ins[2].value = '2025-01'; ins[2].dispatchEvent(new Event('change'));
      ins[3].value = '5.00'; ins[3].dispatchEvent(new Event('change'));
      await new Promise((r) => setTimeout(r, 400));
      return { rowMarked: document.querySelector('#blines').innerText.includes('عدّت') };
    });
    await p.screenshot({ path: OUT + '/after2-expiry-marked.png' });
    await p.evaluate(() => document.getElementById('bsave').click());
    await sleep(2200);
    out.fix2.toast = await p.evaluate(() => document.getElementById('toast').textContent);
    await p.screenshot({ path: OUT + '/after2-expiry-refused.png' });

    // 3. allergy and pregnancy on the customer file
    await tab('customers');
    await p.evaluate(() => { const bt = [...document.querySelectorAll('#main button')].find((x) => /عميل/.test(x.textContent)); if (bt) bt.click(); });
    await sleep(1500);
    out.fix3 = await p.evaluate(async () => {
      document.getElementById('cn').value = 'أم أحمد';
      document.getElementById('cp').value = '01001234567';
      document.getElementById('calg').value = 'بنسلين';
      document.getElementById('cpreg').click();
      document.getElementById('cGo').click();
      await new Promise((r) => setTimeout(r, 1800));
      const c = (await api('customers', { q: 'أم أحمد' })).rows[0];
      return { stored: c && { name: c.name, allergies: c.allergies, pregnant: c.pregnant } };
    });
    await p.screenshot({ path: OUT + '/after3-customer-file.png' });
    await tab('sell');
    await p.evaluate(() => { const c = document.getElementById('cust'); c.value = 'أم أحمد'; c.dispatchEvent(new Event('input')); });
    await sleep(1500);
    await p.evaluate(() => { const r = document.querySelector('#custResults .r[data-id]'); if (r) r.click(); });
    await sleep(1200);
    out.fix3.onInvoice = await p.evaluate(() => ({ allergyBox: document.getElementById('allergy').value, pregnant: document.getElementById('preg').checked }));
    await p.screenshot({ path: OUT + '/after3-allergy-prefill.png' });

    // 4. alternatives after the specs are confirmed
    await tab('drugs');
    await p.evaluate(() => { const bt = [...document.querySelectorAll('#main button')].find((x) => x.textContent.trim() === 'مراجعة المواصفات'); if (bt) bt.click(); });
    await sleep(2200);
    out.fix4 = { review: await p.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 300)) };
    await p.screenshot({ path: OUT + '/after4-spec-review.png' });
    await p.evaluate(() => { const bt = document.getElementById('spAll'); if (bt) bt.click(); });
    await sleep(2500);
    out.fix4.confirmToast = await p.evaluate(() => document.getElementById('toast').textContent);
    await p.evaluate(() => { const q = document.getElementById('dq'); q.value = 'DECLOPHEN 50 MG'; q.dispatchEvent(new Event('input')); });
    await sleep(1500);
    await p.evaluate(() => { const bt = [...document.querySelectorAll('#drows button')].find((x) => x.textContent.trim() === 'بدائل'); if (bt) bt.click(); });
    await sleep(2000);
    out.fix4.dialog = await p.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 400));
    await p.screenshot({ path: OUT + '/after4-alternatives-match.png' });
  } catch (e) { out.fail = String(e).slice(0, 200); }
  console.log(JSON.stringify(out, null, 0));
  await b.close();
})();
