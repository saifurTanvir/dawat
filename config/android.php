<?php

/*
 * The Play Store app (owner, 24 Dec) — android/ in the repo, built by the "Build Android app" workflow.
 * Android trusts that the app may show dawat.cloud full screen only if the app's signing certificate is
 * listed here (served at /.well-known/assetlinks.json). Fingerprints are public, not secrets:
 * - the upload key (printed by the build workflow), and
 * - Play's app signing key (Play Console → Test and release → App integrity → App signing).
 * ANDROID_SHA256 in .env can add more (comma separated).
 */
return [
    'package' => 'cloud.dawat.app',
    'fingerprints' => array_values(array_filter(array_unique(array_merge([
        // upload key — filled after the first build
    ], array_map('trim', explode(',', (string) env('ANDROID_SHA256', ''))))))),
];
