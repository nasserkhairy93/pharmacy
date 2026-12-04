// Item 2: every printed slip, printed for real. Each step counts the print call, then switches the
// page to print media and writes both a screenshot and a PDF (sized from the CSS @page) so the
// paper itself can be checked, not just the screen.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa15 node qa/printing.cjs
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

  const stub = () => p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  const calls = () => p.evaluate(() => window.__printed);
  const slip = () => p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 500));
  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);
  const setVal = (id, v) => p.evaluate((i, x) => {
    const el = document.getElementById(i);
    if (!el) throw new Error('no #' + i);
    el.value = x;
    el.dispatchEvent(new Event('input'));
  }, id, v);
  const clickText = (tag, text) => p.evaluate((t, x) => {
    const b = [...document.querySelectorAll(t)].find((e) => e.textContent.trim().startsWith(x));
    if (!b) return false;
    b.click();
    return true;
  }, tag, text);
  const shot = async (name) => {
    await p.emulateMediaType('print');
    await p.screenshot({ path: `${OUT}/${name}.png`, fullPage: true });
    await p.pdf({ path: `${OUT}/${name}.pdf`, preferCSSPageSize: true, printBackground: true });
    await p.emulateMediaType(null);
  };

  // stock for a real sale
  await p.evaluate(async () => {
    let d = (await api('drugs', { q: 'AUGMENTIN 625 MG 14 TABS', limit: 1 })).rows[0];
    if (!d) d = await api('drug_save', { name_en: 'AUGMENTIN 625 MG 14 TABS', name_ar: '', manufacturer: '', price: '95.00' });
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
    if (have < 5) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'PR-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 20, batch_no: 'P1', expiry: '2027-08', cost: '70.00' }] });
    }
  });

  // 1) the sale invoice
  await tab('بيع');
  await sleep(1500);
  await setVal('q', 'AUGMENTIN');
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
  await sleep(1000);
  await stub();
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  console.log('[sale] print calls:', await calls());
  console.log('[sale] slip:', await slip());
  await shot('pr-1-sale');
  const sale = await p.evaluate(() => api('sales', { limit: 1 }));
  const saleRef = sale.rows[0].ref;
  console.log('[sale] ref:', saleRef);

  // 2) the return receipt
  await tab('مرتجعات');
  await sleep(1500);
  await setVal('rq', saleRef);
  await sleep(1800);
  await p.evaluate(() => { const r = document.querySelector('#rres .r'); if (r) r.click(); });
  await sleep(1500);
  console.log('[return] opened invoice:', await p.evaluate(() => document.getElementById('mbox').innerText.split('\n')[0]));
  await clickText('#mbox button', 'مرتجع');
  await sleep(1000);
  await setVal('rtq', '1');
  await stub();
  await p.evaluate(() => document.getElementById('rGo').click());
  await sleep(2000);
  console.log('[return] print calls:', await calls());
  console.log('[return] slip:', await slip());
  await shot('pr-2-return');

  // 3) the shift close slip
  await tab('الوردية');
  await sleep(1500);
  await stub();
  await p.evaluate(() => document.getElementById('shClose').click());
  await sleep(1000);
  await p.evaluate(() => document.getElementById('shOk').click());
  await sleep(2000);
  console.log('[shift] print calls:', await calls());
  console.log('[shift] slip:', await slip());
  await shot('pr-3-shift');

  // 4) a customer statement (credit customer with a balance)
  await p.evaluate(async () => {
    const d = (await api('drugs', { q: 'AUGMENTIN 625 MG 14 TABS', limit: 1 })).rows[0];
    let c = (await api('customers', { q: '01000000077', limit: 1 })).rows[0];
    if (!c) c = await api('customer_save', { name: 'أحمد علي', phone: '01000000077', credit_limit: 50000 });
    await api('sale_save', { lines: [{ drug_id: d.id, qty: 1 }], discount_pct: 0, customer_id: c.id, credit: true });
  });
  await tab('العملاء');
  await sleep(1500);
  await clickText('#main button', 'كشف حساب');
  await sleep(1500);
  await stub();
  await p.evaluate(() => document.getElementById('stPrint').click());
  await sleep(800);
  console.log('[customer] print calls:', await calls());
  console.log('[customer] slip:', await slip());
  await shot('pr-4-customer-statement');
  await p.evaluate(() => closeModal());

  // 5) a supplier statement
  await tab('الموردين');
  await sleep(1500);
  await clickText('#main button', 'كشف حساب');
  await sleep(1500);
  await stub();
  await p.evaluate(() => document.getElementById('ssPrint').click());
  await sleep(800);
  console.log('[supplier] print calls:', await calls());
  console.log('[supplier] slip:', await slip());
  await shot('pr-5-supplier-statement');
  await p.evaluate(() => closeModal());

  // 6) a barcode label
  await tab('الباركود');
  await sleep(1500);
  await setVal('bcName', 'AUGMENTIN');
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#bcResults .r[data-id]'); if (r) r.click(); });
  await sleep(600);
  await p.evaluate(() => document.getElementById('bcInternal').click());
  await sleep(1200);
  await stub();
  await p.evaluate(() => document.getElementById('bcPrint').click());
  await sleep(1200);
  console.log('[label] print calls:', await calls());
  console.log('[label] slip:', await slip());
  await shot('pr-6-label');

  // 7) the sales report
  await tab('التقارير');
  await sleep(2500);
  await stub();
  await p.evaluate(() => document.getElementById('rPrint').click());
  await sleep(1200);
  console.log('[report] print calls:', await calls());
  console.log('[report] slip:', await slip());
  await shot('pr-7-report');

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
