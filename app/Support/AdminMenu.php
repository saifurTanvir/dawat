<?php

namespace App\Support;

use App\Filament\Clusters;
use App\Filament\Pages;
use App\Filament\Resources;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRecords;

/**
 * Owner (19 Dec): the admin menu in eight groups by kind of work, each menu with one line on what
 * it is for — shown when the mouse is on it, and under the page's title (phones have no hover).
 * A menu's group, order, name and line live here and nowhere else (App\Filament\Concerns\InAdminMenu).
 */
final class AdminMenu
{
    /** Group => what it is for. In menu order. */
    public const GROUPS = [
        'আজকের কাজ' => 'প্রতিদিনের বক্স, মেনু আর ডেলিভারি চালানো',
        'মিটিং ও পরিকল্পনা' => 'মিটিং, পরিকল্পনা, সপ্তাহের সময়সূচি আর সিদ্ধান্তের খাতা', // F247
        'মানুষ' => 'গ্রাহক, গৃহিণী, এলাকা ম্যানেজার আর অফিসের তথ্য',
        'অ্যাকাউন্টস' => 'টাকা কে কাকে দিল, কে কত পাবে, হিসাব মিলছে কিনা',
        'অফার ও প্রচার' => 'ছাড় দেওয়া আর নতুন গ্রাহক আনা',
        'গ্রাহক সেবা' => 'অভিযোগ, প্রশ্ন আর যোগাযোগ',
        'রিপোর্ট' => 'কাজ কেমন চলছে, সংখ্যায়',
        'দাম ও সেটিংস' => 'দামের নিয়ম আর অ্যাপের সাধারণ সেটিং',
        'স্টাফ ও নিরাপত্তা' => 'কে অ্যাডমিনে কী দেখতে বা করতে পারেন',
        'অ্যাডমিনের সহায়ক' => 'হিসাব-পরিকল্পনার টুল, শুধু অ্যাডমিনের জন্য', // owner, 22 Dec
    ];

    /** Groups that never fold. */
    public const OPEN = ['আজকের কাজ', 'মানুষ'];

