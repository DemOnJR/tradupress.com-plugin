// Render HTML files to PNG at exact sizes. usage: node render.js <jobs.json>
// jobs: [{ "html": "/abs/file.html", "out": "/abs/out.png", "w": 772, "h": 250, "css": ":root{--k:2}" }]
const { chromium } = require('playwright-core');
const fs = require('fs');
(async () => {
  const jobs = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  const browser = await chromium.launch({ executablePath: process.env.CHROME, args: ['--no-sandbox', '--font-render-hinting=none'] });
  for (const j of jobs) {
    const page = await browser.newPage({ viewport: { width: j.w, height: j.h }, deviceScaleFactor: 1 });
    await page.goto('file://' + j.html, { waitUntil: 'networkidle' });
    if (j.css) { await page.addStyleTag({ content: j.css }); }
    await page.evaluate(() => document.fonts.ready);
    const fam = await page.evaluate(() => [...document.fonts].filter(f => f.status === 'loaded').map(f => f.family + ' ' + f.weight));
    await page.screenshot({ path: j.out, clip: { x: 0, y: 0, width: j.w, height: j.h } });
    console.log(j.out, 'fonts:', [...new Set(fam)].join(', '));
    await page.close();
  }
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
