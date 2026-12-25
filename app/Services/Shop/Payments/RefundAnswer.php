<?php

namespace App\Services\Shop\Payments;

/** What a payment company says about one refund. */
final readonly class RefundAnswer
{
    public const ON_ITS_WAY = 'on_its_way';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** It waits for the owner, in the company's own account. */
    public const ATTENTION = 'attention';

    public function __construct(public string $status, public ?string $id, public int $amount, public string $currency) {}
}
