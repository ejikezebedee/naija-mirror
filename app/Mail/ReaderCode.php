<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

final class ReaderCode extends Mailable
{
    public function __construct(public readonly string $code, public readonly string $device) {}

    public function build(): self
    {
        return $this->subject('Your Naija Mirror sign-in code')
            ->text('mail.reader-code');
    }
}
