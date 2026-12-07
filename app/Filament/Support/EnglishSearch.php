<?php

namespace App\Filament\Support;

use App\Support\BanglaSearch;
use Filament\Forms\Components\Select;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * F152: every admin search box and dropdown also finds Bangla names typed in English
 * letters ("badda" → "বাড্ডা"). Wired up in AdminPanelProvider::boot().
 */
class EnglishSearch
{
    /** Columns holding a name or title, searched by sound as well as by text. */
    public const NAME_COLUMNS = ['name', 'display_name', 'title', 'topic', 'label'];

    /**
     * Search results for a dropdown: its options (or its relationship's records) whose
     * label matches what was typed, in Bangla or in English letters.
     *
     * @return array<int|string, mixed>
     */
    public static function selectResults(Select $component, ?string $search): array
    {
        $options = $component->hasRelationship() ? self::relationshipOptions($component) : $component->getOptions();

        return BanglaSearch::filterOptions($options, $search, $component->getOptionsLimit());
    }

    /**
     * Every record the relationship dropdown could offer, labelled the way it labels them.
     *
     * @return array<int|string, string>
     */
    private static function relationshipOptions(Select $select): array
    {
        $relationship = Relation::noConstraints(fn () => $select->getRelationship());
        $query = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        $modify = (fn () => $this->modifyRelationshipQueryUsing)->call($select);
        if ($modify) {
            $query = $select->evaluate($modify, ['query' => $query, 'search' => null]) ?? $query;
        }

        $title = $select->getRelationshipTitleAttribute();
        if (empty($query->getQuery()->orders) && $title && ! $select->hasOptionLabelFromRecordUsingCallback()) {
            $query->orderBy($title);
        }

        $key = Str::afterLast($select->getQualifiedRelatedKeyNameForRelationship($relationship), '.');

        return $query->get()
            ->mapWithKeys(fn (Model $record) => [
                $record->{$key} => $select->hasOptionLabelFromRecordUsingCallback()
                    ? $select->getOptionLabelFromRecord($record)
                    : (string) $record->{$title},
            ])
            ->all();
    }

    /**
     * Filament's own table search (every searchable column, word by word), plus "sounds
     * like" on the name and title columns.
     */
    public static function searchTable(Builder $query, string $search, Table $table): void
    {
        $words = $table->shouldSplitSearchTerms()
            ? array_filter(
                str_getcsv(preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $search), separator: ' ', escape: '\\'),
                fn ($word): bool => filled($word),
            )
            : [$search];

        foreach ($words as $word) {
            $query->where(function (Builder $query) use ($table, $word): void {
                $isFirst = true;

                foreach ($table->getColumns() as $column) {
                    if ($column->isHidden() || ! $column->isGloballySearchable()) {
                        continue;
                    }

                    $column->applySearchConstraint($query, $word, $isFirst);

                    foreach (self::soundColumns($column, $query->getModel()) as $path) {
                        BanglaSearch::whereSoundsLike($query, $path, $word, $isFirst);
                    }
                }

                $table->applyExtraSearchConstraints($query, $word, $isFirst);
            });
        }
    }

    /**
     * The name/title columns a table column searches, as paths from the table's model.
     *
     * @return list<string>
     */
    private static function soundColumns(Column $column, Model $model): array
    {
        // A column with its own search query decides for itself.
        if ((fn () => $this->searchQuery)->call($column)) {
            return [];
        }

        $prefix = $column->hasRelationship($model) ? $column->getRelationshipName($model).'.' : '';

        return collect($column->getSearchColumns($model))
            ->filter(fn (string $name) => in_array(Str::afterLast($name, '.'), self::NAME_COLUMNS, true))
            ->map(fn (string $name) => $prefix.$name)
            ->values()
            ->all();
    }
}
