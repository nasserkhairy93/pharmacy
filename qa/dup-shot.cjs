const puppeteer = require('/tmp/pp/node_modules/puppeteer-core');
(async () => {
  const b = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'], headless: 'new' });
  const p = await b.newPage();
  await p.setViewport({ width: 1366, height: 900 });
  await p.goto('http://127.0.0.1:8161', { waitUntil: 'networkidle2' });
  await p.type('#loginForm input[name=u]', 'admin');
  await p.type('#loginForm input[name=p]', 'test1234');
  await p.click('#loginForm button');
  await p.waitForSelector('.stat', { timeout: 20000 });
  await new Promise((r) => setTimeout(r, 1500));
  await p.screenshot({ path: '/downloads/qa27/ui-duplicate-invoices.png' });
  await b.close();
})();
