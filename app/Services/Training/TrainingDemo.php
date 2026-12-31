<?php

namespace App\Services\Training;

use App\Actions\PairCustomer;
use App\Enums\CallRequestStatus;
use App\Enums\CustomerStatus;
use App\Enums\KitchenStatus;
use App\Enums\MealSlot;
use App\Enums\OrderStatus;
use App\Enums\PostStatus;
use App\Enums\ShahidarApplicationStatus;
use App\Enums\UserStatus;
use App\Models\AppNotification;
use App\Models\Area;
use App\Models\CallRequest;
use App\Models\Company;
use App\Models\CookMenu;
use App\Models\Customer;
use App\Models\GuestMeal;
use App\Models\Kitchen;
use App\Models\KitchenServeDay;
use App\Models\MealChoice;
use App\Models\OfficeDrop;
use App\Models\Order;
use App\Models\Post;
use App\Models\Remark;
use App\Models\ShahidarApplication;
use App\Models\User;
use App\Services\Delivery\Dispatch;
use App\Services\Delivery\OfficeReceivers;
use App\Services\Kitchens\CookActions;
use App\Services\Kitchens\CookDay;
use App\Services\Orders\BookingPlanner;
use App\Services\Regular\CustomerDay;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * F185 (owner, 11 Dec): ready-made pretend data for training the team on staging —
 * one set per audience, each wiping the last (`php artisan demo:training ops|cx|delivery`).
 *
 * Test numbers (owner, 11 Dec), counting up from 1:
 *   013 admin · 014 delivery men · 015 Customer Experience · 016 Operation Head
 *   017 cooks · 018 customers          e.g. 01700000001, 01800000012
 * Every login's password (admin panel) is 123456; the app takes any code on staging.
 */
class TrainingDemo
{
    public const PASSWORD = '123456';

    public const SCENARIOS = [
        'ops' => 'অপারেশন ম্যানেজার',
        'cx' => 'কাস্টমার এক্সপেরিয়েন্স',
        'delivery' => 'ডেলিভারি ম্যান',
        'journey' => 'একদিনের পুরো জার্নি (ভিডিও)',
    ];

    /** Five pretend offices round Badda: name, lat, lng, area slug, how they take the boxes. */
    private const OFFICES = [
        ['সবুজ সফটওয়্যার লিমিটেড', 23.7880, 90.4250, 'uttar-badda', 'office_free'],
        ['নদী টেক্সটাইল (হেড অফিস)', 23.7855, 90.4285, 'uttar-badda', 'office_paid'],
        ['আলো ফিন্যান্স', 23.7900, 90.4270, 'uttar-badda', 'team_discount'],
        ['দিগন্ত ডিজাইন স্টুডিও', 23.7810, 90.4245, 'madhya-badda', 'team_free'],
        ['মেঘনা লজিস্টিকস', 23.7795, 90.4275, 'madhya-badda', 'none'],
    ];

    private const COOK_NAMES = ['রহিমা', 'সালমা', 'নাসরিন', 'শাহনাজ', 'রোকসানা', 'ফেরদৌসী', 'মাহমুদা', 'জেসমিন', 'শিরিন', 'তাহমিনা',
        'রাশিদা', 'হাসিনা', 'পারভীন', 'কোহিনূর', 'লাইলী', 'মমতাজ', 'সুফিয়া', 'আছিয়া'];

    private const PEOPLE = ['রাফি', 'তানভীর', 'সাদিয়া', 'নাফিস', 'মাহিন', 'ফারহানা', 'আরিফ', 'জারিন', 'সাকিব', 'নুসরাত', 'ইমরান', 'তাসনিম',
        'রিয়াদ', 'মিথিলা', 'শুভ', 'আনিকা', 'রাকিব', 'সুমাইয়া', 'ফাহিম', 'তানজিলা', 'হাসান', 'মারিয়া', 'নাঈম', 'ঐশী', 'সজীব'];

    private const DISHES = [
        ['ভাত, মুরগির ঝোল, আলু ভর্তা, ডাল', 140], ['ভাত, রুই মাছের ঝোল, সবজি, ডাল', 150], ['খিচুড়ি, ডিম ভুনা, বেগুন ভাজা', 120],
        ['ভাত, গরুর মাংস, শাক, ডাল', 170], ['পোলাও, মুরগির রোস্ট, সালাদ', 180], ['ভাত, ডিমের তরকারি, পটল ভাজি, ডাল', 120],
        ['ভাত, পাঙ্গাস মাছ, লাউ শাক, ডাল', 130], ['ভাত, মুরগি ভুনা, মিক্সড সবজি, ডাল', 150],
    ];

    /** @var array<string, int> next number per prefix */
    private array $next = [];

    private User $admin;

    /** @var Collection<int, User> */
    private Collection $riders;

    /** @var Collection<int, User> */
    private Collection $heads;

    /** @var list<array{0: string, 1: string, 2: string}> what the trainer needs: who, login, note */
    private array $sheet = [];

    /** @var list<string> */
    private array $codes = [];

    private int $officeCount = 0;

