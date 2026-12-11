<?php

namespace Database\Seeders;

use App\Enums\KitchenStatus;
use App\Enums\UserStatus;
use App\Models\Area;
use App\Models\Kitchen;
use App\Models\User;
use App\Support\Geo\GeoPoint;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Owner's test numbers (3 Dec): cooks 0170000000x, customers 0180000000x, area
 * managers (delivery) 0140000000x (owner, 11 Dec), admin 01300000001 — counting up from 1.
 *
 * One login per role for trying the app by hand:
 *   php artisan db:seed --class=TestUsersSeeder
 * Password 123456 everywhere, so it only runs with APP_ENV=local or staging
 * (staging sits behind an nginx password).
 */
class TestUsersSeeder extends Seeder
{
    public const PASSWORD = '123456';

    public function run(): void
    {
        if (! app()->environment('local', 'staging')) {
            throw new RuntimeException('TestUsersSeeder only runs with APP_ENV=local or staging (weak test passwords).');
        }

        $this->call(DatabaseSeeder::class);
        $area = Area::where('slug', 'uttar-badda')->firstOrFail();

        $admin = $this->user('01300000001', 'অ্যাডমিন', Roles::ADMIN, 'admin@dawat.test');

        $cook = $this->user('01700000001', 'টেস্ট গৃহিণী', Roles::COOK, 'cook@dawat.test');
        $kitchen = Kitchen::updateOrCreate(['user_id' => $cook->id], [
            'display_name' => 'টেস্ট রান্নাঘর',
            'area_id' => $area->id,
            'location' => GeoPoint::make(23.7872, 90.4268),
            'allow_call' => true,
            'allow_message' => true,
            'allow_comment' => true,
        ]);
        $kitchen->approve($admin);

        // Owner, 3 Dec: a second approved Badda cook, to see staging-only cook screens (F145).
        $cook2 = $this->user('01700000002', 'টেস্ট গৃহিণী ২', Roles::COOK, 'cook2@dawat.test');
        Kitchen::updateOrCreate(['user_id' => $cook2->id], [
            'display_name' => 'টেস্ট রান্নাঘর ২',
            'area_id' => $area->id,
            'location' => GeoPoint::make(23.7868, 90.4262),
            'allow_call' => true,
            'allow_message' => true,
            'allow_comment' => true,
        ])->approve($admin);

        // Fresh sign-up waiting in the admin's approval queue.
        $pending = $this->user('01700000006', 'অপেক্ষমাণ গৃহিণী', Roles::COOK, 'pending-cook@dawat.test');
        Kitchen::updateOrCreate(['user_id' => $pending->id], [
            'display_name' => 'নতুন রান্নাঘর',
            'area_id' => $area->id,
            'location' => GeoPoint::make(23.7850, 90.4240),
            'status' => KitchenStatus::Pending,
        ]);

        $shahidar = $this->user('01400000001', 'করিম (এলাকা ম্যানেজার)', Roles::SHAHIDAR, 'shahidar@dawat.test');
        $shahidar->shahidarAreas()->syncWithoutDetaching([$area->id]);

        $this->user('01800000018', 'টেস্ট ক্রেতা', Roles::BUYER, 'buyer@dawat.test');

        $this->command?->table(['ভূমিকা', 'ফোন', 'ইমেইল', 'পাসওয়ার্ড'], [
            ['admin', '01300000001', 'admin@dawat.test', self::PASSWORD],
            ['cook (অনুমোদিত)', '01700000001', 'cook@dawat.test', self::PASSWORD],
            ['cook ২ (অনুমোদিত)', '01700000002', 'cook2@dawat.test', self::PASSWORD],
            ['cook (অপেক্ষমাণ)', '01700000006', 'pending-cook@dawat.test', self::PASSWORD],
            ['area manager', '01400000001', 'shahidar@dawat.test', self::PASSWORD],
            ['buyer', '01800000018', 'buyer@dawat.test', self::PASSWORD],
        ]);
    }

    private function user(string $phone, string $name, string $role, string $email): User
    {
        $user = User::where('phone', $phone)->orWhere('email', $email)->first() ?? new User;
        $user->forceFill([
            'name' => $name,
            'phone' => $phone,
            'phone_verified_at' => now(),
            'email' => $email,
            'email_verified_at' => now(),
            'password' => self::PASSWORD,
            'status' => UserStatus::Active,
        ])->save();
        $user->syncRoles([$role]);

        return $user;
    }
}
