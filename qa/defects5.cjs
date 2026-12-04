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
  page.on('dialog', async (d) => { out.promptSeen = d.type() + ':' + d.message().slice(0, 80); await d.accept('عميل معلق'); });
  try {
    await page.goto(BASE, { waitUntil: 'networkidle2' });
    await page.type('#loginForm input[name=u]', 'admin');
    await page.type('#loginForm input[name=p]', 'test1234');
    await page.click('#loginForm button');
    await page.waitForSelector('.stat', { timeout: 20000 });
    await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'sell'); t.click(); });
    await sleep(900);
    await page.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
    await sleep(900);
    await page.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
    await sleep(700);
    await page.evaluate(() => document.getElementById('holdGo').click());
    await sleep(2000);
    out.holdToast = await page.evaluate(() => document.getElementById('toast').textContent);
    await page.evaluate(() => document.getElementById('holdsGo').click());
    await sleep(1500);
    out.holds = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 200));
    await page.screenshot({ path: OUT + '/ui-holds.png' });
    await page.evaluate(() => { const bt = [...document.querySelectorAll('#mbox button')].find((x) => /استرجاع|استلام|فتح|رجّع/.test(x.textContent)); if (bt) bt.click(); });
    await sleep(1800);
    out.afterResume = await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 60));

    // count sheet, as admin
    await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'count'); t.click(); });
    await sleep(2500);
    out.countInputs = await page.evaluate(() => document.querySelectorAll('#main input[type=number]').length);
    await page.evaluate(async () => {
      const i = document.querySelector('#main input[type=number]');
      i.value = '998'; i.dispatchEvent(new Event('change'));
      const bt = [...document.querySelectorAll('#main button')].find((x) => /حفظ/.test(x.textContent)); if (bt) bt.click();
      await new Promise((r) => setTimeout(r, 1200));
    });
    out.countDialog = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 200));
    await page.screenshot({ path: OUT + '/ui-count.png' });
    await page.evaluate(() => { const b2 = document.getElementById('ctYes'); if (b2) b2.click(); });
    await sleep(2000);
    out.countToast = await page.evaluate(() => document.getElementById('toast').textContent);

    // alternatives on a real catalog drug with no confirmed specs
    await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'drugs'); t.click(); });
    await sleep(1200);
    await page.evaluate(() => { const q = document.getElementById('dq'); q.value = 'AUGMENTIN'; q.dispatchEvent(new Event('input')); });
    await sleep(1500);
    await page.evaluate(() => { const bt = [...document.querySelectorAll('#drows button')].find((x) => x.textContent.trim() === 'بدائل'); if (bt) bt.click(); });
    await sleep(2000);
    out.altDialog = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 300));
    await page.screenshot({ path: OUT + '/ui-alternatives-real.png' });
  } catch (e) { out.fail = String(e).slice(0, 200); }
  console.log(JSON.stringify(out, null, 0));
  await b.close();
})();