    /** @return array{sheet: list<array{0: string, 1: string, 2: string}>, codes: list<string>} */
    public function build(string $scenario): array
    {
        if (! array_key_exists($scenario, self::SCENARIOS)) {
            throw new RuntimeException('Scenario must be one of: '.implode(', ', array_keys(self::SCENARIOS)));
        }
        if (app()->isProduction()) {
            throw new RuntimeException('Training demo data never goes on production.');
        }
        $this->team($scenario === 'ops' || $scenario === 'cx' ? 3 : 2);
        $this->{$scenario}();

        return ['sheet' => $this->sheet, 'codes' => $this->codes];
    }

    // ── Who works at Dawat ────────────────────────────────────────────────

    private function team(int $riders): void
    {
        $this->admin = $this->person('013', 'অ্যাডমিন (ট্রেনিং)', 'admin1@dawat.test', Roles::ADMIN);
        $this->sheet[] = ['অ্যাডমিন', $this->admin->phone, 'অ্যাডমিন প্যানেল · সব দেখেন'];

        $this->heads = collect(['মাহফুজ', 'তাহসিন'])->map(function (string $name, int $i) {
            $u = $this->person('016', "{$name} (অপারেশন ম্যানেজার)", 'ops'.($i + 1).'@dawat.test', 'Operation Head');
            $this->sheet[] = ['অপারেশন ম্যানেজার '.($i + 1), $u->phone, $i === 0 ? 'মালিক দেখাবেন' : 'ট্রেনি নিজে করবেন'];

            return $u;
        });
        collect(['নাজমা', 'ফারজানা'])->each(function (string $name, int $i) {
            $u = $this->person('015', "{$name} (কাস্টমার এক্সপেরিয়েন্স)", 'cx'.($i + 1).'@dawat.test', 'Customer Experience');
            $this->sheet[] = ['কাস্টমার এক্সপেরিয়েন্স '.($i + 1), $u->phone, $i === 0 ? 'মালিক দেখাবেন' : 'ট্রেনি নিজে করবেন'];
        });

        $badda = Area::whereIn('slug', ['uttar-badda', 'madhya-badda', 'dakkhin-badda', 'merul-badda'])->pluck('id');
        $this->riders = collect(['রাসেল', 'জুয়েল', 'সোহেল'])->take($riders)->map(function (string $name, int $i) use ($badda) {
            $u = $this->person('014', "{$name} (ডেলিভারি)", 'rider'.($i + 1).'@dawat.test', Roles::SHAHIDAR);
            $u->shahidarAreas()->sync($badda);
            $this->sheet[] = ['ডেলিভারি ম্যান '.($i + 1), $u->phone, 'অ্যাপে লগইন, যেকোনো কোড'.($i === 0 ? ' · মালিক দেখাবেন' : ($i === 1 ? ' · ট্রেনি নিজে করবেন' : ''))];

            return $u;
        });
    }

    // ── Operation manager: 5 offices × 10 people, every kind of trip ────────

    private function ops(): void
    {
        $contacts = $this->at('018');
        $offices = collect(self::OFFICES)->map(fn (array $o) => $this->office(...$o));
        $this->sheet[] = ['অফিসের যোগাযোগ / রিসিভার', $this->span('018', $contacts), '৫টা অফিসের একজন করে'];

        // Office i is cooked for by two lunch-only cooks; office 1 has two people taking 2 plates (12 → 2 trips).
        $cooks1 = $this->at('017');
        $people = $this->at('018');
        foreach ($offices as $i => $office) {
            $cooks = collect([0, 1])->map(fn ($j) => $this->cook($office->location, $i * 2 + $j, 6 + $j));
            for ($n = 0; $n < 10; $n++) {
                $plates = $i === 0 && $n < 2 ? 2 : 1;
                $c = $this->customer($office->area_id, $office, null, [MealSlot::Lunch], $plates, billing: $n % 3 === 0 ? 'weekly' : 'each',
                    maxTaka: $i === 3 && $n === 4 ? 110 : null);
                $this->pair($c, $cooks[$n % 2], $this->riders[$i % $this->riders->count()]);
            }
        }
        $this->sheet[] = ['গৃহিণী — শুধু দুপুর', $this->span('017', $cooks1), 'প্রতি অফিসে দুজন; প্রতিজনের সীমা ৬–৭ প্লেট'];
        $this->sheet[] = ['অফিসের গ্রাহক', $this->span('018', $people), '১০ জন করে; প্রথম অফিসে দুজন ২ প্লেট (তাই ২ ট্রিপ); একজনের দামের সীমা ৳১১০'];

        // Two cooks who give two meals (lunch and dinner) to homes; one home without a map pin.
        $cooks2 = $this->at('017');
        $homes = $this->at('018');
        $home = $this->homeCooks();
        $this->sheet[] = ['গৃহিণী — দুপুর আর রাত', $this->span('017', $cooks2), 'প্রথমজন কাল দেবেন না'];
        $this->sheet[] = ['বাসার গ্রাহক', $this->span('018', $homes), 'মাসিক বিল; শেষজনের ম্যাপের পিন নেই'];

        $this->publishToday();
        $this->tomorrowMenus(skipEvery: 3);
        $this->receivers($offices);

        // A cook who is off tomorrow, and one new cook waiting for approval.
        KitchenServeDay::updateOrCreate(['kitchen_id' => $home[0]->id, 'date' => CookDay::now()->addDay()->toDateString()], ['serving' => false, 'set_by' => $home[0]->user_id]);
        $this->pendingCook();
        $this->sheet[] = ['নতুন গৃহিণী (অনুমোদন বাকি)', $this->last('017'), ''];
    }

