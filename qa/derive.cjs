// Filling dosage form, pack size and strength from the item names: preview, apply, then the list.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa10 node qa/derive.cjs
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
  await p.evaluate(() => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'الأصناف');
    if (b) b.click();
  });
  await sleep(1500);
  const t0 = Date.now();
  await p.evaluate(() => {
    const b = [...document.querySelectorAll('#main button')].find((x) => x.textContent.trim() === 'تعبئة الشكل والحجم');
    if (b) b.click();
  });
  await p.waitForFunction(() => (document.getElementById('mbox') || {}).innerText.includes('اتفحص'), { timeout: 120000 });
  await sleep(400);
  console.log('preview seconds:', ((Date.now() - t0) / 1000).toFixed(1));
  console.log('summary:', await p.evaluate(() => document.getElementById('mbox').innerText.split('\n').slice(0, 6).join(' | ')));
  await p.screenshot({ path: OUT + '/derive-1-preview.png' });
  await p.evaluate(() => { const b = document.getElementById('dvGo'); if (b) b.click(); });
  await sleep(600);
  await p.evaluate(() => { const b = document.getElementById('dvYes'); if (b) b.click(); });
  await sleep(2000);
  console.log('toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  await p.evaluate(() => {
    const q = document.getElementById('dq');
    q.value = 'PANADOL ADVANCE';
    q.dispatchEvent(new Event('input'));
  });
  await sleep(2500);
  await p.screenshot({ path: OUT + '/derive-2-list.png' });
  console.log('rows:', await p.evaluate(() => document.getElementById('drows').innerText.split('\n').slice(0, 8).join(' | ')));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
