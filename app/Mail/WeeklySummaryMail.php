<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WeeklySummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string, mixed> $summary */
    public function __construct(public array $summary, public string $userName)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Seu resumo da semana: '.$this->summary['house']);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.weekly-summary', with: [
            'monthUrl' => route('month'),
            'bankUrl' => route('bank.index'),
            'profileUrl' => route('profile.edit'),
        ]);
    }
}
