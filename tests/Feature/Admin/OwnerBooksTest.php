<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\OwnerBooksPage;
use App\Models\ActivityLog;
use App\Models\OwnerBookEntry;
use App\Models\User;
use App\Support\OwnerBooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F267 (owner, 2 Jan 2027): the owner's own income-expense book — only his account opens it. */
class OwnerBooksTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        config(['dawat.owner_books_email' => 'owner@example.com']);
        $owner = User::factory()->admin()->create(['email' => 'owner@example.com']);
        OwnerBooks::pin();

        return $owner;
    }

    public function test_only_the_owner_opens_the_book_not_other_admins(): void
    {
        $owner = $this->owner();
        $admin = User::factory()->admin()->create(['email' => 'admin@example.com']);

        // The menu is built once per request; another admin first, in his own request.
        $this->actingAs($admin)->get('/admin/taka/cash-box')->assertOk()->assertDontSee('মালিকের হিসাব খাতা');
        $this->actingAs($admin)->get('/admin/taka/owner-books')->assertForbidden();
        $this->flushSession(); // the owner, in his own browser
        $this->actingAs($owner)->get('/admin/taka/owner-books')->assertOk()->assertSee('মালিকের হিসাব খাতা');
        $this->assertFalse(OwnerBooks::allows($admin));
    }

    public function test_taking_the_owners_email_later_does_not_open_it(): void
    {
        $owner = $this->owner();
        $owner->forceFill(['email' => 'new@example.com'])->save();
        $other = User::factory()->admin()->create(['email' => 'owner@example.com']);

        $this->assertFalse(OwnerBooks::allows($other));
        $this->assertFalse(OwnerBooks::allows($owner->fresh())); // his email must still match too
    }

    public function test_rows_pasted_from_the_sheet_go_in_once_and_stay_out_of_the_activity_log(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $rows = "তারিখ\tধরন\tখাত\tবিবরণ\tটাকা (৳)\tনোট\n"
            ."13-Nov-2026\tখরচ\tটেক/হোস্টিং\tডোমেন ও হোস্টিং\t16,000\tআগের খরচ\n"
            ."13-Nov-2026\tআয়\tঅর্ডার\tক্লায়েন্ট ১\t২০\t\n"
            ."2026-12-20\tখরচ\tযন্ত্রপাতি\tমোবাইল ফোন\t8000\n"
            ."কিছু একটা\tভুল\n";

        $r = OwnerBooks::paste($rows);
        $this->assertSame(3, $r['added']);
        $this->assertSame([5], $r['skipped']);
        $this->assertSame(0, OwnerBooks::paste($rows)['added']); // pasting again adds nothing

        $s = OwnerBooks::summary();
        $this->assertSame(2000, $s['income']);
        $this->assertSame(2400000, $s['expense']);
        $this->assertSame(1600000, $s['categories']['টেক/হোস্টিং']);
        $this->assertSame('income', OwnerBookEntry::where('category', 'অর্ডার')->value('type'));
        $this->assertSame(0, ActivityLog::where('subject_type', 'OwnerBookEntry')->count());
    }

    public function test_the_owner_writes_entries_and_a_monthly_budget_on_the_page(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        OwnerBooks::plan('2026-12', 'মার্কেটিং', 1500000);

        Livewire::test(OwnerBooksPage::class)
            ->callAction('expense', ['on' => '2026-12-05', 'category' => 'মার্কেটিং', 'description' => 'ফেসবুক অ্যাড', 'taka' => '1800', 'note' => ''])
            ->assertHasNoActionErrors()
            ->set('plan.0.cells.2026-12', '20000')
            ->call('saveBudget');

        $b = OwnerBooks::budget();
        $this->assertSame(2000000, $b['plan']['মার্কেটিং']['2026-12']);
        $this->assertSame(180000, $b['spent']['মার্কেটিং']['2026-12']);
        $this->assertSame('খরচ', OwnerBookEntry::TYPES[OwnerBookEntry::first()->type]);
    }
}