    // ── Customer Experience: people to call, people saying no ─────────────

    private function cx(): void
    {
        [$name, $lat, $lng, $slug] = self::OFFICES[0];
        $office = $this->office($name, $lat, $lng, $slug, 'office_free');
        $cooks = collect([0, 1, 2])->map(fn ($j) => $this->cook($office->location, $j, 6));
        $customers = collect(range(0, 7))->map(function (int $n) use ($office, $cooks) {
            $c = $this->customer($office->area_id, $office, null, [MealSlot::Lunch], 1, billing: $n < 4 ? 'weekly' : 'each');
            $this->pair($c, $cooks[$n % 3], $this->riders[0]);

            return $c;
        });
        $home = $this->homeCooks();
        $this->publishToday();
        $this->tomorrowMenus(skipEvery: 0);

        $cx = User::where('email', 'cx1@dawat.test')->first();
        $today = CookDay::now()->toDateString();
        $tomorrow = CookDay::now()->addDay()->toDateString();

        // 1) People who asked about Dawat but are not on board yet — call, write a remark, add them.
        $leads = [
            ['messenger', 'নতুন গ্রাহক — উত্তর বাড্ডার অফিসে দুপুরের খাবার চান, ৪ জন', 'Messenger-এ লিখেছেন, দাম জানতে চেয়েছেন'],
            ['whatsapp', 'নতুন গ্রাহক — মধ্য বাড্ডা, বাসায় রাতের খাবার', null],
            ['comment', 'নতুন গ্রাহক — বাড্ডা অ্যাডে কমেন্ট: "দাম কত?"', null],
            ['call', 'নতুন গ্রাহক — মেরুল বাড্ডা অফিস, ১০ জনের দল', 'অফিসের এইচআর, পরে কল দিতে বলেছেন'],
            ['messenger', 'নতুন গ্রাহক — গুলশান ১, অফিসে দুপুরের খাবার', null],
            ['comment', 'নতুন গ্রাহক — বাড্ডা, ডায়াবেটিস রোগীর জন্য কম তেলের খাবার', null],
        ];
        foreach ($leads as $i => [$source, $reason, $note]) {
            $phone = $this->phone('018');
            $r = $this->call(['phone' => $phone, 'name' => self::PEOPLE[($i + 11) % count(self::PEOPLE)], 'reason' => $reason, 'source' => $source,
                'status' => $i === 3 ? CallRequestStatus::NoAnswer : CallRequestStatus::Pending, 'created_by' => $this->admin->id]);
            if ($note) {
                $r->addNote($note, $this->admin);
                $r->save();
            }
        }

        // 2) A would-be cook and a would-be delivery man.
        $this->pendingCook();
        $this->call(['phone' => $this->last('017'), 'name' => 'হাসিনা', 'reason' => 'নতুন গৃহিণী — উত্তর বাড্ডা, দুপুরে ৬ প্লেট দিতে চান', 'source' => 'call',
            'status' => CallRequestStatus::Pending, 'created_by' => $this->admin->id]);
        ShahidarApplication::create(['name' => 'মিজান', 'phone' => $this->phone('014'), 'gender' => 'male', 'age' => 24, 'lives_in' => 'উত্তর বাড্ডা',
            'job' => 'student', 'vehicle' => 'bicycle', 'has_license' => false, 'has_smartphone' => true, 'has_nid' => true, 'hours' => 'part_time',
            'slots' => ['lunch'], 'days_per_week' => 5, 'heard_from' => 'facebook', 'status' => ShahidarApplicationStatus::New]);

        // 3) "কাল খাবার নেব না" — one told the app, one called to stop altogether.
        $skip = $customers[0];
        MealChoice::create(['customer_id' => $skip->id, 'service_date' => $tomorrow, 'meal_slot' => 'lunch', 'choice' => 'skip',
            'kitchen_id' => $skip->pairing()->first()?->kitchen_id, 'shahidar_id' => $this->riders[0]->id,
            'status' => 'handled', 'handled_at' => now(), 'handled_note' => 'আগের দিন অ্যাপে জানিয়েছেন']);
        $quit = $customers[1];
        $this->call(['phone' => $quit->user->phone, 'name' => $quit->user->name, 'user_id' => $quit->user_id,
            'reason' => 'গ্রাহক — আর খাবার নিতে চান না ("খাবারে ঝাল বেশি")', 'source' => 'whatsapp', 'status' => CallRequestStatus::Pending, 'created_by' => $this->admin->id]);
        $this->remark($quit->user, 'গত সপ্তাহে বলেছিলেন ঝাল বেশি — গৃহিণীকে জানানো হয়েছিল।', null, $cx);

        // 4) "কাল খাবার দেব না" — a cook is off tomorrow (her customers need someone else), another wants to stop.
        $off = $cooks[2];
        KitchenServeDay::updateOrCreate(['kitchen_id' => $off->id, 'date' => $tomorrow], ['serving' => false, 'set_by' => $off->user_id]);
        $this->call(['phone' => $off->user->phone, 'name' => $off->user->name, 'user_id' => $off->user_id,
            'reason' => 'গৃহিণী — কাল খাবার দিতে পারবেন না (বাসায় মেহমান)', 'source' => 'call', 'status' => CallRequestStatus::Pending, 'created_by' => $this->admin->id]);
        $this->call(['phone' => $home[1]->user->phone, 'name' => $home[1]->user->name, 'user_id' => $home[1]->user_id,
            'reason' => 'গৃহিণী — আর খাবার দেবেন না (শরীর ভালো নেই)', 'source' => 'whatsapp', 'status' => CallRequestStatus::Pending, 'created_by' => $this->admin->id]);

        // 5) Follow-ups due today, and one waiting customer to pair.
        $this->remark($customers[2]->user, 'নতুন যোগ দিয়েছেন — প্রথম দিনের খাবার কেমন লাগল জিজ্ঞেস করুন।', $today, $cx);
        $this->remark($customers[3]->user, 'সাপ্তাহিক বিল দেননি — নরম করে মনে করিয়ে দিন।', $today, $cx);
        $this->remark($cooks[0]->user, 'বক্স ঠিক সময়ে দেন কিনা জেনে নিন।', $today, $cx);
        $this->customer($office->area_id, $office, null, [MealSlot::Lunch], 1, billing: 'weekly');

        $this->sheet[] = ['গৃহিণী', $this->span('017', 1), $off->user->phone.' কাল দেবেন না · '.$home[1]->user->phone.' আর দেবেন না · '.$this->last('017').' নতুন আবেদন'];
        $this->sheet[] = ['গ্রাহক', $this->span('018', 1), $skip->user->phone.' কাল নেবেন না · '.$quit->user->phone.' বন্ধ করতে চান · '.$this->last('018').' জোড়া বাকি · অন্যরা ফোন করার তালিকায়'];
    }

