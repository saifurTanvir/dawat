import { openSite, BASE } from './lib.mjs';
import { startBrowser, stopBrowser, adminPage } from './ui.mjs';
await openSite(); await startBrowser();
const A = await adminPage();
for (const path of process.argv.slice(2)) {
  await A.goto(BASE + path); await A.waitForLoadState('networkidle');
  const vis = await A.locator('main button:visible, main a.fi-btn:visible, main a.fi-link:visible, main [role=tab]:visible').allInnerTexts();
  console.log('##', path, '\nVIS:', [...new Set(vis.map(x=>x.trim().replace(/\s+/g,' ')).filter(Boolean))].join(' | '));
  const trig = A.locator('main .fi-dropdown-trigger:visible');
  const n = await trig.count();
  for (let i=0;i<n && i<8;i++){ await trig.nth(i).click().catch(()=>{}); await A.waitForTimeout(400);
    const items = await A.locator('.fi-dropdown-panel:visible').allInnerTexts(); if (items.length) console.log('DD', i, items.join(' ').replace(/\s+/g,' ').slice(0,400)); await A.keyboard.press('Escape'); await A.waitForTimeout(200);}
}
await stopBrowser();