    /** @return array<class-string, array{0: string, 1: ?string, 2: string}> class => [group, new name or null, what it is for] */
    public static function items(): array
    {
        return [
            // ১. আজকের কাজ
            Pages\PairingsPage::class => ['আজকের কাজ', null, 'কোন গ্রাহক কোন গৃহিণীর খাবার পান; জুটি বাঁধা ও বদলানো'],
            Pages\Dashboard::class => ['আজকের কাজ', null, 'আজ কত বক্স, কী বাকি, কোথায় সমস্যা — এক নজরে'],
            Pages\MyTasksPage::class => ['আজকের কাজ', null, 'আজ আমাকে যে কাজগুলো দেওয়া হয়েছে; অনলাইন/অফলাইন আর প্রতিটা কাজ কতদূর হলো জানানো'],
            Pages\StaffTasksPage::class => ['আজকের কাজ', null, 'টিমের প্রত্যেককে দিনের কাজ দেওয়া; কে অনলাইন, কোন কাজ কতদূর, আগের দিনের বাকি কাজ (লাল)'],
            Resources\StaffTaskRepeats\StaffTaskRepeatResource::class => ['আজকের কাজ', null, 'যে কাজ নিজে থেকে বারবার আসে — কোন দিন, দিনে একবার নাকি কয়েক ঘণ্টা পরপর'],
            Resources\Orders\OrderResource::class => ['আজকের কাজ', 'সব বক্স (অর্ডার)', 'প্রতিটা বক্স: কার, কোন বেলা, দাম, এখন কোথায়; খোঁজা, বাতিল, অফার দেওয়া'],
            Resources\Posts\PostResource::class => ['আজকের কাজ', null, 'গৃহিণীরা আজ কী রান্না করছেন, দাম আর কত প্লেট'],
            Pages\DispatchPage::class => ['আজকের কাজ', null, 'আজকের বক্স কোন রাইডার নেবেন, ঠিক করা'],
            Resources\Stickers\StickerResource::class => ['আজকের কাজ', null, 'বক্সের গায়ে লাগানোর QR স্টিকার তৈরি ও প্রিন্ট'],
            // F247: মিটিং ও পরিকল্পনা
            Resources\Meetings\MeetingResource::class => ['মিটিং ও পরিকল্পনা', null, 'মিটিং: কখন, কে কে, আলোচ্য বিষয়, মিনিটস, সিদ্ধান্ত; করণীয় এক চাপে টিমের কাজে'],
            Resources\Plans\PlanResource::class => ['মিটিং ও পরিকল্পনা', null, 'পরিকল্পনা: লক্ষ্য, তারিখ, দায়িত্বে কে, ধাপ — কতদূর হলো; ধাপ এক চাপে টিমের কাজে'],
            Pages\SchedulePage::class => ['মিটিং ও পরিকল্পনা', null, 'সপ্তাহ ধরে: কোন দিন কোন মিটিং, পরিকল্পনার ধাপ, কাজের শেষ তারিখ'],
            Pages\DecisionsPage::class => ['মিটিং ও পরিকল্পনা', null, 'সব মিটিংয়ের সিদ্ধান্ত এক জায়গায়, খোঁজা যায়'],
            // ২. মানুষ
            Resources\Customers\CustomerResource::class => ['মানুষ', null, 'প্রতিটা গ্রাহকের ঠিকানা, বুকিং, বিরতি, অফার, বিল'],
            Resources\Kitchens\KitchenResource::class => ['মানুষ', null, 'প্রতিটা রান্নাঘরের তথ্য, অনুমোদন, টাকার দিন'],
            Resources\Shahidars\ShahidarResource::class => ['মানুষ', null, 'কে কোন এলাকায় ডেলিভারি দেন, তাঁদের তথ্য'],
            Resources\ShahidarApplications\ShahidarApplicationResource::class => ['মানুষ', null, 'নতুন যাঁরা এলাকা ম্যানেজার হতে চান, তাঁদের আবেদন দেখা'],
            Resources\Companies\CompanyResource::class => ['মানুষ', null, 'অফিসে খাবার নেওয়া প্রতিষ্ঠান আর তাদের রাউন্ড'],
            Pages\ImportPeople::class => ['মানুষ', null, 'এক্সেল তালিকা থেকে একসঙ্গে অনেক গ্রাহক বা গৃহিণী যোগ করা'],
            // ৩. অ্যাকাউন্টস
            Pages\MoneyControlPage::class => ['অ্যাকাউন্টস', null, 'প্রতিটা বক্সের টাকা কোন ধাপে আছে; ধাপ বদলানো আর টাকার অঙ্ক ঠিক করা'],
            Pages\Money::class => ['অ্যাকাউন্টস', null, 'আজ কাকে কত দিতে হবে, কার কাছ থেকে কত আসবে'],
            Pages\CashBoxPage::class => ['অ্যাকাউন্টস', null, 'দাওয়াতের হাতে নগদ আর বিকাশে কত আছে; জমা-খরচ লেখা'],
            Pages\OwnerBooksPage::class => ['অ্যাকাউন্টস', null, 'আপনার নিজের আয়-খরচের খাতা আর মাসের বাজেট — শুধু আপনি দেখেন'], // F267
            Pages\ReconcilePage::class => ['অ্যাকাউন্টস', null, 'যেকোনো দিন, সপ্তাহ বা মাসের হিসাব মিলছে কিনা, লাভ কত; এক্সেল'],
            Resources\Bills\BillResource::class => ['অ্যাকাউন্টস', null, 'সাপ্তাহিক ও মাসিক গ্রাহকদের বিল, কে দিয়েছেন আর কে দেননি'],
            Pages\MoneyHistoryPage::class => ['অ্যাকাউন্টস', 'টাকার ইতিহাস', 'টাকার প্রতিটা বদল: কে, কখন, কেন'],
            Pages\OpsCashPage::class => ['অ্যাকাউন্টস', null, 'রাইডাররা অপারেশন হেডকে যে নগদ দিয়েছেন, তা মেলানো'],
            Pages\OpsHeadIncomePage::class => ['অ্যাকাউন্টস', null, 'অপারেশন হেডের পাওনা আর দেওয়া টাকা'],
            Pages\AreaManagerBoxesPage::class => ['অ্যাকাউন্টস', 'এলাকা ম্যানেজারের বক্স', 'কোন এলাকা ম্যানেজার কত খালি বক্স পেয়েছেন, কত খরচ হয়েছে, কত বাকি'],
            // ৪. অফার ও প্রচার
            Resources\Offers\OfferResource::class => ['অফার ও প্রচার', null, 'ছাড়ের ধরন বানানো (শতাংশ ছাড়, প্লেটের সর্বোচ্চ দাম, গৃহিণীর ফি মাফ) আর তার খরচ'],
            Pages\OfferCandidates::class => ['অফার ও প্রচার', null, 'যাঁরা খাবার নেওয়া কমিয়েছেন বা থেমে গেছেন; এক চাপে অফার দেওয়া'],
            Pages\FacebookMenuPage::class => ['অফার ও প্রচার', null, 'আজকের মেনু ফেসবুক পেজে পোস্ট করা'],
            Resources\FormLeads\FormLeadResource::class => ['অফার ও প্রচার', null, 'বিজ্ঞাপন থেকে যাঁরা নাম-নম্বর দিয়েছেন; ফোন করে গ্রাহক বানানো'],
            Resources\QrCodes\QrCodeResource::class => ['অফার ও প্রচার', null, 'পোস্টার বা লিফলেটের QR, কোনটা থেকে কত মানুষ এলেন'],
            Pages\ZoneMap::class => ['অফার ও প্রচার', 'জোন (ম্যাপ)', 'ম্যাপে কোন এলাকায় কত গ্রাহক, গৃহিণী আর রাইডার আছেন'],
            // ৫. গ্রাহক সেবা
            Resources\CxIssues\CxIssueResource::class => ['গ্রাহক সেবা', null, 'গ্রাহক বা গৃহিণীর অভিযোগ ও অনুরোধ, সমাধান না হওয়া পর্যন্ত'],
            Resources\CallRequests\CallRequestResource::class => ['গ্রাহক সেবা', null, 'যাঁদের ফোন করার কথা, সেই তালিকা'],
            Resources\MessengerThreads\MessengerThreadResource::class => ['গ্রাহক সেবা', null, 'ফেসবুক মেসেঞ্জার আর WhatsApp-এর কথোপকথন, বট কী উত্তর দিল'],
            Resources\CallRecordings\CallRecordingResource::class => ['গ্রাহক সেবা', null, 'টিমের ফোন কলের রেকর্ড শোনা'],
            Resources\BotFacts\BotFactResource::class => ['গ্রাহক সেবা', null, 'বট যা জানে আর বলে; এখানে বদলালে বটের উত্তর বদলায়'],
            Resources\BotFactChanges\BotFactChangeResource::class => ['গ্রাহক সেবা', null, 'বটের জ্ঞানে প্রস্তাবিত বদল, অনুমোদনের অপেক্ষায়'],
            Pages\PhoneContactsPage::class => ['গ্রাহক সেবা', null, 'দাওয়াতের সব মানুষকে নিজের ফোনের কন্টাক্টে আনা'],
            // ৬. রিপোর্ট
            Pages\StatsReports::class => ['রিপোর্ট', null, 'পোস্ট, যোগাযোগ, QR, অ্যাড আর প্রতি গৃহিণীর প্লেটের সংখ্যা'],
            Pages\BaddaAdsReport::class => ['রিপোর্ট', null, 'বাড্ডার বিজ্ঞাপনে কত খরচ, কত গ্রাহক এলেন'],
            Pages\DeliveryQuality::class => ['রিপোর্ট', 'ডেলিভারির মান', 'কোন রাইডার স্টিকার স্ক্যান না করে বা না মিলিয়ে বক্স দিচ্ছেন'],
            Pages\RoundRoutes::class => ['রিপোর্ট', 'রাউন্ডের পথ', 'অফিস রাউন্ডের পরিকল্পিত সময় আর আসল সময়ের তফাত'],
            Pages\OpsStatus::class => ['রিপোর্ট', null, 'মেসেঞ্জার/হোয়াটসঅ্যাপ বট এখন চলছে কিনা'],
            // ৭. দাম ও সেটিংস
            Pages\CookFeesPage::class => ['দাম ও সেটিংস', null, 'প্রতি বক্সে দাওয়াত গৃহিণীর কাছ থেকে কত রাখে'],
            Pages\DeliveryFeesPage::class => ['দাম ও সেটিংস', null, 'গ্রাহক ডেলিভারির জন্য কত দেবেন'],
            // Owner (22 Dec): one menu with tabs (the order here is the tabs' order).
            Clusters\Prices::class => ['দাম ও সেটিংস', 'খাবারের দাম', 'বাজারদর, খাবার আর ক্যালকুলেটর: একটা খাবারের খরচ আর ন্যায্য দাম; গৃহিণীদের সম্ভাব্য দামের তালিকা'],
            Pages\MealCalculatorPage::class => ['দাম ও সেটিংস', 'ক্যালকুলেটর', 'বাজারদর ধরে একটা খাবারের খরচ আর ন্যায্য দাম বের করা'],
            Resources\MealIngredients\MealIngredientResource::class => ['দাম ও সেটিংস', 'বাজারদর', 'চাল, ডাল, মাছ, মাংসের এখনকার দাম — বদলালে সব খাবারের খরচ আর সম্ভাব্য দাম নিজে থেকে বদলায়'],
            Resources\MealDishes\MealDishResource::class => ['দাম ও সেটিংস', 'খাবার ও উপকরণ', 'কোন খাবারে কোন উপকরণ কতটুকু লাগে'],
            Resources\PriceGuides\PriceGuideResource::class => ['দাম ও সেটিংস', 'সম্ভাব্য দামের তালিকা', 'গৃহিণীরা অ্যাপে যে প্রস্তাবিত দাম দেখেন; খাবার বেছে দিলে দাম ক্যালকুলেটর থেকে নিজে আসে'],
            Pages\CutoffsPage::class => ['দাম ও সেটিংস', null, 'কয়টার মধ্যে মেনু, বুকিং বা বাতিল করতে হবে'],
            Pages\ContactInfoPage::class => ['দাম ও সেটিংস', null, 'অ্যাপে দেখানো দাওয়াতের ফোন, ইমেইল, ঠিকানা'],
            Pages\StoreReviewPage::class => ['দাম ও সেটিংস', null, 'প্লে স্টোর / অ্যাপ স্টোরের রিভিউয়ের জন্য একটা নম্বর আর নির্দিষ্ট কোড'],
            Resources\Areas\AreaResource::class => ['দাম ও সেটিংস', null, 'কোন কোন এলাকায় দাওয়াত চলে'],
            Resources\Tags\TagResource::class => ['দাম ও সেটিংস', null, 'মানুষকে চিহ্নিত করার লেবেল (যেমন "ভিআইপি")'],
            // ৮. স্টাফ ও নিরাপত্তা
            Resources\Staff\StaffResource::class => ['স্টাফ ও নিরাপত্তা', null, 'টিমের সদস্য যোগ করা ও সরানো'],
            Resources\StaffRoles\StaffRoleResource::class => ['স্টাফ ও নিরাপত্তা', null, 'কোন ভূমিকার স্টাফ কোন পাতা দেখতে পারবেন'],
            Resources\Users\UserResource::class => ['স্টাফ ও নিরাপত্তা', null, 'অ্যাপের সব অ্যাকাউন্ট, লগইন বন্ধ বা চালু করা'],
            Resources\ActivityLogs\ActivityLogResource::class => ['স্টাফ ও নিরাপত্তা', null, 'অ্যাডমিনে কে কী বদলেছেন'],
            Pages\StaffActivityPage::class => ['স্টাফ ও নিরাপত্তা', null, 'যে স্টাফ বা গৃহিণী কয়েক দিন অ্যাপে ঢোকেননি'],
            Resources\Reports\ReportResource::class => ['স্টাফ ও নিরাপত্তা', 'রিপোর্ট (অভিযোগ)', 'অ্যাপ থেকে কারো বিরুদ্ধে আসা রিপোর্ট'],
            // ৯. অ্যাডমিনের সহায়ক (owner, 22 Dec)
            Pages\PriceCalculatorPage::class => ['অ্যাডমিনের সহায়ক', 'ফি-পরিকল্পনার ক্যালকুলেটর', 'দাওয়াতের ফি বা ডেলিভারি চার্জ বদলালে গ্রাহক, গৃহিণী, রাইডার আর দাওয়াত কত পাবে — শুধু হিসাব, কারো টাকা বদলায় না'],
        ];
    }

