<?php

namespace App\Mail;

use App\Support\Phrases;

/** An email to a buyer in the language they read the shop in, when we have our own words for it; otherwise in English. */
trait SpeaksTheirLanguage
{
    /** @param  array<string, mixed>  $data */
    private function say(?string $language, string $subject, string $view, array $data = []): static
    {
        if (! in_array($language, Phrases::MAIL, true)) {
            return $this->subject($subject)->text($view, $data);
        }

        return $this->subject(Phrases::line($language, $subject) ?? $subject)
            ->text('mail.words', ['words' => Phrases::text($language, view($view, $data + $this->buildViewData())->render())]);
    }
}
