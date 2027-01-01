<?php

namespace App\Filament\Resources\FormLeads;

use App\Enums\CustomerStatus;
use App\Filament\Concerns\InAdminMenu;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\FormLeads\Pages\ManageFormLeads;
use App\Filament\Support\DeclineFields;
use App\Filament\Support\FeatureGate;
use App\Models\Area;
use App\Models\Customer;
use App\Models\FormLead;
use App\Models\Order;
use App\Models\User;
use App\Services\Regular\Declines;
use App\Support\AdminFeatures;
use App\Support\PhoneNumber;
use App\Support\WhatsApp;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * F195 (owner, 15 Dec): people who left their number on a Meta lead-form ad.
 * Customer Experience calls each one, sets what happened and a follow-up date.
 */
class FormLeadResource extends Resource
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected static ?string $model = FormLead::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'গ্রাহক সেবা';

    protected static ?string $navigationLabel = 'অ্যাডের লিড';

    protected static ?string $modelLabel = 'লিড';

    protected static ?string $pluralModelLabel = 'অ্যাডের লিড';

    protected static ?string $slug = 'ad-leads';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $new = FormLead::where('status', 'new')->where('is_test', false)->count();

        return $new ? Order::banglaDigits((string) $new) : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('handler'))
            ->defaultSort('lead_at', 'desc')
            ->poll('30s')
            ->columns([
                TextColumn::make('name')->label('নাম')->weight('semibold')->placeholder('—')
                    ->description(fn (FormLead $l) => $l->phone)->searchable(['name', 'phone', 'office']),
                TextColumn::make('area')->label('এলাকা · অফিস')->placeholder('—')->wrap()
                    ->badge(fn (FormLead $l) => $l->outside)->color(fn (FormLead $l) => $l->outside ? 'warning' : null)
                    ->tooltip(fn (FormLead $l) => $l->outside ? 'আমাদের এলাকার বাইরে — তবু ফোন করুন' : null)
                    ->description(fn (FormLead $l) => collect([$l->office, $l->people ? (preg_match('/জন|আমি/u', $l->people) ? $l->people : $l->people.' জন') : null, $l->start_when])->filter()->implode(' · ') ?: null),
                TextColumn::make('status')->label('অবস্থা')->badge()
                    ->formatStateUsing(fn (string $state) => FormLead::STATUSES[$state][0] ?? $state)
                    ->color(fn (string $state) => FormLead::STATUSES[$state][1] ?? 'gray')
                    ->description(fn (FormLead $l) => collect([$l->handler?->name, $l->note])->filter()->implode(' — ') ?: null),
                TextColumn::make('follow_up_on')->label('ফলো-আপ')->date('j M')->placeholder('—')->sortable()
                    ->color(fn (FormLead $l) => $l->follow_up_on?->lte(today()) ? 'danger' : null),
                TextColumn::make('ad_name')->label('অ্যাড')->placeholder('—')->wrap()->toggleable()
                    ->description(fn (FormLead $l) => $l->is_test ? 'টেস্ট লিড' : $l->form_name),
                TextColumn::make('lead_at')->label('এসেছে')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('অবস্থা')->multiple()
                    ->options(collect(FormLead::STATUSES)->map(fn ($s) => $s[0])->all())
                    ->default(FormLead::openStatuses()),
                TernaryFilter::make('follow_due')->label('আজকের ফলো-আপ')
                    ->queries(
                        true: fn (Builder $q) => $q->whereDate('follow_up_on', '<=', today()),
                        false: fn (Builder $q) => $q,
                    ),
                // F203 (owner, 17 Dec): leads who are customers now leave the list; on when the page opens.
                TernaryFilter::make('became_customer')->label('গ্রাহক হয়ে গেছেন')
                    ->placeholder('সবাই')->trueLabel('শুধু তাঁরা')->falseLabel('তাঁদের লুকান')->default(false)
                    ->queries(
                        true: fn (Builder $q) => $q->becameCustomer(),
                        false: fn (Builder $q) => $q->whereNot(fn (Builder $w) => $w->becameCustomer()),
                    ),
                TernaryFilter::make('is_test')->label('টেস্ট লিড')->default(false),
                // Owner (30 Dec): the New Year campaign is on — the list opens on the new campaign's leads only;
                // older campaigns (and website forms) are a pick away in this filter.
                // Owner (30 Dec, after seeing it): nothing from the old campaigns by default — while the New Year
                // campaign has no leads yet, the list is empty.
                SelectFilter::make('campaign_name')->label('ক্যাম্পেইন')->multiple()
                    ->options(fn () => [self::NEW_CAMPAIGN => 'নিউ ইয়ারের ক্যাম্পেইন ('.Order::banglaDigits((string) self::newLeadCount()).')'] + self::campaignOptions())
                    ->default([self::NEW_CAMPAIGN])
                    ->query(function (Builder $query, array $data) {
                        $picked = array_values(array_filter((array) ($data['values'] ?? [])));
                        if (! $picked) {
                            return $query;
                        }
                        $names = array_values(array_diff($picked, [self::NEW_CAMPAIGN]));
                        if (in_array(self::NEW_CAMPAIGN, $picked, true)) {
                            $names = [...$names, ...self::newCampaigns()];
                        }

                        return $names ? $query->whereIn('campaign_name', array_unique($names)) : $query->whereRaw('1 = 0');
                    }),
            ])
            ->recordActions([
                Action::make('call')->label('ফোন')->icon(Heroicon::OutlinedPhone)->color('success')
                    ->visible(fn (FormLead $l) => filled($l->phone))
                    ->url(fn (FormLead $l) => 'tel:'.$l->phone),
                Action::make('update')->label('কী হলো')->icon(Heroicon::OutlinedPencilSquare)->color('primary')
                    ->fillForm(fn (FormLead $l) => ['status' => $l->status === 'new' ? 'called' : $l->status, 'follow_up_on' => $l->follow_up_on, 'note' => $l->note])
                    ->schema(fn (FormLead $l) => [
                        Select::make('status')->label('অবস্থা')->required()->live()
                            ->options(collect(FormLead::STATUSES)->except('new')->map(fn ($s) => $s[0])->all())
                            ->afterStateUpdated(fn ($state, Set $set) => in_array($state, self::NO, true)
                                ? [$set('decline_reason', $state === 'outside' ? 'outside' : null), $set('when', Declines::defaultWhen($state === 'outside' ? 'outside' : null))] : null),
                        DatePicker::make('follow_up_on')->label('আবার কবে ফোন')->native(false)->displayFormat('j M Y')
                            ->hidden(fn (Get $get) => in_array($get('status'), self::NO, true)),
                        Textarea::make('note')->label('কী কথা হলো')->maxLength(500)->rows(3)
                            ->placeholder('যেমন: রবিবার থেকে চান, অফিসের আরও ৩ জন আগ্রহী; মাছ খান না'),
                        // Owner (21 Dec): a no leaves the leads for the customers' "খাবার নেবেন না" list.
                        Section::make('খাবার নেবেন না')->description('লিডটা এই তালিকা থেকে সরে গ্রাহকদের "খাবার নেবেন না" ট্যাবে যাবে; আবার যোগাযোগের দিন এলে "আজকের ফলো-আপ"-এ নাম আসবে।')
                            ->visible(fn (Get $get) => in_array($get('status'), self::NO, true) && filled($l->phone) && ! $l->is_test)
                            ->schema([
                                ...DeclineFields::make(),
                                Select::make('area_id')->label('এলাকা')->options(fn () => Area::active()->orderBy('name')->pluck('name', 'id'))->searchable()
                                    ->default($l->guessAreaId())->required(fn (Get $get) => in_array($get('status'), self::NO, true)),
                            ]),
                    ])
                    ->modalSubmitActionLabel('রাখুন')
                    ->action(function (FormLead $record, array $data) {
                        if (in_array($data['status'], self::NO, true) && filled($record->phone) && ! $record->is_test) {
                            $customer = app(Declines::class)->fromLead($record, $data['decline_reason'] ?? ($data['status'] === 'outside' ? 'outside' : 'other'),
                                $data['decline_note'] ?? $data['note'] ?? null, DeclineFields::followUpOn($data), auth()->user(), (int) $data['area_id']);
                            $record->forceFill(['note' => $data['note'] ?? $record->note])->save();
                            Notification::make()->title($customer?->status === CustomerStatus::Stopped ? 'রাখা হলো — "খাবার নেবেন না" তালিকায় গেছেন' : 'রাখা হলো — ইনি আগে থেকেই গ্রাহক')->success()->send();

                            return;
                        }
                        $record->forceFill([
                            'status' => $data['status'],
                            'follow_up_on' => $data['follow_up_on'] ?? null,
                            'note' => $data['note'] ?? null,
                            'handled_by' => auth()->id(),
                            'called_at' => $record->called_at ?? now(),
                        ])->save();
                        Notification::make()->title('রাখা হলো')->success()->send();
                    }),
                self::makeCustomerAction(),
                ActionGroup::make([
                    Action::make('openCustomer')->label('গ্রাহক দেখুন')->icon(Heroicon::OutlinedUser)
                        ->visible(fn (FormLead $l) => $l->user?->customer && AdminFeatures::allows(CustomerResource::class, auth()->user()))
                        ->url(fn (FormLead $l) => CustomerResource::getUrl('view', ['record' => $l->user->customer])),
                    Action::make('whatsapp')->label('WhatsApp')->icon(Heroicon::OutlinedChatBubbleLeftRight)
                        ->visible(fn (FormLead $l) => filled($l->phone))
                        ->url(fn (FormLead $l) => WhatsApp::url($l->phone), shouldOpenInNewTab: WhatsApp::newTab()),
                    Action::make('answers')->label('ফর্মের সব উত্তর')->icon(Heroicon::OutlinedDocumentText)
                        ->modalSubmitAction(false)->modalCancelActionLabel('বন্ধ')
                        ->modalContent(fn (FormLead $l) => new HtmlString('<dl style="display:grid;gap:.6rem">'.collect($l->answers ?? [])
                            ->map(fn ($v, $q) => '<div><dt style="font-size:.8rem;opacity:.7">'.e($q).'</dt><dd style="font-weight:600">'.e($v).'</dd></div>')
                            ->implode('').'</dl>')),
                ]),
            ]);
    }

    /** Statuses that mean no (owner, 21 Dec). */
    private const NO = ['not_interested', 'outside'];

    /**
     * F198 (owner, 15 Dec): a lead who agreed becomes a customer in one go — the customer form opens
     * with what the lead already gave (name, phone, area, office, start, how many, notes); only the
     * address, meals and days are left. The lead is then marked "গ্রাহক হয়েছেন" and linked.
     */
    public static function makeCustomerAction(): Action
    {
        return Action::make('makeCustomer')
            ->label('গ্রাহক বানান')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('success')
            ->visible(fn (FormLead $l) => filled(PhoneNumber::normalize($l->phone)) && ! $l->is_test)
            ->hidden(fn (FormLead $l) => $l->status === 'customer' && $l->user?->customer)
            ->modalHeading(fn (FormLead $l) => ($l->name ?: 'লিড').' — নতুন গ্রাহক')
            ->modalDescription('লিডের তথ্য বসানো আছে। ঠিকানা, বেলা আর দিন দেখে "রাখুন" চাপুন।')
            ->fillForm(fn (FormLead $l) => [
                'phone' => PhoneNumber::normalize($l->phone),
                'name' => mb_substr((string) ($l->name ?: ''), 0, 60),
                'area_id' => $l->guessAreaId(),
                'company_id' => $l->guessCompanyId(),
                'note' => $l->customerNote(),
                'plates' => 1,
                'weekdays' => Customer::ALL_WEEKDAYS,
                'billing' => 'each',
                'welcome_sms' => true,
            ])
            ->schema(fn () => CustomerResource::createFields())
            ->modalSubmitActionLabel('রাখুন')
            ->before(function (FormLead $record, Action $action) {
                $existing = User::where('phone', PhoneNumber::normalize($record->phone))->first()?->customer;
                if ($existing && $existing->status !== CustomerStatus::Stopped) {
                    self::markCustomer($record, $existing);
                    Notification::make()->title('এই নম্বরে আগেই গ্রাহক আছেন')
                        ->body('লিডটা তাঁর সাথে জুড়ে "গ্রাহক হয়েছেন" করা হলো।')
                        ->actions(self::openLink($existing))
                        ->warning()->persistent()->send();
                    $action->cancel();
                }
            })
            ->action(function (FormLead $record, array $data) {
                $customer = CustomerResource::createCustomer($data, source: 'ad_lead');
                self::markCustomer($record, $customer);
                Notification::make()->title('গ্রাহক তৈরি হলো')
                    ->body(($data['welcome_sms'] ?? false) && config('dawat.sms_extra') ? 'স্বাগতম SMS যাচ্ছে।' : null)
                    ->actions(self::openLink($customer))
                    ->success()->send();
            });
    }

    /** Only for people who may open customers. */
    private static function openLink(Customer $customer): array
    {
        return AdminFeatures::allows(CustomerResource::class, auth()->user())
            ? [Action::make('open')->label('গ্রাহক দেখুন')->url(CustomerResource::getUrl('view', ['record' => $customer]))]
            : [];
    }

    private static function markCustomer(FormLead $lead, Customer $customer): void
    {
        $lead->forceFill([
            'status' => 'customer',
            'user_id' => $customer->user_id,
            'handled_by' => auth()->id(),
            'called_at' => $lead->called_at ?? now(),
        ])->save();
    }

    public static function getPages(): array
    {
        return ['index' => ManageFormLeads::route('/')];
    }

    /** @return array<string, string> every campaign a lead came from, newest first */
    public static function campaignOptions(): array
    {
        return FormLead::query()->whereNotNull('campaign_name')->where('campaign_name', '!=', '')
            ->selectRaw('campaign_name, MIN(lead_at) AS since, COUNT(*) AS n')->groupBy('campaign_name')->orderByDesc('since')->get()
            ->mapWithKeys(fn ($r) => [$r->campaign_name => $r->campaign_name.' ('.Order::banglaDigits((string) $r->n).')'])->all();
    }

    /** The filter's choice for "the New Year campaign", whatever Meta names it. */
    public const NEW_CAMPAIGN = '__new_year__';

    /** Owner (30 Dec): the New Year campaign goes out from this day; a campaign whose first lead came since then is new. */
    public const NEW_CAMPAIGN_SINCE = '2026-12-30 00:00:00';

    /**
     * The New Year campaign(s): named so (New Year / নিউ ইয়ার / নববর্ষ / 2027), or first seen since NEW_CAMPAIGN_SINCE.
     * Website forms and the older campaigns are never in it.
     *
     * @return list<string>
     */
    public static function newCampaigns(): array
    {
        $since = Carbon::parse(self::NEW_CAMPAIGN_SINCE, 'Asia/Dhaka');

        return FormLead::query()->whereNotNull('campaign_name')->where('campaign_name', '!=', '')->where('meta_lead_id', 'not like', 'web-%')
            ->selectRaw('campaign_name, MIN(lead_at) AS since')->groupBy('campaign_name')->get()
            ->filter(fn ($r) => preg_match('/new\s*year|newyear|নিউ\s*ইয়ার|নববর্ষ|2027|২০২৭/iu', $r->campaign_name) || Carbon::parse($r->since)->gte($since))
            ->pluck('campaign_name')->values()->all();
    }

    private static function newLeadCount(): int
    {
        $names = self::newCampaigns();

        return $names ? FormLead::whereIn('campaign_name', $names)->count() : 0;
    }
}
