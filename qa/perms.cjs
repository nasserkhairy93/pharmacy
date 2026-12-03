// Real-Chrome check of what a cashier may see and do. Signs in as the cashier, walks the screens
// and tries, through the app's own api() call, the two things the server must refuse.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa4 node qa/perms.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const USER = process.env.USER_NAME || 'cash';
const PASS = process.env.USER_PASS || 'cash1234';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 900 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  p.on('console', (m) => { if (m.type() === 'error') errs.push('console: ' + m.text().slice(0, 200)); });
  p.on('dialog', (d) => d.accept());

  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await sleep(500);
  await p.type('#loginForm input[name=u]', USER);
  await p.type('#loginForm input[name=p]', PASS);
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await sleep(600);
  await p.screenshot({ path: OUT + '/cashier-1-home.png' });

  const clickTab = async (label) => {
    await p.evaluate((l) => {
      const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === l);
      if (b) b.click();
    }, label);
    await sleep(1200);
  };

  await clickTab('المخزون');
  await p.screenshot({ path: OUT + '/cashier-2-stock.png' });

  await clickTab('بيع');
  await p.waitForSelector('#q', { timeout: 10000 });
  // the search box is driven with the same input event a keystroke makes
  await p.evaluate(() => {
    const q = document.getElementById('q');
    q.value = 'BIENADOL';
    q.dispatchEvent(new Event('input'));
  });
  await p.waitForSelector('#results .r', { timeout: 15000 });
  await p.evaluate(() => document.querySelector('#results .r').click());
  await p.waitForSelector('#cart table', { timeout: 15000 });
  await sleep(600);
  // a discount past the admin's limit: the screen clamps it and says so
  await p.evaluate(() => { const d = document.getElementById('disc'); d.value = '30'; d.dispatchEvent(new Event('input')); });
  await sleep(500);
  await p.screenshot({ path: OUT + '/cashier-3-discount-limit.png' });

  // the same 30% straight at the server, and a price below the official one
  const refusals = await p.evaluate(async () => {
    const out = {};
    const id = S.cart[0].drug_id;
    try { await api('sale_save', { lines: [{ drug_id: id, qty: 1, unit_price: money(S.cart[0].price) }], discount_pct: 30, customer: '' }); out.discount = 'SAVED (wrong)'; }
    catch (e) { out.discount = e.message; }
    try { await api('sale_save', { lines: [{ drug_id: id, qty: 1, unit_price: '5.00' }], discount_pct: 0, customer: '' }); out.price = 'SAVED (wrong)'; }
    catch (e) { out.price = e.message; }
    toast(out.discount, 'bad');
    return out;
  });
  await sleep(600);
  await p.screenshot({ path: OUT + '/cashier-4-server-refuses-discount.png' });

  await p.evaluate((m) => toast(m, 'bad'), refusals.price);
  await sleep(400);
  await p.screenshot({ path: OUT + '/cashier-5-server-refuses-price.png' });

  // a sale at the official price goes through, and the invoice shows no cost
  await p.evaluate(() => { const d = document.getElementById('disc'); d.value = '0'; d.dispatchEvent(new Event('input')); });
  await sleep(300);
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2400);
  await p.screenshot({ path: OUT + '/cashier-6-invoice.png' });

  console.log('refusals:', JSON.stringify(refusals));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
