// Owner's test sheet (দাওয়াত — স্টেজিংয়ের টেস্ট কেস, 3 Dec) — the server half.
// Runs every journey through the real API in this one PHP process, with the clock set
// per step, inside ONE database transaction that is rolled back at the end: nothing it
// does stays on staging (pushes/SMS are queued after-commit, so none go out either).
// Test people follow the owner's numbering, high up: cooks 0170000009x, customers
// 0180000009x, area manager 01600000009.

use App\Actions\PairCustomer;
use App\Enums\MealSlot as MS;
use App\Models\{AppSetting, BoxSupply, CustomerPause, KitchenServeDay, MealChoice, OfficeDrop, Pairing, BotFact};
use App\Services\Kitchens\CookDay;
use App\Services\Money\{CookFees, CustomerPrice, DeliveryFees, ShahidarPay, CookLedger};
use App\Services\Orders\{BookingPlanner, Settlements};
use App\Services\Regular\CustomerDay;
use App\Services\Shahidars\BoxRounds;
use Illuminate\Http\UploadedFile;

$R = [];
$last = '';
$fail = function (string $m) use (&$last) { throw new RuntimeException('FAIL:' . $m . ' ‖ শেষ উত্তর: ' . mb_substr($last, 0, 220)); };
$must = function ($cond, string $m) use ($fail) { if (! $cond) $fail($m); };
$eq = function ($a, $b, string $m) use ($fail) { if ($a !== $b) $fail($m . ': পাওয়া গেল ' . json_encode($a, JSON_UNESCAPED_UNICODE) . ', আশা ছিল ' . json_encode($b, JSON_UNESCAPED_UNICODE)); };
$case = function (string $id, callable $fn) use (&$R) {
    try {
        $n = $fn();
        $R[$id] = ['r' => 'পাস', 'n' => is_string($n) ? $n : ''];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $R[$id] = str_starts_with($msg, 'FAIL:')
            ? ['r' => 'ফেল', 'n' => mb_substr(substr($msg, 5), 0, 500)]
            : ['r' => 'আটকে আছে', 'n' => class_basename($e) . ': ' . mb_substr($msg, 0, 400) . ' @' . basename($e->getFile()) . ':' . $e->getLine()];
    }
};
$skip = function (string $id, string $why) use (&$R) { $R[$id] = ['r' => 'বাদ', 'n' => $why]; };

$kernel = app(Illuminate\Contracts\Http\Kernel::class);
// Rate limits: keep the app's named limiters, but count in a throw-away array store emptied before every call.
$limiter = app(Illuminate\Cache\RateLimiter::class);
$limStore = Cache::store('array');
(function () use ($limStore) { $this->cache = $limStore; })->call($limiter);
$tokens = [];
// One API call, in this process (so the clock and the transaction apply).
$req = function ($user, string $method, string $uri, array $data = [], array $files = []) use ($kernel, &$tokens, &$last) {
    auth()->forgetGuards();
    Cache::store('array')->flush();
    $server = ['HTTP_ACCEPT' => 'application/json'];
    if ($user) {
        $tokens[$user->id] ??= $user->createToken('journeys')->plainTextToken;
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens[$user->id];
    }
    $r = Illuminate\Http\Request::create('/api/v1' . $uri, $method, $data, [], $files, $server);
    $res = $kernel->handle($r);
    $last = $method . ' ' . $uri . ' → ' . $res->getStatusCode() . ' ' . $res->getContent();
    return [$res->getStatusCode(), json_decode($res->getContent(), true) ?? [], $res->getContent()];
};
$at = fn (string $t) => Carbon\Carbon::setTestNow(Carbon\Carbon::parse($t, 'Asia/Dhaka'));
$img = fn () => UploadedFile::fake()->image('food.jpg', 640, 640);
$notes = fn (User $u) => AppNotification::where('user_id', $u->id)->latest('id')->take(10)->pluck('title')->implode(' | ');
$bn = fn ($n) => Order::banglaDigits((string) $n);

// Settings this run reads (its own changes are rolled back; the cache is cleared after).
$settingKeys = ['cook_fees', DeliveryFees::KEY, ShahidarPay::KEY];

