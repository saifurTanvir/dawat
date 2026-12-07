// F154 (owner, 7 Dec): speak instead of typing, in every text box — admin panel, app and
// website. When a text box has focus, a small mic button sits at its end; tap it, speak
// Bangla, and the words are written into the box where the cursor is, as if typed (so
// Vue, Livewire and Alpine all see them). Uses the browser's own speech recognition
// (Chrome on Android/desktop, Safari); where there is none, no button is shown.
//
// One button floats over the focused box instead of being put inside each form, so the
// pages' own DOM (Vue, Livewire) is never touched. A box opts out with data-no-mic; a
// form can ask for another language with data-voice-form="en-US".

const Rec = typeof window !== 'undefined' && (window.SpeechRecognition || window.webkitSpeechRecognition);

const TEXT_TYPES = new Set(['text', 'search', 'tel', 'number', '']);
const BN_DIGITS = '০১২৩৪৫৬৭৮৯';
const MIC = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>';
const STOP = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2" fill="currentColor"/></svg>';

export function isVoiceField(el) {
    if (!el || el.disabled || el.readOnly) return false;
    if (el.closest('[data-no-mic], [data-voice-target], .fi-select-input, [role=combobox], [contenteditable]')) return false;
    if (el.getAttribute('role') === 'combobox' || el.autocomplete === 'one-time-code') return false;
    if (el.tagName === 'TEXTAREA') return true;
    return el.tagName === 'INPUT' && TEXT_TYPES.has((el.getAttribute('type') || '').toLowerCase());
}

/** Where the spoken words go: numbers become Western digits for phone/number boxes. */
export function spokenValue(field, said) {
    const numeric = field.type === 'tel' || field.type === 'number' || field.inputMode === 'tel' || field.inputMode === 'numeric';
    if (numeric) {
        const digits = said.replace(/[০-৯]/g, (d) => String(BN_DIGITS.indexOf(d))).replace(/[^\d.+]/g, '');
        return { value: field.value + digits, caret: null };
    }
    const text = said.trim();
    const start = field.selectionStart ?? field.value.length;
    const end = field.selectionEnd ?? start;
    const before = field.value.slice(0, start);
    const after = field.value.slice(end);
    const pre = before && !/\s$/.test(before) ? ' ' : '';
    const post = after && !/^\s/.test(after) ? ' ' : '';
    const inserted = pre + text + post;
    return { value: before + inserted + after, caret: before.length + inserted.length };
}

