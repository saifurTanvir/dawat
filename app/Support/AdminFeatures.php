<?php

namespace App\Support;

use App\Filament\Pages\AreaManagerBoxesPage;
use App\Filament\Pages\BaddaAdsReport;
use App\Filament\Pages\CashBoxPage;
use App\Filament\Pages\ContactInfoPage;
use App\Filament\Pages\CookFeesPage;
use App\Filament\Pages\CutoffsPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DecisionsPage;
use App\Filament\Pages\DeliveryFeesPage;
use App\Filament\Pages\DeliveryQuality;
use App\Filament\Pages\DispatchPage;
use App\Filament\Pages\FacebookMenuPage;
use App\Filament\Pages\ImportPeople;
use App\Filament\Pages\MealCalculatorPage;
use App\Filament\Pages\Money;
use App\Filament\Pages\MoneyControlPage;
use App\Filament\Pages\MoneyHistoryPage;
use App\Filament\Pages\MyTasksPage;
use App\Filament\Pages\OfferCandidates;
use App\Filament\Pages\OpsCashPage;
use App\Filament\Pages\OpsHeadIncomePage;
use App\Filament\Pages\OpsStatus;
use App\Filament\Pages\OwnerBooksPage;
use App\Filament\Pages\PairingsPage;
use App\Filament\Pages\PhoneContactsPage;
use App\Filament\Pages\PriceCalculatorPage;
use App\Filament\Pages\ReconcilePage;
use App\Filament\Pages\RoundRoutes;
use App\Filament\Pages\SchedulePage;
use App\Filament\Pages\StaffActivityPage;
use App\Filament\Pages\StaffTasksPage;
use App\Filament\Pages\StatsReports;
use App\Filament\Pages\StoreReviewPage;
use App\Filament\Pages\ZoneMap;
use App\Filament\PageWidgets\DeliveryQualityTable;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\Areas\AreaResource;
use App\Filament\Resources\Bills\BillResource;
use App\Filament\Resources\BotFactChanges\BotFactChangeResource;
use App\Filament\Resources\BotFacts\BotFactResource;
use App\Filament\Resources\CallRecordings\CallRecordingResource;
use App\Filament\Resources\CallRequests\CallRequestResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\CxIssues\CxIssueResource;
use App\Filament\Resources\FormLeads\FormLeadResource;
use App\Filament\Resources\Kitchens\KitchenResource;
use App\Filament\Resources\MealDishes\MealDishResource;
use App\Filament\Resources\MealIngredients\MealIngredientResource;
use App\Filament\Resources\Meetings\MeetingResource;
use App\Filament\Resources\MessengerThreads\MessengerThreadResource;
use App\Filament\Resources\Offers\OfferResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Posts\PostResource;
use App\Filament\Resources\PriceGuides\PriceGuideResource;
use App\Filament\Resources\QrCodes\QrCodeResource;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Resources\ShahidarApplications\ShahidarApplicationResource;
use App\Filament\Resources\Shahidars\ShahidarResource;
use App\Filament\Resources\Staff\StaffResource;
use App\Filament\Resources\StaffRoles\StaffRoleResource;
use App\Filament\Resources\StaffTaskRepeats\StaffTaskRepeatResource;
use App\Filament\Resources\Stickers\StickerResource;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\CallList;
use App\Filament\Widgets\CallOnboardingPending;
use App\Filament\Widgets\DailyActivityChart;
use App\Filament\Widgets\Dashboard\AttentionNow;
use App\Filament\Widgets\Dashboard\PairsCard;
use App\Filament\Widgets\Dashboard\PeopleCards;
use App\Filament\Widgets\Dashboard\TodayBoard;
use App\Filament\Widgets\Dashboard\TrendChart;
use App\Filament\Widgets\Dashboard\ZoneTable;
use App\Filament\Widgets\DawatStats;
use App\Filament\Widgets\FocusSplitWidget;
use App\Filament\Widgets\FollowUps;
use App\Filament\Widgets\GuestMealRequests;
use App\Filament\Widgets\MealRequests;
use App\Filament\Widgets\PinReviews;
use App\Filament\Widgets\PriceProblems;
use App\Filament\Widgets\SmsProblems;
use App\Filament\Widgets\TodayPlates;
use App\Filament\Widgets\TopKitchens;
use App\Filament\Widgets\TopQrCodes;
use App\Models\User;

