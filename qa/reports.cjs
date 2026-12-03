// The reports screen and the shift, as the admin, then the shift as the cashier (no profit).
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa7 node qa/reports.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function signIn(user, pass) {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1360, height: 950 });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 200)));
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', user);
  await p.type('#loginForm input[name=p]', pass);
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  return { b, p, errs };
}

const openTab = async (p, label) => {
  await p.evaluate((l) => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === l);
    if (b) b.click();
  }, label);
  await sleep(1800);
};

(async () => {
  // admin: reports and shift
  const a = await signIn('admin', 'pharm1234');
  await openTab(a.p, 'التقارير');
  await a.p.screenshot({ path: OUT + '/reports-1-admin.png' });
  await openTab(a.p, 'الوردية');
  await a.p.screenshot({ path: OUT + '/shift-1-admin.png' });
  console.log('admin errors:', JSON.stringify(a.errs));
  await a.b.close();

  // cashier: the same shift screen without profit
  const c = await signIn('cash', 'cash1234');
  await openTab(c.p, 'الوردية');
  await c.p.screenshot({ path: OUT + '/shift-2-cashier.png' });
  console.log('cashier tabs:', await c.p.evaluate(() => [...document.querySelectorAll('#tabs button')].map((x) => x.textContent.trim()).join('|')));
  console.log('cashier errors:', JSON.stringify(c.errs));
  await c.b.close();
})();
