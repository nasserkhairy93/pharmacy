const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8161';
const OUT = process.env.OUT || '/downloads/qa27';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const page = await b.newPage();
  await page.setViewport({ width: 1366, height: 768 });
  await page.goto(BASE, { waitUntil: 'networkidle2' });
  await page.type('#loginForm input[name=u]', 'admin');
  await page.type('#loginForm input[name=p]', 'test1234');
  await page.click('#loginForm button');
  await page.waitForSelector('.stat', { timeout: 20000 });

  const res = await page.evaluate(async () => {
    const R = [];
    const probe = async (name, fn) => { try { R.push({ name, got: 'OK', data: await fn() }); } catch (e) { R.push({ name, got: 'ERR ' + (e.status || '') + ' ' + e.message.slice(0, 90) }); } };
    const find = async (q) => (await api('drugs', { q, limit: 5 })).rows;

    // returns, with the movement key the service uses
    await probe('return more than sold', async () => {
      const last = (await api('sales', { limit: 1 })).rows[0];
      const s = await api('sale_get', { id: last.id });
      const line = s.lines[0];
      const mv = line.movement_id || line.move_id || line.id;
      return { keys: Object.keys(line), mv, r: await api('return_customer', { sale_movement_id: mv, qty: 999 }) };
    });
    await probe('double return of the same line', async () => {
      const last = (await api('sales', { limit: 1 })).rows[0];
      const s = await api('sale_get', { id: last.id });
      const line = s.lines[0];
      const mv = line.movement_id || line.move_id || line.id;
      const q = Math.abs(line.qty);
      await api('return_customer', { sale_movement_id: mv, qty: q });
      return api('return_customer', { sale_movement_id: mv, qty: 1 });
    });
    await probe('count apply with wild difference', async () => {
      const st = await api('stock', { limit: 1 });
      const row = st.rows[0];
      return api('count_apply', { note: 'جرد تجريبي', lines: [{ batch_id: row.batch_id || row.id, counted_qty: 100000 }] });
    });
    await probe('tax invoice math', async () => {
      const pan = (await find('PANADOL'))[0];
      const s = await api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 0 });
      const t = await api('tax_invoice', { id: s.id, vat_pct: 14, tax_id: '123-456-789' });
      return { gross: t.gross, base: t.base, vat: t.vat, net: t.net, sum_ok: (t.base + t.vat) === t.net };
    });
    await probe('dose label wording for a syrup', async () => {
      const pan = (await find('PANADOL'))[0];
      const s = await api('sale_save', { lines: [{ drug_id: pan.id, qty: 1 }], discount_pct: 0 });
      await api('dose_save', { sale_id: s.id, drug_id: pan.id, dose: '5 مل', times: 3, timing: 'بعد الأكل', days: 5, note: '' });
      const l = await api('dose_get', { sale_id: s.id });
      return l.rows[0];
    });
    await probe('alerts after an expired purchase', async () => {
      const a = await api('alerts');
      return { expired: (a.expired || []).length, near: (a.near_expiry || []).length, low: (a.low_stock || []).length,
        sample: (a.expired || [])[0] || null };
    });
    return R;
  });
  console.log(JSON.stringify(res, null, 0));

  // screenshots: customers list with the 300-char name, alerts screen
  await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'customers'); t.click(); });
  await sleep(1500);
  await page.screenshot({ path: OUT + '/ui-long-customer-name.png' });
  await page.evaluate(() => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === 'alerts'); t.click(); });
  await sleep(1500);
  await page.screenshot({ path: OUT + '/ui-alerts.png' });
  await b.close();
})();
