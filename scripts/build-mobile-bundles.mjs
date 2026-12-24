// Owner (24 Dec): after every deploy build, the newest screens of each store app as a zip the apps
// download by themselves (live update — api/v1/app-update/<app>). Same code as the website.
import { createHash } from 'node:crypto';
import { execSync } from 'node:child_process';
import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';

const apps = JSON.parse(readFileSync('mobile/apps.json', 'utf8'));
const version = process.env.MOBILE_BUILD || new Date().toISOString().replace(/\D/g, '').slice(0, 14);

for (const [app, cfg] of Object.entries(apps)) {
    execSync('npx vite build --config vite.mobile.config.js --logLevel warn', { stdio: 'inherit', env: { ...process.env, MOBILE_APP: app, MOBILE_BUILD: version } });
    const out = `public/app-bundles/${app}`;
    rmSync(out, { recursive: true, force: true });
    mkdirSync(out, { recursive: true });
    const file = `${version}.zip`;
    execSync(`cd mobile/dist/${app} && zip -qr ../../../${out}/${file} .`);
    // The apps refuse a bundle without its SHA-256.
    const checksum = createHash('sha256').update(readFileSync(`${out}/${file}`)).digest('hex');
    writeFileSync(`${out}/latest.json`, JSON.stringify({ version, file, checksum, native_min: cfg.nativeMin ?? '1.0' }));
    console.log(`${app}: ${out}/${file}`);
}
