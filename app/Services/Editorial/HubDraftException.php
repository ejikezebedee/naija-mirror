<?php

namespace App\Services\Editorial;

/** A hub draft that cannot be loaded (HubDraftImporter); nothing was written. */
class HubDraftException extends \RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
