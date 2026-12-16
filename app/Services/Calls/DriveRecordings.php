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

    /** @return array{folder: ?string, email: ?string, last_at: ?string, error: ?string, new: ?int} */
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

    /** Service account → short-lived read-only Drive token (JWT bearer grant). */
    private function token(): string
    {
        $key = self::key() ?? throw new \RuntimeException('Google চাবি বসানো হয়নি');
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $b64(json_encode([
            'iss' => $key['client_email'], 'scope' => 'https://www.googleapis.com/auth/drive.readonly',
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
