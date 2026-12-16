<?php

namespace App\Models;

use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** F200: one recorded call (Customer Experience phone) and its transcript. */
class CallRecording extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['called_at' => 'datetime', 'transcribed_at' => 'datetime'];
    }

    public const STATUSES = [
        'waiting' => ['রাতে লেখা হবে', 'warning'],
        'done' => ['লেখা হয়েছে', 'success'],
        'failed' => ['লেখা যায়নি', 'danger'],
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(FormLead::class, 'form_lead_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Phone recorder apps put the number and time in the file name, e.g.
     * "Call recording 01712345678_20261215_143012.m4a" or "+8801712345678 2026-12-15 14-30-12.mp3".
     *
     * @return array{phone: ?string, at: ?Carbon}
     */
    public static function guessFromName(string $name): array
    {
        $phone = null;
        if (preg_match('/(?:\+?88)?(01[3-9]\d{8})/', str_replace([' ', '-'], '', $name), $m)) {
            $phone = PhoneNumber::normalize($m[1]);
        }
        $at = null;
        if (preg_match('/(20\d\d)[-_.]?(\d\d)[-_.]?(\d\d)[ _T-]?(\d\d)[-_.:]?(\d\d)(?:[-_.:]?(\d\d))?/', $name, $d)) {
            try {
                $at = Carbon::create((int) $d[1], (int) $d[2], (int) $d[3], (int) $d[4], (int) $d[5], (int) ($d[6] ?? 0), 'Asia/Dhaka')->utc(); // stored as UTC
            } catch (\Throwable) {
                $at = null;
            }
        }

        return ['phone' => $phone, 'at' => $at];
    }
}
