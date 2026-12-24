// Owner (24 Dec): the store apps' start. Same app as the website (resources/js/app.js); the
// contact numbers the site writes into the page come from the server here.
import '../resources/css/app.css';
import { API_ORIGIN } from '../resources/js/lib/native';

const KEY = 'dawat.app-config';
try {
    window.DAWAT_CONTACT = JSON.parse(localStorage.getItem(KEY) || 'null')?.contact;
} catch {
    // first open: the built-in numbers (lib/contact.js) until the server answers
}
fetch(`${API_ORIGIN}/api/v1/app-config`, { headers: { Accept: 'application/json' } })
    .then((r) => (r.ok ? r.json() : null))
    .then((cfg) => cfg && localStorage.setItem(KEY, JSON.stringify(cfg)))
    .catch(() => {});

import('../resources/js/app.js');
