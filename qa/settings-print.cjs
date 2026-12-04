// Item 1: the pharmacy's own head and foot on the printed receipt, the warning windows, the shift
// cash count, and the roles table. Every number here comes from the running app.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa14 node qa/settings-print.cjs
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

  // one item with stock, so there is something real to sell
  await p.evaluate(async () => {
    let d = (await api('drugs', { q: 'AUGMENTIN 625 MG 14 TABS', limit: 1 })).rows[0];
    if (!d) d = await api('drug_save', { name_en: 'AUGMENTIN 625 MG 14 TABS', name_ar: '', manufacturer: '', price: '95.00' });
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, b) => n + b.qty_on_hand, 0);
    if (have < 5) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'SET-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 20, batch_no: 'S1', expiry: '2027-08', cost: '70.00' }] });
    }
  });

  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);
  const setVal = (id, v) => p.evaluate((i, x) => {
    const el = document.getElementById(i);
    el.value = x;
    el.dispatchEvent(new Event('input'));
  }, id, v);

  // ---- the settings screen, filled in and saved
  await tab('الإعدادات');
  await sleep(1500);
  await p.screenshot({ path: OUT + '/set-1-screen.png' });
  await setVal('sname', 'صيدلية النيل');
  await setVal('saddr', 'شارع الجمهورية، المنيا');
  await setVal('sphone', '086 234 5678');
  await setVal('sfoot', 'الاسترجاع خلال 3 أيام بالإيصال');
  await p.evaluate(() => document.getElementById('sIdGo').click());
  await sleep(1200);
  await setVal('sed', '120');
  await setVal('slow', '7');
  await setVal('sdisc', '15');
  await p.evaluate(() => document.getElementById('sGo').click());
  await sleep(1000);
  await setVal('shmax', '8');
  await p.evaluate(() => { const c = document.getElementById('shcash'); if (!c.checked) c.click(); });
  await p.evaluate(() => document.getElementById('shGo').click());
  await sleep(1200);
  console.log('saved settings:', JSON.stringify(await p.evaluate(() => api('settings'))));
  await p.screenshot({ path: OUT + '/set-2-saved.png' });

  // ---- a real sale through the screen, and the receipt it prints
  await tab('بيع');
  await sleep(1500);
  await p.evaluate(() => {
    const q = document.getElementById('q');
    q.value = 'AUGMENTIN';
    q.dispatchEvent(new Event('input'));
  });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
  await sleep(1200);
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2000);
  console.log('print calls:', await p.evaluate(() => window.__printed));
  const receipt = await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | '));
  console.log('printed receipt:', receipt);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:40px auto auto 40px;background:#fff;border:1px solid #333;z-index:99';
  });
  await p.screenshot({ path: OUT + '/set-3-receipt.png' });
  await p.evaluate(() => { document.getElementById('print').style.cssText = ''; });

  // ---- the shift screen: hours open, expected cash, and the count at close
  await tab('الوردية');
  await sleep(1500);
  const shift = await p.evaluate(() => api('shift_current'));
  console.log('shift:', JSON.stringify({ revenue: shift.revenue, credit: shift.credit, cash_expected: shift.cash_expected,
    hours_open: shift.hours_open, max_hours: shift.max_hours, count_cash: shift.count_cash }));
  await p.screenshot({ path: OUT + '/set-4-shift.png' });
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('shClose').click());
  await sleep(1000);
  const expected = (shift.cash_expected / 100).toFixed(2);
  const short = ((shift.cash_expected - 500) / 100).toFixed(2);
  console.log('count dialog default:', await p.evaluate(() => document.getElementById('shCash').value), 'expected:', expected);
  await setVal('shCash', short);
  await p.evaluate(() => document.getElementById('shOk').click());
  await sleep(2000);
  console.log('print calls at close:', await p.evaluate(() => window.__printed));
  console.log('shift slip:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ')));
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:40px auto auto 40px;background:#fff;border:1px solid #333;z-index:99';
  });
  await p.screenshot({ path: OUT + '/set-5-shift-slip.png' });
  await p.evaluate(() => { document.getElementById('print').style.cssText = ''; });

  // ---- who may do what
  await tab('المستخدمين');
  await sleep(1500);
  console.log('users screen:', await p.evaluate(() => document.getElementById('main').innerText.replace(/\n+/g, ' | ').slice(0, 700)));
  await p.screenshot({ path: OUT + '/set-6-roles.png', fullPage: true });
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