    // ── One whole day, for the owner's video (F187): the evening before, nothing sent yet ──

    private function journey(): void
    {
        $tomorrow = CookDay::now()->addDay()->toDateString();
        [$an, $alat, $alng, $aslug] = self::OFFICES[0];
        [$bn, $blat, $blng, $bslug] = self::OFFICES[1];
        $a = $this->office($an, $alat, $alng, $aslug, 'office_free');
        $b = $this->office($bn, $blat, $blng, $bslug, 'team_discount');
        // Office A's receiver is not settled yet: Customer Experience calls and sets it.
        $a->forceFill(['receiver_name' => null, 'receiver_phone' => null])->save();
        $cooksAt = $this->at('017');
        $k1 = $this->cook($a->location, 0, 7);
        $k2 = $this->cook($a->location, 1, 7);
        $k3 = $this->cook($b->location, 2, 8);
        $k4 = $this->cook(GeoPoint::make(23.7840, 90.4230), 3, 6); // lunch and dinner
        $k5 = $this->cook(GeoPoint::make(23.7905, 90.4300), 4, 4); // will say "কাল দেব না"
        $people = $this->at('018');
        // Office A: 5 people paying cash at the office; Office B: 12 plates (two trips), weekly bill.
        foreach (range(0, 4) as $n) {
            $this->pair($this->customer($a->area_id, $a, null, [MealSlot::Lunch], 1, billing: 'each'), $n < 3 ? $k1 : $k2, $this->riders[0]);
        }
        foreach (range(0, 10) as $n) {
            $c = $this->customer($b->area_id, $b, null, [MealSlot::Lunch], $n === 0 ? 2 : 1, billing: 'weekly');
            $this->pair($c, $n < 7 ? $k3 : ($n < 9 ? $k2 : $k1), $this->riders[1]);
        }
        $h1 = $this->customer($k4->area_id, null, GeoPoint::make(23.7832, 90.4255), [MealSlot::Lunch, MealSlot::Dinner], 1, billing: 'each');
        $this->pair($h1, $k4, $this->riders[0]);
        $h2 = $this->customer($k5->area_id, null, GeoPoint::make(23.7915, 90.4280), [MealSlot::Lunch], 1, billing: 'each');
        $this->pair($h2, $k5, $this->riders[0]);
        $this->sheet[] = ['গৃহিণী', $this->span('017', $cooksAt), '১–৩ শুধু দুপুর, ৪ দুপুর আর রাত, ৫ "কাল দেব না" বলবেন'];
        $this->sheet[] = ['গ্রাহক', $this->span('018', $people), 'অফিস ক: নগদ · অফিস খ: সাপ্তাহিক বিল (১২ প্লেট) · ২ বাসা'];

        // Today's lunch already went out (so tonight's prices are her last ones); nothing for tomorrow yet.
        // Today's lunch (and the home dinner) went out already: delivered; cash ones paid by bKash, the office on its weekly bill.
        $this->publishToday();
        $done = now()->setTime(13, 10);
        foreach (Order::with('customer')->get() as $o) {
            $o->forceFill(['status' => OrderStatus::Delivered, 'ready_at' => $done->copy()->subHour(), 'picked_at' => $done->copy()->subMinutes(40), 'delivered_at' => $done,
                'paid_at' => $o->customer?->billing === 'each' ? $done : null, 'payment_method' => $o->customer?->billing === 'each' ? 'bkash' : $o->payment_method])->save();
        }
        OfficeDrop::query()->update(['delivered_at' => $done]);

        // People Customer Experience calls tonight.
        $cx = User::where('email', 'cx1@dawat.test')->first();
        foreach ([
            ['নতুন গ্রাহক — উত্তর বাড্ডার অফিসে দুপুরের খাবার চান (সবুজ সফটওয়্যার)', 'messenger'],
            ['নতুন গ্রাহক — বাড্ডা অফিস, দাম জানতে চান', 'comment'],
            ['নতুন গ্রাহক — বাড্ডা, বাসায় দুপুরের খাবার', 'whatsapp'],
        ] as $i => [$reason, $source]) {
            $this->call(['phone' => $this->phone('018'), 'name' => ['ইমন', 'রুবিনা', 'জাহিদ'][$i], 'reason' => $reason, 'source' => $source,
                'status' => CallRequestStatus::Pending, 'created_by' => $this->admin->id]);
        }
        $this->sheet[] = ['নতুন লিড', $this->span('018', $this->at('018') - 3), 'ইমন রাজি হবেন · রুবিনা "এখন না" · জাহিদ ফোন ধরবেন না'];
        $this->remark($h1->user, 'রাতে কম তেলের খাবার চেয়েছিলেন — গৃহিণীকে বলা আছে।', null, $cx);
        AppNotification::query()->delete(); // the video starts with empty bells
    }

