{{-- Owner (19 Dec): one line on what each menu (and each group) is for, when the mouse is on it. --}}
<style>
    .dw-about { margin-top: .25rem; font-size: .875rem; color: rgb(107 114 128); }
    .dark .dw-about { color: rgb(156 163 175); }
    #dw-tip { position: fixed; z-index: 60; max-width: 260px; padding: .45rem .65rem; border-radius: .5rem; font-size: .8rem; line-height: 1.35;
        background: #1f2937; color: #fff; box-shadow: 0 4px 14px rgba(0, 0, 0, .25); pointer-events: none; opacity: 0; transition: opacity .12s; }
    .dark #dw-tip { background: #f3f4f6; color: #111827; }
    #dw-tip.on { opacity: 1; }
    @media (hover: none) { #dw-tip { display: none; } }
</style>
<script>
    (() => {
        const hovers = @json($hovers);
        const groups = @json($groups);
        if (window.dwMenuTip) { window.dwMenuTip.hovers = hovers; return; }
        const tip = document.createElement('div');
        tip.id = 'dw-tip';
        tip.setAttribute('role', 'tooltip');
        document.body.appendChild(tip);
        window.dwMenuTip = { hovers };
        const textFor = (el) => {
            const a = el.closest('.fi-sidebar-item a, a.fi-sidebar-item-btn, .fi-sidebar-item-button');
            if (a && a.getAttribute('href')) {
                try { return window.dwMenuTip.hovers[new URL(a.href, location.origin).pathname] ?? null; } catch (e) { return null; }
            }
            const g = el.closest('.fi-sidebar-group-btn, .fi-sidebar-group-label, .fi-sidebar-group-button');
            if (g) return groups[g.textContent.trim()] ?? null;
            return null;
        };
        let current = null;
        document.addEventListener('mouseover', (e) => {
            const side = e.target.closest('.fi-sidebar');
            const text = side ? textFor(e.target) : null;
            const host = text ? (e.target.closest('.fi-sidebar-item, .fi-sidebar-group-btn, .fi-sidebar-group-label, .fi-sidebar-group-button') ?? e.target) : null;
            if (!text) { tip.classList.remove('on'); current = null; return; }
            if (host === current) return;
            current = host;
            tip.textContent = text;
            const r = host.getBoundingClientRect();
            const sr = side.getBoundingClientRect();
            tip.style.left = Math.min(sr.right + 8, window.innerWidth - 270) + 'px';
            tip.style.top = Math.max(8, r.top + r.height / 2 - 18) + 'px';
            tip.classList.add('on');
        });
        document.addEventListener('scroll', () => tip.classList.remove('on'), true);
    })();
</script>
