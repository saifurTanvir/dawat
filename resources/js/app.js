import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { router } from './router';
import { registerServiceWorker } from './lib/pwa';
import { NATIVE, startNativeBack } from './lib/native';
import { startNativePush } from './lib/push';
import './voice-input'; // F154: a mic on every text box

const app = createApp(App);
app.use(createPinia());
app.use(router);
app.mount('#app');

if (NATIVE) {
    // A store app: phone notifications, and the newest screens from the server (lib/native.js).
    startNativePush(router);
    startNativeBack(router);
    import('@capgo/capacitor-updater').then(({ CapacitorUpdater }) => CapacitorUpdater.notifyAppReady()).catch(() => {});
} else {
    registerServiceWorker();
}
