<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class EscalationMail extends Mailable
{
    /** @param  list<string>  $locales */
    public function __construct(public string $title, public string $record, public array $locales) {}

    public function build(): static
    {
        return $this->subject("{$this->title}: {$this->record}")->view('mails.escalation');
    }
}
