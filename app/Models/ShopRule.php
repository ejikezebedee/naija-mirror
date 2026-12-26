<?php

namespace App\Models;

use App\Services\Shop\Rules\RuleEvent;
use App\Services\Shop\Rules\RuleStep;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * "When this happens, do that", as the owner chose it from fixed lists.
 *
 * @property int $id
 * @property string $name
 * @property RuleEvent $event
 * @property array{currency?: string, least?: int, product?: int, first?: bool, days?: int, hours?: int, tag?: string} $options
 * @property list<string> $steps
 * @property bool $is_on
 * @property \Illuminate\Support\Carbon|null $on_since
 */
class ShopRule extends Model
{
    protected $fillable = ['name', 'event', 'options', 'steps', 'is_on', 'on_since', 'user_id'];

    protected $attributes = ['is_on' => false, 'options' => '[]', 'steps' => '[]'];

    protected function casts(): array
    {
        return ['event' => RuleEvent::class, 'options' => 'array', 'steps' => 'array', 'is_on' => 'boolean', 'on_since' => 'datetime'];
    }

    /** @return HasMany<ShopRuleRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(ShopRuleRun::class, 'rule_id');
    }

    /** "Email the office. Add a tag to the buyer: New." */
    public function does(): string
    {
        return implode(' ', array_map(fn (RuleStep $step) => $step->label().($step === RuleStep::Tag ? ': '.($this->options['tag'] ?? '').'.' : '.'), $this->stepList()));
    }

    /** @return list<RuleStep> */
    public function stepList(): array
    {
        return array_values(array_filter(array_map(RuleStep::tryFrom(...), $this->steps)));
    }
}
