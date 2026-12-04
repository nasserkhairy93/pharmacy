// UI/UX audit: walk every tab as a role at a desktop size, screenshot it, and measure layout faults.
//   ROLE=admin W=1366 H=768 OUT=/downloads/qa26 node qa/uxaudit.cjs
const puppeteer = require(process.env.PUPPETEER || '/tmp/pp/node_modules/puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:8160';
const OUT = process.env.OUT || '/downloads';
const ROLE = process.env.ROLE || 'admin';
const W = Number(process.env.W || 1366), H = Number(process.env.H || 768);
const CHROME = process.env.CHROME || '/usr/bin/google-chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const CREDS = { admin: ['admin', 'pharm1234'], pharmacist: ['pharma', 'pharma1234'], cashier: ['cash', 'cash1234'] };

(async () => {
  const b = await puppeteer.launch({ executablePath: CHROME, args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: W, height: H });
  const errs = [];
  p.on('pageerror', (e) => errs.push(String(e).slice(0, 160)));
  p.on('console', (m) => { if (m.type() === 'error') errs.push('console: ' + m.text().slice(0, 160)); });
  p.on('dialog', (d) => d.accept());
  await p.goto(BASE, { waitUntil: 'networkidle2' });
  const [u, pw] = process.env.USER_NAME ? [process.env.USER_NAME, process.env.PASS] : CREDS[ROLE];
  await p.type('#loginForm input[name=u]', u);
  await p.type('#loginForm input[name=p]', pw);
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });

  const tabs = await p.evaluate(() => [...document.querySelectorAll('#tabs button')].map((x) => [x.dataset.tab, x.textContent.trim()]));
  const out = [];
  for (const [key, label] of tabs) {
    await p.evaluate((k) => { const t = [...document.querySelectorAll('#tabs button')].find((x) => x.dataset.tab === k); if (t) t.click(); }, key);
    await sleep(1100);
    const m = await p.evaluate(() => {
      const vis = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
      const main = document.getElementById('main');
      const docOver = document.documentElement.scrollWidth - window.innerWidth;
      const clipped = [];
      main.querySelectorAll('td,th,button,label,h2,h3,h4,span,div,option').forEach((el) => {
        if (!vis(el) || el.children.length) return;
        const s = getComputedStyle(el);
        if ((s.overflow === 'hidden' || s.overflowX === 'hidden' || s.textOverflow === 'ellipsis' || s.whiteSpace === 'nowrap')
          && (el.scrollWidth > el.clientWidth + 3)) {
          clipped.push(el.tagName + '.' + (el.className || '') + ' "' + el.textContent.trim().slice(0, 34) + '" +' + (el.scrollWidth - el.clientWidth) + 'px');
        }
      });
      const small = [...main.querySelectorAll('button')].filter(vis).map((el) => el.getBoundingClientRect())
        .filter((r) => r.height < 26 || r.width < 26).length;
      const boxes = [...main.querySelectorAll('button,input,select,.chip,th,td')].filter(vis)
        .map((el) => ({ el, r: el.getBoundingClientRect() }));
      let overlaps = 0; const pairs = [];
      for (let i = 0; i < boxes.length; i++) {
        for (let j = i + 1; j < boxes.length; j++) {
          const A = boxes[i], B = boxes[j];
          if (A.el.contains(B.el) || B.el.contains(A.el)) continue;
          const w = Math.min(A.r.right, B.r.right) - Math.max(A.r.left, B.r.left);
          const h = Math.min(A.r.bottom, B.r.bottom) - Math.max(A.r.top, B.r.top);
          if (w <= 1 || h <= 1) continue;
          const area = w * h, small2 = Math.min(A.r.width * A.r.height, B.r.width * B.r.height);
          if (small2 > 0 && area / small2 > 0.4) { overlaps++; if (pairs.length < 3) pairs.push(A.el.tagName + '|' + B.el.tagName + ' ' + Math.round(area / small2 * 100) + '%'); }
        }
      }
      const dir = getComputedStyle(main).direction;
      return { docOver, clipped: clipped.slice(0, 6), clippedCount: clipped.length, small, overlaps, pairs, dir,
        rows: main.querySelectorAll('tbody tr').length, textLen: main.innerText.replace(/\s+/g, ' ').trim().length };
    });
    const file = `${OUT}/${ROLE}-${W}-${key}.png`;
    await p.screenshot({ path: file });
    out.push({ tab: key, label, ...m, file });
  }
  console.log(JSON.stringify({ role: ROLE, width: W, height: H, errs: errs.slice(0, 5), screens: out }, null, 0));
  await b.close();
})();
