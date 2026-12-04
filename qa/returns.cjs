// Item 3: a return through the screen, cash and credit, with the printed slip and the account after it.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa16 node qa/returns.cjs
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
  const clickText = (sel, text) => p.evaluate((t, x) => {
    const b = [...document.querySelectorAll(t)].find((e) => e.textContent.trim().startsWith(x));
    if (!b) return false;
    b.click();
    return true;
  }, sel, text);
  const shot = async (name) => {
    await p.emulateMediaType('print');
    await p.pdf({ path: `${OUT}/${name}.pdf`, preferCSSPageSize: true, printBackground: true });
    await p.emulateMediaType(null);
    await p.evaluate(() => {
      const el = document.getElementById('print');
      el.style.cssText = 'display:block;position:fixed;inset:40px auto auto 40px;background:#fff;border:1px solid #333;z-index:99';
    });
    await p.screenshot({ path: `${OUT}/${name}.png` });
    await p.evaluate(() => { document.getElementById('print').style.cssText = ''; });
  };

  // stock and a credit customer
  const setup = await p.evaluate(async () => {
    let d = (await api('drugs', { q: 'AUGMENTIN 625 MG 14 TABS', limit: 1 })).rows[0];
    if (!d) d = await api('drug_save', { name_en: 'AUGMENTIN 625 MG 14 TABS', name_ar: '', manufacturer: '', price: '95.00' });
    const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
    if (have < 20) {
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'RT-' + Date.now(), invoice_date: '2026-12-01',
        lines: [{ drug_id: d.id, qty: 40, batch_no: 'R' + Date.now(), expiry: '2027-09', cost: '70.00' }] });
    }
    let c = (await api('customers', { q: '01000000099', limit: 1 })).rows[0];
    if (!c) c = await api('customer_save', { name: 'سامي حسن', phone: '01000000099', credit_limit: 50000 });
    const cashSale = await api('sale_save', { lines: [{ drug_id: d.id, qty: 4 }], discount_pct: 0 });
    const creditSale = await api('sale_save', { lines: [{ drug_id: d.id, qty: 3 }], discount_pct: 0, customer_id: c.id, credit: true });
    return { drugId: d.id, customerId: c.id, cashRef: cashSale.ref, cashId: cashSale.id, creditRef: creditSale.ref, creditId: creditSale.id };
  });
  console.log('setup:', JSON.stringify(setup));

  // ---- a cash return on the paid invoice
  await tab('مرتجعات');
  await sleep(1500);
  await setVal('rq', setup.cashRef);
  await sleep(1800);
  await p.evaluate(() => { const r = document.querySelector('#rres .r'); if (r) r.click(); });
  await sleep(1500);
  await clickText('#mbox button', 'مرتجع');
  await sleep(1000);
  console.log('[cash] dialog:', await p.evaluate(() => document.getElementById('mbox').innerText.replace(/\n+/g, ' | ')));
  await setVal('rtq', '2');
  await p.screenshot({ path: OUT + '/ret-1-dialog.png' });
  await stub();
  await p.evaluate(() => document.getElementById('rGo').click());
  await sleep(2000);
  console.log('[cash] print calls:', await calls());
  console.log('[cash] slip:', await slip());
  await shot('ret-2-cash-slip');

  // ---- a credit return on the account invoice
  await tab('مرتجعات');
  await sleep(1500);
  await setVal('rq', setup.creditRef);
  await sleep(1800);
  await p.evaluate(() => { const r = document.querySelector('#rres .r'); if (r) r.click(); });
  await sleep(1500);
  await clickText('#mbox button', 'مرتجع');
  await sleep(1000);
  console.log('[credit] default method:', await p.evaluate(() => document.getElementById('rref').value));
  await setVal('rtq', '1');
  await stub();
  await p.evaluate(() => document.getElementById('rGo').click());
  await sleep(2000);
  console.log('[credit] print calls:', await calls());
  console.log('[credit] slip:', await slip());
  await shot('ret-3-credit-slip');

  const after = await p.evaluate(async (id) => {
    const st = await api('customer_statement', { id });
    return { balance: st.customer.balance, ledger: st.ledger.filter((l) => l.kind === 'return').map((l) => l.amount) };
  }, setup.customerId);
  console.log('[account] after return:', JSON.stringify(after));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
