<?php

namespace App\Jobs\Auth;

use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendWhatsAppOtpJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15];

    public function __construct(
        public string $phone,
        public string $code
    ) {}

    public function handle(WhatsAppCloudService $whatsAppService): void
    {
        $whatsAppService->sendOtp($this->phone, $this->code);
    }
}
