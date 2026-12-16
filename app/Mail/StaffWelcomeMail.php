<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/** The kit's welcome mail, with the temporary password in it. */
class StaffWelcomeMail extends UserCreateMail
{
    public function content(): Content
    {
        return new Content(view: 'mails.staff-welcome', with: $this->data);
    }
}
