<?php

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Cx\CxIssues;
use Illuminate\Database\Migrations\Migration;

/** F225 follow-up: today's meals that were held up by price before the list existed. */
return new class extends Migration
{
    public function up(): void
    {
        $today = now('Asia/Dhaka')->toDateString();
        Order::with('customer.user')->whereDate('service_date', $today)->whereNotNull('customer_id')
            ->where(fn ($q) => $q->where('status', OrderStatus::Asking)->orWhere(fn ($w) => $w->where('status', OrderStatus::Cancelled)->where('cancel_reason', 'দামের উত্তর আসেনি')))
            ->get()->each(function (Order $o) {
                $name = $o->customer->user?->name ?: 'গ্রাহক';
                $gone = $o->status === OrderStatus::Cancelled;
                CxIssues::price($o->customer, $o->service_date->toDateString(), $o->meal_slot,
                    ($gone ? 'দামের কারণে খাবার যায়নি: ' : 'দাম সীমার বেশি: ').$name.'-এর আজ '.$o->meal_slot->of(),
                    $gone ? 'উত্তর আসেনি, বক্স বাতিল হয়েছে। ফোন করুন — অন্য গৃহিণীর খাবার, অফার, বা সীমা বদলানো।' : 'বক্স দামের উত্তরের অপেক্ষায় আটকে। ফোন করে রাজি করান বা অফার দিন।',
                    $o->id, $o->kitchen_id);
            });
    }

    public function down(): void {}
};
