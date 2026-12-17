<?php

namespace App\Services\Calls;

use App\Models\CallRecording;
use App\Models\FormLead;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * F200: free speech-to-text on our own server — whisper.cpp with the multilingual "small" model
 * (Bangla), set up by the "Build speech model" workflow in shared/whisper. Runs one file at a
 * time at the lowest CPU priority, only at night, so the site stays fast.
 */
class Transcriber
{
    /** Words that help the model spell our names right. */
    public const PROMPT = 'দাওয়াত, ঘরের খাবার, অফিস লাঞ্চ, গৃহিণী, প্লেট, টাকা, ডেলিভারি, মেনু, বাড্ডা, গুলশান, বনানী, বসুন্ধরা, আফতাবনগর, বনশ্রী, শাহজাদপুর।';

    public static function dir(): string
    {
        return (string) config('services.whisper.dir');
    }

    public static function ready(): bool
    {
        $d = self::dir();

        return is_file("$d/READY") && is_executable("$d/whisper-cli") && is_executable("$d/ffmpeg") && is_file("$d/".config('services.whisper.model'));
    }

    public function transcribe(CallRecording $rec): bool
    {
        if (! self::ready()) {
            $rec->update(['error' => 'স্পিচ মডেল সার্ভারে নেই — "Build speech model" ওয়ার্কফ্লো চালাতে হবে']);

            return false;
        }
        $d = self::dir();
        $src = Storage::disk('local')->path($rec->path);
        $wav = sys_get_temp_dir().'/call-'.$rec->id.'-'.bin2hex(random_bytes(4)).'.wav';
        $start = time();
        try {
            $ff = new Process(['nice', '-n', '19', "$d/ffmpeg", '-hide_banner', '-loglevel', 'error', '-y', '-i', $src, '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le', $wav]);
            $ff->setTimeout(300)->run();
            if (! $ff->isSuccessful() || ! is_file($wav)) {
                return $this->fail($rec, 'অডিও পড়া যায়নি: '.mb_substr(trim($ff->getErrorOutput()), 0, 150));
            }
            $seconds = (int) round(max(0, filesize($wav) - 44) / 32000);
            $w = new Process(['nice', '-n', '19', "$d/whisper-cli", '-m', "$d/".config('services.whisper.model'),
                '-f', $wav, '-l', 'bn', '-t', (string) config('services.whisper.threads'), '-nt', '-np',
                '--prompt', self::PROMPT]);
            $w->setTimeout(max(600, $seconds * 12))->run();
            if (! $w->isSuccessful()) {
                return $this->fail($rec, 'লেখা যায়নি: '.self::reason($w->getErrorOutput()));
            }
            $text = trim((string) preg_replace('/[ \t]+/u', ' ', $w->getOutput()));
            $rec->update([
                'status' => 'done', 'transcript' => $text, 'seconds' => $seconds, 'error' => null,
                'took_seconds' => time() - $start, 'transcribed_at' => now(),
                'form_lead_id' => $rec->form_lead_id ?? ($rec->phone ? FormLead::where('phone', $rec->phone)->latest('lead_at')->value('id') : null),
            ]);

            return true;
        } finally {
            @unlink($wav);
        }
    }

    /** The line that says what went wrong (the model's log is long; the error is near the end). */
    public static function reason(string $stderr): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr))));
        $hit = collect($lines)->last(fn ($l) => preg_match('/error|not found|failed|cannot|illegal|killed/i', $l));
        $line = $hit ?? (end($lines) ?: 'কারণ জানা যায়নি');

        return mb_strlen($line) > 180 ? '…'.mb_substr($line, -180) : $line;
    }

    private function fail(CallRecording $rec, string $why): bool
    {
        $rec->update(['status' => 'failed', 'error' => mb_substr($why, 0, 250)]);

        return false;
    }
}
