import { openSite, BASE } from './lib.mjs';
import { startBrowser, stopBrowser, adminPage } from './ui.mjs';
await openSite(); await startBrowser();
const A = await adminPage();
const plan = JSON.parse(process.argv[2]);
for (const [path, btn] of plan) {
  await A.goto(BASE + path); await A.waitForLoadState('networkidle');
  if (!btn) { console.log('##', path, (await A.locator('main button:visible, main a:visible').allInnerTexts()).map(x=>x.trim().replace(/\s+/g,' ')).filter(Boolean).join(' | ').slice(0,700)); continue; }
  await A.getByRole('button', { name: btn }).or(A.getByRole('link', { name: btn })).locator('visible=true').first().click(); await A.waitForTimeout(1500);
  const m = A.locator('.fi-modal-window:visible').last();
  console.log('##', path, btn, '=>', (await m.locator('label, .fi-modal-footer-actions button').allInnerTexts()).map(x=>x.trim().replace(/\s+/g,' ')).filter(Boolean).join(' | ').slice(0, 900));
}
await stopBrowser();
