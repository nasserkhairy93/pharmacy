// Item 7: writing off expired stock, on the real screen, with the printed document.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa20 node qa/destroy.cjs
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

  // two expired batches and one that is still good
  console.log('[seed]', await p.evaluate(async () => {
    const out = [];
    for (const [name, expiry, qty] of [['AMOXIL 500 MG 20 CAPS', '2025-04', 8], ['VENTOLIN INHALER', '2024-11', 3], ['ZINNAT 250 MG 10 TABS', '2028-05', 6]]) {
      const d = (await api('drugs', { q: name.split(' ')[0], limit: 1 })).rows[0];
      if (!d) { out.push(name + ': no drug'); continue; }
      await api('purchase_save', { supplier: 'شركة النيل', supplier_invoice_no: 'EX7-' + d.id + '-' + Date.now(),
        invoice_date: '2026-12-01', lines: [{ drug_id: d.id, qty, batch_no: 'E' + Date.now() + d.id, expiry, cost: '35.00' }] });
      out.push(name + ' ok');
    }
    return out.join(' | ');
  }));

  await p.evaluate(() => {
    const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'الإتلاف');
    t.click();
  });
  await sleep(2000);
  console.log('[candidates] rows:', await p.evaluate(() => document.querySelectorAll('.dvc').length));
  console.log('[chip]', await p.evaluate(() => document.getElementById('dvCount').textContent));
  await p.screenshot({ path: OUT + '/dest7-1-candidates.png' });

  // pick the first two expired batches
  await p.evaluate(() => {
    const boxes = Array.from(document.querySelectorAll('.dvc')).slice(0, 2);
    boxes.forEach((x) => { x.checked = true; x.dispatchEvent(new Event('change')); });
    document.getElementById('dvWitness').value = 'محمد سيد';
    document.getElementById('dvNote').value = 'إتلاف شهري';
  });
  await sleep(500);
  console.log('[chip] after pick:', await p.evaluate(() => document.getElementById('dvCount').textContent));
  await p.evaluate(() => { window.__printed = 0; window.print = () => { window.__printed++; }; });
  await p.evaluate(() => document.getElementById('dvGo').click());
  await sleep(3000);
  console.log('[save] toast:', await p.evaluate(() => document.getElementById('toast').textContent));
  console.log('[print] calls:', await p.evaluate(() => window.__printed));
  console.log('[paper] text:', await p.evaluate(() => document.getElementById('print').innerText.replace(/\n+/g, ' | ').slice(0, 600)));
  await sleep(1500);
  console.log('[docs] rows:', await p.evaluate(() => document.querySelectorAll('#dvDocs tbody tr').length));
  console.log('[docs] first row:', await p.evaluate(() => { const r = document.querySelector('#dvDocs tbody tr'); return r ? r.innerText.replace(/\n+/g, ' | ') : ''; }));
  console.log('[candidates] left:', await p.evaluate(() => document.querySelectorAll('.dvc').length));
  await p.screenshot({ path: OUT + '/dest7-2-after.png' });

  await p.emulateMediaType('print');
  await p.pdf({ path: OUT + '/dest7-3-document.pdf', preferCSSPageSize: true, printBackground: true });
  await p.emulateMediaType(null);
  await p.evaluate(() => {
    const el = document.getElementById('print');
    el.style.cssText = 'display:block;position:fixed;inset:20px auto auto 20px;background:#fff;border:1px solid #333;z-index:99;transform:scale(.8);transform-origin:top left';
  });
  await p.screenshot({ path: OUT + '/dest7-4-paper.png' });

  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
