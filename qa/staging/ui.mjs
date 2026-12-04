// Browser checks on staging (Playwright, phone-sized Chrome).
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';
import { BASE, cookieValue } from './lib.mjs';

let browser;
mkdirSync('shots', { recursive: true });

export async function startBrowser() {
    browser = await chromium.launch(process.env.QA_CHROME ? { executablePath: process.env.QA_CHROME } : {});
}
export async function stopBrowser() { await browser?.close(); }

/** A phone-sized page, signed in as token (or signed out). */
export async function phone(token, { width = 390, height = 844 } = {}) {
    const ctx = await browser.newContext({
        viewport: { width, height }, deviceScaleFactor: 1, locale: 'bn-BD', timezoneId: 'Asia/Dhaka',
        httpCredentials: { username: (process.env.STAGING_AUTH || ':').split(':')[0], password: (process.env.STAGING_AUTH || ':').split(':').slice(1).join(':') },
    });
    await ctx.addCookies([{ name: 'dawat_stage', value: cookieValue(), domain: new URL(BASE).hostname, path: '/', secure: true, httpOnly: true }]);
    const p = await ctx.newPage();
    p.errors = [];
    p.on('pageerror', (e) => p.errors.push(String(e)));
    p.on('dialog', async (d) => { p.nativeDialog = d.message(); await d.dismiss(); });
    if (token !== undefined) {
        await p.goto(BASE + '/app', { waitUntil: 'domcontentloaded' });
        await p.evaluate((t) => { localStorage.clear(); if (t) localStorage.setItem('dawat.token', t); }, token);
    }
    return p;
}
export async function open(p, path, waitFor) {
    // The app keeps a connection open (notifications), so "network idle" never comes.
    await p.goto(BASE + path, { waitUntil: 'domcontentloaded', timeout: 45000 });
    if (waitFor) await p.waitForSelector(waitFor, { timeout: 20000 });
    else await p.waitForTimeout(3000);
    await p.waitForTimeout(500);
    return (await p.locator('body').innerText()).replace(/\s+/g, ' ');
}
export async function shot(p, name) {
    await p.screenshot({ path: `shots/${name}.jpg`, quality: 70, type: 'jpeg', fullPage: true });
}
export async function close(p) { if (p) await p.context().close(); }
export async function adminPage() {
    let last = '';
    for (let attempt = 0; attempt < 3; attempt++) {
        const p = await phone(undefined, { width: 1280, height: 900 });
        await p.goto(BASE + '/admin/login', { waitUntil: 'domcontentloaded', timeout: 60000 }); await p.waitForSelector('input[type=email]', { timeout: 30000 });
        await p.waitForTimeout(2500); // let Livewire wire the form first
        await p.locator('input[type=email]').first().pressSequentially('admin@dawat.test', { delay: 20 });
        await p.locator('input[type=password]').first().pressSequentially('123456', { delay: 20 });
        await p.locator('input[type=password]').first().press('Enter');
        await p.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 30000 }).catch(() => {});
        if (!p.url().includes('/login')) return p;
        last = (await p.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300);
        await shot(p, 'admin-login');
        await close(p);
    }
    throw new Error('অ্যাডমিন লগইন হয়নি: ' + last);
}
