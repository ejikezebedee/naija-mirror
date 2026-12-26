<?php

namespace App\Models;

use App\Services\Shop\Rules\RuleEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time a rule did something, or tried to.
 *
 * @property int $id
 * @property int $rule_id
 * @property RuleEvent $event what the rule waited for when this was written
 * @property string $subject
 * @property string $title
 * @property string|null $body
 * @property string $url
 * @property int|null $order_id
 * @property string $state
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $next_at
 * @property list<string> $steps_done
 * @property string|null $problem
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read ShopRule $rule
 */
class ShopRuleRun extends Model
{
    public const WAITS = 'waits';

    /** Being done now. When the server stopped in the middle, it is tried again. */
    public const DOING = 'doing';

    public const RETRY = 'retry';

    public const DONE = 'done';

    public const GAVE_UP = 'gave_up';

    /** The rule waits for something else now, so this is never done. */
    public const ENDED = 'ended';

    public const STATES = [self::WAITS => 'Waits', self::DOING => 'Being done', self::RETRY => 'Did not work, tried again soon', self::DONE => 'Done', self::GAVE_UP => 'Gave up', self::ENDED => 'Not done, the rule was changed or turned off'];

    protected $fillable = ['rule_id', 'event', 'subject', 'title', 'body', 'url', 'order_id', 'state', 'attempts', 'next_at', 'steps_done', 'problem', 'ended_at'];

    protected $attributes = ['state' => self::WAITS, 'attempts' => 0, 'steps_done' => '[]'];

    protected function casts(): array
    {
        return ['event' => RuleEvent::class, 'attempts' => 'integer', 'next_at' => 'datetime', 'steps_done' => 'array', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<ShopRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(ShopRule::class, 'rule_id');
    }
}
