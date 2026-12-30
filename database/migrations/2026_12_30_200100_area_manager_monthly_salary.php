<?php

use App\Models\AppSetting;
use App\Services\Money\ShahidarPay;
use Illuminate\Database\Migrations\Migration;

/** F259 (owner, 30 Dec): area managers are on a monthly salary by default; boxes delivered from now earn nothing per parcel. */
return new class extends Migration
{
    public function up(): void
    {
        AppSetting::put(ShahidarPay::KEY, ['type' => 'salary', 'value' => 0]);
    }

    public function down(): void {}
};
