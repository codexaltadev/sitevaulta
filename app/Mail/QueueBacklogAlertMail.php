<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells an admin that a queue is stuck or moving again. Deliberately not queued: the stuck queue may be the one
 * that would have to carry it.
 */
class QueueBacklogAlertMail extends Mailable
{
    public function __construct(
        public string $heading,
        public string $body,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "[SiteVaulta] {$this->heading}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.queue-backlog-alert');
    }
}
