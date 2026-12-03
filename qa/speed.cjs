// The sell screen at speed, as the cashier: quick items, a typed quantity, parking an invoice.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa8 node qa/speed.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 950 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  p.on('dialog', (d) => d.accept());
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'cash');
  await p.type('#loginForm input[name=p]', 'cash1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await p.evaluate(() => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'بيع');
    if (b) b.click();
  });
  await sleep(2000);
  await p.screenshot({ path: OUT + '/speed-1-sell-empty.png' });

  // one click on a recent item, then a typed quantity of 3
  await p.evaluate(() => {
    const btn = document.querySelector('#recent button');
    if (btn) btn.click();
  });
  await sleep(1200);
  await p.evaluate(() => {
    const q = document.querySelector('#cart input[type=number]');
    if (q) { q.value = '3'; q.dispatchEvent(new Event('change')); }
  });
  await sleep(800);
  await p.screenshot({ path: OUT + '/speed-2-cart.png' });

  // park it
  await p.evaluate(() => document.getElementById('holdGo').click());
  await sleep(600);
  await p.type('#holdName', 'أبو محمد - روشتة');
  await p.screenshot({ path: OUT + '/speed-3-hold.png' });
  await p.evaluate(() => document.getElementById('holdOk').click());
  await sleep(1500);
  await p.screenshot({ path: OUT + '/speed-4-held.png' });
  console.log('hold count chip:', await p.evaluate(() => document.getElementById('holdCount').textContent));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
