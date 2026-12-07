<?php

namespace App\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * F156 (owner, 7 Dec): "কপি করে নতুন" on every list where things are added — offices,
 * areas, price guide, bot facts, tags, QR codes, staff, roles, call list. The add-form
 * opens filled from this row; change what differs and submit, and a new one is created
 * the way the list's own "add" creates it (same ->mutateDataUsing() / ->using()). The
 * original is never touched.
 *
 * Give it the resource's form with ->schema(fn (Schema $s) => XResource::form($s)).
 * Fields that hydrate themselves from the record (afterStateHydrated) read the original,
 * which is what a copy wants. ->blank([...]) empties fields that must be new (a slug, an
 * e-mail); ->fillUsing() turns the record into form data when the form edits it
 * differently (a POINT as two numbers, paisa as taka).
 */
class CloneAction extends Action
{
    use CanCustomizeProcess;

    protected ?Closure $fillUsing = null;

    /** @var list<string> */
    protected array $blank = [];

    public static function getDefaultName(): ?string
    {
        return 'clone';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('কপি করে নতুন')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->modalHeading('কপি করে নতুন')
            ->modalDescription('সব তথ্য এটা থেকে নেওয়া হয়েছে। যা আলাদা শুধু সেটা বদলে জমা দিন — নতুন একটা যোগ হবে, এটা যেমন আছে তেমনই থাকবে।')
            ->modalSubmitActionLabel('নতুন হিসেবে যোগ করুন')
            ->extraModalWindowAttributes(['data-voice-form' => 'bn-BD'])
            ->fillForm(function (Model $record): array {
                // Objects (a POINT, …) can't sit in a form; fields that need them use fillUsing().
                $data = array_filter($record->attributesToArray(), fn ($value) => ! is_object($value));
                if ($this->fillUsing) {
                    $data = $this->evaluate($this->fillUsing, ['data' => $data, 'record' => $record]);
                }
                foreach ($this->blank as $field) {
                    $data[$field] = null;
                }

                return $data;
            })
            ->action(function (Schema $schema): void {
                $model = $this->getModel();

                try {
                    $copy = $this->process(function (array $data) use ($model): Model {
                        $copy = new $model;
                        $copy->fill($data);
                        $copy->save();

                        return $copy;
                    });
                } catch (UniqueConstraintViolationException) {
                    Notification::make()->title('এই নাম বা কোড আগেই আছে — নতুনটার জন্য আলাদা দিন।')->danger()->send();
                    $this->halt();
                }

                $schema->model($copy)->saveRelationships();

                Notification::make()->title('নতুন একটা যোগ হয়েছে')->success()->send();
            });
    }

    /** The add-form, not the edit-form: fields that only show or save on "create" do here too. */
    public function getSchema(Schema $schema): ?Schema
    {
        return parent::getSchema($schema)?->operation('create');
    }

    /** Turn the original into form data: fn (array $data, Model $record): array */
    public function fillUsing(?Closure $callback): static
    {
        $this->fillUsing = $callback;

        return $this;
    }

    /** Fields left empty in the copy because they must be new. */
    public function blank(array $fields): static
    {
        $this->blank = $fields;

        return $this;
    }
}
