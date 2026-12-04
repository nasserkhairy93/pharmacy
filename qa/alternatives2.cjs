// The loop closes: a pharmacist confirms the specs on an unverified item, and only then can it match.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa25 node qa/alternatives2.cjs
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
    const tag = 'QB' + Date.now().toString().slice(-5);
    const ing = 'Metformin ' + tag;
    const mk = async (n) => (await api('drug_save', { id: 0, name_en: n + ' ' + tag, name_ar: '', manufacturer: 'شركة تجريبية',
      active_ingredient: ing, price: '5.00', min_stock: 2 })).id;
    const a = await mk('GLUCOPHAGE 500 TAB');
    const c = await mk('CANDID 500 TAB');
    await api('drug_spec_save', { id: a, strength: '500mg', form: 'tab', route: 'oral', release_type: 'immediate', verified: 1 });
    await api('drug_spec_save', { id: c, strength: '500mg', form: 'tab', route: 'oral', release_type: 'immediate', verified: 0 });
    return { tag, a, c };
  });
  const before = await p.evaluate((id) => api('alternatives', { id }), seed.a);
  console.log('[before]', JSON.stringify({ rows: before.rows.length, others: before.others.map((x) => (x.differs || []).join('+')) }));

  await p.evaluate((id) => altDlg(id), seed.a);
  await sleep(1500);
  await p.evaluate((id) => drugSpecDlg(id), seed.c);
  await sleep(1500);
  const boxState = await p.evaluate(() => document.getElementById('spV').checked);
  console.log('[unverified item opens with the confirm box empty]', boxState === false);
  await p.screenshot({ path: OUT + '/alt25-4-confirm-form.png' });
  await p.evaluate(() => { const c = document.getElementById('spV'); if (!c.checked) c.click(); document.getElementById('spGo').click(); });
  await sleep(2500);
  await p.screenshot({ path: OUT + '/alt25-5-after-confirm.png' });
  const after = await p.evaluate((id) => api('alternatives', { id }), seed.a);
  const toast = await p.evaluate(() => document.getElementById('toast').textContent);
  console.log('[after]', JSON.stringify({ rows: after.rows.map((x) => x.name_en), others: after.others.length, toast }));
  console.log('[errs]', JSON.stringify(errs));
  await b.close();
})();
