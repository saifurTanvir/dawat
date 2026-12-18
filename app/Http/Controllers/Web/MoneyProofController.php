<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\MoneyProof;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** F222: a receipt photo, for the admin team only (kept on the private disk). */
class MoneyProofController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        abort_unless($request->user()?->isTeam(), 403);
        $path = (string) $request->query('path');
        abort_unless(str_starts_with($path, MoneyProof::DIR.'/') && ! str_contains($path, '..') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }
}
