<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Owner (24 Dec): a store app on a phone that can be sent notifications (App\Services\Push\Fcm). */
class DeviceToken extends Model
{
    public const APPS = ['customer', 'cook', 'delivery'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /** Which store app a notification belongs in, by the page it opens. */
    public static function appFor(string $url): string
    {
        return match (true) {
            str_starts_with($url, '/cook'), str_starts_with($url, '/rannaghor') => 'cook',
            str_starts_with($url, '/shahidar') => 'delivery',
            default => 'customer',
        };
    }
}