/**
 * F69: the admin panel split into features. An admin makes staff roles from
 * these (e.g. "কল টিম" = যোগাযোগ ও ফলো-আপ) and gives them to staff, who see
 * only those parts. Admins see everything. Anything not listed here —
 * areas, staff and roles, login links, "view as", deleting — is admins' only.
 */
final class AdminFeatures
{
    /** key => [label, what it opens] */
    public const FEATURES = [
        'contacts' => ['যোগাযোগ ও ফলো-আপ', 'যোগাযোগ করতে হবে, আজকের ফলো-আপ, রিমার্কস, Messenger চ্যাট, বটের জ্ঞান (স্টাফের বদল অ্যাডমিনের অনুমোদনে), উত্তরের অবস্থা, ফোনে কন্টাক্ট'],
        'kitchens' => ['গৃহিণী ও পোস্ট', 'গৃহিণী (রান্নাঘর), পোস্ট, ট্যাগ, জোন, পিন যাচাই'],
        'customers' => ['নিয়মিত গ্রাহক ও অফিস', 'নিয়মিত গ্রাহক, অফিস, গ্রাহক–গৃহিণী জুটি, অন্য খাবার ও অতিথির খাবারের অনুরোধ'],
        'orders' => ['অর্ডার ও ডেলিভারি', 'অর্ডার (বক্স), ডেলিভারির হিসাব, রাউন্ডের পথের হিসাব, আজকের প্লেট, ড্যাশবোর্ডের "আজ" ও "এখনই দেখুন"'],
        'shahidars' => ['এলাকা ম্যানেজার', 'এলাকা ম্যানেজার, এলাকা ম্যানেজার আবেদন'],
        'money' => ['টাকা ও বিল', 'টাকার হিসাব, বিল, বক্সের হিসাব, গৃহিণীর ফি ও কাটা, গ্রাহকের ডেলিভারি চার্জ, দামের হিসাব (ক্যালকুলেটর), খাবারের দাম হিসাব, বাজারদর, দাম হিসাবের খাবার, সম্ভাব্য দামের তালিকা'],
        'import' => ['নতুন মানুষ যোগ', 'তালিকা থেকে যোগ, ড্যাশবোর্ডের দ্রুত যোগের বাটন'],
        'reports' => ['রিপোর্ট ও ইউজার', 'রিপোর্ট, ইউজার, কোড না আসার সমস্যা'],
        'stats' => ['পরিসংখ্যান ও QR', 'ড্যাশবোর্ডের সংখ্যা ও তালিকা, জোনের হিসাব ও চার্ট, হিসাবের রিপোর্ট, বাড্ডা অ্যাডের রিপোর্ট, QR কোড'],
        // F178 (owner, 10 Dec): every menu is given from a staff role
        // F184 (owner, 11 Dec): the Operation Head
        'dispatch' => ['রাইডার বণ্টন', 'প্রতিটা ট্রিপে ডেলিভারি ম্যান ঠিক করা, রাইডারের কাছ থেকে নগদ বুঝে নেওয়া আর দাওয়াতকে দেওয়া (হাতের টাকা), আর নিজের আয় (প্রতি সফল ডেলিভারিতে চার্জের ভাগ)'],
        'cutoffs' => ['সময়সীমা', 'সবার সময়সীমা (কখন পর্যন্ত মেনু, হ্যাঁ/না, বাতিল)'],
        // F188 (owner, 12 Dec)
        // F193 (owner, 14 Dec)
        'facebook' => ['ফেসবুক পোস্ট', 'প্রতিদিনের মেনু — AI-এর লেখা দেখে এক চাপে ফেসবুক পেজে পাঠানো, সময় আর "নিজে থেকে পাঠান"; এর নোটিফিকেশনও'],
        'cx' => ['গ্রাহক সেবা', 'সমস্যা ও অনুরোধ: গ্রাহক খাবেন না, গৃহিণী খাবার দেবেন না, খাবার পছন্দ হয়নি, অতিথির খাবার — ফোন, রিমার্কস, ব্যবস্থা; অ্যাডের লিড (ফেসবুক অ্যাডের ফর্মে নম্বর দেওয়া মানুষ); কল রেকর্ডিং ও তার লেখা; এগুলোর নোটিফিকেশনও'],
    ];

    /**
     * F178: the only menus no role can give — who may log in and where Dawat runs.
     * A test checks that every other menu sits in PARTS.
     */
    public const ADMIN_ONLY = [PriceCalculatorPage::class, AreaResource::class, StaffResource::class, StaffRoleResource::class, ContactInfoPage::class,
        ActivityLogResource::class, StaffActivityPage::class, OfferResource::class, OfferCandidates::class, StaffTasksPage::class, StoreReviewPage::class, StaffTaskRepeatResource::class, OwnerBooksPage::class]; // F248 repeating tasks, admins only like giving tasks; // F237 store review login; F201; F211 offers: admins only; F216; owner 24 Dec: the team's tasks

