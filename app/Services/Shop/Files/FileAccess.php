<?php

namespace App\Services\Shop\Files;

use App\Models\ProductVersion;
use App\Models\ShopFileRight;
use Illuminate\Support\Carbon;

/** Whether the buyer of one file can download it now, and if not, why. */
final readonly class FileAccess
{
    public const STOPPED = 'stopped';

    public const RETURNED = 'returned';

    public const OVER = 'over';

    public const USED = 'used';

    /** What the buyer reads. */
    public const WHY = [
        self::STOPPED => 'This download is closed.',
        self::RETURNED => 'You got your money back for this file, so you cannot download it any more.',
        self::OVER => 'The time to download it is over.',
        self::USED => 'You used all your downloads.',
    ];

    /** @param  array{file_path: string, file_name: string, file_size: int}|null  $file  null when there is none on the disk */
    public function __construct(
        public ?array $file,
        public ?ProductVersion $version,
        public ?ShopFileRight $right,
        public int $taken,
        public ?Carbon $last,
        public ?int $most,
        public ?Carbon $until,
        public ?string $why,
    ) {}

    public function isOpen(): bool
    {
        return $this->file !== null && $this->why === null;
    }

    public function left(): ?int
    {
        return $this->most === null ? null : max(0, $this->most - $this->taken);
    }

    /** Why not, in words for the buyer. */
    public function reason(): string
    {
        return $this->why === self::USED && $this->most !== null ? "You used all {$this->most} downloads." : self::WHY[$this->why ?? self::STOPPED];
    }
}
