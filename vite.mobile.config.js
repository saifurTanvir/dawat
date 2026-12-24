// Owner (24 Dec): builds the website's app for one store app — `MOBILE_APP=customer npm run build:mobile`.
// Same code as the site; output in mobile/dist/<app>, which Capacitor puts inside the app.
import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { cpSync, mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const app = process.env.MOBILE_APP || 'customer';
const pub = `mobile/.public-${app}`;
mkdirSync(pub, { recursive: true });
for (const dir of ['brand', 'icons', 'fonts']) {
    try {
        cpSync(`public/${dir}`, `${pub}/${dir}`, { recursive: true });
    } catch {
        // not every folder exists
    }
}

export default defineConfig({
    root: 'mobile',
    base: './',
    publicDir: `.public-${app}`,
    define: {
        'import.meta.env.VITE_APP_FLAVOR': JSON.stringify(app),
        'import.meta.env.VITE_APP_BUILD': JSON.stringify(process.env.MOBILE_BUILD || 'dev'),
    },
    plugins: [
        vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } }),
        tailwindcss(),
    ],
    resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) } },
    build: { outDir: `dist/${app}`, emptyOutDir: true },
});
