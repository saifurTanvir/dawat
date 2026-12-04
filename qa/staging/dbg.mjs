import { openSite, BASE } from './lib.mjs';
import { startBrowser, stopBrowser, adminPage, shot } from './ui.mjs';
await openSite(); await startBrowser();
const A = await adminPage();
const steps = JSON.parse(process.argv[2]);
for (const s of steps) {
  if (s.go) { await A.goto(BASE + s.go, { waitUntil: 'domcontentloaded' }); await A.waitForLoadState('networkidle').catch(()=>{}); }
  if (s.scroll) { for (let i=0;i<10;i++){ await A.mouse.wheel(0, 800); await A.waitForTimeout(500);} await A.waitForLoadState('networkidle').catch(()=>{}); }
  if (s.click) { await A.getByRole('button', { name: s.click }).or(A.getByRole('link',{name:s.click})).locator('visible=true').first().click(); await A.waitForTimeout(1500); }
  if (s.wait) await A.waitForTimeout(s.wait);
  if (s.text) console.log('TEXT', (await A.locator(s.text).first().innerText()).replace(/\s+/g,' ').slice(0, 3000));
  if (s.labels) console.log('LABELS', JSON.stringify(await A.locator('.fi-modal-window:visible label, .fi-modal-window:visible [role=switch], .fi-modal-window:visible button').evaluateAll(es => es.map(e => (e.tagName+'|'+(e.innerText||'').trim().replace(/\s+/g,' ')+'|'+(e.getAttribute('for')||e.getAttribute('aria-label')||'')).slice(0,120)))));
  if (s.html) console.log('HTML', (await A.locator(s.html).first().innerHTML()).replace(/\s+/g,' ').slice(0, 4000));
  if (s.shot) await shot(A, s.shot);
}
await stopBrowser();
