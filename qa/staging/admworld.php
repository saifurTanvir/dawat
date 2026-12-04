// Admin-sheet test people (owner's numbering, high end): made fresh before the run, removed after.
// Cooks 0170000009x, customers 0180000009x, area manager 01600000009. Nothing else is touched.
use App\Actions\PairCustomer;
use App\Services\Kitchens\CookDay;
use App\Support\ShahidarApplicationOptions as Opt;
$area = qa_area();
$admin = qa_admin();
$am = qa_user('01600000009', 'J করিম', Roles::SHAHIDAR); $am->shahidarAreas()->syncWithoutDetaching([$area->id]);
$mk = fn ($ph, $n, $kn, $i, $plates) => qa_cook($ph, $n, $kn, 23.7860 - $i * 0.0008, 90.4280 + $i * 0.0008, ['daily_plates' => $plates]);
[$c1, $k1] = $mk('01700000091', 'J রহিমা', 'J রহিমার রান্নাঘর', 1, 1);
[$c2, $k2] = $mk('01700000092', 'J সালমা', 'J সালমার রান্নাঘর', 2, 2);
[$c5, $k5] = $mk('01700000095', 'J ফাতেমা', 'J ফাতেমার রান্নাঘর', 5, 1);
foreach ([['01700000093', 'J নাসরিন', 'J নাসরিনের রান্নাঘর', 3], ['01700000094', 'J শিরিন', 'J শিরিনের রান্নাঘর', 4]] as [$ph, $n, $kn, $i]) {
    [, $kp] = $mk($ph, $n, $kn, $i, 1);
    $kp->forceFill(['status' => KitchenStatus::Pending, 'approved_at' => null, 'approved_by' => null])->save();
}
$co = Company::firstOrCreate(['name' => 'J অফিস'], ['address' => 'J অফিস, গুলশান ২', 'area_id' => $area->id, 'is_active' => true]);
$co->location = GeoPoint::make(23.7925, 90.4078); $co->save();
$mkC = function ($ph, $name, $billing, $k = null) use ($area, $am, $admin) {
    $c = Customer::whereHas('user', fn ($q) => $q->where('phone', $ph))->first();
    if (! $c) {
        $c = App\Filament\Resources\Customers\CustomerResource::createCustomer(['phone' => $ph, 'name' => $name, 'area_id' => $area->id,
            'address' => 'বাসা ৯, রোড ২, উত্তর বাড্ডা', 'meal_slots' => ['lunch'], 'plates' => 1,
            'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => $billing, 'welcome_sms' => false]);
        $c->location = GeoPoint::make(23.7870, 90.4270); $c->save();
        if ($k) app(PairCustomer::class)($c->fresh(), $k->fresh(), $am, $admin);
    }
    return $c->fresh();
};
$g1 = $mkC('01800000091', 'J আরিফ', 'each', $k1);
$g2 = $mkC('01800000092', 'J তানিয়া', 'monthly', $k2);
$g3 = $mkC('01800000093', 'J সাকিব', 'each');
// yesterday: both cooks cooked, J করিম delivered; আরিফ paid cash, তানিয়া is on the monthly bill
$y = now('Asia/Dhaka')->subDay()->toDateString();
Carbon\Carbon::setTestNow(Carbon\Carbon::parse("$y 08:00", 'Asia/Dhaka'));
foreach ([[$k1, $c1], [$k2, $c2]] as [$k, $u]) {
    if (! Order::where('kitchen_id', $k->id)->whereDate('service_date', $y)->exists()) {
        app(CookDay::class)->sendMenu($k->fresh(), MealSlot::Lunch, 'J ভাত, মাছ, ডাল', 12000, [], $u);
    }
}
Carbon\Carbon::setTestNow(Carbon\Carbon::parse("$y 13:00", 'Asia/Dhaka'));
foreach (Order::whereIn('kitchen_id', [$k1->id, $k2->id])->whereDate('service_date', $y)->where('status', OrderStatus::Booked)->get() as $i => $o) {
    $o->forceFill(['status' => OrderStatus::Delivered, 'picked_at' => now(), 'delivered_at' => now(), 'shahidar_id' => $am->id,
        'confirm_method' => $o->kitchen_id === $k1->id ? 'shahidar_tap' : 'shahidar_code']
        + ($o->customer_id === $g1->id ? ['paid_at' => now(), 'collected_by' => $am->id, 'payment_method' => 'cash'] : []))->save();
}
Carbon\Carbon::setTestNow();
// today: সালমা (৩ প্লেট) cooked lunch at 8am — her regular got a box, two plates went to the feed; two buyers took one each
$k2->forceFill(['daily_plates' => 3])->save();
$today = now('Asia/Dhaka')->toDateString();
if (! Post::where('kitchen_id', $k2->id)->where('published_at', '>=', $today)->exists()) {
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse("$today 08:00", 'Asia/Dhaka'));
    $post = app(CookDay::class)->sendMenu($k2->fresh(), MealSlot::Lunch, 'J খিচুড়ি, ডিম', 13000, [], $c2, 2);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse("$today 08:30", 'Asia/Dhaka'));
    $b1 = qa_user('01800000095', 'J ক্রেতা এক', Roles::BUYER); $b2 = qa_user('01800000096', 'J ক্রেতা দুই', Roles::BUYER);
    $p = Post::where('kitchen_id', $k2->id)->latest('id')->first();
    app(App\Actions\PlaceOrder::class)($p, $b1, 1, 'self', null, 'J নিজে নেব');
    app(App\Actions\PlaceOrder::class)($p, $b2, 1, 'delivery', 'বাসা ৪, উত্তর বাড্ডা', 'J পৌঁছে দিন');
}
// রহিমা (দুপুর ৳১২০) — আরিফের সীমা ৳১০০, তাই তাঁর বক্স "দাম বেশি, জিজ্ঞেস করা হচ্ছে"
$g1->forceFill(['max_price_paisa' => 10000])->save();
if (! Post::where('kitchen_id', $k1->id)->where('published_at', '>=', $today)->exists()) {
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse("$today 08:05", 'Asia/Dhaka'));
    app(CookDay::class)->sendMenu($k1->fresh(), MealSlot::Lunch, 'J ভাত, রুই মাছ', 12000, [], $c1);
}
Carbon\Carbon::setTestNow();
// a review to answer, a contact number waiting for approval
$o1 = Order::where('kitchen_id', $k1->id)->where('status', OrderStatus::Delivered)->first();
if ($o1) App\Models\BoxReview::firstOrCreate(['order_id' => $o1->id], ['kitchen_id' => $k1->id, 'user_id' => $g1->user_id, 'stars' => 4, 'body' => 'J খুব ভালো রান্না']);
$k1->forceFill(['pending_contact_phone' => '01700000099', 'pending_contact_name' => 'J মেয়ে', 'pending_contact_method' => 'admin', 'pending_contact_requested_at' => now()])->save();
$k5->forceFill(['daily_plates' => null])->save();
// one application and one call request to work on
App\Models\ShahidarApplication::firstOrCreate(['phone' => '01600000008'], ['name' => 'J আবেদনকারী', 'gender' => array_key_first(Opt::GENDER), 'age' => 25,
    'lives_in' => 'উত্তর বাড্ডা', 'job' => array_key_first(Opt::JOB), 'vehicle' => 'motorbike', 'has_license' => true, 'has_smartphone' => true, 'has_nid' => true,
    'hours' => array_key_first(Opt::HOURS), 'slots' => [array_key_first(Opt::SLOTS)], 'days_per_week' => 6, 'heard_from' => array_key_first(Opt::HEARD_FROM), 'status' => 'new']);
