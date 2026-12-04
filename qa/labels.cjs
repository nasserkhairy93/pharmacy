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
  const setVal = (sel, v) => page.evaluate((s, val) => { const el = document.querySelector(s); if (!el) throw new Error('no ' + s); el.value = val; el.dispatchEvent(new Event('input')); el.dispatchEvent(new Event('change')); }, sel, v);
  const tab = async (t) => { await page.evaluate((tt) => { [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === tt).click(); }, t); await sleep(1400); };
  const login = async (u, p) => {
    await page.goto(BASE, { waitUntil: 'networkidle2' });
    await setVal('#loginForm input[name=u]', u); await setVal('#loginForm input[name=p]', p);
    await page.click('#loginForm button'); await page.waitForSelector('.stat', { timeout: 20000 }); await sleep(800);
  };

  await login('admin', 'test1234');
  // a syrup and a controlled drug, made through the app's own API
  out.seed = await page.evaluate(async () => {
    const syrup = await api('drug_save', { name_en: 'QA SYRUP 120 ML', name_ar: 'شراب', manufacturer: '', price: '30.00' });
    await api('drug_spec_save', { id: syrup.id, strength: '100mg/5ml', form: 'syrup', route: 'oral', release_type: 'immediate', verified: 1 });
    const ctl = await api('drug_save', { name_en: 'QA CONTROLLED 10 MG', name_ar: 'مخدر', manufacturer: '', price: '80.00', controlled: 1 });
    const opts = await api('dose_units', { drug_id: syrup.id });
    await api('purchase_save', { supplier: 'مورد', supplier_invoice_no: 'QA-1', invoice_date: '2026-12-04',
      lines: [{ drug_id: syrup.id, qty: 10, batch_no: 'S1', expiry: '2028-06', cost: '20.00' },
              { drug_id: ctl.id, qty: 10, batch_no: 'C1', expiry: '2028-06', cost: '60.00' }] });
    await api('user_save', { username: 'cash', password: 'cash1234', role: 'cashier' });
    return { syrup: syrup.id, ctl: ctl.id, units: opts.units };
  });

  // 1) the sticker units for a syrup
  await tab('sell');
  await setVal('#q', 'QA SYRUP');
  await sleep(900);
  await page.evaluate(() => document.querySelector('#results .r').click());
  await sleep(800);
  await page.click('#saveSale');
  await sleep(2200);
  await page.evaluate(() => { const b2 = [...document.querySelectorAll('#mbox button')].find((x) => /إرشادات/.test(x.textContent)); if (b2) b2.click(); });
  await sleep(1500);
  out.doseUnits = await page.evaluate(() => [...document.querySelectorAll('#dsDose option')].map((o) => o.textContent));
  out.doseDialog = await page.evaluate(() => document.querySelector('#mbox').innerText.slice(0, 400));
  await shot('05-dose-units-syrup');
  await page.evaluate(() => closeModal());
  await sleep(400);

  // 2) the drug screen shows the controlled flag
  await tab('drugs');
  await setVal('#dq', 'QA CONTROLLED');
  await sleep(1200);
  await page.evaluate(() => { const b2 = [...document.querySelectorAll('#drows button')].find((x) => /تعديل/.test(x.textContent)); if (b2) b2.click(); });
  await sleep(1200);
  out.controlledChecked = await page.evaluate(() => !!document.getElementById('dctl') && document.getElementById('dctl').checked);
  await shot('06-drug-controlled-flag');
  await page.evaluate(() => closeModal());

  // 3) a cashier cannot put it on the invoice
  await page.evaluate(() => document.getElementById('btnOut').click());
  await sleep(1200);
  await login('cash', 'cash1234');
  await tab('sell');
  await setVal('#q', 'QA CONTROLLED');
  await sleep(900);
  out.chipInResults = await page.evaluate(() => document.querySelector('#results .r').innerText);
  await page.evaluate(() => document.querySelector('#results .r').click());
  await sleep(1200);
  out.cashierToast = await page.evaluate(() => document.getElementById('toast').textContent);
  out.cartAfter = await page.evaluate(() => document.getElementById('cart').innerText.trim());
  await shot('07-cashier-blocked');
  require('fs').writeFileSync(`${OUT}/labels.json`, JSON.stringify(out, null, 2));
  console.log(JSON.stringify(out, null, 2).slice(0, 1500));
  await b.close();
})();
