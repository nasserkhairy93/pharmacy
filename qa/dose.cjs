// Item 6: the Arabic dosing sticker, written on the invoice and printed on 50mm paper.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa19 node qa/dose.cjs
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
  await p.evaluate(() => { window.print = () => {}; });

  // stock for two items
  await p.evaluate(async () => {
    for (const name of ['AUGMENTIN', 'PANADOL']) {
      const d = (await api('drugs', { q: name, limit: 1 })).rows[0];
      const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
      if (have < 3) {
        await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'DS6-' + d.id + '-' + Date.now(), invoice_date: '2026-12-01',
          lines: [{ drug_id: d.id, qty: 10, batch_no: 'Z' + Date.now(), expiry: '2027-11', cost: '70.00' }] });
      }
    }
    const c = (await api('customers', { q: 'أحمد', limit: 1 })).rows[0];
    if (!c) await api('customer_save', { id: 0, name: 'أحمد علي', phone: '01000000001', credit_limit: 0 });
  });

  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);

  await tab('بيع');
  await sleep(1200);
  const pick = async (word) => {
    await p.evaluate(() => { const q = document.getElementById('q'); q.value = ''; q.dispatchEvent(new Event('input')); });
    await sleep(500);
    await p.evaluate((w) => { const q = document.getElementById('q'); q.value = w; q.dispatchEvent(new Event('input')); }, word);
    await sleep(1500);
    await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
    await sleep(700);
  };
  await pick('AUGMENTIN');
  await pick('PANADOL');

  // attach a real customer, so the sticker carries the patient
  await p.evaluate(() => { const c = document.getElementById('cust'); c.value = 'أحمد'; c.dispatchEvent(new Event('input')); });
  await sleep(1500);
  await p.evaluate(() => { const r = document.querySelector('#custResults .r[data-id]'); if (r) r.click(); });
  await sleep(600);
  console.log('[customer]', await p.evaluate(() => (document.getElementById('cust') || {}).value));

  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  console.log('[sale]', await p.evaluate(() => document.getElementById('toast').textContent));

  const openForm = async (n) => {
    await p.evaluate((i) => {
      const bs = [...document.querySelectorAll('#modal button')].filter((x) => x.textContent.trim() === 'إرشادات');
      bs[i].click();
    }, n);
    await sleep(1200);
  };

  await openForm(0);
  await p.select('#dsDose', 'قرص');
  await p.select('#dsTimes', '3');
  await p.select('#dsWhen', 'بعد الأكل');
  await p.evaluate(() => { document.getElementById('dsDays').value = '7'; document.getElementById('dsNote').value = 'للالتهاب'; });
  await p.screenshot({ path: OUT + '/dose6-1-form.png' });

  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('dsGo').click());
  await sleep(2500);
  console.log('[save 1] toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('[print] calls after 1st:', await p.evaluate(() => window.__printed));
  console.log('[sticker 1]', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ')));
  await sleep(1000);

  await openForm(1);
  await p.select('#dsDose', 'قرصين');
  await p.select('#dsTimes', '2');
  await p.select('#dsWhen', 'قبل النوم');
  await p.evaluate(() => { document.getElementById('dsDays').value = '0'; document.getElementById('dsNote').value = ''; });
  await p.evaluate(() => document.getElementById('dsGo').click());
  await sleep(2500);
  console.log('[print] calls after 2nd:', await p.evaluate(() => window.__printed));
  await sleep(1200);
  console.log('[labels] rows:', await p.evaluate(() => document.querySelectorAll('#doseBox tbody tr').length));
  console.log('[labels] text:', await p.evaluate(() => document.getElementById('doseBox').innerText.replace(/\n+/g, ' | ')));
  await p.screenshot({ path: OUT + '/dose6-2-invoice.png' });

  // print both stickers from the invoice button
  await p.evaluate(() => document.getElementById('dosePrint').click());
  await sleep(1500);
  console.log('[print] calls after button:', await p.evaluate(() => window.__printed));
  console.log('[paper] text:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ')));
  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/dose6-3-sticker.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:30px auto auto 30px;background:#fff;border:1px solid #333;z-index:99';
  });
  await p.screenshot({ path: OUT + '/dose6-4-paper.png' });

  // an edited sticker keeps one row, not two
  await openForm(0);
  await p.select('#dsTimes', '4');
  await p.evaluate(() => document.getElementById('dsGo').click());
  await sleep(2000);
  console.log('[edit] rows after edit:', await p.evaluate(() => document.querySelectorAll('#doseBox tbody tr').length));
  console.log('[edit] text:', await p.evaluate(() => document.getElementById('doseBox').innerText.replace(/\n+/g, ' | ')));
  await p.screenshot({ path: OUT + '/dose6-5-edited.png' });

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