App\Models\ShahidarApplication::firstOrCreate(['phone' => '01600000007'], ['name' => 'J আবেদনকারী দুই', 'gender' => array_key_first(Opt::GENDER), 'age' => 30,
    'lives_in' => 'উত্তর বাড্ডা', 'job' => array_key_first(Opt::JOB), 'vehicle' => 'motorbike', 'has_license' => true, 'has_smartphone' => true, 'has_nid' => true,
    'hours' => array_key_first(Opt::HOURS), 'slots' => [array_key_first(Opt::SLOTS)], 'days_per_week' => 6, 'heard_from' => array_key_first(Opt::HEARD_FROM), 'status' => 'new']);
App\Models\CallRequest::firstOrCreate(['phone' => '01800000094'], ['name' => 'J ফোন চাওয়া', 'reason' => 'J খাবার নিয়ে কথা', 'source' => 'admin', 'status' => 'pending']);
App\Models\CallRequest::firstOrCreate(['phone' => '01700000096'], ['name' => 'J রান্না করতে চান', 'reason' => 'J রান্না করতে চাই', 'source' => 'admin', 'status' => 'pending']);
return ['am' => $am->id, 'k' => [$k1->id, $k2->id, $k5->id], 'g' => [$g1->id, $g2->id, $g3->id], 'company' => $co->id,
    'orders' => Order::whereIn('kitchen_id', [$k1->id, $k2->id])->pluck('status', 'id')];
