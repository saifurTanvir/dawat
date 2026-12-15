<?php

use App\Models\FormLead;
use App\Services\Ads\LeadAds;
use Illuminate\Database\Migrations\Migration;

/** F197: leads saved before the fix kept Meta's underscores ("গুলশান_১_/_২"). */
return new class extends Migration
{
    public function up(): void
    {
        FormLead::query()->each(function (FormLead $l) {
            foreach (['area', 'office', 'people', 'start_when'] as $f) {
                if (is_string($l->{$f})) {
                    $l->{$f} = LeadAds::tidy($l->{$f}) ?: null;
                }
            }
            $l->outside = ! FormLead::isInside($l->area);
            $l->saveQuietly();
        });
    }

    public function down(): void {}
};
