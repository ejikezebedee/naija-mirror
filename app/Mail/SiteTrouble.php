<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** Tells the office that something about the site needs a look. Only numbers and names of programs; App\Services\Health\SiteHealth decides. */
final class SiteTrouble extends Mailable
{
    public const KINDS = [
        'failed' => ['Jobs of the site failed', 'A job is work the site does by itself, for example sending an email or making the files for the printer. These were tried several times and then given up.'],
        'waiting' => ['Many jobs of the site wait', 'Work the site does by itself takes long. After a big newsletter that is normal. If it stays like this, the program that does the jobs may stand still.'],
        'signins' => ['Many sign-ins to the office failed', 'Somebody may be trying passwords. The site makes each of them wait after a few tries. If it was not a colleague, look at the audit log.'],
        'faults' => ['The same fault comes again and again', 'Something in the site does not work. Show this email to the person who looks after the site; the log has the details.'],
    ];

    /** @param  list<string>  $lines */
    public function __construct(public readonly string $kind, public readonly array $lines) {}

    public function build(): self
    {
        return $this->subject('Site: '.self::KINDS[$this->kind][0])->text('mail.site-trouble', ['meaning' => self::KINDS[$this->kind][1]]);
    }
}
