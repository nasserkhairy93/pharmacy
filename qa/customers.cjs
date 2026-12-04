// Customer file, a credit sale from the counter, and the statement.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa12 node qa/customers.cjs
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

  const seeded = await p.evaluate(async () => {
    const d = await api('drugs', { q: 'PANADOL ADVANCE 500 MG 24', limit: 1 });
    const drug = d.rows[0];
    await api('purchase_save', { supplier: 'مورد تجريبي', supplier_invoice_no: 'QA-CUST', invoice_date: '2026-12-04',
      lines: [{ drug_id: drug.id, qty: 30, batch_no: 'QA1', expiry: '2027-12', cost: '5.00' }] });
    return drug;
  });
  console.log('drug:', seeded.name_en, seeded.id);

  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);

  // 1. a new customer file
  await tab('العملاء');
  await sleep(1200);
  await p.evaluate(() => { const b = [...document.querySelectorAll('#main button')].find((x) => x.textContent.includes('عميل جديد')); if (b) b.click(); });
  await sleep(800);
  await p.evaluate(() => {
    document.getElementById('cn').value = 'أبو محمد';
    document.getElementById('cp').value = '01001234567';
    document.getElementById('cl').value = '200';
    document.getElementById('cnote').value = 'جيران الصيدلية';
  });
  await p.evaluate(() => document.getElementById('cGo').click());
  await sleep(1500);
  console.log('toast1:', await p.evaluate(() => document.getElementById('toast').textContent));
  await p.screenshot({ path: OUT + '/cust-1-file.png' });

  // 2. a credit sale from the counter
  await tab('بيع');
  await sleep(1200);
  await p.evaluate((n) => {
    const q = document.getElementById('q');
    q.value = n;
    q.dispatchEvent(new Event('input'));
  }, seeded.name_en);
  await sleep(1800);
  await p.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(1200);
  await p.evaluate(() => {
    const c = document.getElementById('cust');
    c.value = 'أبو';
    c.dispatchEvent(new Event('input'));
  });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#custResults .r'); if (r) r.click(); });
  await sleep(600);
  await p.evaluate(() => { document.getElementById('credit').click(); });
  await sleep(600);
  await p.screenshot({ path: OUT + '/cust-2-sale.png' });
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  console.log('toast2:', await p.evaluate(() => document.getElementById('toast').textContent));

  // 3. the statement
  await tab('العملاء');
  await sleep(1500);
  await p.evaluate(() => { const b = [...document.querySelectorAll('#main button')].find((x) => x.textContent.trim() === 'كشف حساب'); if (b) b.click(); });
  await sleep(1500);
  console.log('statement:', await p.evaluate(() => document.getElementById('mbox').innerText.split('\n').slice(0, 8).join(' | ')));
  await p.screenshot({ path: OUT + '/cust-3-statement.png' });
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