    public static function group(string $class): ?string
    {
        return self::items()[$class][0] ?? null;
    }

    /** Order inside the group: the order above. */
    public static function sort(string $class): ?int
    {
        $i = array_search($class, array_keys(self::items()), true);

        return $i === false ? null : $i + 1;
    }

    public static function label(string $class): ?string
    {
        return self::items()[$class][1] ?? null;
    }

    public static function about(string $class): ?string
    {
        return self::items()[$class][2] ?? null;
    }

    /**
     * The line under a page's title: a menu page itself, or a resource's list (not each record's page).
     *
     * @param  array<int, string>  $scopes  the page class, and its resource
     */
    public static function aboutFor(array $scopes): ?string
    {
        $page = $scopes[0] ?? null;
        if ($page && self::about($page)) {
            return self::about($page);
        }
        $resource = $scopes[1] ?? null;
        $isList = $page && (is_subclass_of($page, ListRecords::class) || is_subclass_of($page, ManageRecords::class));

        return $resource && $isList ? self::about($resource) : null;
    }

    /** URL => line, for the hover box (only menus this person can open). @return array<string, string> */
    public static function hovers(): array
    {
        $out = [];
        foreach (self::items() as $class => [, , $about]) {
            try {
                if ($class::canAccess()) {
                    $out[parse_url($class::getUrl(), PHP_URL_PATH)] = $about;
                }
            } catch (\Throwable) {
                // a page without a plain URL is simply left out
            }
        }

        return $out;
    }
}
