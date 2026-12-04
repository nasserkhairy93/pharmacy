// Item 10: the drawer and the card machine — split payment, the shift's two totals, and the close receipt.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa24 node qa/drawer.cjs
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

  console.log('[seed]', await p.evaluate(async () => {
    const d = (await api('drugs', { q: 'PANADOL', limit: 1 })).rows[0];
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
    if (have < 6) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'DR10-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 20, batch_no: 'D' + Date.now(), expiry: '2027-11', cost: '20.00' }] });
    }
    return d.name_en + ' have=' + have;
  }));

  const tab = async (name) => {
    await p.evaluate((n) => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n); if (t) t.click(); }, name);
    await sleep(1500);
  };

  const sell = async (pay, cardAmount) => {
    await tab('بيع');
    await p.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
    await sleep(1500);
    await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
    await sleep(800);
    await p.evaluate((k) => { const b = document.querySelector(`#totals button[data-pay="${k}"]`); if (b) b.click(); }, pay);
    await sleep(500);
    if (pay === 'mixed' && cardAmount) {
      await p.evaluate((v) => { const i = document.getElementById('cardAmt'); i.value = v; i.dispatchEvent(new Event('input')); }, cardAmount);
      await sleep(300);
    }
    await p.evaluate(() => document.getElementById('saveSale').click());
    await sleep(2500);
    return p.evaluate(() => ({
      toast: document.getElementById('toast').textContent,
      paper: document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 240),
    }));
  };

  console.log('[card sale]', JSON.stringify(await sell('card')));
  console.log('[mixed sale]', JSON.stringify(await sell('mixed', '30.00')));
  await p.screenshot({ path: OUT + '/draw10-1-sell.png' });

  await tab('الوردية');
  console.log('[shift] cards:', await p.evaluate(() => document.querySelector('#main .grid').innerText.replace(/\n+/g, ' | ')));
  await p.screenshot({ path: OUT + '/draw10-2-shift.png' });

  const expected = await p.evaluate(async () => {
    const s = await api('shift_current');
    return { cash: s.cash_expected, card: s.card_expected, invoices: s.invoices };
  });
  console.log('[expected]', JSON.stringify(expected));

  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('shClose').click());
  await sleep(1200);
  console.log('[dialog] text:', await p.evaluate(() => document.getElementById('mbox').innerText.replace(/\n+/g, ' | ').slice(0, 260)));
  // the machine is five pounds short of what the till expects
  await p.evaluate((card) => { document.getElementById('shCard').value = card; }, ((expected.card - 500) / 100).toFixed(2));
  await p.screenshot({ path: OUT + '/draw10-3-close.png' });
  await p.evaluate(() => document.getElementById('shOk').click());
  await sleep(2500);
  console.log('[close] toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('[print] calls:', await p.evaluate(() => window.__printed));
  console.log('[paper] text:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 600)));
  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/draw10-4-close.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:30px auto auto 30px;background:#fff;border:1px solid #333;z-index:99';
  });
  await p.screenshot({ path: OUT + '/draw10-5-paper.png' });

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
