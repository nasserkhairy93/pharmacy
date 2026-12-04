// Item 5: the prescription photo on the invoice, on the real screen, and its printed page.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa18 RX=/tmp/rx-sample.png node qa/prescription.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const RX = process.env.RX || '/tmp/rx-sample.png';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 1000 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'admin');
  await p.type('#loginForm input[name=p]', 'pharm1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await p.evaluate(() => { window.print = () => {}; });

  // stock for a sale
  await p.evaluate(async () => {
    const d = (await api('drugs', { q: 'AUGMENTIN 625 MG 14 TABS', limit: 1 })).rows[0];
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
    if (have < 3) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'RX5-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 10, batch_no: 'Z' + Date.now(), expiry: '2027-11', cost: '70.00' }] });
    }
  });

  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);

  await tab('بيع');
  await sleep(1500);
  await p.evaluate(() => { const q = document.getElementById('q'); q.value = 'AUGMENTIN'; q.dispatchEvent(new Event('input')); });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
  await sleep(900);
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  console.log('[sale]', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('[modal] has photo button:', await p.evaluate(() => !!document.getElementById('rxUp')));

  // attach the photo through the file input, the way a phone camera would
  const input = await p.$('#rxFile');
  await input.uploadFile(RX);
  await sleep(2500);
  console.log('[upload] toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('[upload] thumbnails:', await p.evaluate(() => document.querySelectorAll('#rxShot img').length));
  console.log('[upload] note:', await p.evaluate(() => document.getElementById('rxShot').innerText.replace(/\n+/g, ' | ')));
  await p.screenshot({ path: OUT + '/rx5-1-invoice.png' });

  // print it for real
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => { const b = [...document.querySelectorAll('#rxShot button')].find((x) => x.textContent.trim() === 'طباعة'); b.click(); });
  await sleep(1500);
  console.log('[print] calls:', await p.evaluate(() => window.__printed));
  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/rx5-2-print.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:40px auto auto 40px;background:#fff;border:1px solid #333;z-index:99;max-height:820px;overflow:hidden';
  });
  await p.screenshot({ path: OUT + '/rx5-3-printed.png' });

  const url = await p.evaluate(() => { const i = document.querySelector('#rxShot img'); return i ? i.getAttribute('src') : null; });
  console.log('[photo] url:', url);
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
