<?php

declare(strict_types=1);

namespace App\Modules\Family\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class HouseholdInvitationMail extends Mailable
{
    public function __construct(
        public readonly string $householdName,
        public readonly string $acceptUrl,
        public readonly CarbonInterface $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Undangan bergabung ke rumah tangga '.$this->householdName);
    }

    public function content(): Content
    {
        return new Content(view: 'family::mail.invitation');
    }
}
