// Item 4: prescribing warnings at the counter, on the real screen.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa17 node qa/interactions.cjs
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

  // four items with known ingredients, and stock for each
  const made = await p.evaluate(async () => {
    const want = [
      ['MAREVAN 5 MG 28 TABS', 'WARFARIN'],
      ['BRUFEN 400 MG 30 TABS', 'IBUPROFEN'],
      ['ROACCUTANE 20 MG 30 CAPS', 'ISOTRETINOIN'],
      ['AMOXIL 500 MG 20 CAPS', 'AMOXICILLIN'],
    ];
    const out = {};
    for (const [name, ing] of want) {
      let d = (await api('drugs', { q: name, limit: 1 })).rows.find((x) => x.name_en === name);
      if (!d) d = await api('drug_save', { name_en: name, name_ar: '', manufacturer: '', price: '50.00', active_ingredient: ing });
      const have = (await api('batches', { drug_id: d.id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
      if (have < 3) {
        await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'RX-' + Date.now() + d.id,
          invoice_date: '2026-12-01', lines: [{ drug_id: d.id, qty: 10, batch_no: 'X' + d.id, expiry: '2027-10', cost: '30.00' }] });
      }
      out[ing] = d.id;
    }
    return out;
  });
  console.log('drugs:', JSON.stringify(made));

  const tab = (name) => p.evaluate((n) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === n);
    if (b) b.click();
  }, name);
  const add = async (name) => {
    await p.evaluate((n) => { const q = document.getElementById('q'); q.value = n; q.dispatchEvent(new Event('input')); }, name);
    await sleep(1300);
    await p.evaluate(() => { const r = document.querySelector('#results .r[onclick]'); if (r) r.click(); });
    await sleep(900);
  };
  const warn = () => p.evaluate(() => (document.getElementById('rxwarn') || {}).innerText.replace(/\n+/g, ' | '));

  await tab('بيع');
  await sleep(1500);

  // 1) two drugs that clash
  await add('MAREVAN 5 MG');
  await add('BRUFEN 400 MG');
  console.log('[interaction]', await warn());
  await p.screenshot({ path: OUT + '/rx-1-interaction.png' });

  // 2) a pregnant patient and a drug that must not be given
  await p.evaluate(() => { const c = document.getElementById('preg'); c.click(); });
  await sleep(500);
  await add('ROACCUTANE 20 MG');
  console.log('[pregnancy]', await warn());
  await p.screenshot({ path: OUT + '/rx-2-pregnancy.png' });

  // 3) a stated allergy
  await p.evaluate(() => { const c = document.getElementById('preg'); if (c.checked) c.click(); });
  await p.evaluate(() => {
    const el = document.getElementById('allergy');
    el.value = 'بنسلين';
    el.dispatchEvent(new Event('input'));
  });
  await sleep(900);
  await add('AMOXIL 500 MG');
  console.log('[allergy]', await warn());
  await p.screenshot({ path: OUT + '/rx-3-allergy.png' });

  // 4) the sale goes through and the warning is on the record
  await p.evaluate(async () => {
    for (const l of S.cart) {
      const have = (await api('batches', { drug_id: l.drug_id })).rows.reduce((n, x) => n + x.qty_on_hand, 0);
      if (have < 2) {
        await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'RXS-' + Date.now() + l.drug_id,
          invoice_date: '2026-12-01', lines: [{ drug_id: l.drug_id, qty: 10, batch_no: 'Y' + l.drug_id, expiry: '2027-10', cost: '30.00' }] });
      }
    }
  });
  await p.evaluate(() => { window.print = () => {}; });
  await p.evaluate(() => document.getElementById('saveSale').click());
  await sleep(2500);
  console.log('[sale] toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
