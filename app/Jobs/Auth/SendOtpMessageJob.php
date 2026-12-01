<?php

namespace App\Jobs\Auth;

use App\Enums\OtpChannel;
use App\Services\Otp\OtpEmailService;
use App\Services\Sms\ZomloaSmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendOtpMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15];

    public function __construct(
        public string $identifier,
        public OtpChannel $channel,
        public string $code,
        public int $ttlMinutes = 10
    ) {}

    public function handle(OtpEmailService $emailService, ZomloaSmsService $smsService): void
    {
        if ($this->channel === OtpChannel::Email) {
            $emailService->send($this->identifier, $this->code);
        } elseif ($this->channel === OtpChannel::Sms) {
            $smsService->send(
                $this->identifier,
                "Ton code BANGO est : {$this->code}. Il expire dans {$this->ttlMinutes} minutes."
            );
        }
    }
}
