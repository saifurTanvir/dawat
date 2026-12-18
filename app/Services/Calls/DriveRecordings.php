<?php

namespace App\Services\Calls;

use App\Models\AppSetting;
use App\Models\CallRecording;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * F202 (owner, 16 Dec): the Customer Experience phone uploads every call recording to a Google
 * Drive folder (FolderSync). Each night the server reads that folder with its own read-only
 * Google service account and brings new recordings in for transcription — nobody uploads by hand.
 */
class DriveRecordings
{
    public const SETTING = 'call_drive';

    private const API = 'https://www.googleapis.com/drive/v3';

    /** F205: the server rewrites this text file in the recordings folder; the morning CX report reads it. */
    public const TRANSCRIPTS_FILE = 'call-transcripts.txt';

    /** @return array{folder: ?string, email: ?string, last_at: ?string, error: ?string, new: ?int, text_at: ?string, text_error: ?string} */
    public static function status(): array
    {
        $s = AppSetting::get(self::SETTING);
        $key = self::key();

        return [
            'folder' => $s['folder'] ?? null,
            'email' => $key['client_email'] ?? null,
            'last_at' => $s['last_at'] ?? null,
            'error' => $s['error'] ?? null,
            'new' => $s['new'] ?? null,
            'text_at' => $s['text_at'] ?? null,
            'text_error' => $s['text_error'] ?? null,
        ];
    }

    public static function configured(): bool
    {
        $st = self::status();

        return filled($st['folder']) && filled($st['email']);
    }

    /** Folder id from a pasted link or id. */
    public static function folderId(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('~folders/([A-Za-z0-9_-]{10,})~', $input, $m)) {
            return $m[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{10,}$~', $input) ? $input : null;
    }

    public static function save(string $json, string $folder): ?string
    {
        $key = json_decode(trim($json), true);
        if (! is_array($key) || ($key['type'] ?? '') !== 'service_account' || empty($key['private_key']) || empty($key['client_email'])) {
            return 'এটা Google সার্ভিস অ্যাকাউন্টের JSON চাবি নয়';
        }
        $id = self::folderId($folder);
        if (! $id) {
            return 'ফোল্ডারের লিংক বা আইডি ঠিক নেই';
        }
        AppSetting::put(self::SETTING, [...AppSetting::get(self::SETTING), 'key' => Crypt::encryptString(json_encode($key)), 'folder' => $id, 'error' => null]);

        return null;
    }

    private static function key(): ?array
    {
        $enc = AppSetting::get(self::SETTING)['key'] ?? null;
        if (! is_string($enc) || $enc === '') {
            return null;
        }
        try {
            return json_decode(Crypt::decryptString($enc), true) ?: null;
        } catch (DecryptException) {
            return null;
        }
    }

    /** Service account → short-lived Drive token (JWT bearer grant); read-only unless writing the transcripts file. */
    private function token(string $scope = 'https://www.googleapis.com/auth/drive.readonly'): string
    {
        $key = self::key() ?? throw new \RuntimeException('Google চাবি বসানো হয়নি');
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $b64(json_encode([
            'iss' => $key['client_email'], 'scope' => $scope,
            'aud' => $key['token_uri'] ?? 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3000,
        ]));
        openssl_sign("$head.$claim", $sig, $key['private_key'], 'sha256WithRSAEncryption') || throw new \RuntimeException('চাবি দিয়ে সই করা গেল না');
        $r = Http::asForm()->timeout(20)->post($key['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => "$head.$claim.".$b64($sig),
        ]);

        return (string) ($r->json('access_token') ?: throw new \RuntimeException('Google: '.($r->json('error_description') ?: $r->json('error') ?: 'token error '.$r->status())));
    }

    /** @return array{ok: bool, new: int, error: ?string} */
    public function pull(int $max = 500): array
    {
        $folder = self::status()['folder'];
        if (! $folder || ! self::key()) {
            return ['ok' => false, 'new' => 0, 'error' => 'গুগল ড্রাইভ যুক্ত করা হয়নি'];
        }
        $new = 0;
        try {
            $token = $this->token();
            Storage::disk('local')->makeDirectory('calls/drive'); // Guzzle cannot write into a missing folder
            $folders = [$folder];
            // One level of sub-folders too (recorder apps sometimes make one per day).
            $subs = $this->list($token, "'$folder' in parents and trashed=false and mimeType='application/vnd.google-apps.folder'");
            foreach ($subs as $f) {
                $folders[] = $f['id'];
            }
            foreach ($folders as $fid) {
                foreach ($this->list($token, "'$fid' in parents and trashed=false and (mimeType contains 'audio/' or mimeType='video/mp4' or name contains '.amr' or name contains '.m4a')") as $file) {
                    if ($new >= $max || CallRecording::where('drive_file_id', $file['id'])->exists()) {
                        continue;
                    }
                    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) ?: 'audio';
                    $path = 'calls/drive/'.$file['id'].'.'.preg_replace('/[^a-z0-9]/', '', $ext);
                    $dl = Http::withToken($token)->timeout(120)->sink(Storage::disk('local')->path($path))
                        ->get(self::API.'/files/'.$file['id'], ['alt' => 'media', 'supportsAllDrives' => 'true']);
                    if ($dl->failed()) {
                        Storage::disk('local')->delete($path);

                        continue;
                    }
                    $g = CallRecording::guessFromName((string) $file['name']);
                    CallRecording::create([
                        'path' => $path, 'drive_file_id' => $file['id'], 'original_name' => mb_substr((string) $file['name'], 0, 191),
                        'phone' => $g['phone'], 'called_at' => $g['at'] ?? (isset($file['createdTime']) ? Carbon::parse($file['createdTime']) : null),
                    ]);
                    $new++;
                }
            }
            AppSetting::put(self::SETTING, [...AppSetting::get(self::SETTING), 'last_at' => now()->toIso8601String(), 'error' => null, 'new' => $new]);

            return ['ok' => true, 'new' => $new, 'error' => null];
        } catch (ConnectionException $e) {
            $why = 'Google-এ পৌঁছানো যায়নি: '.mb_substr($e->getMessage(), 0, 160);
        } catch (Throwable $e) {
            $why = mb_substr($e->getMessage(), 0, 200);
        }
        AppSetting::put(self::SETTING, [...AppSetting::get(self::SETTING), 'last_at' => now()->toIso8601String(), 'error' => $why]);

        return ['ok' => false, 'new' => $new, 'error' => $why];
    }

