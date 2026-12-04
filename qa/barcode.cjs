// Barcode entry, the label, and a distributor file preview.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa11 node qa/barcode.cjs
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
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'الباركود');
    if (b) b.click();
  });
  await sleep(1200);

  // scan a code, then pick the item by name and save it
  await p.evaluate(() => {
    const c = document.getElementById('bcCode');
    c.value = '6221001234567';
    c.dispatchEvent(new Event('input'));
    c.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
  });
  await sleep(1200);
  await p.evaluate(() => {
    const n = document.getElementById('bcName');
    n.value = 'PANADOL ADVANCE 500 MG 24';
    n.dispatchEvent(new Event('input'));
  });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#bcResults .r'); if (r) r.click(); });
  await sleep(400);
  await p.evaluate(() => document.getElementById('bcSave').click());
  await sleep(1200);
  await p.evaluate(() => {
    const n = document.getElementById('bcName');
    n.value = 'PANADOL ADVANCE 500 MG 24';
    n.dispatchEvent(new Event('input'));
  });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#bcResults .r'); if (r) r.click(); });
  await sleep(300);
  await p.evaluate(() => document.getElementById('bcPrint').click());
  await sleep(1200);
  console.log('toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('found:', await p.evaluate(() => document.getElementById('bcFound').innerText));
  await p.screenshot({ path: OUT + '/barcode-1-screen.png' });

  // the distributor file
  const input = await p.$('#bcFile');
  await input.uploadFile('/tmp/bc-sample.csv');
  await sleep(800);
  await p.evaluate(() => document.getElementById('bcPrev').click());
  await sleep(1500);
  console.log('import:', await p.evaluate(() => document.getElementById('bcImport').innerText.split('\n').slice(0, 6).join(' | ')));
  await p.evaluate(() => document.getElementById('bcImport').scrollIntoView({ block: 'center' }));
  await p.screenshot({ path: OUT + '/barcode-2-import.png' });
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
