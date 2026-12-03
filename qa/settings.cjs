// Just the settings screen, as the admin: the discount limit and the backup card.
//   BASE=http://127.0.0.1:8160 OUT=/downloads/qa6 node qa/settings.cjs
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
  await p.type('#loginForm input[name=u]', process.env.USER_NAME || 'admin');
  await p.type('#loginForm input[name=p]', process.env.USER_PASS || 'pharm1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await p.evaluate(() => {
    const b = [...document.querySelectorAll('#tabs button')].find((x) => x.textContent.trim() === 'الإعدادات');
    if (b) b.click();
  });
  await sleep(1500);
  // take a fresh backup from the screen, so the picture shows the button working
  await p.evaluate(() => document.getElementById('bkGo').click());
  await sleep(2500);
  await p.screenshot({ path: OUT + '/backup-1-settings.png' });
  console.log('backups on screen:', await p.evaluate(() => document.getElementById('bkrows').innerText.slice(0, 200)));
  console.log('page errors:', JSON.stringify(errs));
  await b.close();
})();
