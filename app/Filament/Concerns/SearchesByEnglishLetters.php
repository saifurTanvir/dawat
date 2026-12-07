<?php

namespace App\Filament\Concerns;

use App\Filament\Support\EnglishSearch;
use App\Support\BanglaSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * F152: the admin's top search bar also finds this resource's Bangla names typed in
 * English letters.
 */
trait SearchesByEnglishLetters
{
    protected static function applyGlobalSearchAttributeConstraint(Builder $query, string $search, array $searchAttributes, bool &$isFirst): Builder
    {
        parent::applyGlobalSearchAttributeConstraint($query, $search, $searchAttributes, $isFirst);

        foreach ($searchAttributes as $attribute) {
            if (in_array(Str::afterLast($attribute, '.'), EnglishSearch::NAME_COLUMNS, true)) {
                BanglaSearch::whereSoundsLike($query, $attribute, $search, $isFirst);
            }
        }

        return $query;
    }
}
