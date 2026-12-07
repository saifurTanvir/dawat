<?php

namespace App\Console\Commands;

use App\Support\Geo\Geocoder;
use App\Support\Geo\MapLink;
use Illuminate\Console\Command;

/**
 * F157: why does a pasted map link give no location? Follows it from this server (as the
 * forms do) and prints every address on the way and what was read. Reads only.
 */
class MapsCheck extends Command
{
    protected $signature = 'maps:check {url : a Google Maps / WhatsApp location link}';

    protected $description = 'Follow a map link and show where it leads and the point read from it';

    public function handle(Geocoder $geocoder): int
    {
        $url = Geocoder::mapUrl((string) $this->argument('url'));
        if (! $url) {
            $this->error('Not a map link this app follows.');

            return self::FAILURE;
        }

        $result = $geocoder->follow($url);
        foreach ($result['hops'] as $i => $hop) {
            $this->line(($i + 1).'. '.mb_substr($hop, 0, 400));
        }
        $this->line('status: '.($result['status'] ?? 'cached'));
        if (! $result['point']) {
            $this->line('page starts: '.preg_replace('/\s+/', ' ', (string) ($result['body'] ?? '')));
        }
        $this->line('point: '.($result['point'] ? $result['point']->lat.', '.$result['point']->lng : 'none'));
        if (! $result['point']) {
            $this->line('name to look up: '.(MapLink::placeName($result['url'] ?? '') ?? 'none'));
        }

        return $result['point'] ? self::SUCCESS : self::FAILURE;
    }
}
