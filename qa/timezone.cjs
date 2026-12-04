// Item 8: the clock on the wall. The receipt, the invoice and the day report all show Cairo time.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa21 node qa/timezone.cjs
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

  console.log('[utc now]', new Date().toISOString().slice(0, 16));

  // the settings screen carries the clock
  await p.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'الإعدادات'); t.click(); });
  await sleep(1500);
  console.log('[settings] timezone select:', await p.evaluate(() => {
    const s = document.getElementById('stz');
    return s ? s.value + ' / ' + s.options.length + ' options' : 'MISSING';
  }));
  await p.screenshot({ path: OUT + '/tz8-1-settings.png' });

  // sell something and read the receipt it prints
  await p.evaluate(async () => {
    const d = (await api('drugs', { q: 'AUGMENTIN', limit: 1 })).rows[0];
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
    if (have < 2) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'TZ8-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 10, batch_no: 'T' + Date.now(), expiry: '2027-11', cost: '70.00' }] });
    }
  });
  await p.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'بيع'); t.click(); });
  await sleep(1200);
  await p.evaluate(() => { const q = document.getElementById('q'); q.value = 'AUGMENTIN'; q.dispatchEvent(new Event('input')); });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
  await sleep(700);
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  const receipt = await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 200));
  console.log('[receipt]', receipt);
  console.log('[print] calls:', await p.evaluate(() => window.__printed));
  console.log('[invoice] header:', await p.evaluate(() => (document.querySelector('#modal .muted') || {}).innerText || ''));
  await p.screenshot({ path: OUT + '/tz8-2-invoice.png' });

  // today's numbers should count that sale on the local day
  const today = await p.evaluate(async () => {
    const d = await api('daily', {});
    return { day: d.date, invoices: d.invoices, revenue: d.revenue };
  });
  console.log('[daily]', JSON.stringify(today));

  // the same sale, read from the API: the hour on the wall
  const sale = await p.evaluate(async () => {
    const s = (await api('sales', { limit: 1 })).rows[0];
    return { ref: s.ref, at: s.at };
  });
  console.log('[sale]', JSON.stringify(sale));

  // show the printed receipt as paper
  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/tz8-3-receipt.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:30px auto auto 30px;background:#fff;border:1px solid #333;z-index:99';
  });
  await p.screenshot({ path: OUT + '/tz8-4-receipt.png' });

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
