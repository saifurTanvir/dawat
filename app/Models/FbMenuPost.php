<?php

namespace App\Models;

use App\Enums\MealSlot;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F193: one meal's menu post for the Facebook Page — a draft until someone sends it. */
#[Fillable(['service_date', 'meal_slot', 'status', 'caption', 'dishes', 'ai_written', 'fb_post_id', 'error', 'posted_by', 'posted_at'])]
class FbMenuPost extends Model
{
    public const STATUS_LABELS = [
        'draft' => 'পাঠানো বাকি',
        'posted' => 'পেজে গেছে',
        'failed' => 'যায়নি',
        'skipped' => 'বাদ',
    ];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'meal_slot' => MealSlot::class,
            'dishes' => 'array',
            'ai_written' => 'boolean',
            'posted_at' => 'datetime',
        ];
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function fbUrl(): ?string
    {
        return $this->fb_post_id ? 'https://www.facebook.com/'.$this->fb_post_id : null;
    }
}
