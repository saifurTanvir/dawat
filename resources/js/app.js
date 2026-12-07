import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { router } from './router';
import { registerServiceWorker } from './lib/pwa';
import './voice-input'; // F154: a mic on every text box

const app = createApp(App);
app.use(createPinia());
app.use(router);
app.mount('#app');

registerServiceWorker();
