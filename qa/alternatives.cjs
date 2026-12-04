// Alternatives QA: same ingredient is not the same medicine. Catalogue matches only, for the pharmacist.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa25 node qa/alternatives.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 1100 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  p.on('dialog', (d) => d.accept());
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'admin');
  await p.type('#loginForm input[name=p]', 'pharm1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });

  const seed = await p.evaluate(async () => {
    const tag = 'QA' + Date.now().toString().slice(-5);
    const mk = async (name, price, ing) => (await api('drug_save', { id: 0, name_en: name + ' ' + tag, name_ar: '', manufacturer: 'شركة تجريبية',
      active_ingredient: ing, price: price, min_stock: 2 })).id;
    const spec = async (id, strength, form, route, release, verified) => api('drug_spec_save',
      { id, strength, form, route, release_type: release, verified: verified ? 1 : 0 });
    const a = await mk('PANADOL 500 TAB', '10.00', 'Paracetamol');
    const b = await mk('ADOL 500 TAB', '8.00', 'Paracetamol');
    const c = await mk('PANADOL EXTRA 1G TAB', '12.00', 'Paracetamol');
    const d = await mk('PANADOL SYRUP 100ML', '9.00', 'Paracetamol');
    const e = await mk('PANADOL SR 500 TAB', '14.00', 'Paracetamol');
    const f = await mk('ADOL EXTRA 500 TAB', '7.50', 'Paracetamol');
    await spec(a, '500mg', 'tab', 'oral', 'immediate', true);
    await spec(b, '500 MG', 'tab', 'oral', 'immediate', true);
    await spec(c, '1g', 'tab', 'oral', 'immediate', true);
    await spec(d, '500mg', 'syrup', 'oral', 'immediate', true);
    await spec(e, '500mg', 'tab', 'oral', 'extended', true);
    await spec(f, '500mg', 'tab', 'oral', 'immediate', false);
    return { tag, a };
  });
  console.log('[seed]', JSON.stringify(seed));

  const api1 = await p.evaluate((id) => api('alternatives', { id }), seed.a);
  console.log('[api]', JSON.stringify({ basis: api1.basis, label: api1.label, source: api1.source,
    rows: api1.rows.map((x) => x.name_en + ' ' + x.strength + '/' + x.form + '/' + x.route + '/' + x.release_type),
    others: api1.others.map((x) => x.name_en + ' -> ' + (x.differs || []).join('+')) }));

  await p.evaluate((q) => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'الأصناف'); if (t) t.click(); }, null);
  await sleep(1200);
  await p.evaluate((tag) => { const q = document.getElementById('dq'); q.value = 'PANADOL 500 TAB ' + tag; q.dispatchEvent(new Event('input')); }, seed.tag);
  await sleep(1800);
  await p.screenshot({ path: OUT + '/alt25-1-list.png' });
  await p.evaluate(() => { const b = [...document.querySelectorAll('#drows button')].find((x) => x.textContent.trim() === 'بدائل'); if (b) b.click(); });
  await sleep(2500);
  await p.screenshot({ path: OUT + '/alt25-2-matches.png', fullPage: false });
  const dlg = await p.evaluate(() => {
    const m = document.querySelector('#modal, .modal');
    return { text: m ? m.innerText.replace(/\n+/g, ' | ').slice(0, 900) : 'NO MODAL',
      buttons: m ? [...m.querySelectorAll('button')].map((x) => x.textContent.trim()) : [] };
  });
  console.log('[dialog]', JSON.stringify(dlg));
  // the spec dialog, where a person confirms what makes a match possible
  await p.evaluate(() => { const b = [...document.querySelectorAll('button')].find((x) => x.textContent.includes('تسجيل وتأكيد المواصفات')); if (b) b.click(); });
  await sleep(1500);
  await p.screenshot({ path: OUT + '/alt25-3-spec.png' });
  console.log('[errs]', JSON.stringify(errs));
  await b.close();
})();
