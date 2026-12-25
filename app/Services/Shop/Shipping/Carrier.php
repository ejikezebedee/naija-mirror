<?php

namespace App\Services\Shop\Shipping;

/** Who takes a parcel to the buyer. A carrier with a connection of its own would book here and get its number and label. */
interface Carrier
{
    /** At most 20 characters: it is kept with every parcel. */
    public function key(): string;

    public function name(): string;

    /** What the owner must supply before this carrier can be used, in his words; null when it works. */
    public function needs(): ?string;

    /**
     * Hands a parcel over and says what the buyer can follow.
     *
     * @param  array{carrier_name: string|null, tracking: string|null}  $typed  what somebody wrote on the order page
     * @return array{carrier_name: string|null, tracking: string|null, tracking_url: string|null}
     */
    public function book(array $typed): array;
}
