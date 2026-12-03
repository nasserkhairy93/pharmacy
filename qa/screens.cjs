// Real-Chrome walk through the pharmacy app: sign in, look at every screen, take a picture of each.
//   BASE=http://127.0.0.1:8150 OUT=/downloads node qa/screens.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8150';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const USER = process.env.USER_NAME || 'admin';
const PASS = process.env.USER_PASS || 'pharm1234';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 860 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  p.on('console', (m) => { if (m.type() === 'error') errs.push('console: ' + m.text().slice(0, 200)); });
  p.on('dialog', (d) => d.accept());

  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await sleep(600);
  await p.screenshot({ path: OUT + '/ph-0-login.png' });

  await p.type('#loginForm input[name=u]', USER);
  await p.type('#loginForm input[name=p]', PASS);
  await p.click('#loginForm button');
  // wait for the home numbers, not just for time to pass: the first load after a cold cache is slow
  await p.waitForSelector('.stat', { timeout: 20000 });
  await sleep(400);
  await p.screenshot({ path: OUT + '/ph-1-home.png' });

  const clickTab = async (label) => {
    await p.evaluate((l) => {
      const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === l);
      if (b) b.click();
    }, label);
    await sleep(1200);
  };

  await clickTab('بيع');
  await p.type('#q', 'بنادول');
  await sleep(1400);
  await p.screenshot({ path: OUT + '/ph-2-sell-search.png' });
  await p.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(900);
  await p.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(900);
  await p.screenshot({ path: OUT + '/ph-3-sell-cart.png' });

  await clickTab('شراء من مورد');
  await p.screenshot({ path: OUT + '/ph-4-buy.png' });

  await clickTab('المخزون');
  await p.screenshot({ path: OUT + '/ph-5-stock.png' });

  await clickTab('التنبيهات');
  await p.screenshot({ path: OUT + '/ph-6-alerts.png' });

  await clickTab('الأصناف');
  await p.screenshot({ path: OUT + '/ph-7-drugs.png' });

  await clickTab('المستخدمين');
  await p.screenshot({ path: OUT + '/ph-8-users.png' });

  // the camera scanner: headless Chrome has no camera, so this is the manual-entry path
  await clickTab('بيع');
  await p.click('#scanBtn');
  await sleep(900);
  await p.screenshot({ path: OUT + '/ph-9-scanner.png' });
  await p.type('#scman', '6221001234567');
  await p.click('#scgo');
  await sleep(1200);
  await p.screenshot({ path: OUT + '/ph-10-scanner-unknown.png' });
  await p.evaluate(() => window.closeScanner());
  await sleep(400);

  await clickTab('الإعدادات');
  await sleep(1200);
  await p.screenshot({ path: OUT + '/ph-11-settings.png' });

  // a real purchase then a real sale, so the pictures show stock that exists
  await clickTab('شراء من مورد');
  await p.type('#sup', 'مورد تجريبي');
  await p.type('#invNo', 'QA-1001');
  await p.type('#bq', 'BIENADOL');
  await sleep(1400);
  await p.evaluate(() => { const r = document.querySelector('#bres .r'); if (r) r.click(); });
  await sleep(900);
  await p.evaluate(() => {
    document.querySelectorAll('#blines tbody tr').forEach((row) => {
      const set = (i, v) => { const el = row.querySelectorAll('input')[i]; el.value = v; el.dispatchEvent(new Event('change')); };
      set(0, '20'); set(1, 'QA-1'); set(2, '2028-06'); set(3, '10.00');
    });
  });
  await sleep(300);
  await p.screenshot({ path: OUT + '/ph-4-buy.png' });
  await p.click('#bsave');
  await sleep(1600);

  await clickTab('بيع');
  await p.type('#q', 'BIENADOL');
  await sleep(1400);
  await p.evaluate(() => { const r = document.querySelector('#results .r'); if (r) r.click(); });
  await sleep(900);
  await p.click('#saveSale');
  await sleep(2200);
  await p.screenshot({ path: OUT + '/ph-12-sale-saved.png' });

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
