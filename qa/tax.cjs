// Item 9: the tax invoice, on the real screen and on A4 paper.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa23 node qa/tax.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 1000 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  p.on('dialog', (d) => d.accept());
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'admin');
  await p.type('#loginForm input[name=p]', 'pharm1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await p.evaluate(() => { window.print = () => {}; });

  // the shop's registration numbers and a 14% rate, so the invoice has something to show
  console.log('[settings]', await p.evaluate(async () => {
    await api('settings_save', { tax_id: '214-875-963', commercial_register: 'CR-55219', vat_pct: 14 });
    const s = await api('settings');
    return s.tax_id + ' / ' + s.commercial_register + ' / ' + s.vat_pct + '%';
  }));

  await p.evaluate(async () => {
    const d = (await api('drugs', { q: 'AUGMENTIN', limit: 1 })).rows[0];
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
    if (have < 2) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'TX9-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 10, batch_no: 'X' + Date.now(), expiry: '2027-11', cost: '70.00' }] });
    }
    const c = (await api('customers', { q: 'أحمد', limit: 1 })).rows[0];
    if (c) { S.saleCustomer = { id: c.id, name: c.name }; }
  });

  await p.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'بيع'); t.click(); });
  await sleep(1500);
  await p.evaluate(() => { const q = document.getElementById('q'); q.value = 'AUGMENTIN'; q.dispatchEvent(new Event('input')); });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
  await sleep(700);
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  console.log('[sale]', await p.evaluate(() => document.getElementById('toast').textContent));

  // the invoice modal carries the tax button
  console.log('[modal] tax button:', await p.evaluate(() => {
    const b = [...document.querySelectorAll('#modal button')].find((x) => x.textContent.trim() === 'فاتورة ضريبية');
    if (b) { b.click(); return 'clicked'; }
    return 'MISSING';
  }));
  await sleep(1500);
  console.log('[dialog] text:', await p.evaluate(() => document.getElementById('mbox').innerText.replace(/\n+/g, ' | ').slice(0, 300)));
  await p.evaluate(() => { document.getElementById('btx').value = '998-771-552'; });
  await p.screenshot({ path: OUT + '/tax9-1-dialog.png' });

  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('btxGo').click());
  await sleep(2000);
  console.log('[print] calls:', await p.evaluate(() => window.__printed));
  console.log('[paper] text:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 800)));
  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/tax9-2-invoice.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:20px auto auto 20px;background:#fff;border:1px solid #333;z-index:99;transform:scale(.8);transform-origin:top left';
  });
  await p.screenshot({ path: OUT + '/tax9-3-paper.png' });

  // the buyer's number stuck to the invoice afterwards
  console.log('[saved]', await p.evaluate(async () => {
    const s = (await api('sales', { limit: 1 })).rows[0];
    const t = await api('tax_invoice', { id: s.id });
    return s.ref + ' buyer=' + t.buyer_tax_id + ' net=' + t.net + ' vat=' + t.vat + ' sub=' + t.subtotal;
  }));

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
