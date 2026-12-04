const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8161';
const OUT = process.env.OUT || '/downloads/qa27';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const page = await b.newPage();
  await page.setViewport({ width: 1366, height: 768 });
  const out = {};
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
    await page.evaluate(() => document.getElementById('holdGo').click());
    await sleep(1200);
    await page.evaluate(() => { const bt = [...document.querySelectorAll('#mbox button')].find((x) => /علّقها/.test(x.textContent)); if (bt) bt.click(); });
    await sleep(2000);
    out.holdToast = await page.evaluate(() => document.getElementById('toast').textContent);
    out.holds = await page.evaluate(() => api('holds').then((r) => r.rows.map((x) => ({ id: x.id, name: x.name, total: x.total }))));
    await page.evaluate(() => document.getElementById('holdsGo').click());
    await sleep(1500);
    out.holdButtons = await page.evaluate(() => [...document.querySelectorAll('#mbox button')].map((x) => x.textContent.trim()));
    await page.screenshot({ path: OUT + '/ui-hold-resume.png' });
    await page.evaluate(() => { const bt = [...document.querySelectorAll('#mbox button')].find((x) => !/إغلاق/.test(x.textContent)); if (bt) bt.click(); });
    await sleep(2200);
    out.cartAfterResume = await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 60));
    out.toastResume = await page.evaluate(() => document.getElementById('toast').textContent);

    // count sheet
    await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'count'); t.click(); });
    await sleep(2500);
    out.countRows = await page.evaluate(() => document.querySelectorAll('#main input[type=number]').length);
    await page.evaluate(() => { const i = document.querySelector('#main input[type=number]'); i.value = '997'; i.dispatchEvent(new Event('change')); });
    await sleep(300);
    await page.evaluate(() => { const bt = [...document.querySelectorAll('#main button')].find((x) => /حفظ/.test(x.textContent)); if (bt) bt.click(); });
    await sleep(1500);
    out.countDialog = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 180));
    await page.screenshot({ path: OUT + '/ui-count.png' });
    await page.evaluate(() => { const b2 = document.getElementById('ctYes'); if (b2) b2.click(); });
    await sleep(2500);
    out.countToast = await page.evaluate(() => document.getElementById('toast').textContent);
  } catch (e) { out.fail = String(e).slice(0, 160); }
  console.log(JSON.stringify(out, null, 0));
  await b.close();
})();