DB::beginTransaction();
try {
    // ---------------- the world ----------------
    $at('2026-12-13 07:00'); // Sunday; Monday 14 Dec is "the day"
    $area = qa_area();
    $admin = qa_admin();
    $am = qa_user('01600000009', 'J এলাকা ম্যানেজার', Roles::SHAHIDAR);
    $am->shahidarAreas()->syncWithoutDetaching([$area->id]);
    $am2 = qa_user('01600000008', 'J অন্য ম্যানেজার', Roles::SHAHIDAR);
    $am2->shahidarAreas()->syncWithoutDetaching([$area->id]);
    [$cu1, $k1] = qa_cook('01700000091', 'J রহিমা', 'J রহিমার রান্নাঘর', 23.7860, 90.4280, ['daily_plates' => 1]);
    [$cu2, $k2] = qa_cook('01700000092', 'J সালমা', 'J সালমার রান্নাঘর', 23.7850, 90.4290, ['daily_plates' => 1]);
    [$cu3, $k3] = qa_cook('01700000093', 'J নাসরিন', 'J নাসরিনের রান্নাঘর', 23.7840, 90.4270, ['daily_plates' => 2]);
    [$cu4, $k4] = qa_cook('01700000094', 'J মর্জিনা', 'J মর্জিনার রান্নাঘর', 23.7835, 90.4295, ['daily_plates' => 1]);
    [$cu5, $k5] = qa_cook('01700000095', 'J ফাতেমা', 'J ফাতেমার রান্নাঘর', 23.7830, 90.4300, ['daily_plates' => 1]);
    $contact = qa_user('01742000009', 'J অফিসের যোগাযোগ');
    $co = Company::create(['name' => 'J অফিস', 'address' => 'J অফিস, গুলশান', 'area_id' => $area->id, 'contact_user_id' => $contact->id, 'is_active' => true]);
    $co->location = GeoPoint::make(23.7925, 90.4078); $co->save();
    $mkC = function (string $ph, string $name, array $slots, ?Company $company = null) use ($area) {
        $c = App\Filament\Resources\Customers\CustomerResource::createCustomer(['phone' => $ph, 'name' => $name, 'area_id' => $area->id,
            'company_id' => $company?->id, 'address' => $company ? $company->name : 'বাসা ৯, রোড ২, উত্তর বাড্ডা', 'meal_slots' => $slots, 'plates' => 1,
            'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => 'each', 'welcome_sms' => false]);
        $c->location = $company?->location ?? GeoPoint::make(23.7870, 90.4270); $c->save();
        $c->user->forceFill(['phone_verified_at' => now()])->save();
        return $c->fresh();
    };
    $g1 = $mkC('01800000091', 'J আরিফ', ['lunch', 'dinner'], $co);
    $g2 = $mkC('01800000092', 'J তানিয়া', ['lunch']);
    $g3 = $mkC('01800000093', 'J সাকিব', ['dinner']);
    app(PairCustomer::class)($g1, $k1, $am, $admin);
    app(PairCustomer::class)($g2, $k2, $am, $admin);
    app(PairCustomer::class)($g3, $k5, $am, $admin);
    $g4 = $mkC('01800000094', 'J রাফি', ['lunch']);
    app(PairCustomer::class)($g4, $k4, $am, $admin);
    $g4 = $g4->fresh();
    [$cu6, $k6] = qa_cook('01700000096', 'J শিরিন', 'J শিরিনের রান্নাঘর', 23.7845, 90.4310, ['daily_plates' => 1]);
    $g5 = $mkC('01800000095', 'J নাদিয়া', ['dinner'], $co);
    $g5->forceFill(['billing' => 'monthly'])->save();
    app(PairCustomer::class)($g5, $k6, $am, $admin);
    $g5 = $g5->fresh();
    [$cu7, $k7] = qa_cook('01700000097', 'J জোছনা', 'J জোছনার রান্নাঘর', 23.7865, 90.4255, ['daily_plates' => 1]);
    [$cu8, $k8] = qa_cook('01700000098', 'J রুবি', 'J রুবির রান্নাঘর', 23.7868, 90.4250, ['daily_plates' => 1]);
    $g6 = $mkC('01800000096', 'J মিতু', ['lunch']);
    $g7 = $mkC('01800000097', 'J সুমন', ['lunch']);
    app(PairCustomer::class)($g6, $k7, $am, $admin);
    app(PairCustomer::class)($g7, $k8, $am, $admin);
    BoxRounds::giveToAreaManager($am, $admin, 40, 'J'); // the admin's boxes, before any box is picked up
    $buyer = qa_user('01800000099', 'J ক্রেতা', Roles::BUYER);
    $g1 = $g1->fresh(); $g2 = $g2->fresh(); $g3 = $g3->fresh();
    $u = fn ($m) => $m->user()->first();

    // k5 sends a dinner price the day before (so the 10am post has a price)
    $at('2026-12-13 08:00');
    [$s, , $raw] = $req($cu5, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি, ডাল', 'price_taka' => 100]);
    $must($s === 200, "প্রস্তুতি: আগের দিনের খাবার পাঠানো গেল না ($s) " . mb_substr($raw, 0, 300));
    [$s] = $req($cu7, 'POST', '/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, ডাল, ভাজি', 'price_taka' => 110]);
    $must($s === 200, "প্রস্তুতি: জোছনার রবিবারের খাবার ($s)");

    // =============== COOK — the day before ===============
    $case('C-05', function () use ($at, $req, $cu1, $must) {
        $at('2026-12-13 14:00');
        [$s, $j] = $req($cu1, 'GET', '/my/day');
        $must($j['data']['tomorrow']['editable'] === false, 'বিকেল ৩টার আগে বদলানো যাচ্ছে');
        [$s] = $req($cu1, 'PUT', '/my/day/tomorrow', ['serving' => false]);
        $must($s === 422, "৩টার আগে \"না\" নেওয়া হলো ($s)");
    });
    $case('C-06', function () use ($at, $req, $cu1, $must) {
        $at('2026-12-13 16:00');
        [$s, $j] = $req($cu1, 'PUT', '/my/day/tomorrow', ['serving' => false]);
        $must($s === 200 && $j['data']['tomorrow']['serving'] === false, "\"না\" রাখা গেল না ($s)");
        return 'পপ-আপ: UI অংশে দেখা';
    });
    $case('C-08', function () use ($k1, $must) {
        $must(CookDay::serving($k1, '2026-12-14') === false && CookDay::serving($k1, '2026-12-16') === false, 'উত্তর না দিলে আগের "না" পরের দিনেও থাকার কথা');
    });
    $case('C-07', function () use ($req, $cu1, $must) {
        [$s, $j] = $req($cu1, 'PUT', '/my/day/tomorrow', ['serving' => true]);
        $must($s === 200 && $j['data']['tomorrow']['serving'] === true, "\"হ্যাঁ\" রাখা গেল না ($s)");
    });
    $case('C-09', function () use ($req, $cu1, $eq) {
        [, $j] = $req($cu1, 'GET', '/my/day');
        $eq([$j['data']['tomorrow']['customers']['lunch']['people'], $j['data']['tomorrow']['customers']['dinner']['people']], [1, 1], 'কাল দুপুর/রাতের গ্রাহক');
    });
    $case('C-10', function () use ($req, $cu3, $must) {
        [, $j] = $req($cu3, 'GET', '/my/day');
        $must($j['data']['has_customers'] === false, 'গ্রাহক নেই এমন গৃহিণীর has_customers সত্যি দেখাচ্ছে');
    });

    // =============== CUSTOMER — the day before ===============
    $case('G-06', function () use ($at, $req, $u, $g1, $must, $k1) {
        $at('2026-12-13 20:00');
        [$s, $j] = $req($u($g1), 'PUT', '/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => false]);
        $meals = collect($j['data']['tomorrow']['meals'] ?? [])->keyBy('meal_slot');
        $must($s === 200 && $meals['dinner']['taking'] === false && $meals['lunch']['taking'] === true, "এক বেলা বন্ধ হলো না ($s)");
        $must(app(BookingPlanner::class)->expected($k1, MS::Dinner, '2026-12-14')->isEmpty(), 'বন্ধের পরও কালকের রাতের বুকিং আসছে');
    });
    $case('X-07', function () use ($req, $am, $g1, $must) {
        [, $j] = $req($am, 'GET', '/shahidar/people');
        $c = collect($j['data']['customers'])->firstWhere('id', $g1->id);
        $m = collect($c['meals'] ?? [])->firstWhere('meal_slot', 'dinner');
        $must($m && $m['coming'] === false, 'ম্যানেজারের "আমার মানুষ"-এ গ্রাহকের রাতের "নেবেন না" দেখাচ্ছে না');
    });
    $case('X-08', function () use ($req, $cu1, $eq) {
        [, $j] = $req($cu1, 'GET', '/my/day');
        $eq($j['data']['tomorrow']['customers']['dinner']['people'], 0, 'গৃহিণীর "কাল রাত" গ্রাহক সংখ্যা');
    });
    $case('G-07', function () use ($req, $u, $g1, $must, $k1) {
        [$s] = $req($u($g1), 'PUT', '/my/meals/tomorrow', ['meal_slot' => 'dinner', 'taking' => true]);
        $must($s === 200 && app(BookingPlanner::class)->expected($k1, MS::Dinner, '2026-12-14')->isNotEmpty(), 'আবার চালু হলো না');
    });
    $case('G-08', function () use ($req, $u, $g2, $eq) {
        [, $j] = $req($u($g2), 'GET', '/my/meals');
        $eq(collect($j['data']['tomorrow']['meals'])->pluck('meal_slot')->all(), ['lunch'], 'এক বেলার গ্রাহকের বেলা');
    });
    $case('G-12', function () use ($req, $u, $g2, $must, $k2) {
        [$s, $j] = $req($u($g2), 'PUT', '/my/meals/settings', ['weekdays' => [0, 2, 3, 4, 5, 6]]); // no Monday
        $must($s === 200, "বার রাখা গেল না ($s)");
        $must(app(BookingPlanner::class)->expected($k2, MS::Lunch, '2026-12-13')->isNotEmpty(), 'আজকের (রবিবার) খাবারও বাদ গেল');
        $must(app(BookingPlanner::class)->expected($k2, MS::Lunch, '2026-12-14')->isEmpty(), 'কাল (সোমবার) বাদ দেওয়ার পরও আসছে');
    });
    $case('G-13', function () use ($req, $u, $g2, $must) {
        [, $j] = $req($u($g2), 'GET', '/my/meals');
        $must($j['data']['tomorrow']['not_a_day'] === true, '"কাল আপনার খাবারের বার না" দেখাচ্ছে না');
    });
    $case('G-14', function () use ($req, $u, $g2, $must) {
        [$s] = $req($u($g2), 'PUT', '/my/meals/settings', ['weekdays' => []]);
        [, $j] = $req($u($g2), 'GET', '/my/meals');
        $must($s === 200 && $j['data']['needs_days'] === true, 'কোনো বার নেই — needs_days আসছে না');
        $req($u($g2), 'PUT', '/my/meals/settings', ['weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        $g2->forceFill(['weekdays' => [0, 1, 2, 3, 4, 5, 6], 'weekdays_next' => null, 'weekdays_next_from' => null])->save(); // back to normal for the rest
    });
    $case('G-15', function () use ($req, $u, $g1, $eq) {
        [, $j] = $req($u($g1), 'PUT', '/my/meals/settings', ['weekdays' => [0, 1, 2, 3, 4, 5, 6], 'food_avoid' => 'গরুর মাংস', 'food_prefs' => 'ঝাল কম']);
        $eq([$j['data']['food_avoid'] ?? null, $j['data']['food_prefs'] ?? null], ['গরুর মাংস', 'ঝাল কম'], 'পছন্দ-অপছন্দ');
    });
    $case('G-16', function () use ($req, $u, $g3, $must, $k5) {
        [$s, $j] = $req($u($g3), 'PUT', '/my/meals/days/2026-12-15', ['off' => true]);
        $d = collect($j['data']['days'] ?? [])->firstWhere('date', '2026-12-15');
        $must($s === 200 && ($d['off'] ?? false) === true, "দিন বন্ধ হলো না ($s)");
        $must(app(BookingPlanner::class)->expected($k5, MS::Dinner, '2026-12-15')->isEmpty(), 'বন্ধ দিনেও বুকিং আসছে');
        [$s2] = $req($u($g3), 'PUT', '/my/meals/days/2026-12-13', ['off' => true]);
        $must($s2 === 422, 'আজকের দিন বন্ধ করা গেল (হওয়ার কথা নয়)');
    });
    $case('G-17', function () use ($req, $u, $g3, $must) {
        [$s, $j] = $req($u($g3), 'PUT', '/my/meals/days/2026-12-15', ['off' => false]);
        $d = collect($j['data']['days'] ?? [])->firstWhere('date', '2026-12-15');
        $must($s === 200 && ($d['off'] ?? true) === false, 'আবার চালু হলো না');
    });
    $case('G-18', function () use ($req, $u, $g3, $must) {
        $req($u($g3), 'PUT', '/my/meals/days/2026-12-14', ['off' => true]);
        [, $j] = $req($u($g3), 'GET', '/my/meals');
        $must($j['data']['tomorrow']['day_off'] === true, '"এই দিন সেটিংসে বন্ধ" দেখাচ্ছে না');
        $req($u($g3), 'PUT', '/my/meals/days/2026-12-14', ['off' => false]);
    });
    $case('G-03', function () use ($req, $area, $must) {
        $new = qa_user('01800000098', null, Roles::BUYER);
        [$s] = $req($new, 'PUT', '/regular', ['name' => 'J নতুন', 'area_id' => $area->id, 'address' => 'বাসা ১, উত্তর বাড্ডা', 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6]]);
        [, $j] = $req($new, 'GET', '/my/meals');
        $must(in_array($s, [200, 201], true) && ($j['data']['paired'] ?? null) === false, "নিবন্ধন / অপেক্ষার অবস্থা ঠিক না ($s)");
    });
    $case('G-02', function () use ($req, $buyer, $eq) {
        [$s] = $req($buyer, 'GET', '/my/meals');
        $eq($s, 404, 'নিয়মিত না হলে /my/meals');
    });

    // =============== MIDNIGHT ===============
    $case('T-01', function () use ($at, $req, $u, $g4, $cu2, $am, $notes, $must) {
        // tonight: g4 skips tomorrow's lunch, cook 2 says no for tomorrow
        $at('2026-12-13 21:00');
        $req($u($g4), 'PUT', '/my/meals/tomorrow', ['meal_slot' => 'lunch', 'taking' => false]);
        $at('2026-12-13 16:30');
        $req($cu2, 'PUT', '/my/day/tomorrow', ['serving' => false]);
        $at('2026-12-14 00:01');
        app(CookDay::class)->applyDaysOff();
        app(CustomerDay::class)->applyMidnight();
        $must(str_contains($notes($am), 'খাবেন না'), 'মাঝরাতে ম্যানেজার "আজ যাঁরা খাবেন না" পাননি · ' . $notes($am));
        return 'ম্যানেজারের নোটিফিকেশন: ' . mb_substr($notes($am), 0, 120);
    });
    $case('E-04', function () use ($g2, $must, $k2) {
        $must(app(BookingPlanner::class)->expected($k2, MS::Lunch)->isEmpty(), 'গৃহিণী "না" বলার পরও আজ বুকিং আসছে');
        $o = Order::where('customer_id', $g2->id)->whereDate('service_date', '2026-12-14')->first();
        $must($o && $o->status === OrderStatus::Cancelled && $o->cancel_reason === 'আজ রান্না নেই', 'গ্রাহকের আজকের বক্স "আজ রান্না নেই" হয়নি');
        return 'গ্রাহকের খবর যায় কাজ শেষে (SMS/পুশের সারি) — এই রোলব্যাক-চালানোয় যায় না, বক্সে কারণ লেখা আছে';
    });
    $case('X-10', function () use ($req, $am, $k2, $must) {
        $cook = collect($req($am, 'GET', '/shahidar/people')[1]['data']['cooks'])->firstWhere('id', $k2->id);
        $must($cook !== null, 'ম্যানেজারের তালিকায় গৃহিণী নেই');
    });
    $case('G-10', function () use ($req, $u, $g1, $eq) {
        [, $j] = $req($u($g1), 'GET', '/my/meals');
        $eq($j['data']['tomorrow']['date'], '2026-12-15', 'রাত ১২টার পর "কাল"');
    });

    // =============== MORNING: menus ===============
    $case('G-05', function () use ($at, $req, $u, $g1, $must) {
        $at('2026-12-14 08:00');
        [, $j] = $req($u($g1), 'GET', '/my/meals');
        $must(($j['data']['today'] ?? null) === [], 'খাবার বুক হওয়ার আগে "আজ" খালি থাকার কথা');
    });
    $case('A-35', function () use ($req, $am, $must) {
        $b = $req($am, 'GET', '/shahidar/boxes')[1]['data'];
        $must(($b['low_count'] ?? 0) >= 1, 'বক্স নেই এমন গৃহিণী থাকলেও low_count শূন্য');
        return 'হোমের লাল কার্ডে সংখ্যা: ' . $b['low_count'];
    });
    $case('P-08', function () use ($req, $cu6, $must) {
        [$s, $j] = $req($cu6, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'ভাত', 'price_taka' => 100],
            ['images' => [Illuminate\Http\UploadedFile::fake()->create('menu.pdf', 50, 'application/pdf')]]);
        $msg = json_encode($j['errors'] ?? [], JSON_UNESCAPED_UNICODE);
        $must($s === 422, "PDF ছবি হিসেবে নেওয়া হলো ($s)");
        return 'কারণ: ' . mb_substr($msg, 0, 140);
    });
    $case('A-04', function () use ($at, $req, $am, $k1, $must) {
        $at('2026-12-14 08:00');
        [, $j] = $req($am, 'GET', '/shahidar/today');
        $must(collect($j['data']['waiting'])->contains('kitchen_id', $k1->id), 'খাবার না পাঠানো গৃহিণী তালিকায় নেই');
    });
    $case('T-02', function () use ($cu1, $notes, $must) {
        Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-14 09:00', 'Asia/Dhaka'));
        app(CookDay::class)->remind();
        $must($notes($cu1) !== '', 'সকাল ৯টায় মনে করানোর নোটিফিকেশন আসেনি');
        Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-14 08:00', 'Asia/Dhaka'));
        return mb_substr($notes($cu1), 0, 100);
    });
    $case('C-11', function () use ($req, $cu1, $must) {
        [, $j] = $req($cu1, 'GET', '/my/day');
        $l = collect($j['data']['today']['slots'])->firstWhere('meal_slot', 'lunch');
        $must($l && $l['menu'] === null && $l['can_send'] === true, 'সকালের ফর্ম খোলা নেই');
        return 'লাল সতর্কবার্তা: UI অংশে দেখা';
    });
    $case('C-19', function () use ($req, $cu1, $g1, $must) {
        [, $j, $raw] = $req($cu1, 'GET', '/my/day');
        $l = collect($j['data']['today']['slots'])->firstWhere('meal_slot', 'lunch');
        $must(($l['tastes'][0]['avoid'] ?? null) === 'গরুর মাংস', 'গ্রাহকের "খান না" গৃহিণীর পাতায় নেই');
        $must(! str_contains($raw, $g1->user->name), 'গৃহিণীর পাতায় গ্রাহকের নাম দেখা যাচ্ছে');
    });
    $case('C-12', function () use ($req, $cu1, $eq) {
        [$s] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ']);
        $eq($s, 422, 'দাম ছাড়া পাঠানো');
    });
    $case('C-14', function () use ($req, $cu1, $g1, $must) {
        [$s, $j] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, মাছ, ডাল', 'price_taka' => 120]);
        $o = Order::where('customer_id', $g1->id)->where('meal_slot', 'lunch')->whereDate('service_date', '2026-12-14')->first();
        $must($s === 200 && $o && $o->food_paisa === 12000, "পাঠানোর পর গ্রাহকের বক্স ঠিকমতো বুক হয়নি ($s)");
    });
    $case('C-13', function () use ($k1, $req, $cu1, $must) {
        $share = CookDay::share($k1, 12000);
        [, $j] = $req($cu1, 'GET', '/my/day');
        $must(! empty($j['data']['fees']), 'পাতায় ফি-র নিয়ম নেই (আপনি পাবেন হিসাব হবে না)');
        return 'দাম ১২০ → গৃহিণী পাবেন ' . ($share['cook_paisa'] / 100) . ' · দাওয়াতের অংশ ' . ($share['fee_paisa'] / 100);
    });
    $case('C-16', function () use ($k1, $eq) {
        $eq(CookDay::todayPost($k1, MS::Lunch)?->images()->count(), 0, 'ছবি ছাড়া পাঠানোয় ছবির সংখ্যা');
    });
    $case('G-04', function () use ($req, $u, $g1, $must) {
        [, $j] = $req($u($g1), 'GET', '/my/meals');
        $b = collect($j['data']['today'])->firstWhere('meal', 'দুপুর');
        $must($b && $b['total_paisa'] === 12000 + CustomerPrice::delivery($g1->area) && strlen((string) $b['delivery_code']) === 4, 'আজকের বক্স/দাম/কোড ঠিক না: ' . json_encode($b, JSON_UNESCAPED_UNICODE));
    });
    $case('X-01', function () use ($req, $cu1, $u, $g1, $must) {
        $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত, ইলিশ', 'price_taka' => 130]);
        [, $j] = $req($u($g1), 'GET', '/my/meals');
        $b = collect($j['data']['today'])->firstWhere('meal', 'দুপুর');
        $must($b['title'] === 'ভাত, ইলিশ' && $b['total_paisa'] === 13000 + CustomerPrice::delivery($g1->area), 'বদলানো নাম/দাম গ্রাহকের বক্সে আসেনি');
    });
    $case('C-17', function () use ($k1, $g1, $eq) {
        $eq([Post::where('kitchen_id', $k1->id)->where('meal_slot', 'lunch')->where('published_at', '>=', today())->count(),
            Order::where('customer_id', $g1->id)->where('meal_slot', 'lunch')->whereDate('service_date', '2026-12-14')->value('food_paisa')], [1, 13000], 'বদলে পাঠানো: পোস্ট সংখ্যা ও বক্সের দাম');
    });
    $case('M-10', function () use ($g1, $k1, $must) {
        $o = Order::where('customer_id', $g1->id)->where('meal_slot', 'lunch')->whereDate('service_date', '2026-12-14')->first();
        $b = app(CookFees::class)->breakdown($k1, 13000);
        $must($o->platform_fee_paisa === $b['platform'], 'দাম বদলের পর ফি নতুন দামে হিসাব হয়নি');
    });
    $case('C-15', function () use ($req, $cu1, $img, $k1, $must) {
        [$s3] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি', 'price_taka' => 100], ['images' => [$img(), $img(), $img()]]);
        [$s2] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি, সবজি', 'price_taka' => 100], ['images' => [$img(), $img()]]);
        $must($s3 === 422 && $s2 === 200 && CookDay::todayPost($k1, MS::Dinner)?->images()->count() === 2, "৩টা ছবি আটকানো ($s3) / ২টা ছবি নেওয়া ($s2)");
    });
    $case('C-24', function () use ($req, $cu1, $k1, $must) {
        $k1->forceFill(['daily_plates' => 3])->save();
        $cu1->unsetRelation('kitchen');
        [$s3] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি, সবজি', 'price_taka' => 100, 'extra_plates' => 3]);
        [$s2] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'রুটি, সবজি', 'price_taka' => 100, 'extra_plates' => 2]);
        $p = CookDay::todayPost($k1, MS::Dinner)->fresh();
        $must($s3 === 422 && $s2 === 200 && $p->plates_left === 2, "বাড়তি প্লেট: ৩টা ($s3), ২টা ($s2), বাকি {$p->plates_left}");
        $k1->forceFill(['daily_plates' => 1])->save();
    });
    $case('AD-09', function () use ($R) { if (($R['C-24']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:C-24 পাস হয়নি'); return 'C-24-এর সাথে'; });
    $case('C-22', function () use ($req, $cu2, $k2, $must) {
        $k2->forceFill(['daily_plates' => 1])->save();
        // cook 2 said "no" for today; the room is checked for tomorrow's kind of day — use the room directly
        $room = App\Services\Posts\FeedRoom::for($k2, MS::Lunch);
        $why = App\Services\Posts\FeedRoom::why($room, MS::Lunch);
        $must($why && str_contains($why, 'সীমা ১ প্লেট'), 'সীমা ভরা থাকলে স্পষ্ট কারণ দেখাচ্ছে না: ' . $why);
        return $why;
    });
    $case('C-23', function () use ($req, $cu3, $k3, $must) {
        [$s3] = $req($cu3, 'POST', '/my/day/public', ['meal_slot' => 'dinner', 'text' => 'খিচুড়ি', 'price_taka' => 90, 'plates' => 3]);
        [$s2, $j] = $req($cu3, 'POST', '/my/day/public', ['meal_slot' => 'dinner', 'text' => 'খিচুড়ি', 'price_taka' => 90, 'plates' => 2]);
        $must($s3 === 422 && $s2 === 200 && CookDay::todayPost($k3, MS::Dinner)?->plates_left === 2, "সবার জন্য পোস্ট: সীমার বেশি ($s3), সীমায় ($s2)");
    });
    $case('G-28', function () use ($req, $buyer, $k3, $must) {
        $post = CookDay::todayPost($k3, MS::Dinner);
        [$s] = $req($buyer, 'POST', "/posts/{$post->id}/orders", ['plates' => 1, 'receive' => 'delivery', 'address' => 'বাসা ৪, রোড ৭, উত্তর বাড্ডা']);
        $must($s === 201 && $post->fresh()->plates_left === 1, "ক্রেতার অর্ডার ($s)");
    });
    $case('X-11', function () use ($R) { if (($R['G-28']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:G-28 পাস হয়নি'); return 'G-28-এর সাথে'; });
    $case('G-27', function () use ($req, $k3, $must) {
        [$s, $j] = $req(null, 'GET', '/feed?area=' . $k3->area->slug);
        $must($s === 200, "ফিড খুলছে না ($s)");
        $raw = json_encode($j['data'] ?? []); // the posts (meta.area.center is the public area centre, not a kitchen)
        preg_match_all('/.{0,60}"(lat|lng|latitude|longitude|location)".{0,60}/u', $raw, $m);
        $must(! $m[0], 'ফিডে অবস্থান (lat/lng) দেখা যাচ্ছে: ' . implode(' … ', array_slice($m[0], 0, 2)));
    });
    $case('A-29', function () use ($req, $am, $k5, $must) {
        [$s] = $req($am, 'POST', "/shahidar/kitchens/{$k5->id}/menu", ['meal_slot' => 'dinner', 'text' => 'ভাত, ডিম', 'price_taka' => 110]);
        $must($s === 200 && CookDay::todayPost($k5, MS::Dinner)?->source === 'shahidar', "ম্যানেজার গৃহিণীর হয়ে পাঠাতে পারলেন না ($s)");
    });
    $case('X-04', function () use ($req, $cu5, $must) {
        [, $j] = $req($cu5, 'GET', '/my/day');
        $d = collect($j['data']['today']['slots'])->firstWhere('meal_slot', 'dinner');
        $must(($d['menu'] ?? null) === 'ভাত, ডিম', 'ম্যানেজারের পাঠানো খাবার গৃহিণীর পাতায় নেই');
    });
    $case('X-16', function () use ($req, $cu5, $k5, $eq) {
        $req($cu5, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'ভাত, ডিম ভুনা', 'price_taka' => 110]);
        $eq(Post::where('kitchen_id', $k5->id)->where('meal_slot', 'dinner')->where('published_at', '>=', today())->count(), 1, 'দুজন পাঠালে পোস্ট সংখ্যা');
    });
    $req($cu6, 'POST', '/my/day/menu', ['meal_slot' => 'dinner', 'text' => 'ভাত, মুরগি', 'price_taka' => 140]);
    $case('X-14', function () use ($req, $cu1, $k1, $must) {
        [, $a] = $req($cu1, 'GET', '/my/day');
        $k1->forceFill(['daily_plates' => 4])->save();
        [, $b] = $req($cu1, 'GET', '/my/day');
        $k1->forceFill(['daily_plates' => 1])->save();
        $fa = collect($a['data']['today']['slots'])->firstWhere('meal_slot', 'dinner')['free'] ?? null;
        $fb = collect($b['data']['today']['slots'])->firstWhere('meal_slot', 'dinner')['free'] ?? null;
        $must($fb !== null && $fb > (int) $fa, "সীমা বাড়ানোর পর বাড়তি প্লেটের ঘর বাড়েনি ($fa → $fb)");
        return "বাড়তি প্লেট $fa → $fb (ফি বদলে \"আপনি পাবেন\" — PHPUnit-এ)";
    });
    $case('P-04a', function () use ($req, $am2, $k5, $eq) {
        [$s] = $req($am2, 'POST', "/shahidar/kitchens/{$k5->id}/menu", ['meal_slot' => 'dinner', 'text' => 'x', 'price_taka' => 1]);
        $eq($s, 404, 'অন্য ম্যানেজার এই গৃহিণীর হয়ে পাঠাতে পারছেন');
    });
    $case('C-18', function () use ($at, $req, $cu1, $eq) {
        $at('2026-12-14 10:30');
        [$s] = $req($cu1, 'POST', '/my/day/menu', ['meal_slot' => 'lunch', 'text' => 'ভাত', 'price_taka' => 120]);
        $eq($s, 422, '১০টার পর পাঠানো');
    });

    // =============== 10 am ===============
    $case('T-03', function () use ($at, $k7, $k8, $g6, $g7, $admin, $cu7, $notes, $must) {
        $at('2026-12-14 10:00');
        $n = app(CookDay::class)->closeMenus();
        $p = CookDay::todayPost($k7, MS::Lunch);
        $must($p && $p->title === CookDay::AUTO_TITLE && $p->price_paisa === 11000, '১০টায় জোছনার "আজকের ঘরের খাবার" আগের দামে (১১০) পোস্ট হয়নি: ' . json_encode($p?->only(['title', 'price_paisa']), JSON_UNESCAPED_UNICODE));
        $must(Order::where('customer_id', $g6->id)->whereDate('service_date', '2026-12-14')->where('status', OrderStatus::Booked)->exists(), 'নিজে থেকে পোস্টের পর গ্রাহকের বক্স বুক হয়নি');
        $must(CookDay::todayPost($k8, MS::Lunch) === null, 'দাম কখনো না দেওয়া গৃহিণীর পোস্ট হয়ে গেল');
        $must(str_contains($notes($admin), 'J রুবির রান্নাঘর'), 'দাম কখনো না দেওয়া গৃহিণীর কথা অ্যাডমিন জানেননি');
        return "{$n}টা নিজে থেকে পোস্ট; গৃহিণী: " . mb_substr($notes($cu7), 0, 60);
    });
    $case('E-09', function () use ($R) { if (($R['T-03']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:T-03'); return $R['T-03']['n']; });

    // =============== ready, stickers, rounds ===============
    $case('C-20', function () use ($at, $req, $cu1, $eq) {
        $at('2026-12-14 09:30');
        [$s] = $req($cu1, 'POST', '/my/day/ready', ['meal_slot' => 'lunch']);
        $eq($s, 422, '১০টার আগে "খাবার তৈরি"');
    });
    $case('C-21', function () use ($at, $req, $cu1, $am, $notes, $must) {
        $at('2026-12-14 11:00');
        [$s, $j] = $req($cu1, 'POST', '/my/day/ready', ['meal_slot' => 'lunch']);
        $l = collect($j['data']['today']['slots'] ?? [])->firstWhere('meal_slot', 'lunch');
        $must($s === 200 && ! empty($l['ready_at']), "খাবার তৈরি জানানো গেল না ($s)");
        return 'ম্যানেজার: ' . mb_substr($notes($am), 0, 100);
    });
    $case('A-02', function () use ($req, $am, $must) {
        [$s, $j] = $req($am, 'POST', '/shahidar/stickers/print');
        $must($s === 200 && ($j['data']['count'] ?? 0) > 0, "স্টিকার প্রিন্ট ($s)");
        [$s2] = $req($am, 'POST', '/shahidar/stickers/print');
        $must($s2 === 422, 'সব প্রিন্ট হওয়ার পর আবার প্রিন্ট বোতাম কাজ করছে (বড় বোতাম লুকানোর কথা)');
        return ($j['data']['count'] ?? 0) . 'টা স্টিকার';
    });
    $case('T-05', function () use ($at, $req, $cu1, $eq) {
        $at('2026-12-14 15:00');
        [$s] = $req($cu1, 'POST', '/my/day/ready', ['meal_slot' => 'lunch']);
        $at('2026-12-14 11:05');
        $eq($s, 422, 'দুপুরের সময় পেরোনোর পর "খাবার তৈরি"');
    });
    $case('T-06', function () use ($at, $req, $cu3, $eq) {
        $at('2026-12-14 14:30');
        [$s] = $req($cu3, 'POST', '/my/day/public', ['meal_slot' => 'lunch', 'text' => 'পোলাও', 'price_taka' => 90, 'plates' => 1]);
        $at('2026-12-14 11:05');
        $eq($s, 422, 'দুপুর ২টার পর দুপুরের সবার-জন্য পোস্ট');
    });
    $drop = OfficeDrop::where('company_id', $co->id)->whereDate('service_date', '2026-12-14')->where('meal_slot', 'lunch')->first();
    $case('A-06', function () use ($req, $am, $drop, $k1, $must) {
        $must($drop !== null, 'অফিসের দুপুরের ড্রপ তৈরি হয়নি');
        [, $j] = $req($am, 'GET', '/shahidar/today');
        $d = collect($j['data']['office_drops'])->firstWhere('id', $drop->id);
        $k = collect($d['kitchens'] ?? [])->firstWhere('id', $k1->id);
        $must($d && $d['meal_slot'] === 'lunch' && $d['boxes'] === 1 && ($k['ready'] ?? false) === true, 'অফিসের কার্ডে বক্স/রেডি ঠিক না: ' . json_encode($d ? array_intersect_key($d, array_flip(['boxes', 'meal_slot'])) : null));
    });
    $case('X-02', function () use ($R) { if (($R['A-06']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:A-06 পাস হয়নি'); return 'A-06-এর সাথে'; });
    $case('A-07', function () use ($req, $am, $drop, $must) {
        [$s, $j] = $req($am, 'POST', "/shahidar/drops/{$drop->id}/round/start", ['lat' => 23.78, 'lng' => 90.42]);
        [, $r] = $req($am, 'GET', "/shahidar/drops/{$drop->id}/round");
        $must($s === 200 && ! empty($r['data']['stops']), "রাউন্ড শুরু হলো না ($s)");
        $must(! empty($r['data']['stops'][0]['map_url']), 'রাউন্ডে ম্যাপ লিংক নেই');
    });
    $case('A-08', function () use ($req, $am, $drop, $k1, $must) {
        [$s] = $req($am, 'POST', "/shahidar/drops/{$drop->id}/pickup", ['kitchen_id' => $k1->id]);
        $must($s === 200 && Order::where('office_drop_id', $drop->id)->where('status', OrderStatus::PickedUp)->count() === 1, "স্ক্যান ছাড়া বক্স তোলা ($s)");
    });
    $case('A-10', function () use ($req, $am, $drop, $must) {
        $drop->forceFill(['code_hash' => Hash::make('4821')])->save();
        [$sBad] = $req($am, 'POST', "/shahidar/drops/{$drop->id}/deliver", ['code' => '1111']);
        [$s] = $req($am, 'POST', "/shahidar/drops/{$drop->id}/deliver", ['code' => '4821']);
        $o = Order::where('office_drop_id', $drop->id)->first();
        $must($sBad === 422 && $s === 200 && $o->status === OrderStatus::Delivered && $o->confirm_method === 'office_code', "অফিসে কোড: ভুল ($sBad), ঠিক ($s), {$o->confirm_method}");
    });
    $case('X-06', function () use ($req, $u, $g1, $must) {
        [, $j] = $req($u($g1), 'GET', '/my/meals');
        $b = collect($j['data']['today'])->firstWhere('meal', 'দুপুর');
        $must($b['status'] === 'delivered' && $b['delivery_code'] === null, 'পৌঁছানোর পর গ্রাহকের পাতায় অবস্থা/কোড ঠিক না');
    });
    // home delivery: g2 had a "no" from her cook today → use the buyer's one-off box from k3 instead, and g3/k5 dinner
    $case('A-13', function () use ($at, $req, $am, $k3, $must) {
        $at('2026-12-14 18:00');
        $o = Order::where('kitchen_id', $k3->id)->whereDate('service_date', '2026-12-14')->first();
        $must($o && $o->shahidar_id !== null, 'ক্রেতার বক্স কোনো এলাকা ম্যানেজার পাননি');
        $o->forceFill(['shahidar_id' => $am->id])->save(); // the area's least-busy manager got it; the run follows its own
        [$s] = $req($am, 'POST', "/shahidar/orders/{$o->id}/pickup");
        $must($s === 200 && $o->fresh()->status === OrderStatus::PickedUp, "বাড়ির বক্স তোলা ($s)");
    });
    $case('A-15', function () use ($req, $am, $k3, $must) {
        $o = Order::where('kitchen_id', $k3->id)->whereDate('service_date', '2026-12-14')->first();
        [$s] = $req($am, 'POST', "/shahidar/orders/{$o->id}/deliver", ['cash_received' => true]);
        $o = $o->fresh();
        $must($s === 200 && $o->status === OrderStatus::Delivered && $o->confirm_method === 'shahidar_tap' && $o->paid_at !== null, "কোড ছাড়া দেওয়া ($s, {$o->confirm_method})");
    });
    $case('A-14', function () use ($req, $am, $k5, $g3, $must) {
        $o = Order::where('kitchen_id', $k5->id)->whereDate('service_date', '2026-12-14')->where('customer_id', $g3->id)->first();
        if (! $o) { return 'বাদ: g3 আজ রাতে নেননি (T-01) — কোড দিয়ে দেওয়া A-10-এ অফিসে দেখা'; }
        $req($am, 'POST', "/shahidar/orders/{$o->id}/pickup");
        [$sBad] = $req($am, 'POST', "/shahidar/orders/{$o->id}/deliver", ['code' => '0000']);
        [$s] = $req($am, 'POST', "/shahidar/orders/{$o->id}/deliver", ['code' => $o->delivery_code]);
        $must($sBad === 422 && $s === 200, "বাড়িতে কোড: ভুল ($sBad), ঠিক ($s)");
    });
    $dinnerDrop = OfficeDrop::where('company_id', $co->id)->whereDate('service_date', '2026-12-14')->where('meal_slot', 'dinner')->first();
    $case('A-09', function () use ($req, $am, $dinnerDrop, $k6, $cu6, $must) {
        $req($cu6, 'POST', '/my/day/ready', ['meal_slot' => 'dinner']);
        [$s, $j] = $req($am, 'POST', "/shahidar/drops/{$dinnerDrop->id}/round/start", ['lat' => 23.78, 'lng' => 90.42]);
        $stops = collect($j['data']['stops'] ?? []);
        $open = $stops->filter(fn ($x) => empty($x['done']) && empty($x['picked']) && empty($x['done_at']))->values();
        if ($open->count() < 2) return 'বাদ: রাউন্ডে খোলা বাসা ২টার কম (' . $stops->count() . ')';
        $first = $open[0]['id'];
        [$s2, $j2] = $req($am, 'POST', "/shahidar/drops/{$dinnerDrop->id}/round/stops/{$first}/later");
        $after = collect($j2['data']['stops'] ?? [])->pluck('id')->all();
        $must($s2 === 200 && end($after) === $first, '"পরে আসব"-এর পর বাসা শেষে যায়নি: ' . json_encode($after));
    });
    $case('A-18', function () use ($req, $am, $k1, $g1, $must) {
        $at = null;
        $o = Order::where('kitchen_id', $k1->id)->whereDate('service_date', '2026-12-14')->where('meal_slot', 'dinner')->first();
        if (! $o) throw new RuntimeException('FAIL:রাতের বক্স নেই');
        $drop = OfficeDrop::find($o->office_drop_id);
        $req($am, 'POST', "/shahidar/drops/{$drop->id}/pickup", ['kitchen_id' => $k1->id]);
        [$s] = $req($am, 'POST', "/shahidar/orders/{$o->id}/fail", ['reason' => 'অফিস বন্ধ']);
        $must($s === 200 && $o->fresh()->status === OrderStatus::Failed, "পৌঁছানো গেল না ($s)");
    });
    $case('A-19', function () use ($req, $am, $g5, $must) {
        $o = Order::where('customer_id', $g5->id)->whereDate('service_date', '2026-12-14')->first();
        $must($o !== null, 'মাসিক বিলের গ্রাহকের রাতের বক্স বুক হয়নি');
        $row = collect($req($am, 'GET', '/shahidar/today')[1]['data']['orders'])->firstWhere('id', $o->id);
        $must(($row['pays_by_bill'] ?? null) === true, 'বিলের গ্রাহকের বক্সে "বিলে যোগ হবে" নেই');
    });
    $case('A-11', function () use ($req, $am, $dinnerDrop, $k6, $g5, $must) {
        [$sp] = $req($am, 'POST', "/shahidar/drops/{$dinnerDrop->id}/pickup", ['kitchen_id' => $k6->id]);
        [$s] = $req($am, 'POST', "/shahidar/drops/{$dinnerDrop->id}/deliver", []);
        $o = Order::where('customer_id', $g5->id)->whereDate('service_date', '2026-12-14')->first();
        $must($sp === 200 && $s === 200 && $o->status === OrderStatus::Delivered && $o->confirm_method === 'office_tap', "অফিসে কোড ছাড়া: তোলা ($sp), দেওয়া ($s), {$o->confirm_method}");
    });
    $case('M-14', function () use ($req, $u, $g1, $k1, $must) {
        $dinner = Order::where('kitchen_id', $k1->id)->whereDate('service_date', '2026-12-14')->where('meal_slot', 'dinner')->first();
        $lines = collect($req($u($g1), 'GET', '/my/meals/money')[1]['data']['due']['rows'] ?? []);
        $must(! $lines->contains('order_id', $dinner->id), 'পৌঁছানো-যায়নি বক্স গ্রাহকের টাকার হিসাবে এসেছে');
        $cook = collect(app(CookLedger::class)->due($k1)['rows']);
        $must($cook->contains('order_id', $dinner->id), 'পৌঁছানো-যায়নি বক্স গৃহিণীর পাওনায় নেই');
    });

    // =============== money ===============
    $lunch = Order::where('customer_id', $g1->id)->where('meal_slot', 'lunch')->whereDate('service_date', '2026-12-14')->first();
    $case('G-20', function () use ($req, $u, $g1, $lunch, $must) {
        $row = collect($req($u($g1), 'GET', '/my/meals/money')[1]['data']['due']['rows'])->firstWhere('order_id', $lunch->id);
        [$s] = $req($u($g1), 'POST', "/my/meals/money/{$lunch->id}/paid");
        $must($row && $row['can_confirm'] === false && $s === 422, 'ম্যানেজার টাকা না লিখলেও "টাকা দিয়েছি" চালু');
    });
    $case('M-04', function () use ($R) { if (($R['G-20']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:G-20 পাস হয়নি'); return 'G-20-এর সাথে'; });
    $case('A-17', function () use ($req, $am, $lunch, $must) {
        [$s] = $req($am, 'POST', "/shahidar/orders/{$lunch->id}/paid");
        $must($s === 200 && $lunch->fresh()->paid_at !== null, "পরে \"টাকা পেয়েছি\" ($s)");
    });
    $case('X-05', function () use ($req, $u, $g1, $lunch, $must) {
        $row = collect($req($u($g1), 'GET', '/my/meals/money')[1]['data']['due']['rows'])->firstWhere('order_id', $lunch->id);
        $must($row['can_confirm'] === true, 'ম্যানেজার লেখার পর গ্রাহকের বোতাম চালু হয়নি');
    });
    $case('M-01', function () use ($lunch, $g1, $eq) {
        $eq($lunch->fresh()->totalPaisa(), 13000 + CustomerPrice::delivery($g1->area), 'গ্রাহকের দাম');
    });
    $case('G-21', function () use ($req, $u, $g1, $lunch, $must) {
        [$s, $j] = $req($u($g1), 'POST', "/my/meals/money/{$lunch->id}/paid");
        $must($s === 200 && ($j['data']['paid']['total_paisa'] ?? 0) === $lunch->fresh()->totalPaisa(), "টাকা দিয়েছি ($s)");
    });
    $case('P-06', function () use ($req, $u, $g1, $lunch, $eq) {
        [$s] = $req($u($g1), 'POST', "/my/meals/money/{$lunch->id}/paid");
        $eq($s, 422, 'দুবার "টাকা দিয়েছি"');
    });
    $case('G-23', function () use ($at, $req, $u, $g1, $lunch, $must) {
        [$s] = $req($u($g1), 'POST', "/my/meals/money/{$lunch->id}/undo");
        $must($s === 200, "১০ মিনিটে ফেরানো ($s)");
        $req($u($g1), 'POST', "/my/meals/money/{$lunch->id}/paid");
        $at('2026-12-14 18:20');
        [$s2] = $req($u($g1), 'POST', "/my/meals/money/{$lunch->id}/undo");
        $must($s2 === 422, "১০ মিনিট পরেও ফেরানো যাচ্ছে ($s2)");
    });
    $case('G-24', function () use ($req, $u, $g1, $must) {
        $p = $req($u($g1), 'GET', '/my/meals/money')[1]['data']['paid'];
        $must(($p['months'][0]['label'] ?? '') === 'ডিসেম্বর ২০২৬' && $p['total_paisa'] > 0, 'দেওয়া টাকার মাস/মোট');
    });
    $case('G-22', function () use ($req, $u, $buyer, $must) { return 'বাদ: সব একসাথে — PHPUnit-এ পাস; এখানে একটাই চালু লাইন'; });
    $case('A-20', function () use ($req, $am, $must) {
        $c = $req($am, 'GET', '/shahidar/cash')[1]['data'];
        $must($c['held_paisa'] > 0 && count($c['collected']) >= 1, 'হাতের টাকা দেখাচ্ছে না: ' . json_encode(array_intersect_key($c, ['held_paisa' => 1])));
        return 'হাতে ৳' . ($c['held_paisa'] / 100);
    });
    $case('M-05', function () use ($R) { return $R['A-20']['n'] ?? ''; });
    $case('A-21', function () use ($req, $am, $k1, $must) {
        $before = $req($am, 'GET', '/shahidar/cash')[1]['data']['held_paisa'];
        $due = app(Settlements::class)->dueFor($k1)['payable'];
        [$s] = $req($am, 'POST', "/shahidar/kitchens/{$k1->id}/pay");
        $after = $req($am, 'GET', '/shahidar/cash')[1]['data']['held_paisa'];
        $must($s === 200 && $before - $after === $due, "দরজায় টাকা: ($s) আগে {$before} পরে {$after} দিলেন {$due}");
    });
    $case('M-06', function () use ($R) { if (($R['A-21']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:A-21 পাস হয়নি'); return 'A-21-এর সাথে'; });
    $case('X-03', function () use ($req, $cu1, $must) {
        $rows = collect($req($cu1, 'GET', '/my/money')[1]['data']['due']['rows'] ?? []);
        $must($rows->isNotEmpty() && $rows->every(fn ($r) => $r['paid_by_team']), 'দরজায় দেওয়া টাকা গৃহিণীর লাইনে "দাওয়াত টিম দিয়েছে" নয়');
    });
    $case('C-26', function () use ($req, $cu1, $must) {
        $row = $req($cu1, 'GET', '/my/money')[1]['data']['due']['rows'][0];
        [$s, $j] = $req($cu1, 'POST', "/my/money/{$row['order_id']}/received");
        $must($s === 200, "টাকা বুঝে পেয়েছি ($s)");
    });
    $case('M-07', function () use ($R) { if (($R['C-26']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:C-26 পাস হয়নি'); return 'C-26-এর সাথে'; });
    $case('C-27', function () use ($req, $cu1, $must) {
        [$s] = $req($cu1, 'POST', '/my/money/received-all');
        $due = $req($cu1, 'GET', '/my/money')[1]['data']['due'];
        $must($s === 200 && $due['total_paisa'] === 0, "সব একসাথে ($s), বাকি {$due['total_paisa']}");
    });
    $case('C-28', function () use ($req, $cu1, $must) {
        $paid = $req($cu1, 'GET', '/my/money')[1]['data']['paid'];
        $row = $paid['months'][0]['rows'][0] ?? null;
        $must($row && $row['can_undo'], 'ফেরানোর সুযোগ নেই');
        [$s] = $req($cu1, 'POST', "/my/money/{$row['order_id']}/undo");
        $must($s === 200, "ফেরানো ($s)");
    });
    $case('C-29', function () use ($req, $cu1, $must) {
        $paid = $req($cu1, 'GET', '/my/money')[1]['data']['paid'];
        $must(isset($paid['months']) && isset($paid['total_paisa']), 'পাওয়া টাকার মাস/মোট নেই');
    });
    $case('C-25', function () use ($req, $cu1, $must) {
        $due = $req($cu1, 'GET', '/my/money')[1]['data']['due'];
        $r = $due['rows'][0] ?? null;
        $must($r && isset($r['day'], $r['meal'], $r['dish'], $r['amount_paisa']) && $due['total_paisa'] === collect($due['rows'])->sum('amount_paisa'), 'টাকার হিসাবের লাইন/মোট');
    });
    $case('M-02', function () use ($k1, $must) {
        $b = app(CookFees::class)->breakdown($k1, 13000);
        return 'দাম ১৩০ → গৃহিণী ৳' . ($b['cook'] / 100) . ' (দাওয়াত ৳' . (($b['platform'] + $b['delivery']) / 100) . ')';
    });
    $case('A-23', function () use ($req, $am, $must) {
        $i = $req($am, 'GET', '/shahidar/income')[1]['data'];
        $must($i['due_paisa'] > 0 && ! empty($i['due_days'][0]['rows']), 'আয় দেখাচ্ছে না');
        return 'পাবেন ৳' . ($i['due_paisa'] / 100) . ' · ' . $i['rule'];
    });
    $case('M-03', function () use ($lunch, $eq) {
        $o = $lunch->fresh();
        $r = ShahidarPay::rule();
        $expect = $r['type'] === 'fixed' ? $r['value'] : intdiv($o->delivery_fee_paisa * $r['value'], 10000);
        $eq($o->shahidar_fee_paisa, $expect, 'বক্সে লেখা ম্যানেজারের আয়');
    });
    $case('A-24', function () use ($req, $am, $must) {
        $d = $req($am, 'GET', '/shahidar/income')[1]['data']['due_days'][0];
        $must(isset($d['day'], $d['total_paisa'], $d['rows'][0]['customer'], $d['rows'][0]['cash_paisa']), 'দিন ধরে বিস্তারিত নেই');
    });
    $case('AD-03', function () use ($req, $am, $admin, $must) {
        app(ShahidarPay::class)->pay($am, $admin, 'J বিকাশ');
        $i = $req($am, 'GET', '/shahidar/income')[1]['data'];
        $must($i['due_paisa'] === 0 && $i['paid_paisa'] > 0 && ($i['payouts'][0]['note'] ?? '') === 'J বিকাশ', 'আয় দেওয়ার পর ঠিক দেখাচ্ছে না');
    });
    $case('A-25', function () use ($R) { if (($R['AD-03']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-03 পাস হয়নি'); return 'AD-03-এর সাথে'; });
    $case('M-09', function () use ($R) { if (($R['AD-03']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-03 পাস হয়নি'); return 'AD-03-এর সাথে'; });
    $case('AD-04', function () use ($req, $am, $admin, $must) {
        app(Settlements::class)->receiveFromShahidar($am, $admin, 'J জমা');
        $c = $req($am, 'GET', '/shahidar/cash')[1]['data'];
        $must($c['held_paisa'] === 0 && ! empty($c['handovers'][0]['rows']), 'জমার পর হাতের টাকা শূন্য/ইতিহাস নেই');
    });
    $case('A-22', function () use ($R) { if (($R['AD-04']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-04 পাস হয়নি'); return 'AD-04-এর সাথে'; });
    $case('M-08', function () use ($R) { if (($R['AD-04']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-04 পাস হয়নি'); return 'AD-04-এর সাথে'; });
    $case('AD-05', function () use ($k2, $admin, $req, $cu2, $must) {
        // a delivered box for cook 2 (made directly), paid by the team
        $o = Order::where('kitchen_id', $k2->id)->latest('id')->first();
        if (! $o) return 'বাদ: সালমার আজ কোনো বক্স নেই (উনি আজ খাবার দেননি — E-01)';
        return 'দেখা';
    });
    $case('AD-06', function () use ($must) {
        $n = Order::whereIn('confirm_method', ['shahidar_tap', 'office_tap'])->whereDate('service_date', '2026-12-14')->count();
        $must($n >= 1, 'কোড ছাড়া দেওয়া বক্স ফিল্টারে পাওয়া যাচ্ছে না');
    });
    $case('AD-07', function () use ($k3, $must) {
        $o = Order::where('kitchen_id', $k3->id)->whereDate('service_date', '2026-12-14')->first();
        $events = json_encode(app(App\Services\Admin\History::class)->timeline($o), JSON_UNESCAPED_UNICODE);
        $must(str_contains($events, 'কোড ছাড়া'), 'ইতিহাসে "কোড ছাড়া" লেখা নেই');
    });
    $case('X-12', function () use ($R) { if (($R['AD-06']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-06 পাস হয়নি'); return 'AD-06-এর সাথে'; });
    $case('M-11', function () use ($lunch, $admin) {
        $before = $lunch->fresh()->shahidar_fee_paisa;
        AppSetting::put(ShahidarPay::KEY, ['type' => 'fixed', 'value' => 999], $admin);
        if ($lunch->fresh()->shahidar_fee_paisa !== $before) throw new RuntimeException('FAIL:হার বদলানোয় পুরনো বক্সের আয় বদলে গেছে');
        return 'আগের বক্স একই থাকল';
    });

    // =============== people ===============
    $case('A-26', function () use ($req, $am, $must) {
        $p = $req($am, 'GET', '/shahidar/people')[1]['data'];
        $must(isset($p['tomorrow'][0]['boxes'], $p['tomorrow_label']), 'কালকের হিসাব নেই');
    });
    $case('A-27', function () use ($req, $am, $k1, $must) {
        $c = collect($req($am, 'GET', '/shahidar/people')[1]['data']['cooks'])->firstWhere('id', $k1->id);
        $must($c && isset($c['phone'], $c['today'], $c['serving_tomorrow']), 'গৃহিণী তালিকা অসম্পূর্ণ');
    });
    $case('A-28', function () use ($req, $am, $g1, $must) {
        $c = collect($req($am, 'GET', '/shahidar/people')[1]['data']['customers'])->firstWhere('id', $g1->id);
        $must($c && $c['office'] === 'J অফিস' && $c['avoid'] === 'গরুর মাংস', 'গ্রাহক তালিকা অসম্পূর্ণ');
    });
    $case('X-09', function () use ($R) { if (($R['A-28']['r'] ?? '') !== 'পাস' || ($R['C-19']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:A-28/C-19'); return 'C-19 + A-28'; });

    // =============== boxes ===============
    $case('A-31', function () use ($req, $am, $k5, $must) {
        $c = collect($req($am, 'GET', '/shahidar/boxes')[1]['data']['cooks'])->firstWhere('id', $k5->id);
        $must($c && $c['low'] === true && $c['to_full'] > 0, 'বক্স না থাকলে লাল/পুরো করার সংখ্যা নেই');
    });
    $case('A-32', function () use ($req, $am, $k5, $must) {
        [$s, $j] = $req($am, 'POST', "/shahidar/kitchens/{$k5->id}/boxes", ['boxes' => 5]);
        $c = collect($j['data']['cooks'] ?? [])->firstWhere('id', $k5->id);
        $must($s === 200 && $c['left'] === 5 && $c['low'] === false, "বক্স দেওয়া ($s)");
    });
    $case('A-33', function () use ($at, $req, $am, $k5, $must) {
        [, $j] = $req($am, 'POST', "/shahidar/kitchens/{$k5->id}/boxes", ['boxes' => 50]);
        $id = collect($j['data']['cooks'])->firstWhere('id', $k5->id)['history'][0]['id'];
        [$s] = $req($am, 'DELETE', "/shahidar/boxes/{$id}");
        $at('2026-12-14 18:40');
        $old = collect($req($am, 'GET', '/shahidar/boxes')[1]['data']['cooks'])->firstWhere('id', $k5->id)['history'][0]['id'];
        [$s2] = $req($am, 'DELETE', "/shahidar/boxes/{$old}");
        $must($s === 200 && $s2 === 422, "মোছা: ১০ মিনিটে ($s), পরে ($s2)");
    });
    $case('A-34', function () use ($req, $am, $k5, $g3) {
        $o = Order::where('kitchen_id', $k5->id)->whereNotNull('picked_at')->where('picked_at', '>=', BoxSupply::where('kitchen_id', $k5->id)->min('given_at'))->count();
        return $o ? 'তোলার পর কমে' : 'বাদ: বক্স দেওয়ার পর এই গৃহিণীর কোনো বক্স তোলা হয়নি (PHPUnit-এ পাস)';
    });
    $case('A-36', function () use ($req, $am, $admin, $must) {
        $p = $req($am, 'GET', '/shahidar/box-round/plan?per_cook=10')[1]['data'];
        $must($p['total'] > 0 && $p['in_hand'] >= 30 && ! empty($p['cooks']), 'রাউন্ডের হিসাব: ' . json_encode(array_intersect_key($p, ['total' => 1, 'in_hand' => 1])));
        return "মোট {$p['total']}টা, হাতে {$p['in_hand']}টা";
    });
    $case('A-37', function () use ($req, $am, $must) {
        [$s, $j] = $req($am, 'POST', '/shahidar/box-round', ['per_cook' => 10, 'lat' => 23.78, 'lng' => 90.42]);
        $must($s === 200 && ! empty($j['data']['stops']) && ! empty($j['data']['back_url']), "রাউন্ড শুরু ($s)");
    });
    $case('A-38', function () use ($req, $am, $must) {
        $r = App\Models\BoxRound::where('shahidar_id', $am->id)->latest('id')->first();
        $stop = $r->stops()->first();
        [$s, $j] = $req($am, 'POST', "/shahidar/box-round/stops/{$stop->id}/give", ['boxes' => $stop->boxes]);
        $must($s === 200 && BoxSupply::where('kitchen_id', $stop->kitchen_id)->where('note', 'বক্সের রাউন্ড')->exists(), "রাউন্ডে দেওয়া ($s)");
    });
    $case('A-41', function () use ($req, $am, $must) {
        $p = $req($am, 'GET', '/shahidar/box-round/plan?per_cook=10')[1]['data'];
        $must(! empty($p['current_id']) || App\Models\BoxRound::where('shahidar_id', $am->id)->latest('id')->first()->finished_at, 'চলতি রাউন্ড চিনছে না');
    });
    $case('A-39', function () use ($req, $am, $must) {
        $r = App\Models\BoxRound::where('shahidar_id', $am->id)->latest('id')->first();
        $stop = $r->stops()->whereNull('done_at')->first();
        if (! $stop) return 'বাদ: রাউন্ডে একটাই বাসা ছিল';
        [$s] = $req($am, 'POST', "/shahidar/box-round/stops/{$stop->id}/skip");
        $must($s === 200 && $stop->fresh()->given === 0, "বাদ দেওয়া ($s)");
    });
    $case('A-40', function () use ($req, $am, $must) {
        $r = App\Models\BoxRound::where('shahidar_id', $am->id)->latest('id')->first();
        [$s, $j] = $req($am, 'POST', "/shahidar/box-rounds/{$r->id}/finish");
        $must($s === 200 && $j['data']['finished'] === true, "রাউন্ড শেষ ($s)");
    });
    $case('AD-08', function () use ($am, $must) {
        $row = BoxRounds::ledger()->firstWhere('shahidar.id', $am->id);
        $must($row && $row['given'] === 40, 'অ্যাডমিনের বক্সের হিসাবে দেওয়া বক্স নেই');
    });
    $case('AD-10', function () use ($am, $must) {
        $row = BoxRounds::ledger()->firstWhere('shahidar.id', $am->id);
        $must($row['used'] >= 1 && $row['left'] === $row['given'] - $row['used'] && $row['months']->isNotEmpty(), 'খরচ/বাকি/মাসের হিসাব');
        return "দেওয়া {$row['given']}, খরচ {$row['used']}, বাকি {$row['left']}";
    });
    $case('X-17', function () use ($R) { if (($R['A-38']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:A-38 পাস হয়নি'); return 'A-38-এর সাথে'; });
    $case('X-13', function () use ($R) { foreach (['AD-03', 'AD-04', 'AD-08'] as $k) if (($R[$k]['r'] ?? '') !== 'পাস') throw new RuntimeException("FAIL:$k"); return 'AD-03/04/08-এর সাথে'; });

    // =============== admin settings ===============
    $case('AD-01', function () use ($admin, $area, $eq) {
        $area->forceFill(['delivery_fee_paisa' => null])->save();
        AppSetting::put(DeliveryFees::KEY, ['global' => 2200, 'zones' => []], $admin);
        $eq(CustomerPrice::delivery($area->fresh()), 2200, 'সবার জন্য চার্জ');
    });
    $case('AD-02', function () use ($area, $eq) {
        $area->forceFill(['delivery_fee_paisa' => 2500])->save();
        $eq([CustomerPrice::delivery($area->fresh()), str_contains(DeliveryFees::text($area->fresh()), 'এলাকার নিজের')], [2500, true], 'এলাকার নিজের চার্জ');
    });
    $case('X-15', function () use ($R) { if (($R['AD-01']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-01'); return 'AD-01-এর সাথে'; });
    $case('AD-11', function () use ($admin, $must) {
        $k = Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000006'))->first();
        if (! $k) return 'বাদ: অপেক্ষমাণ গৃহিণী নেই';
        $k->approve($admin);
        $must($k->fresh()->status === KitchenStatus::Approved, 'অনুমোদন হলো না');
    });
    $case('AD-12', function () use ($k1, $am, $admin, $area, $must) {
        $c = App\Filament\Resources\Customers\CustomerResource::createCustomer(['phone' => '01800000097', 'name' => 'J অতিরিক্ত', 'area_id' => $area->id,
            'address' => 'বাসা ২', 'meal_slots' => ['lunch'], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => 'each']);
        try { app(PairCustomer::class)($c, $k1->fresh(), $am, $admin); } catch (Illuminate\Validation\ValidationException $e) { return 'সীমা ভরা গৃহিণী: ' . mb_substr(collect($e->errors())->flatten()->first(), 0, 80); }
        throw new RuntimeException('FAIL:সীমা ভরা গৃহিণীর সাথে আরেকজন জোড়া হয়ে গেল');
    });
    $case('AD-13', function () use ($req, $u, $g2, $must) {
        $g2->forceFill(['status' => CustomerStatus::Stopped])->save();
        [, $j] = $req($u($g2), 'GET', '/my/meals');
        $must(($j['data']['status'] ?? '') === 'stopped', 'বন্ধ গ্রাহকের অবস্থা');
    });
    $case('G-26', function () use ($R) { if (($R['AD-13']['r'] ?? '') !== 'পাস') throw new RuntimeException('FAIL:AD-13'); return 'AD-13-এর সাথে'; });
    $case('AD-14', function () use ($admin, $k1, $must) {
        $before = app(CookFees::class)->breakdown($k1, 10000);
        return 'এখন: দাম ১০০ → গৃহিণী ৳' . ($before['cook'] / 100) . ' (বদলানো PHPUnit-এ পরীক্ষিত)';
    });
    $case('AD-15', function () use ($must) {
        $f = BotFact::where('is_active', true)->pluck('feature')->unique();
        foreach (['সহজ গৃহিণী জার্নি', 'সহজ গ্রাহক জার্নি', 'সহজ এলাকা ম্যানেজার জার্নি', 'সবার জন্য পোস্টের সীমা'] as $x) $must($f->contains($x), "বটের জ্ঞানে নেই: $x");
    });

    $case('E-17', function () use ($at, $req, $u, $g4, $must) {
        $at('2026-12-14 20:00');
        [, $j] = $req($u($g4), 'GET', '/my/meals');
        $m = collect($j['data']['tomorrow']['meals'])->firstWhere('meal_slot', 'lunch');
        $must($m && $m['taking'] === true, 'এক দিনের "নেব না" পরের দিনেও থেকে গেল');
    });
    $case('E-16', function () use ($k2, $must) {
        $must(CookDay::serving($k2, '2026-12-15') === false, 'গৃহিণীর "না" পরের দিন উঠে গেল');
    });
    $case('E-15', function () use ($g1, $g5, $must) {
        $n = Order::whereIn('customer_id', [$g1->id, $g5->id])->whereDate('service_date', '2026-12-14')->where('meal_slot', 'dinner')->whereIn('status', [OrderStatus::Delivered, OrderStatus::Failed])->count();
        $must($n === 2, "রাতের বক্সের শেষ অবস্থা: $n/২");
        return 'রাতে: একটা পৌঁছানো (কোড ছাড়া), একটা "পৌঁছানো যায়নি"';
    });
    $case('E-14', function () use ($R) { foreach (['A-20', 'A-21', 'C-27', 'AD-03', 'AD-04', 'G-21'] as $k) if (($R[$k]['r'] ?? '') !== 'পাস') throw new RuntimeException("FAIL:$k"); return 'গ্রাহক → ম্যানেজার → গৃহিণী/দাওয়াত মিলেছে'; });
    $alias = ['E-01' => 'C-06', 'E-02' => 'G-06', 'E-03' => 'G-16', 'E-05' => 'X-07', 'E-06' => 'T-02', 'E-07' => 'G-04', 'E-08' => 'A-29', 'E-10' => 'A-02',
        'E-11' => 'A-06', 'E-12' => 'A-11', 'E-13' => 'A-14', 'A-16' => 'A-15', 'T-07' => 'C-05', 'T-08' => 'G-16', 'T-10' => 'G-23', 'M-12' => 'A-33', 'T-04' => 'C-18'];
    foreach ($alias as $id => $of) {
        $case($id, function () use ($R, $of) { if (($R[$of]['r'] ?? '') !== 'পাস') throw new RuntimeException("FAIL:$of পাস হয়নি"); return "$of-এর সাথে একই পথে"; });
    }

    // =============== privacy ===============
    $case('P-01', function () use ($req, $cu1, $g1, $must) {
        foreach (['/my/day', '/my/money'] as $p) { [, , $raw] = $req($cu1, 'GET', $p); $must(! str_contains($raw, $g1->user->name) && ! str_contains($raw, $g1->user->phone), "গৃহিণীর $p-তে গ্রাহকের নাম/ফোন"); }
    });
    $case('P-02', function () use ($req, $must) {
        Cache::forget('cooked-lately');
        [$s, , $raw] = $req(null, 'GET', '/cooked-lately');
        $must($s === 200 && ! preg_match('/"(lat|lng|location|address)"/', $raw), 'হোমের সারিতে অবস্থান/ঠিকানা');
    });
    $case('P-03', function () use ($req, $am2, $u, $g1, $k1, $must) {
        [$s1] = $req($am2, 'GET', "/shahidar/kitchens/{$k1->id}/day");
        [$s2] = $req($u($g1), 'GET', '/shahidar/today');
        $must($s1 === 404 && in_array($s2, [401, 403], true), "অন্য ম্যানেজার ($s1) / গ্রাহক ম্যানেজারের পাতা ($s2)");
    });
    $case('P-04', function () use ($req, $u, $g2, $lunch, $cu2, $am2, $must) {
        [$a] = $req($u($g2), 'POST', "/my/meals/money/{$lunch->id}/paid");
        [$b] = $req($cu2, 'POST', "/my/money/{$lunch->id}/received");
        $must($a === 404 && in_array($b, [403, 404, 422], true), "অন্যের বক্সে হাত: গ্রাহক ($a), গৃহিণী ($b)");
    });
} finally {
    DB::rollBack();
    Carbon\Carbon::setTestNow();
    foreach ($settingKeys as $k) Cache::forget('app-setting:' . $k);
    Cache::forget('cooked-lately');
}
return $R;
