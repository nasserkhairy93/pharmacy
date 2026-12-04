const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8161';
const OUT = process.env.OUT || '/downloads/qa27';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const out = {};
  const page = await b.newPage();
  await page.setViewport({ width: 1366, height: 768 });
  page.on('dialog', async (d) => { out.prompt = d.type() + ':' + d.message().slice(0, 60); await d.accept('معلق'); });
  try {
    await page.goto(BASE, { waitUntil: 'networkidle2' });
    await page.type('#loginForm input[name=u]', 'admin');
    await page.type('#loginForm input[name=p]', 'test1234');
    await page.click('#loginForm button');
    await page.waitForSelector('.stat', { timeout: 20000 });
    await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'sell'); t.click(); });
    await sleep(1000);
    await page.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
    await sleep(1000);
    await page.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
    await sleep(800);
    out.cartBeforeHold = await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 50));
    await page.evaluate(() => document.getElementById('holdGo').click());
    await sleep(2500);
    out.toastAfterHold = await page.evaluate(() => document.getElementById('toast').textContent);
    out.modalAfterHold = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 200));
    out.holdsApi = await page.evaluate(() => api('holds').then((r) => r.rows.map((x) => x.name || x.ref || x.id)));
    out.cartAfterHold = await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 50));
    await page.screenshot({ path: OUT + '/ui-hold.png' });
    // resume it
    await page.evaluate(() => document.getElementById('holdsGo').click());
    await sleep(1500);
    out.holdsModal = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 200));
    out.holdButtons = await page.evaluate(() => [...document.querySelectorAll('#mbox button')].map((x) => x.textContent.trim()));
    await page.evaluate(() => { const bt = [...document.querySelectorAll('#mbox button')].find((x) => !/إغلاق/.test(x.textContent)); if (bt) bt.click(); });
    await sleep(2000);
    out.cartAfterResume = await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 60));
    await page.screenshot({ path: OUT + '/ui-hold-resume.png' });
  } catch (e) { out.fail = String(e).slice(0, 160); }
  console.log(JSON.stringify(out, null, 0));
  await b.close();
})();
