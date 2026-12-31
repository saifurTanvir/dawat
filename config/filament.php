<?php

return [
    /*
     * Owner (31 Dec, "admin panel খুব slow"): Filament's CSS/JS (≈1.3 MB) were served from /css/filament and
     * /js/filament with no cache header, so every admin page downloaded them again. Under /build/assets/
     * nginx already caches for a year; each file carries ?v=<Filament version>, so an update still reaches
     * browsers. Published there on every deploy (deploy/release.sh: filament:assets). The rest of
     * Filament's settings keep their defaults (merged from the package).
     */
    'assets_path' => 'build/assets/filament',
];
