<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The Play Store app opens dawat.cloud full screen only when this file names its signing key. */
class AssetLinksTest extends TestCase
{
    public function test_assetlinks_names_the_app_and_its_keys(): void
    {
        config(['android.fingerprints' => ['AA:BB']]);
        $this->get('/.well-known/assetlinks.json')->assertOk()->assertJsonPath('0.target.package_name', 'cloud.dawat.app')
            ->assertJsonPath('0.target.sha256_cert_fingerprints', ['AA:BB'])
            ->assertJsonPath('0.relation', ['delegate_permission/common.handle_all_urls']);

        config(['android.fingerprints' => []]);
        $this->get('/.well-known/assetlinks.json')->assertOk()->assertExactJson([]);
    }
}
