<?php

namespace Tests\Feature;

use App\Filament\Pages\PhoneContactsPage;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Kitchen;
use App\Models\ShahidarApplication;
use App\Models\User;
use App\Services\Contacts\DawatContacts;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** F147 (owner, 4 Dec): calls from Dawat people show who they are, via CardDAV contacts. */
class PhoneContactsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['phone' => '01300000009', 'name' => 'মালিক']);
        $this->admin->forceFill(['contacts_token' => hash('sha256', 'secret-pass')])->save();
    }

    private function dav(string $method, string $uri, string $body = '', array $headers = [], string $password = 'secret-pass')
    {
        return $this->call($method, $uri, [], [], [], array_merge([
            'PHP_AUTH_USER' => '01300000009',
            'PHP_AUTH_PW' => $password,
            'CONTENT_TYPE' => 'application/xml',
        ], $headers), $body);
    }

    public function test_everyone_gets_a_name_role_and_area(): void
    {
        $area = Area::factory()->create(['name' => 'উত্তর বাড্ডা']);
        $cook = User::factory()->cook()->create(['name' => 'রহিমা', 'phone' => '01711111111']);
        Kitchen::factory()->for($cook)->create(['area_id' => $area->id]);
        $buyer = User::factory()->create(['name' => 'করিম', 'phone' => '01822222222']);
        Customer::factory()->for($buyer)->create(['area_id' => $area->id]);
        $am = User::factory()->create(['name' => 'মহসিন', 'phone' => '01633333333']);
        $am->assignRole(Roles::SHAHIDAR);
        $am->shahidarAreas()->attach($area);

        $names = collect(app(DawatContacts::class)->all())->pluck('name', 'phone');

        $this->assertSame('দাওয়াত গৃহিণী · রহিমা · উত্তর বাড্ডা', $names['01711111111']);
        $this->assertSame('দাওয়াত গ্রাহক · করিম · উত্তর বাড্ডা', $names['01822222222']);
        $this->assertSame('দাওয়াত এলাকা ম্যানেজার · মহসিন · উত্তর বাড্ডা', $names['01633333333']);
        $this->assertSame('দাওয়াত অ্যাডমিন · মালিক', $names['01300000009']);
    }

    public function test_the_phone_must_sign_in_with_the_contacts_password(): void
    {
        $this->dav('PROPFIND', '/dav/', password: 'wrong')->assertStatus(401);

        $cook = User::factory()->cook()->create(['phone' => '01744444444']);
        $cook->forceFill(['contacts_token' => hash('sha256', 'x')])->save();
        $this->call('PROPFIND', '/dav/', [], [], [], ['PHP_AUTH_USER' => '01744444444', 'PHP_AUTH_PW' => 'x'])->assertStatus(401);
    }

    public function test_the_address_book_lists_and_serves_vcards_read_only(): void
    {
        $cook = User::factory()->cook()->create(['name' => 'রহিমা', 'phone' => '01711111111']);
        Kitchen::factory()->for($cook)->create();

        $this->dav('PROPFIND', '/dav/addressbooks/01300000009/', headers: ['HTTP_DEPTH' => '1'])
            ->assertStatus(207)->assertSee('dawat', false);

        $list = $this->dav('PROPFIND', '/dav/addressbooks/01300000009/dawat/', headers: ['HTTP_DEPTH' => '1']);
        $list->assertStatus(207)->assertSee('user-'.$cook->id.'.vcf', false);

        $card = $this->dav('GET', '/dav/addressbooks/01300000009/dawat/user-'.$cook->id.'.vcf');
        $card->assertOk();
        $this->assertStringContainsString('TEL;TYPE=CELL:+8801711111111', $card->getContent());
        $this->assertStringContainsString('FN:দাওয়াত গৃহিণী · রহিমা', $card->getContent());

        $this->dav('PUT', '/dav/addressbooks/01300000009/dawat/new.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:x\r\nEND:VCARD\r\n", ['CONTENT_TYPE' => 'text/vcard'])
            ->assertStatus(403);
    }

    public function test_davx5_can_discover_the_book_and_fetch_cards_in_one_report(): void
    {
        $cook = User::factory()->cook()->create(['name' => 'রহিমা', 'phone' => '01711111111']);
        Kitchen::factory()->for($cook)->create();

        $this->dav('PROPFIND', '/dav/', '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>', ['HTTP_DEPTH' => '0'])
            ->assertStatus(207)->assertSee('/dav/principals/01300000009/', false);

        $this->dav('PROPFIND', '/dav/principals/01300000009/', '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav"><d:prop><card:addressbook-home-set/></d:prop></d:propfind>', ['HTTP_DEPTH' => '0'])
            ->assertStatus(207)->assertSee('/dav/addressbooks/01300000009/', false);

        $uri = '/dav/addressbooks/01300000009/dawat/user-'.$cook->id.'.vcf';
        $this->dav('REPORT', '/dav/addressbooks/01300000009/dawat/', '<?xml version="1.0"?><card:addressbook-multiget xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav"><d:prop><d:getetag/><card:address-data/></d:prop><d:href>'.$uri.'</d:href></card:addressbook-multiget>', ['HTTP_DEPTH' => '1'])
            ->assertStatus(207)->assertSee('+8801711111111', false);

        $this->get('/.well-known/carddav')->assertRedirect('/dav/');
    }

    public function test_applicants_without_an_account_are_included_and_nothing_shows_a_location(): void
    {
        $a = new ShahidarApplication;
        $a->forceFill(['name' => 'জামাল', 'phone' => '01655555555', 'gender' => 'male', 'lives_in' => 'বাড্ডা', 'job' => 'student',
            'vehicle' => 'cycle', 'has_smartphone' => true, 'has_nid' => true, 'hours' => 'part', 'slots' => [], 'days_per_week' => 5])->save();

        $all = app(DawatContacts::class)->all();
        $this->assertSame('দাওয়াত এলাকা ম্যানেজার আবেদন · জামাল', collect($all)->firstWhere('phone', '01655555555')['name']);
        foreach ($all as $c) {
            $this->assertStringNotContainsString('maps', app(DawatContacts::class)->vcard($c));
        }
    }

    public function test_a_team_member_makes_a_password_on_the_admin_page(): void
    {
        $this->actingAs($this->admin);

        $page = Livewire::test(PhoneContactsPage::class)->callAction('makePassword');
        $plain = $page->get('newPassword');

        $this->assertNotEmpty($plain);
        $this->assertSame(hash('sha256', $plain), $this->admin->fresh()->contacts_token);
    }
}
