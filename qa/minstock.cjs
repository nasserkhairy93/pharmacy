// Item 8: the minimum shelf level per item, and the printed purchase order.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa22 node qa/minstock.cjs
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
  p.on('dialog', (d) => d.accept());
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'admin');
  await p.type('#loginForm input[name=p]', 'pharm1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await p.evaluate(() => { window.print = () => {}; });

  // a few short items with a real supplier, so the order has something to print
  console.log('[seed]', await p.evaluate(async () => {
    const out = [];
    for (const [q, min] of [['AMOXIL', 20], ['CONGESTAL', 15], ['FLAGYL', 12]]) {
      const d = (await api('drugs', { q, limit: 1 })).rows[0];
      if (!d) { out.push(q + ': no drug'); continue; }
      await api('min_stock_save', { drug_id: d.id, min_stock: min });
      let have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
      if (have === 0) {
        await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'MS8-' + d.id + '-' + Date.now(),
          invoice_date: '2026-12-01', lines: [{ drug_id: d.id, qty: 3, batch_no: 'M' + Date.now(), expiry: '2027-11', cost: '25.00' }] });
        have = 3;
      }
      out.push(q + ' min=' + min + ' have=' + have);
    }
    return out.join(' | ');
  }));

  // the minimum can be set from the stock row itself
  await p.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'المخزون'); t.click(); });
  await sleep(1800);
  console.log('[stock] min inputs:', await p.evaluate(() => document.querySelectorAll('.msk').length));
  const before = await p.evaluate(() => {
    const el = document.querySelector('.msk');
    return { drug: el.dataset.drug, value: el.value };
  });
  console.log('[stock] first row min:', JSON.stringify(before));
  await p.evaluate(() => {
    const el = document.querySelector('.msk');
    el.value = '77';
    el.dispatchEvent(new Event('change'));
  });
  await sleep(1800);
  console.log('[stock] toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('[stock] saved min:', await p.evaluate(async (id) => {
    const d = await api('drugs', { q: '', limit: 1 });
    const row = (await api('stock', { q: '', limit: 200 })).rows.find((x) => String(x.drug.id) === String(id));
    return row ? row.drug.min_stock + ' / low=' + row.low : 'not found';
  }, before.drug));
  await p.screenshot({ path: OUT + '/min8-1-stock.png' });

  // the order, grouped by supplier, printed on A4
  await p.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'التنبيهات'); t.click(); });
  await sleep(2500);
  console.log('[order] rows:', await p.evaluate(() => document.querySelectorAll('.ordc').length));
  console.log('[order] card:', await p.evaluate(() => { const c = [...document.querySelectorAll('.card')].find((x) => x.innerText.includes('اقتراح الطلبية')); return c ? c.innerText.replace(/\n+/g, ' | ').slice(0, 320) : 'missing'; }));
  await p.screenshot({ path: OUT + '/min8-2-order.png' });

  // untick the last row: it must not reach the paper
  await p.evaluate(() => {
    const boxes = document.querySelectorAll('.ordc');
    if (boxes.length > 1) { const last = boxes[boxes.length - 1]; last.checked = false; }
  });
  const ticked = await p.evaluate(() => document.querySelectorAll('.ordc:checked').length);
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('ordPrint').click());
  await sleep(1500);
  console.log('[print] calls:', await p.evaluate(() => window.__printed), 'ticked:', ticked);
  console.log('[paper] text:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 700)));
  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/min8-3-order.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:20px auto auto 20px;background:#fff;border:1px solid #333;z-index:99;transform:scale(.8);transform-origin:top left';
  });
  await p.screenshot({ path: OUT + '/min8-4-paper.png' });

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
