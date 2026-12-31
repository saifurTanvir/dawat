{{-- F62: Leaflet (served from /vendor/leaflet) and the location box's helper, loaded once for the admin panel. --}}
    <style>
        .dl-box { display: grid; gap: .5rem; }
        .dl-row { display: flex; flex-wrap: wrap; gap: .5rem; }
        .dl-input { width: 100%; border: 1px solid rgb(209 213 219); border-radius: .5rem; padding: .5rem .75rem; font-size: .875rem; background: #fff; }
        .dl-grow { flex: 1 1 14rem; width: auto; min-width: 0; }
        .dl-btn { border: 1px solid rgb(209 213 219); border-radius: .5rem; padding: .45rem .8rem; font-size: .875rem; font-weight: 600; background: #fff; white-space: nowrap; }
        .dl-btn:disabled { opacity: .6; }
        .dl-primary { background: rgb(30 91 63); border-color: rgb(30 91 63); color: #fff; }
        .dl-msg { color: rgb(185 28 28); font-size: .875rem; }
        .dl-results { border: 1px solid rgb(229 231 235); border-radius: .5rem; font-size: .875rem; }
        .dl-results li + li { border-top: 1px solid rgb(229 231 235); }
        .dl-results button { display: block; width: 100%; text-align: start; padding: .5rem .75rem; }
        .dl-results button:hover { background: rgb(249 250 251); }
        .dl-map { height: 22rem; width: 100%; border: 1px solid rgb(229 231 235); border-radius: .5rem; overflow: hidden; }
        .dl-hint { font-size: .75rem; color: rgb(107 114 128); }
        .dl-hint a { color: rgb(30 91 63); font-weight: 600; }
        .dark .dl-input, .dark .dl-btn:not(.dl-primary) { background: rgba(255,255,255,.05); border-color: rgba(255,255,255,.1); color: inherit; }
    </style>
    {{-- Owner, 31 Dec: from /build/assets/ (cached a year by nginx; deploy/release.sh copies it there), else the old path --}}
    @php($leaflet = is_file(public_path('build/assets/leaflet-1.9.4/leaflet.js')) ? 'build/assets/leaflet-1.9.4' : 'vendor/leaflet')
    <link rel="stylesheet" href="{{ asset($leaflet.'/leaflet.css') }}" />
    <script src="{{ asset($leaflet.'/leaflet.js') }}" defer></script>
    <script>
        window.dawatLocation = window.dawatLocation || function ({ state, searchUrl }) {
            const COORD = /(-?\d{1,2}\.\d{2,})\s*,\s*(-?\d{2,3}\.\d{2,})/;
            return {
                state, searchUrl, query: '', results: [], message: '', busy: false, point: null, map: null, marker: null,
                init() { this.fromText(true); },
                fromText(quiet = false) {
                    const text = String(this.state || '').trim();
                    let decoded = text;
                    try { decoded = decodeURIComponent(text); } catch { /* keep as typed */ }
                    const m = decoded.match(COORD);
                    if (m) { this.message = ''; this.show(parseFloat(m[1]), parseFloat(m[2])); return; }
                    // F157: a share link without numbers in it (maps.app.goo.gl/…) — the server follows it.
                    if (/https?:\/\//.test(text) && !quiet) this.resolve(text);
                },
                isLink(text) { return /https?:\/\//.test(text) || COORD.test(text); },
                // F157: open Google Maps (the app, on a phone) at the pin or at Dhaka, to pick the place there.
                get googleUrl() {
                    return this.point
                        ? `https://www.google.com/maps/search/?api=1&query=${this.point.lat},${this.point.lng}`
                        : 'https://www.google.com/maps/@23.7808,90.4067,13z';
                },
                async paste() {
                    this.message = '';
                    let text = '';
                    try { text = (await navigator.clipboard.readText()).trim(); } catch { /* not allowed */ }
                    if (!text) { this.message = 'কপি করা লিংক পাওয়া গেল না। ওপরের ঘরে চেপে ধরে "Paste" করুন।'; return; }
                    this.state = text;
                    this.fromText();
                },
                async resolve(text) {
                    this.message = ''; this.results = [];
                    this.busy = 'link';
                    try {
                        const r = await fetch(`${this.searchUrl}?q=${encodeURIComponent(text)}`, { headers: { Accept: 'application/json' } });
                        const found = (await r.json()).data || [];
                        if (found.length === 1 && found[0].label === 'লিংকের জায়গা') this.set(found[0].lat, found[0].lng);
                        else if (found.length) { this.results = found; this.message = 'লিংকে ঠিক পিনটা নেই — জায়গার নাম দিয়ে খুঁজে পাওয়া গেল। ঠিকটা বেছে নিন, তারপর পিন টেনে মিলিয়ে নিন।'; }
                        else this.message = 'এই লিংক থেকে লোকেশন পড়া গেল না। গুগল ম্যাপে জায়গাটায় চেপে ধরে লাল পিন ফেলুন, তারপর "শেয়ার" থেকে লিংক কপি করে আবার দিন — অথবা নিচের ম্যাপে পিন বসান।';
                    } catch { this.message = 'এখন লিংক পড়া যাচ্ছে না, একটু পরে আবার চেষ্টা করুন।'; }
                    this.busy = false;
                },
                set(lat, lng) {
                    this.state = `${lat.toFixed(6)}, ${lng.toFixed(6)}`;
                    this.show(lat, lng);
                },
                show(lat, lng) {
                    this.point = { lat, lng };
                    this.$nextTick(() => {
                        if (!window.L) return;
                        if (!this.map) {
                            this.map = L.map(this.$refs.map).setView([lat, lng], 17);
                            // F112: satellite photo first, so the house's roof can be found.
                            const esri = (path, extra = {}) => L.tileLayer(`https://server.arcgisonline.com/ArcGIS/rest/services/${path}/MapServer/tile/{z}/{y}/{x}`, { maxNativeZoom: 19, maxZoom: 20, ...extra });
                            const satellite = L.layerGroup([esri('World_Imagery', { attribution: 'ছবি © Esri, Maxar' }), esri('Reference/World_Transportation'), esri('Reference/World_Boundaries_and_Places')]).addTo(this.map);
                            const streets = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxNativeZoom: 19, maxZoom: 20, attribution: '© OpenStreetMap' });
                            L.control.layers({ 'স্যাটেলাইট': satellite, 'রাস্তা': streets }, null, { collapsed: false }).addTo(this.map);
                            this.marker = L.marker([lat, lng], { draggable: true }).addTo(this.map);
                            this.marker.on('dragend', () => { const p = this.marker.getLatLng(); this.set(p.lat, p.lng); });
                            this.map.on('click', (e) => { this.marker.setLatLng(e.latlng); this.set(e.latlng.lat, e.latlng.lng); });
                        } else {
                            this.marker.setLatLng([lat, lng]);
                            this.map.setView([lat, lng], Math.max(this.map.getZoom(), 16));
                        }
                        setTimeout(() => this.map.invalidateSize(), 50);
                    });
                },
                here() {
                    this.message = '';
                    if (!navigator.geolocation) { this.message = 'এই ব্রাউজারে লোকেশন নেওয়া যায় না।'; return; }
                    this.busy = 'here';
                    navigator.geolocation.getCurrentPosition(
                        (pos) => { this.busy = false; this.set(pos.coords.latitude, pos.coords.longitude); },
                        () => { this.busy = false; this.message = 'লোকেশন পাওয়া যায়নি। ব্রাউজারে লোকেশনের অনুমতি দিন, বা লিংক/ঠিকানা দিন।'; },
                        { enableHighAccuracy: true, timeout: 15000 },
                    );
                },
                async search() {
                    // A link or numbers typed in the address box: read them as a location.
                    if (this.isLink(this.query)) { this.state = this.query.trim(); this.query = ''; this.fromText(); return; }
                    this.message = ''; this.results = [];
                    this.busy = 'search';
                    try {
                        const r = await fetch(`${this.searchUrl}?q=${encodeURIComponent(this.query)}`, { headers: { Accept: 'application/json' } });
                        const json = await r.json();
                        this.results = json.data || [];
                        if (this.results.length === 1) this.pick(this.results[0]);
                        if (!this.results.length) this.message = 'খুঁজে পাওয়া যায়নি। কাছের বড় জায়গার নাম লিখুন, বা গুগল ম্যাপের লিংক দিন।';
                    } catch { this.message = 'এখন খোঁজা যাচ্ছে না।'; }
                    this.busy = false;
                },
                pick(r) { this.results = []; this.set(r.lat, r.lng); },
            };
        };
    </script>