    /**
     * F205 (owner, 18 Dec): the last days' transcripts go into one text file in the recordings folder,
     * so the morning Customer Experience report (which reads Drive) can judge what was said.
     * A service account owns no Drive space, so it cannot create files: it only rewrites a file a person
     * made there ("call-transcripts.txt") and shared with it as editor.
     *
     * @return array{ok: bool, calls: int, error: ?string}
     */
    public function pushTranscripts(int $days = 7): array
    {
        $folder = self::status()['folder'];
        if (! $folder || ! self::key()) {
            return ['ok' => false, 'calls' => 0, 'error' => 'গুগল ড্রাইভ যুক্ত করা হয়নি'];
        }
        $calls = 0;
        try {
            $token = $this->token('https://www.googleapis.com/auth/drive');
            $file = $this->list($token, "'$folder' in parents and trashed=false and name='".self::TRANSCRIPTS_FILE."'")[0]
                ?? throw new \RuntimeException('রেকর্ডিংয়ের ফোল্ডারে '.self::TRANSCRIPTS_FILE.' নেই — ফাইলটা বানিয়ে সার্ভারের ইমেইলকে Editor দিন');
            [$text, $calls] = self::transcriptsText($days);
            $r = Http::withToken($token)->timeout(60)->withBody($text, 'text/plain; charset=UTF-8')
                ->patch('https://www.googleapis.com/upload/drive/v3/files/'.$file['id'].'?uploadType=media&supportsAllDrives=true');
            if ($r->failed()) {
                throw new \RuntimeException('Drive-এ লেখা গেল না: '.($r->json('error.message') ?: 'error '.$r->status()));
            }
            AppSetting::put(self::SETTING, [...AppSetting::get(self::SETTING), 'text_at' => now()->toIso8601String(), 'text_error' => null]);

            return ['ok' => true, 'calls' => $calls, 'error' => null];
        } catch (ConnectionException $e) {
            $why = 'Google-এ পৌঁছানো যায়নি: '.mb_substr($e->getMessage(), 0, 160);
        } catch (Throwable $e) {
            $why = mb_substr($e->getMessage(), 0, 200);
        }
        AppSetting::put(self::SETTING, [...AppSetting::get(self::SETTING), 'text_at' => now()->toIso8601String(), 'text_error' => $why]);

        return ['ok' => false, 'calls' => $calls, 'error' => $why];
    }

    /** @return array{0: string, 1: int} the file's text (newest day first) and how many calls are in it */
    public static function transcriptsText(int $days = 7): array
    {
        $since = now('Asia/Dhaka')->subDays($days)->startOfDay()->utc();
        $recs = CallRecording::with('lead')->where('status', 'done')
            ->where(fn ($q) => $q->where('called_at', '>=', $since)->orWhere(fn ($w) => $w->whereNull('called_at')->where('created_at', '>=', $since)))
            ->get()->sortByDesc(fn ($r) => ($r->called_at ?? $r->created_at)->getTimestamp());
        $out = "দাওয়াত — Customer Experience ফোনের কলের লেখা (সার্ভার নিজে লেখে, প্রতি রাতে বদলায়; শেষ $days দিন)\n"
            .'বানানো: '.now('Asia/Dhaka')->format('Y-m-d H:i')." (ঢাকা)। লেখা মেশিনের, ভুল থাকতে পারে।\n";
        $day = null;
        foreach ($recs as $r) {
            $at = ($r->called_at ?? $r->created_at)->copy()->tz('Asia/Dhaka');
            if ($day !== $at->format('Y-m-d')) {
                $day = $at->format('Y-m-d');
                $out .= "\n=== $day ===\n";
            }
            $len = $r->seconds ? intdiv((int) $r->seconds, 60).':'.str_pad((string) ((int) $r->seconds % 60), 2, '0', STR_PAD_LEFT) : '?';
            $out .= "\n--- ".$at->format('H:i').' · '.($r->phone ?: 'নম্বর অজানা').' · '.$len.' মিনিট'
                .($r->lead ? ' · অ্যাডের লিড: '.$r->lead->name : '').' · ফাইল: '.$r->original_name."\n"
                .trim((string) $r->transcript)."\n";
        }

        return [$recs->isEmpty() ? $out."\n(এই কয়দিনে লেখা হওয়া কোনো কল নেই)\n" : $out, $recs->count()];
    }

    private function list(string $token, string $q): array
    {
        $out = [];
        $page = null;
        do {
            $r = Http::withToken($token)->timeout(30)->get(self::API.'/files', array_filter([
                'q' => $q, 'fields' => 'nextPageToken,files(id,name,mimeType,createdTime,size)', 'pageSize' => 200,
                'orderBy' => 'createdTime', 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true', 'pageToken' => $page,
            ]));
            if ($r->failed()) {
                throw new \RuntimeException('Drive: '.($r->json('error.message') ?: 'error '.$r->status()));
            }
            $out = [...$out, ...$r->json('files', [])];
            $page = $r->json('nextPageToken');
        } while ($page);

        return $out;
    }
}
