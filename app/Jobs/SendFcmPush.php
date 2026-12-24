<?php

namespace App\Jobs;

use App\Services\Push\Fcm;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Owner (24 Dec): one notification to a person's store apps. */
class SendFcmPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $userId, public string $title, public string $body, public string $url, public ?string $tag = null) {}

    public function handle(): void
    {
        Fcm::send($this->userId, $this->title, $this->body, $this->url, $this->tag);
    }
}