function setup() {
    if (!Rec || window.__dawatVoice) return;
    window.__dawatVoice = true;

    const style = document.createElement('style');
    style.textContent = `
.dawat-voice{position:fixed;z-index:2147483000;display:none;align-items:center;gap:.35rem;pointer-events:none}
.dawat-voice button{pointer-events:auto;width:2rem;height:2rem;border-radius:9999px;display:grid;place-items:center;border:0;cursor:pointer;
  color:rgb(30 91 63);background:rgb(223 233 226);box-shadow:0 1px 3px rgb(0 0 0/.15)}
.dawat-voice button:focus-visible{outline:3px solid rgb(217 160 40);outline-offset:2px}
.dawat-voice[data-on] button{color:#fff;background:rgb(184 50 42);animation:dawat-voice-pulse 1.2s infinite}
.dawat-voice span{pointer-events:none;font:600 .8rem/1.2 system-ui,sans-serif;color:#fff;background:rgb(30 30 30/.85);
  padding:.3rem .55rem;border-radius:.5rem;white-space:nowrap;display:none}
.dawat-voice span:not(:empty){display:block}
@keyframes dawat-voice-pulse{50%{opacity:.65}}
@media (prefers-reduced-motion:reduce){.dawat-voice[data-on] button{animation:none}}`;
    document.head.appendChild(style);

    const box = document.createElement('div');
    box.className = 'dawat-voice';
    box.innerHTML = `<span role="status" aria-live="polite"></span><button type="button" title="বলে লিখুন (বাংলায়)" aria-label="বলে লিখুন">${MIC}</button>`;
    const note = box.querySelector('span');
    const button = box.querySelector('button');
    document.body.appendChild(box);

    let field = null;
    let rec = null;
    let padded = null; // [field, its own inline padding] while room is made for the button
    let noteTimer = null;

    const say = (text, ms = 0) => {
        clearTimeout(noteTimer);
        note.textContent = text;
        if (ms) noteTimer = setTimeout(() => { note.textContent = ''; }, ms);
    };

    // Make room at the box's end so the button never sits on the text.
    function pad(el) {
        if (padded?.[0] === el) return;
        unpad();
        const own = el.style.paddingInlineEnd;
        if (parseFloat(getComputedStyle(el).paddingInlineEnd) < 40) el.style.paddingInlineEnd = '2.6rem';
        padded = [el, own];
    }

    function unpad() {
        if (padded) padded[0].style.paddingInlineEnd = padded[1];
        padded = null;
    }

    function place() {
        if (!field || !field.isConnected) return hide(true);
        pad(field);
        const r = field.getBoundingClientRect();
        if (r.width < 60 || r.bottom < 0 || r.top > window.innerHeight) { box.style.display = 'none'; return; }
        const size = 32;
        const top = field.tagName === 'TEXTAREA' ? r.top + 6 : r.top + (r.height - size) / 2;
        box.style.display = 'flex';
        box.style.top = `${Math.round(top)}px`;
        box.style.right = `${Math.round(window.innerWidth - r.right + 6)}px`;
    }

    function hide(force = false) {
        if (rec && !force) return;
        if (rec) rec.abort();
        unpad();
        field = null;
        box.style.display = 'none';
        say('');
    }

    function stopped() {
        rec = null;
        box.removeAttribute('data-on');
        button.innerHTML = MIC;
        button.setAttribute('aria-label', 'বলে লিখুন');
        if (field && document.activeElement !== field) hide();
    }

    function write(said) {
        if (!field || !said.trim()) return;
        const { value, caret } = spokenValue(field, said);
        field.focus({ preventScroll: true });
        field.value = value;
        if (caret !== null) {
            try { field.setSelectionRange(caret, caret); } catch { /* number boxes have no cursor */ }
        }
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function start() {
        if (rec) { rec.stop(); return; }
        const r = new Rec();
        r.lang = field.closest('[data-voice-form]')?.dataset.voiceForm || 'bn-BD';
        r.interimResults = true;
        r.maxAlternatives = 1;
        r.onresult = (e) => {
            let final = '';
            let partial = '';
            for (let i = e.resultIndex; i < e.results.length; i++) {
                if (e.results[i].isFinal) final += e.results[i][0].transcript;
                else partial += e.results[i][0].transcript;
            }
            if (partial) say(partial);
            if (final) { say(''); write(final); }
        };
        r.onerror = (e) => {
            say(e.error === 'not-allowed' || e.error === 'service-not-allowed'
                ? 'মাইকের অনুমতি দিন (ঠিকানার পাশের তালা চিহ্ন থেকে)'
                : e.error === 'no-speech' ? 'কিছু শোনা যায়নি, আবার চাপুন'
                    : e.error === 'aborted' ? '' : 'শোনা গেল না, আবার চেষ্টা করুন', 4000);
        };
        r.onend = stopped;
        rec = r;
        box.setAttribute('data-on', '');
        button.innerHTML = STOP;
        button.setAttribute('aria-label', 'শুনছি… থামাতে চাপুন');
        say('শুনছি… বলুন');
        try { r.start(); } catch { stopped(); }
    }

    // Keep the box's focus (and the phone keyboard) while the mic is tapped.
    button.addEventListener('pointerdown', (e) => e.preventDefault());
    button.addEventListener('mousedown', (e) => e.preventDefault());
    button.addEventListener('click', (e) => { e.preventDefault(); if (field) start(); });

    document.addEventListener('focusin', (e) => {
        if (e.target === button) return;
        if (isVoiceField(e.target)) {
            if (rec && field !== e.target) rec.abort();
            field = e.target;
            place();
        } else if (!rec) {
            hide();
        }
    });
    document.addEventListener('focusout', () => {
        setTimeout(() => {
            const now = document.activeElement;
            if (now !== field && now !== button && !(isVoiceField(now))) hide();
        }, 150);
    });

    const follow = () => field && requestAnimationFrame(place);
    // Boxes also move without a scroll (a pop-up sliding in, a form growing): follow them.
    setInterval(() => { if (field) place(); }, 250);
    window.addEventListener('scroll', follow, true);
    window.addEventListener('resize', follow);
    window.visualViewport?.addEventListener('resize', follow);
    window.visualViewport?.addEventListener('scroll', follow);
    document.addEventListener('input', (e) => { if (e.target === field) follow(); });
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setup);
    else setup();
}
