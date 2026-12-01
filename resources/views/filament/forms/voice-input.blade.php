{{-- Owner, 1 Dec: speak a remark instead of typing it. --}}
<div
    x-data="{
        supported: !! (window.SpeechRecognition || window.webkitSpeechRecognition),
        listening: false,
        error: '',
        rec: null,
        target() {
            const scope = $el.closest('form') || $el.closest('.fi-modal') || document;
            return scope.querySelector('[data-voice-target]');
        },
        toggle() {
            if (this.listening) { this.rec && this.rec.stop(); return; }
            const R = window.SpeechRecognition || window.webkitSpeechRecognition;
            const rec = new R();
            rec.lang = 'bn-BD';
            rec.interimResults = false;
            rec.continuous = false;
            rec.maxAlternatives = 1;
            rec.onresult = (e) => {
                let said = '';
                for (let i = e.resultIndex; i < e.results.length; i++) {
                    if (e.results[i].isFinal) said += e.results[i][0].transcript;
                }
                said = said.trim();
                const box = this.target();
                if (! said || ! box) return;
                box.value = box.value.trim() ? box.value.trimEnd() + ' ' + said : said;
                box.dispatchEvent(new Event('input', { bubbles: true }));
            };
            rec.onerror = (e) => {
                this.error = e.error === 'not-allowed' ? 'মাইকের অনুমতি দিন (ব্রাউজারের ঠিকানার পাশের তালা চিহ্ন থেকে)।'
                    : (e.error === 'no-speech' ? 'কিছু শোনা যায়নি, আবার চাপুন।' : 'শোনা গেল না, আবার চেষ্টা করুন।');
            };
            rec.onend = () => { this.listening = false; };
            this.error = '';
            this.rec = rec;
            rec.start();
            this.listening = true;
        },
    }"
    style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap"
>
    <template x-if="supported">
        <button type="button" x-on:click="toggle()"
            x-bind:style="listening ? 'background:#dc2626' : 'background:#16a34a'"
            style="display:inline-flex;align-items:center;gap:.4rem;color:#fff;font-weight:700;padding:.55rem 1rem;border-radius:999px;border:0">
            <span x-text="listening ? '⏹ থামান' : '🎤 বলে লিখুন'"></span>
        </button>
    </template>
    <span x-show="listening" style="font-size:.85rem;opacity:.8">শুনছি… কথা শেষ হলে নিজে থেকেই লিখে দেবে</span>
    <span x-show="error" x-text="error" style="font-size:.85rem;color:#dc2626"></span>
    <span x-show="! supported" style="font-size:.85rem;opacity:.7">এই ব্রাউজারে ভয়েস চলে না — ফোনের Chrome-এ খুলুন, বা কিবোর্ডের মাইক চাপুন।</span>
</div>
