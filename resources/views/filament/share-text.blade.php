<div x-data="{ text: @js($text), copied: false, copy() { navigator.clipboard.writeText(this.text).then(() => { this.copied = true; setTimeout(() => this.copied = false, 2000) }) } }" style="display:grid;gap:.75rem">
    <textarea readonly rows="14" x-model="text" style="width:100%;font-size:.85rem;line-height:1.45;border-radius:.5rem;border:1px solid rgb(209 213 219);padding:.6rem;background:transparent;font-family:inherit"></textarea>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
        <x-filament::button type="button" icon="heroicon-o-clipboard-document" x-on:click="copy()">
            <span x-show="! copied">লেখা কপি করুন</span><span x-show="copied" x-cloak>কপি হয়েছে ✓</span>
        </x-filament::button>
        <x-filament::button type="button" color="success" icon="heroicon-o-chat-bubble-left-right" tag="a" target="_blank" href="https://wa.me/?text={{ rawurlencode($text) }}">
            WhatsApp-এ পাঠান
        </x-filament::button>
    </div>
</div>
