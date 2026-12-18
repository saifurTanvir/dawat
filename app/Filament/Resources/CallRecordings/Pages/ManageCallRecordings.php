<?php

namespace App\Filament\Resources\CallRecordings\Pages;

use App\Filament\Resources\CallRecordings\CallRecordingResource;
use App\Models\CallRecording;
use App\Services\Calls\CallsNight;
use App\Services\Calls\DriveRecordings;
use App\Services\Calls\Transcriber;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

class ManageCallRecordings extends ManageRecords
{
    protected static string $resource = CallRecordingResource::class;

    public function getSubheading(): ?string
    {
        $wait = CallRecording::where('status', 'waiting')->count();

        $d = DriveRecordings::status();
        $drive = DriveRecordings::configured()
            ? ' গুগল ড্রাইভ থেকে প্রতি রাতে নিজে আসে'.($d['last_at'] ? ' (শেষ: '.Carbon::parse($d['last_at'])->diffForHumans().(isset($d['new']) ? ', নতুন '.$d['new'].'টা' : '').')' : '').'।'.($d['error'] ? ' ⚠️ ড্রাইভ: '.$d['error'] : '')
                .($d['text_error'] ? ' ⚠️ লেখার ফাইল: '.$d['text_error'] : ($d['text_at'] ? ' লেখা Drive-এর '.DriveRecordings::TRANSCRIPTS_FILE.'-এ গেছে '.Carbon::parse($d['text_at'])->diffForHumans().'।' : ''))
            : ' গুগল ড্রাইভ এখনো যুক্ত হয়নি — ততদিন হাতে তুলুন।';

        if (! CallsNight::on()) {
            return 'কাস্টমারের সাথে কলের রেকর্ডিং। ⏸️ রাতের কাজ (ড্রাইভ থেকে আনা, লেখায় বদলানো) এখন বন্ধ — কল হাতে শুনে দেখুন। আগের লেখা আর অডিও এখানে থাকছে।';
        }

        return 'কাস্টমারের সাথে কলের রেকর্ডিং। রাত ১২টা থেকে সকাল ৭টা সার্ভার নিজে এগুলো লেখায় বদলায় (বিনা খরচে) — সকালে পড়া যায়।'.$drive
            .($wait ? " অপেক্ষায়: $wait টা।" : '')
            .(Transcriber::ready() ? '' : ' ⚠️ স্পিচ মডেল এখনো সার্ভারে বসানো হয়নি।');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('night')->label(fn () => CallsNight::on() ? 'রাতের কাজ বন্ধ করুন' : 'রাতের কাজ চালু করুন')
                ->icon(fn () => CallsNight::on() ? Heroicon::OutlinedPauseCircle : Heroicon::OutlinedPlay)->color('gray')
                ->visible(fn () => auth()->user()?->isAdmin())
                ->requiresConfirmation()
                ->modalDescription(fn () => CallsNight::on()
                    ? 'রাতে ড্রাইভ থেকে রেকর্ডিং আনা আর লেখায় বদলানো বন্ধ হবে। আগের সব থাকবে।'
                    : 'রাত ১২টা থেকে ৭টা সার্ভার আবার ড্রাইভ থেকে রেকর্ডিং এনে লেখায় বদলাবে। সকালের CX রিপোর্ট আলাদা — সেটা Claude-কে বলে চালু করুন।')
                ->action(fn () => CallsNight::set(! CallsNight::on())),
            Action::make('driveNow')->label('ড্রাইভ থেকে এখনই আনুন')->icon(Heroicon::OutlinedCloudArrowDown)
                ->visible(fn () => DriveRecordings::configured())
                ->action(function (DriveRecordings $drive) {
                    $r = $drive->pull();
                    $r['ok']
                        ? Notification::make()->title('নতুন রেকর্ডিং: '.$r['new'])->success()->send()
                        : Notification::make()->title('আনা যায়নি')->body($r['error'])->danger()->send();
                }),
            // F205: the transcripts file is rewritten each night anyway; this sends it now.
            Action::make('textNow')->label('লেখা Drive-এ পাঠান')->icon(Heroicon::OutlinedDocumentText)->color('gray')
                ->visible(fn () => DriveRecordings::configured())
                ->action(function (DriveRecordings $drive) {
                    $r = $drive->pushTranscripts();
                    $r['ok']
                        ? Notification::make()->title('Drive-এর '.DriveRecordings::TRANSCRIPTS_FILE.'-এ '.$r['calls'].'টা কলের লেখা গেছে')->success()->send()
                        : Notification::make()->title('পাঠানো যায়নি')->body($r['error'])->danger()->send();
                }),
            Action::make('drive')->label(fn () => DriveRecordings::configured() ? 'ড্রাইভের চাবি বদলান' : 'গুগল ড্রাইভ যুক্ত করুন')
                ->icon(Heroicon::OutlinedLink)->color('gray')
                ->visible(fn () => auth()->user()?->isAdmin())
                ->modalDescription(fn () => 'Google Cloud-এ একটা সার্ভিস অ্যাকাউন্ট খুলে তার JSON চাবি এখানে দিন, আর কল রেকর্ডিংয়ের ফোল্ডারটা ওই অ্যাকাউন্টের ইমেইলের সাথে "Viewer" হিসেবে শেয়ার করুন। চাবি লুকিয়ে (এনক্রিপ্ট করে) রাখা হয়; সার্ভার শুধু পড়তে পারে।'
                    .(DriveRecordings::status()['email'] ? ' এখনকার ইমেইল: '.DriveRecordings::status()['email'] : ''))
                ->schema([
                    TextInput::make('folder')->label('ফোল্ডারের লিংক বা আইডি')->required()
                        ->default(fn () => DriveRecordings::status()['folder'] ?? 'https://drive.google.com/drive/folders/1d4-24EYL5bKB-2Oh9IeGiJ7yaXED9aJ-'),
                    Textarea::make('key')->label('সার্ভিস অ্যাকাউন্টের JSON চাবি')->rows(6)->required(),
                ])
                ->action(function (array $data) {
                    $err = DriveRecordings::save($data['key'], $data['folder']);
                    $err
                        ? Notification::make()->title('বসানো যায়নি')->body($err)->danger()->send()
                        : Notification::make()->title('ড্রাইভ যুক্ত হলো')->body('এখন "ড্রাইভ থেকে এখনই আনুন" চেপে দেখুন।')->success()->send();
                }),
            Action::make('upload')->label('রেকর্ডিং তুলুন')->icon(Heroicon::OutlinedArrowUpTray)
                ->schema([
                    FileUpload::make('files')->label('কলের অডিও (একসাথে অনেকগুলো দেওয়া যায়)')
                        ->multiple()->maxFiles(50)->required()
                        ->disk('local')->directory('calls')->visibility('private')
                        ->storeFileNamesIn('names')
                        ->maxSize(60 * 1024)
                        ->acceptedFileTypes(['audio/*', 'video/mp4', 'application/octet-stream']),
                ])
                ->action(function (array $data) {
                    $n = 0;
                    foreach ((array) $data['files'] as $path) {
                        $name = (string) ($data['names'][$path] ?? basename($path));
                        $g = CallRecording::guessFromName($name);
                        CallRecording::create([
                            'path' => $path, 'original_name' => mb_substr($name, 0, 191),
                            'phone' => $g['phone'], 'called_at' => $g['at'], 'uploaded_by' => auth()->id(),
                        ]);
                        $n++;
                    }
                    Notification::make()->title("$n টা রেকর্ডিং তোলা হলো")->body('রাতে লেখা হবে।')->success()->send();
                }),
        ];
    }
}
