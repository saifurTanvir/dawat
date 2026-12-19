<?php

namespace Tests\Feature\Admin;

use App\Models\Area;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F223 (owner, 19 Dec): the areas offered when a customer is added are where Dawat runs now. */
class AreasWhereDawatRunsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_has_every_area_the_owner_named(): void
    {
        $names = array_values(Area::customerOptions());
        foreach (['বনশ্রী', 'আফতাবনগর', 'বসুন্ধরা আবাসিক এলাকা', 'নদ্দা', 'উত্তর বাড্ডা', 'মধ্য বাড্ডা', 'দক্ষিণ বাড্ডা', 'মেরুল বাড্ডা',
            'গুলশান ২', 'বনানী', 'মহাখালী', 'নিকেতন', 'বারিধারা', 'হাতিরঝিল (মেরুল বাড্ডা-রামপুরার পাশ)'] as $n) {
            $this->assertContains($n, $names);
        }
        $this->assertNotNull(Area::where('slug', 'niketan')->value('center'));
    }
}
