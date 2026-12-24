// Owner (24 Dec): three store apps from the one website app. MOBILE_APP picks which (mobile/apps.json);
// each has its own Android and iOS project under mobile/<app>/.
import { readFileSync } from 'fs';

const apps = JSON.parse(readFileSync(__dirname + '/mobile/apps.json', 'utf8'));
const app = process.env.MOBILE_APP || 'customer';
const a = apps[app as keyof typeof apps];

const config = {
    appId: a.appId,
    appName: a.appName,
    webDir: `mobile/dist/${app}`,
    android: { path: `mobile/${app}/android` },
    ios: { path: `mobile/${app}/ios` },
    server: { androidScheme: 'https' },
    plugins: {
        // Dark icons on our light page; the page keeps clear of the bars itself (app.css).
        SystemBars: { style: 'LIGHT', insetsHandling: 'css', initialViewportFitValueHint: 'cover' },
        SplashScreen: { launchShowDuration: 800, backgroundColor: '#FBF8F1' },
        PushNotifications: { presentationOptions: ['badge', 'sound', 'alert'] },
        // The newest screens come from our own server after every deploy (no store update needed).
        CapacitorUpdater: { autoUpdate: true, updateUrl: `https://dawat.cloud/api/v1/app-update/${app}`, statsUrl: '', channelUrl: '', appReadyTimeout: 15000 },
    },
};

export default config;
