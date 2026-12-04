// Supplier balance, a payment, the printed statement, and the total owed on the reports screen.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa13 node qa/suppliers.cjs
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
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'admin');
  await p.type('#loginForm input[name=p]', 'pharm1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });

  // a real invoice so the supplier has a balance
  await p.evaluate(async () => {
    const d = await api('drugs', { q: 'PANADOL ADVANCE 500 MG 24', limit: 1 });
    await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'NILE-77', invoice_date: '2026-12-01',
      lines: [{ drug_id: d.rows[0].id, qty: 10, batch_no: 'N1', expiry: '2027-05', cost: '5.00' }] });
  });

  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);

  await tab('الموردين');
  await sleep(1500);
  console.log('list:', await p.evaluate(() => document.getElementById('srows').innerText.split('\n').slice(0, 6).join(' | ')));
  await p.screenshot({ path: OUT + '/sup-1-list.png' });

  // a payment of 30 against the 50
  await p.evaluate(() => { const b = [...document.querySelectorAll('#main button')].find((x) => x.textContent.trim() === 'دفعة'); if (b) b.click(); });
  await sleep(800);
  await p.evaluate(() => {
    document.getElementById('spAmt').value = '30';
    document.getElementById('spMethod').value = 'cash';
    document.getElementById('spNote').value = 'دفعة أولى';
  });
  await p.evaluate(() => document.getElementById('spGo').click());
  await sleep(1500);
  console.log('toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  await p.screenshot({ path: OUT + '/sup-2-after-pay.png' });

  // the statement, and the print path for real
  await p.evaluate(() => { const b = [...document.querySelectorAll('#main button')].find((x) => x.textContent.trim() === 'كشف حساب'); if (b) b.click(); });
  await sleep(1500);
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('ssPrint').click());
  await sleep(800);
  console.log('print calls:', await p.evaluate(() => window.__printed));
  console.log('printed slip:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ')));
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:40px auto auto 40px;background:#fff;border:1px solid #333;z-index:99';
  });
  await p.screenshot({ path: OUT + '/sup-3-printed.png' });
  await p.evaluate(() => { document.getElementById('print').style.cssText = ''; });

  // the reports screen shows the liability
  await tab('التقارير');
  await sleep(2500);
  console.log('owed card:', await p.evaluate(() => (document.getElementById('owedCard') || {}).innerText));
  await p.screenshot({ path: OUT + '/sup-4-reports.png' });
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
