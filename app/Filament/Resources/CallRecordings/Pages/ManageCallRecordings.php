<?php

namespace App\Filament\Resources\CallRecordings\Pages;

use App\Filament\Resources\CallRecordings\CallRecordingResource;
use App\Models\CallRecording;
use App\Services\Calls\Transcriber;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageCallRecordings extends ManageRecords
{
    protected static string $resource = CallRecordingResource::class;

    public function getSubheading(): ?string
    {
        $wait = CallRecording::where('status', 'waiting')->count();

        return 'কাস্টমারের সাথে কলের রেকর্ডিং এখানে তুলুন। রাত ১টা থেকে ৬টার মধ্যে সার্ভার নিজে এগুলো লেখায় বদলায় (বিনা খরচে) — সকালে পড়া যায়।'
            .($wait ? " অপেক্ষায়: $wait টা।" : '')
            .(Transcriber::ready() ? '' : ' ⚠️ স্পিচ মডেল এখনো সার্ভারে বসানো হয়নি।');
    }

    protected function getHeaderActions(): array
    {
        return [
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
