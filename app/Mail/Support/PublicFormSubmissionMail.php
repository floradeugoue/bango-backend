<?php

namespace App\Mail\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PublicFormSubmissionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $fields
     */
    public function __construct(
        public string $mailSubject,
        public string $heading,
        public array $fields,
        public ?string $replyToEmail = null,
        public ?string $replyToName = null,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = [];
        if (! empty($this->replyToEmail) && filter_var($this->replyToEmail, FILTER_VALIDATE_EMAIL)) {
            $replyTo[] = new Address($this->replyToEmail, $this->replyToName ?: '');
        }

        return new Envelope(
            subject: $this->mailSubject,
            replyTo: $replyTo,
        );
    }

    public function content(): Content
    {
        $lines = [$this->heading, str_repeat('-', 40)];
        foreach ($this->fields as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $formatted = is_array($value) ? implode(', ', $value) : (string) $value;
            $lines[] = "{$label} : {$formatted}";
        }

        return new Content(
            text: null,
            htmlString: nl2br(e(implode("\n", $lines))),
        );
    }
}
