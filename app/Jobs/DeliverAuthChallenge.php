<?php

namespace App\Jobs;

use App\Services\AuthChallengeDelivery;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeliverAuthChallenge implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 15;

    /** @param array{name: string, role: string, password: string}|null $registration */
    public function __construct(public string $email, public string $purpose, public ?array $registration) {}

    public function handle(AuthChallengeDelivery $delivery): void
    {
        $delivery->deliver($this->email, $this->purpose, $this->registration);
    }
}
