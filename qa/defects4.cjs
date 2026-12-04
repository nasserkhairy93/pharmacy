const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8161';
const OUT = process.env.OUT || '/downloads/qa27';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const page = await b.newPage();
  await page.setViewport({ width: 1366, height: 768 });
  const errs = [];
  page.on('pageerror', (e) => errs.push(String(e).slice(0, 120)));
  await page.goto(BASE, { waitUntil: 'networkidle2' });
  await page.type('#loginForm input[name=u]', 'cash');
  await page.type('#loginForm input[name=p]', 'cash1234');
  await page.click('#loginForm button');
  await page.waitForSelector('.stat', { timeout: 20000 });
  await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'sell'); t.click(); });
  await sleep(900);

  const out = {};
  try {
  // 1. does the search box hold focus after a saved invoice? (the scanner writes into whatever has focus)
  await page.evaluate(() => { const q = document.getElementById('q'); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
  await sleep(900);
  await page.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(600);
  out.focusBeforeSave = await page.evaluate(() => document.activeElement && (document.activeElement.id || document.activeElement.tagName));
  await page.keyboard.press('F9');
  await sleep(2500);
  out.focusAfterSave = await page.evaluate(() => document.activeElement && (document.activeElement.id || document.activeElement.tagName));
  await page.screenshot({ path: OUT + '/ui-focus-after-save.png' });

  // 2. a scan while nothing is focused
  await page.mouse.click(400, 60);
  const before = await page.evaluate(() => (document.getElementById('cart') || {}).innerText || '');
  await page.keyboard.type('6221000000011');
  await page.keyboard.press('Enter');
  await sleep(1200);
  out.scanWithoutFocus = { cartBefore: before.trim().slice(0, 40), cartAfter: await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 40)) };
  await page.screenshot({ path: OUT + '/ui-scan-no-focus.png' });

  // 3. hold and resume
  await page.evaluate(() => { const q = document.getElementById('q'); q.focus(); q.value = 'PANADOL'; q.dispatchEvent(new Event('input')); });
  await sleep(900);
  await page.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(600);
  await page.keyboard.press('F4');
  await sleep(1500);
  out.holdToast = await page.evaluate(() => document.getElementById('toast').textContent);
  await page.evaluate(() => document.getElementById('holdsGo').click());
  await sleep(1500);
  out.holdsDialog = await page.evaluate(() => (document.querySelector('#mbox').innerText || '').replace(/\n+/g, ' | ').slice(0, 220));
  await page.screenshot({ path: OUT + '/ui-holds.png' });
  await page.evaluate(() => { const bt = [...document.querySelectorAll('#mbox button')].find((x) => /استرجاع|استلام|فتح/.test(x.textContent)); if (bt) bt.click(); });
  await sleep(1800);
  out.afterResume = await page.evaluate(() => (document.getElementById('cart') || {}).innerText.trim().slice(0, 60));

  // 4. the count sheet, through its own dialog
  await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'count'); t.click(); });
  await sleep(2500);
  out.countRows = await page.evaluate(() => document.querySelectorAll('#main input[type=number]').length);
  const counted = await page.evaluate(async () => {
    const i = document.querySelector('#main input[type=number]');
    if (!i) return 'no counted input';
    i.value = '999'; i.dispatchEvent(new Event('change'));
    const bt = [...document.querySelectorAll('#main button')].find((x) => /حفظ/.test(x.textContent));
    if (bt) bt.click();
    await new Promise((r) => setTimeout(r, 1200));
    const dlg = document.querySelector('#mbox');
    return dlg ? dlg.innerText.replace(/\n+/g, ' | ').slice(0, 200) : 'no dialog';
  });
  out.countConfirm = counted;
  await page.screenshot({ path: OUT + '/ui-count.png' });
  await page.evaluate(() => { const b2 = document.getElementById('ctYes'); if (b2) b2.click(); });
  await sleep(2000);
  out.countToast = await page.evaluate(() => document.getElementById('toast').textContent);
  out.errs = errs;
  } catch (e) { out.fail = String(e).slice(0, 200); }
  console.log(JSON.stringify(out, null, 0));
  await b.close();
})();