    /** Panel page/resource/widget class => feature key. */
    public const PARTS = [
        CallRequestResource::class => 'contacts',
        MessengerThreadResource::class => 'contacts',
        BotFactResource::class => 'contacts',
        BotFactChangeResource::class => 'contacts', // F183
        OpsStatus::class => 'contacts',
        PhoneContactsPage::class => 'contacts',
        CallList::class => 'contacts',
        CallOnboardingPending::class => 'contacts',
        FollowUps::class => 'contacts',
        KitchenResource::class => 'kitchens',
        PostResource::class => 'kitchens',
        TagResource::class => 'kitchens',
        ZoneMap::class => 'kitchens',
        PinReviews::class => 'kitchens',
        TopKitchens::class => 'kitchens',
        CustomerResource::class => 'customers',
        CxIssueResource::class => 'cx', // F188
        FormLeadResource::class => 'cx', // F195
        CallRecordingResource::class => 'cx', // F200
        PriceProblems::class => 'cx', // F225
        CompanyResource::class => 'customers',
        PairingsPage::class => 'customers',
        MealRequests::class => 'customers',
        GuestMealRequests::class => 'customers',
        OrderResource::class => 'orders',
        StickerResource::class => 'orders',
        DeliveryQuality::class => 'orders',
        RoundRoutes::class => 'orders',
        DeliveryQualityTable::class => 'orders',
        TodayPlates::class => 'orders',
        AttentionNow::class => 'orders',
        TodayBoard::class => 'orders',
        ShahidarResource::class => 'shahidars',
        ShahidarApplicationResource::class => 'shahidars',
        Money::class => 'money',
        CashBoxPage::class => 'money', // F220
        ReconcilePage::class => 'money', // F221
        MoneyControlPage::class => 'money', // F222
        MoneyHistoryPage::class => 'money', // F222
        BillResource::class => 'money',
        CookFeesPage::class => 'money',
        AreaManagerBoxesPage::class => 'money',
        DeliveryFeesPage::class => 'money',
        PriceGuideResource::class => 'money',
        MealCalculatorPage::class => 'money',
        MealIngredientResource::class => 'money',
        MealDishResource::class => 'money',
        ImportPeople::class => 'import',
        ReportResource::class => 'reports',
        UserResource::class => 'reports',
        SmsProblems::class => 'reports',
        DawatStats::class => 'stats',
        PeopleCards::class => 'stats',
        PairsCard::class => 'stats',
        ZoneTable::class => 'stats',
        TrendChart::class => 'stats',
        FocusSplitWidget::class => 'stats',
        BaddaAdsReport::class => 'stats',
        StatsReports::class => 'stats',
        DailyActivityChart::class => 'stats',
        TopQrCodes::class => 'stats',
        QrCodeResource::class => 'stats',
        CutoffsPage::class => 'cutoffs',
        DispatchPage::class => 'dispatch',
        OpsHeadIncomePage::class => 'dispatch',
        OpsCashPage::class => 'dispatch', // F186
        FacebookMenuPage::class => 'facebook', // F193
    ];

    /** Every staff member has these, whatever their role (owner, 24 Dec: their own task list). */
    public const EVERY_STAFF = [Dashboard::class, MyTasksPage::class, MeetingResource::class, PlanResource::class, SchedulePage::class, DecisionsPage::class]; // F246/F247: each sees the meetings and plans they are in

    public const PREFIX = 'feature:';

    /** May the signed-in person open this part of the panel? */
    public static function allows(string $class, ?User $user = null): bool
    {
        $user ??= auth()->user();
        if (! $user instanceof User || $user->isBlocked()) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (in_array($class, self::EVERY_STAFF, true)) {
            return $user->isStaff();
        }
        $key = self::PARTS[$class] ?? null;

        return $key !== null && $user->canUseFeature($key);
    }

    /** @return array<string, string> key => "label — what it opens", for checkboxes */
    public static function options(): array
    {
        return collect(self::FEATURES)->map(fn (array $f) => $f[0])->all();
    }

    /** @return array<string, string> */
    public static function descriptions(): array
    {
        return collect(self::FEATURES)->map(fn (array $f) => $f[1])->all();
    }
}
