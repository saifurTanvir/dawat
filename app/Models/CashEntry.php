<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F220: a line the admin writes in Dawat's cash box by hand (see the cash_entries migration). */
class CashEntry extends Model
{
    protected $guarded = ['id'];

    public const KINDS = ['expense' => 'খরচ', 'income' => 'অন্য আয়', 'opening' => 'শুরুর টাকা', 'count' => 'গুনে দেখা'];

    public const EXPENSES = ['ads' => 'বিজ্ঞাপন', 'boxes' => 'বক্স কেনা', 'rent' => 'ভাড়া', 'transport' => 'যাতায়াত', 'other' => 'অন্যান্য'];

    public const METHODS = ['cash' => 'নগদ', 'bkash' => 'বিকাশ'];

    protected function casts(): array
    {
        return [
            'proof' => 'array', /* F222 */ 'on' => 'date', 'amount_paisa' => 'integer'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
