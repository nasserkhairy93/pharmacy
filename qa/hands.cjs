const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8162';
const OUT = process.env.OUT || '/downloads/qa29';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const NAME = 'HANDSON TEST 20 TABS';

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const page = await b.newPage();
  await page.setViewport({ width: 1366, height: 768 });
  const log = [];
  const shot = (n) => page.screenshot({ path: `${OUT}/${n}.png` });
  const setVal = (sel, val) => page.evaluate((s, v) => {
    const el = document.querySelector(s);
    if (!el) throw new Error('no element ' + s);
    el.value = v; el.dispatchEvent(new Event('input')); el.dispatchEvent(new Event('change'));
  }, sel, val);
  const tab = async (t) => {
    await page.evaluate((tt) => { const x = [...document.querySelectorAll('#tabs button')].find((y) => y.dataset.tab === tt); if (!x) throw new Error('no tab ' + tt); x.click(); }, t);
    await sleep(1300);
  };
  const closeIfOpen = () => page.evaluate(() => { if (document.getElementById('modal').classList.contains('open')) closeModal(); });
  const toast = () => page.evaluate(() => document.getElementById('toast').textContent);
  const drugInfo = () => page.evaluate(async (nm) => {
    const r = await api('drugs', { q: nm, limit: 5 });
    const row = r.rows.find((x) => x.name_en === nm);
    return row ? { id: row.id, price: row.price, spb: row.strips_per_box } : null;
  }, NAME);
  const stockQty = () => page.evaluate(async (nm) => {
    const r = await api('stock', { q: nm, limit: 20 });
    const row = r.rows.find((x) => x.drug.name_en === nm);
    return row ? row.qty : null;
  }, NAME);
  const step = async (name, fn) => {
    try { const v = await fn(); log.push({ step: name, ...v }); }
    catch (e) { log.push({ step: name, error: String((e && e.message) || e) }); await shot('99-' + name).catch(() => {}); }
  };

  await page.goto(BASE, { waitUntil: 'networkidle2' });

  await step('login', async () => {
    await shot('01-login');
    await setVal('#loginForm input[name=u]', 'admin');
    await setVal('#loginForm input[name=p]', 'test1234');
    await page.click('#loginForm button');
    await page.waitForSelector('.stat', { timeout: 20000 });
    await sleep(900);
    await shot('02-home');
    return { pass: true, who: await page.evaluate(() => document.querySelector('.who').textContent.trim()),
      stats: await page.evaluate(() => [...document.querySelectorAll('.stat')].map((x) => x.textContent.trim())) };
  });

  await step('drug', async () => {
    await tab('drugs');
    await page.evaluate(() => { const x = [...document.querySelectorAll('#main button')].find((y) => /صنف جديد/.test(y.textContent)); x.click(); });
    await sleep(700);
    await setVal('#dn1', NAME);
    await setVal('#dn2', 'صنف تجربة');
    await setVal('#dp', '50.00');
    await setVal('#dms', '2');
    await setVal('#dsp', '20');
    await shot('03-drug-form');
    await page.click('#dGo');
    await sleep(1800);
    await closeIfOpen();
    const d = await drugInfo();
    return { pass: !!d && d.spb === 20 && d.price === 5000, drug: d, toast: await toast() };
  });

  await step('purchase', async () => {
    await tab('buy');
    await setVal('#sup', 'مورد التجربة');
    await setVal('#invNo', 'HANDS-1');
    await setVal('#bq', 'HANDSON');
    await sleep(1000);
    await page.evaluate(() => { const r = document.querySelector('#bres .r'); if (!r) throw new Error('no search result'); r.click(); });
    await sleep(1000);
    const setRow = (i, v) => page.evaluate((idx, val) => {
      const el = document.querySelectorAll('#blines tbody tr:nth-child(1) input')[idx];
      if (!el) throw new Error('no buy input ' + idx);
      el.value = val; el.dispatchEvent(new Event('input')); el.dispatchEvent(new Event('change'));
    }, i, v);
    await setRow(0, '40'); await setRow(1, 'B1'); await setRow(2, '2028-06'); await setRow(3, '2.00');
    await sleep(500);
    await shot('04-buy-form');
    await page.click('#bsave');
    await sleep(2200);
    const q = await stockQty();
    return { pass: q === 40, toast: await toast(), stock: q };
  });

  await step('sale_box', async () => {
    const before = await stockQty();
    await tab('sell');
    await setVal('#unit', 'b');
    await setVal('#q', 'HANDSON');
    await sleep(1000);
    await page.evaluate(() => { const r = document.querySelector('#results .r'); if (!r) throw new Error('no result'); r.click(); });
    await sleep(900);
    await page.evaluate(() => { const i = document.querySelector('#cart input[type=number]'); i.value = '1'; i.dispatchEvent(new Event('change')); });
    await sleep(700);
    const cart = await page.evaluate(() => ({ cart: document.getElementById('cart').innerText, totals: document.getElementById('totals').innerText }));
    await shot('05-cart-box');
    await page.click('#saveSale');
    await sleep(2400);
    const dialog = await page.evaluate(() => (document.querySelector('#mbox') ? document.querySelector('#mbox').innerText : ''));
    await shot('06-box-sale-saved');
    const after = await stockQty();
    await closeIfOpen();
    return { before, after, deduct: before !== null && after !== null ? before - after : null,
      expected_deduct: 20, cart, dialog: dialog.slice(0, 800), toast: await toast() };
  });

  await step('sale_strip', async () => {
    const before = await stockQty();
    await setVal('#unit', 's');
    await setVal('#q', 'HANDSON');
    await sleep(1000);
    await page.evaluate(() => { const r = document.querySelector('#results .r'); if (!r) throw new Error('no result'); r.click(); });
    await sleep(900);
    await page.evaluate(() => { const i = document.querySelector('#cart input[type=number]'); i.value = '3'; i.dispatchEvent(new Event('change')); });
    await sleep(700);
    const cart = await page.evaluate(() => ({ cart: document.getElementById('cart').innerText, totals: document.getElementById('totals').innerText }));
    await shot('07-cart-strip');
    await page.click('#saveSale');
    await sleep(2400);
    const dialog = await page.evaluate(() => (document.querySelector('#mbox') ? document.querySelector('#mbox').innerText : ''));
    await shot('08-strip-sale-saved');
    const after = await stockQty();
    await closeIfOpen();
    return { before, after, deduct: before !== null && after !== null ? before - after : null, cart, dialog: dialog.slice(0, 800), toast: await toast() };
  });

  await step('stock_screen', async () => {
    await tab('stock');
    await setVal('#stq', 'HANDSON');
    await sleep(1400);
    await shot('09-stock-list');
    await page.evaluate(() => { const x = document.querySelector('#strows button.sm'); if (x) x.click(); });
    await sleep(1600);
    await shot('10-stock-detail');
    return { detail: await page.evaluate(() => (document.getElementById('detail') ? document.getElementById('detail').innerText : '').slice(0, 1500)) };
  });

  await step('count', async () => {
    const before = await stockQty();
    await tab('count');
    await setVal('#ctq', 'HANDSON');
    await sleep(1600);
    await shot('11-count-sheet');
    const counted = before - 2;
    await page.evaluate((v) => { const el = document.querySelector('#ctrows .ctc'); if (!el) throw new Error('no count row'); el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); }, String(counted));
    await sleep(900);
    const summary = await page.evaluate(() => (document.getElementById('ctsum') ? document.getElementById('ctsum').innerText : ''));
    await shot('12-count-summary');
    await page.click('#ctGo');
    await sleep(900);
    const confirm = await page.evaluate(() => document.querySelector('#mbox').innerText);
    await shot('13-count-confirm');
    await page.click('#ctYes');
    await sleep(2400);
    const after = await stockQty();
    await shot('14-count-after');
    return { before, counted, after, pass: after === counted, summary, confirm: confirm.slice(0, 600), toast: await toast() };
  });

  await step('reports', async () => {
    await tab('reports');
    await sleep(2800);
    await shot('15-reports');
    const reports = await page.evaluate(() => ({
      sum: document.getElementById('rsum').innerText, top: document.getElementById('rtop').innerText,
      days: document.getElementById('rdays').innerText, owed: document.getElementById('owedCard').innerText }));
    const sales = await page.evaluate(() => api('sales', { limit: 20 }).then((r) => r.rows.map((x) => ({ ref: x.ref, net: x.net, gross: x.gross, at: x.at }))));
    const sumApi = await page.evaluate(() => api('report_sales', { from: '2026-12-01', to: '2026-12-31' }));
    const daily = await page.evaluate(() => api('daily').catch(() => null));
    return { reports, sales, sumApi, daily };
  });

  await step('home_after', async () => {
    await tab('home');
    await sleep(1600);
    await shot('16-home-after');
    return { stats: await page.evaluate(() => [...document.querySelectorAll('.stat')].map((x) => x.textContent.trim())),
      text: await page.evaluate(() => document.querySelector('#main').innerText.slice(0, 800)) };
  });

  require('fs').writeFileSync(`${OUT}/report.json`, JSON.stringify(log, null, 2));
  await b.close();
  console.log(JSON.stringify(log.map((x) => ({ step: x.step, pass: x.pass, before: x.before, after: x.after, deduct: x.deduct, error: x.error, toast: x.toast })), null, 2));
})();