    /** F187: the evening's end — tomorrow's menus closed and every regular customer told the dish and price. */
    public function night(): int
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Never on production.');
        }
        app(CookDay::class)->closeMenus();

        return app(CookDay::class)->tellCustomers(CookDay::now()->addDay()->toDateString());
    }

    /**
     * F187: "রাত পেরিয়ে সকাল" for the video — what was said for tomorrow becomes today's, then
     * what the night and the morning do on their own: cooks off today tell their customers,
     * tomorrow's menus close, and the menus are posted and boxes booked.
     *
     * @return array{boxes: int, posts: int, drops: list<string>}
     */
    public function nextMorning(): array
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Never on production.');
        }
        $today = BookingPlanner::today();
        $tomorrow = CookDay::now()->addDay()->toDateString();
        app(CookDay::class)->closeMenus();
        $yesterday = CookDay::now()->subDay()->toDateString();
        DB::transaction(function () use ($today, $tomorrow, $yesterday) {
            // What happened today becomes yesterday.
            Order::whereDate('service_date', $today)->update(['service_date' => $yesterday]);
            OfficeDrop::whereDate('service_date', $today)->update(['service_date' => $yesterday]);
            CookMenu::whereDate('date', $today)->update(['date' => $yesterday]);
            MealChoice::whereDate('service_date', $today)->update(['service_date' => $yesterday]);
            KitchenServeDay::whereDate('date', $today)->update(['date' => $yesterday]);
            Post::query()->update(['published_at' => now()->subDay(), 'status' => PostStatus::Expired]);
            CookMenu::whereDate('date', $tomorrow)->update(['date' => $today]);
            MealChoice::whereDate('service_date', $tomorrow)->update(['service_date' => $today]);
            KitchenServeDay::whereDate('date', $tomorrow)->update(['date' => $today]);
            GuestMeal::whereDate('service_date', $tomorrow)->update(['service_date' => $today]);
        });
        app(CookDay::class)->applyDaysOff();
        app(CustomerDay::class)->applyMidnight();
        $n = 0;
        foreach (Kitchen::where('status', KitchenStatus::Approved)->orderBy('id')->get() as $k) {
            if (! CookDay::serving($k, $today)) {
                continue;
            }
            foreach ([MealSlot::Lunch, MealSlot::Dinner] as $slot) {
                if (app(BookingPlanner::class)->expected($k, $slot)->isEmpty()) {
                    continue;
                }
                $menu = CookMenu::for($k, $today, $slot) ?? new CookMenu(['kitchen_id' => $k->id, 'date' => $today, 'meal_slot' => $slot, 'title' => CookDay::AUTO_TITLE, 'price_paisa' => (int) CookDay::price($k, $slot), 'auto' => true]);
                $n += app(CookDay::class)->publishMenu($menu, $k)->exists ? 1 : 0;
            }
        }
        // A team-received office: one person on each trip takes the boxes (and gets the discount).
        foreach (OfficeDrop::whereDate('service_date', $today)->with('company')->get() as $drop) {
            if ($drop->company->receivesByTeam() && ! $drop->receiver_customer_id) {
                $first = $drop->orders()->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])->orderBy('id')->first();
                if ($first) {
                    app(OfficeReceivers::class)->set($drop, ['mode' => $drop->company->receive_mode, 'customer_id' => $first->customer_id]);
                }
            }
        }
        $drops = OfficeDrop::whereDate('service_date', $today)->with('company')->orderBy('company_id')->orderBy('trip')->get()
            ->map(fn (OfficeDrop $d) => $d->company->name.' · ট্রিপ '.$d->trip.' — কোড '.$d->code.($d->receiver_customer_id ? ' · রিসিভার '.Customer::find($d->receiver_customer_id)?->user?->name.' ('.Customer::find($d->receiver_customer_id)?->user?->phone.')' : ''))->all();

        return ['boxes' => Order::whereDate('service_date', $today)->count(), 'posts' => $n, 'drops' => $drops];
    }

    // ── Delivery man: three trips each, set by the Operation Head with a notification ──

    private function delivery(): void
    {
        // Two delivery men get the same set: the owner shows with the first, the trainee repeats with the second.
        foreach ($this->riders as $r => $rider) {
            $offices = collect([0, 3])->map(function (int $o) use ($r) {
                [$name, $lat, $lng, $slug] = self::OFFICES[$o + $r];

                return $this->office($name, $lat, $lng, $slug, 'office_free');
            });
            foreach ($offices as $i => $office) {
                $cooks = collect([0, 1])->map(fn ($j) => $this->cook($office->location, $r * 6 + $i * 2 + $j, 6));
                for ($n = 0; $n < 4; $n++) {
                    $this->pair($this->customer($office->area_id, $office, null, [MealSlot::Lunch], 1), $cooks[$n % 2], $rider);
                }
            }
            $k = $this->cook(GeoPoint::make(23.7860 - $r * 0.004, 90.4230), $r * 6 + 4, 6);
            $home = $this->customer($k->area_id, null, GeoPoint::make(23.7838 - $r * 0.004, 90.4262), [MealSlot::Lunch], 1);
            $this->pair($home, $k, $rider);
        }
        $this->publishToday();

        // The Operation Head sets each trip's delivery man — he hears it on his phone.
        $head = $this->heads[0];
        foreach (app(Dispatch::class)->trips(BookingPlanner::today()) as $trip) {
            $box = $this->boxesOf($trip['key'])->first();
            app(Dispatch::class)->assign($head, $trip['key'], (int) $box->shahidar_id);
        }

        // The cooks are ready, so the round can start at once.
        Kitchen::whereIn('id', Order::whereDate('service_date', BookingPlanner::today())->pluck('kitchen_id'))->get()
            ->each(fn (Kitchen $k) => rescue(fn () => app(CookActions::class)->ready($k, MealSlot::Lunch, null), report: false));
        $this->receivers(Company::all());
        $this->homeCodes();
        $this->sheet[] = ['গৃহিণী', $this->span('017', 1), 'সবার রান্না "তৈরি" — বক্স তোলা যাবে'];
        $this->sheet[] = ['গ্রাহক ও রিসিভার', $this->span('018', 1), 'প্রতি ডেলিভারি ম্যানের ৩ ট্রিপ: ২টা অফিস (৪ জন করে) আর ১টা বাসা'];
    }

    // ── Building blocks ──────────────────────────────────────────────────

    private function person(string $prefix, string $name, ?string $email, string $role): User
    {
        $u = User::create(['name' => $name, 'phone' => $this->phone($prefix), 'email' => $email, 'password' => self::PASSWORD,
            'status' => UserStatus::Active, 'phone_verified_at' => now(), 'verified_via' => 'training']);
        $u->assignRole(Role::findByName($role, 'web'));

        return $u->fresh();
    }

    private function phone(string $prefix): string
    {
        $n = $this->next[$prefix] = ($this->next[$prefix] ?? 0) + 1;

        return $prefix.str_pad((string) $n, 8, '0', STR_PAD_LEFT);
    }

    private function at(string $prefix): int
    {
        return ($this->next[$prefix] ?? 0) + 1;
    }

    /** "01700000001 – 01700000010" from the first number taken at $from up to the last. */
    private function span(string $prefix, int $from): string
    {
        $one = fn (int $n) => $prefix.str_pad((string) $n, 8, '0', STR_PAD_LEFT);
        $to = $this->next[$prefix] ?? 0;

        return $from >= $to ? $one($from) : $one($from).' – '.$one($to);
    }

    private function last(string $prefix): string
    {
        return $prefix.str_pad((string) ($this->next[$prefix] ?? 0), 8, '0', STR_PAD_LEFT);
    }

    private function areaAt(GeoPoint $p): Area
    {
        return Area::whereIn('slug', ['uttar-badda', 'madhya-badda', 'dakkhin-badda', 'merul-badda'])->get()
            ->sortBy(fn (Area $a) => ($a->center->lat - $p->lat) ** 2 + ($a->center->lng - $p->lng) ** 2)->first();
    }

    private function office(string $name, float $lat, float $lng, string $slug, string $mode): Company
    {
        $contact = $this->person('018', self::PEOPLE[(20 + $this->officeCount++) % count(self::PEOPLE)].' (অফিসের যোগাযোগ)', null, Roles::BUYER);
        $company = new Company;
        $company->forceFill([
            'name' => $name, 'address' => 'বাড্ডা, ঢাকা (ট্রেনিং)', 'area_id' => Area::where('slug', $slug)->value('id'),
            'contact_user_id' => $contact->id, 'is_active' => true,
            'receive_mode' => $mode === 'none' ? 'office_free' : $mode,
            'receiver_name' => in_array($mode, ['office_free', 'office_paid'], true) ? 'রিসেপশন — '.$contact->name : null,
            'receiver_phone' => in_array($mode, ['office_free', 'office_paid'], true) ? $contact->phone : null,
        ]);
        $company->location = GeoPoint::make($lat, $lng);
        $company->save();

        return $company;
    }

    private function cook(GeoPoint $near, int $i, int $plates): Kitchen
    {
        // Around the office, 300–900 m out, in a ring so trips have a direction.
        $angle = $i * 1.9;
        $d = 0.003 + ($i % 3) * 0.002;
        $at = GeoPoint::make($near->lat + $d * sin($angle), $near->lng + $d * cos($angle));
        $name = self::COOK_NAMES[($this->next['017'] ?? 0) % count(self::COOK_NAMES)];
        $u = $this->person('017', $name, null, Roles::COOK);
        $k = new Kitchen;
        $k->forceFill([
            'user_id' => $u->id, 'display_name' => $name.(preg_match('/[\x{09BE}-\x{09CC}]$/u', $name) ? 'র' : 'ের').' রান্নাঘর', 'area_id' => $this->areaAt($at)->id,
            'pickup_address' => 'বাসা '.(10 + $i).', রোড '.(2 + $i % 7).', বাড্ডা', 'daily_plates' => $plates,
            'allow_call' => true, 'allow_message' => true, 'allow_comment' => true, 'status' => KitchenStatus::Pending,
        ]);
        $k->location = $at;
        $k->save();
        $k->approve($this->admin);

        return $k->fresh();
    }

    private function pendingCook(): void
    {
        $u = $this->person('017', 'হাসিনা (নতুন আবেদন)', null, Roles::COOK);
        $k = new Kitchen;
        $k->forceFill(['user_id' => $u->id, 'display_name' => 'হাসিনার রান্নাঘর', 'area_id' => Area::where('slug', 'uttar-badda')->value('id'),
            'pickup_address' => 'বাসা ৭, রোড ৩, উত্তর বাড্ডা', 'status' => KitchenStatus::Pending, 'daily_plates' => 6]);
        $k->location = GeoPoint::make(23.7872, 90.4240);
        $k->save();
    }

    /** @param list<MealSlot> $slots */
    private function customer(int $areaId, ?Company $office, ?GeoPoint $home, array $slots, int $plates, string $billing = 'each', ?int $maxTaka = null): Customer
    {
        $name = self::PEOPLE[($this->next['018'] ?? 0) % count(self::PEOPLE)];
        $u = $this->person('018', $name, null, Roles::BUYER);
        $c = new Customer;
        $c->forceFill([
            'user_id' => $u->id, 'area_id' => $areaId, 'company_id' => $office?->id,
            'address' => $office ? $office->name.', বাড্ডা' : 'বাসা '.(($this->next['018'] ?? 1) % 40 + 1).', বাড্ডা',
            'status' => CustomerStatus::Waiting, 'meal_slots' => array_map(fn (MealSlot $s) => $s->value, $slots), 'plates' => $plates,
            'weekdays' => Customer::ALL_WEEKDAYS, 'billing' => $billing, 'max_price_paisa' => $maxTaka ? $maxTaka * 100 : null, 'price_mode' => $maxTaka ? 'dynamic' : 'flat', // F262: a price limit only matters on the worked-out price
            'source' => 'training',
            'food_avoid' => ($this->next['018'] % 7 === 0) ? 'গরুর মাংস খান না' : null,
        ]);
        if ($home) {
            $c->location = $home;
        }
        $c->save();

        return $c;
    }

    private function pair(Customer $c, Kitchen $k, User $rider): void
    {
        app(PairCustomer::class)($c, $k, $rider, $this->admin);
    }

    /** Two cooks giving lunch and dinner to four homes; the last home has no map pin. */
    private function homeCooks(): Collection
    {
        $cooks = collect([[23.7840, 90.4230], [23.7905, 90.4300]])->map(function (array $at, int $i) {
            return $this->cook(GeoPoint::make(...$at), 20 + $i, 6);
        });
        foreach ([[0, [23.7832, 90.4255], ['lunch', 'dinner']], [0, [23.7851, 90.4212], ['lunch']], [1, [23.7915, 90.4280], ['lunch', 'dinner']], [1, null, ['dinner']]] as [$k, $pin, $slots]) {
            $kitchen = $cooks[$k];
            $c = $this->customer($kitchen->area_id, null, $pin ? GeoPoint::make(...$pin) : null, array_map(fn ($s) => MealSlot::from($s), $slots), 1, billing: 'monthly');
            $this->pair($c, $kitchen, $this->riders[$k % $this->riders->count()]);
        }

        return $cooks;
    }

    /** Today's dish for every cook with customers, as if posted this morning: the boxes are booked. */
    private function publishToday(): void
    {
        $today = BookingPlanner::today();
        $i = 0;
        foreach (Kitchen::where('status', KitchenStatus::Approved)->orderBy('id')->get() as $k) {
            foreach ([MealSlot::Lunch, MealSlot::Dinner] as $slot) {
                if (app(BookingPlanner::class)->expected($k, $slot)->isEmpty()) {
                    continue;
                }
                [$title, $taka] = self::DISHES[$i++ % count(self::DISHES)];
                $menu = CookMenu::create(['kitchen_id' => $k->id, 'date' => $today, 'meal_slot' => $slot->value, 'title' => $title,
                    'price_paisa' => $taka * 100, 'sent_by' => $k->user_id]);
                app(CookDay::class)->publishMenu($menu, $k);
            }
        }
    }

    /** Tomorrow's dish: every $skipEvery-th cook has not sent hers (the red "এখনো আসেনি"). */
    private function tomorrowMenus(int $skipEvery): void
    {
        $tomorrow = CookDay::now()->addDay()->toDateString();
        foreach (Kitchen::where('status', KitchenStatus::Approved)->orderBy('id')->get()->values() as $n => $k) {
            if ($skipEvery && $n % $skipEvery === $skipEvery - 1) {
                continue;
            }
            foreach ([MealSlot::Lunch, MealSlot::Dinner] as $slot) {
                if (app(BookingPlanner::class)->expected($k, $slot, $tomorrow)->isEmpty()) {
                    continue;
                }
                [$title, $taka] = self::DISHES[($n + 3) % count(self::DISHES)];
                CookMenu::create(['kitchen_id' => $k->id, 'date' => $tomorrow, 'meal_slot' => $slot->value, 'title' => $title,
                    'price_paisa' => $taka * 100, 'sent_by' => $k->user_id]);
            }
        }
    }

    /** Each office trip's receiver as its mode says; the office codes go on the trainer's sheet. */
    private function receivers(Collection $offices): void
    {
        $this->codes = [];
        foreach ($offices as $office) {
            foreach (OfficeDrop::where('company_id', $office->id)->whereDate('service_date', BookingPlanner::today())->orderBy('trip')->get() as $drop) {
                if ($office->receivesByTeam()) {
                    $first = $drop->orders()->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking])->orderBy('id')->first();
                    if ($first) {
                        app(OfficeReceivers::class)->set($drop->load('company'), ['mode' => $office->receive_mode, 'customer_id' => $first->customer_id]);
                    }
                }
                $drop->refresh();
                $who = $drop->receiver_customer_id ? Customer::find($drop->receiver_customer_id)?->user?->phone : ($office->receiver_phone ?: 'রিসিভার ঠিক হয়নি');
                $rider = $drop->orders()->with('shahidar')->first()?->shahidar;
                $this->codes[] = $office->name.' · ট্রিপ '.$drop->trip.' — কোড '.($drop->code ?: '—').' · রিসিভার '.$who.' · ডেলিভারি '.($rider ? $rider->name.' '.$rider->phone : '—');
            }
        }
    }

    private function homeCodes(): void
    {
        Order::whereDate('service_date', BookingPlanner::today())->whereNull('office_drop_id')->with('customer.user')->get()
            ->each(fn (Order $o) => $this->codes[] = 'বাসা · '.$o->customer?->user?->name.' ('.$o->customer?->user?->phone.') — কোড '.($o->delivery_code ?: '—').' · ডেলিভারি '.$o->shahidar?->name.' '.$o->shahidar?->phone);
    }

    /** @return Collection<int, Order> */
    private function boxesOf(string $key): Collection
    {
        [$kind, $id] = explode(':', $key, 2);

        return $kind === 'office' ? Order::where('office_drop_id', (int) $id)->get() : Order::whereKey((int) $id)->get();
    }

    /** A row on "যোগাযোগ করতে হবে": in the office-lunch campaign (so it shows when the page opens), except the one from outside Badda. */
    private function call(array $row): CallRequest
    {
        $outside = str_contains((string) $row['reason'], 'গুলশান');

        return CallRequest::create($row + ['campaign' => $outside ? null : 'office_trial']);
    }

    private function remark(User $about, string $body, ?string $followUp, ?User $by): void
    {
        Remark::create(['user_id' => $about->id, 'body' => $body, 'follow_up_on' => $followUp ? Carbon::parse($followUp) : null, 'created_by' => $by?->id ?? $this->admin->id]);
    }
}
