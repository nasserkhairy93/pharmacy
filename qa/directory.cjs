// The drug directory: alternatives by active ingredient and the price history, in one dialog.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa9 node qa/directory.cjs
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
  await p.evaluate(() => {
    const q = document.getElementById('dq');
    q.value = 'بنادول';
    q.dispatchEvent(new Event('input'));
  });
  await sleep(2500);
  await p.screenshot({ path: OUT + '/dir-1-drugs.png' });
  await p.evaluate(() => {
    const btn = [...document.querySelectorAll('#drows button')].find((x) => x.textContent.trim() === 'بدائل');
    if (btn) btn.click();
  });
  await sleep(2000);
  await p.screenshot({ path: OUT + '/dir-2-alternatives.png' });
  console.log('dialog:', await p.evaluate(() => document.getElementById('mbox').innerText.slice(0, 300)));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
