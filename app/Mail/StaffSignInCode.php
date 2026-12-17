<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The backup sign-in code for staff who cannot reach their authenticator app. */
class StaffSignInCode extends Mailable
{
    public function __construct(public string $code, public int $minutes = 10) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->code} is your staff sign-in code");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.staff-sign-in-code');
    }
}
