const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8162';
const OUT = process.env.OUT || '/downloads/qa30';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const page = await b.newPage();
  await page.setViewport({ width: 1366, height: 768 });
  const out = {};
  const shot = (n) => page.screenshot({ path: `${OUT}/${n}.png` });
  await page.goto(BASE, { waitUntil: 'networkidle2' });
  await page.evaluate(() => { document.querySelector('#loginForm input[name=u]').value = 'admin'; document.querySelector('#loginForm input[name=p]').value = 'test1234'; document.querySelector('#loginForm button').click(); });
  await page.waitForSelector('.stat', { timeout: 20000 });
  await sleep(800);
  // sell tab
  await page.evaluate(() => { [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'sell').click(); });
  await sleep(1500);
  // nothing focused: click on an empty part of the page, then type like a scanner would
  await page.mouse.click(700, 700);
  out.focusedBefore = await page.evaluate(() => document.activeElement.tagName + '#' + (document.activeElement.id || ''));
  await shot('01-nothing-focused');
  await page.keyboard.type('PANADOL', { delay: 30 });
  await sleep(1200);
  out.searchBox = await page.evaluate(() => document.getElementById('q').value);
  out.focusedAfter = await page.evaluate(() => document.activeElement.id);
  out.results = await page.evaluate(() => (document.getElementById('results') ? document.getElementById('results').innerText.slice(0, 200) : ''));
  await shot('02-scan-landed');
  // the count sheet: open it, type a counted number, and read the summary
  await page.evaluate(() => { [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'count').click(); });
  await sleep(2000);
  out.countRows = await page.evaluate(() => document.querySelectorAll('#ctrows .ctc').length);
  out.countApi = await page.evaluate(() => api('count_sheet', { limit: 5 }).then((r) => ({ n: r.rows.length, first: r.rows[0] ? { name: r.rows[0].name_en, batches: r.rows[0].batches.length } : null })).catch((e) => String(e)));
  out.countText = await page.evaluate(() => document.getElementById('ctrows').innerText.slice(0, 200));
  await shot('03-count-sheet');
  await page.evaluate(() => { const el = document.querySelector('#ctrows .ctc'); if (el) { el.value = String(Number(el.dataset.qty) + 1); el.dispatchEvent(new Event('input', { bubbles: true })); } });
  await sleep(800);
  out.countSummary = await page.evaluate(() => (document.getElementById('ctsum') ? document.getElementById('ctsum').innerText.slice(0, 200) : ''));
  await shot('04-count-summary');
  require('fs').writeFileSync(`${OUT}/report.json`, JSON.stringify(out, null, 2));
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();
