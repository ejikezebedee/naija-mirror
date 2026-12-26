<?php

namespace App\Services\Shop\Rules;

use App\Mail\ShopRuleNotice;
use App\Models\Setting;
use App\Models\ShopReturn;
use App\Models\ShopRule;
use App\Models\ShopRuleRun;
use App\Services\NewsroomNotifier;
use App\Services\Shop\Care\CustomerFile;
use App\Services\Shop\Returns\Returns;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Does what the owner's rules say. It looks every few minutes for what happened, writes it down once, and does the steps.
 * A step that fails is tried again after 5, 10, 20 and 40 minutes; then a person is told and can start it again.
 */
final class Rules
{
    public const TRIES = 5;

    public const FIRST_WAIT = 5;

    /** Older than this, something is not news any more, also when the rules stood still. */
    private const DAYS_BACK = 7;

    public const TRIAL_DAYS = 30;

    public function __construct(private readonly Watch $watch, private readonly NewsroomNotifier $notifier) {}

    public static function ready(): bool
    {
        return Tables::ready('shop_rule_runs');
    }

    public static function isOn(): bool
    {
        return self::ready() && ShopSwitch::Rules->isOn();
    }

    /** @return int how many were done */
    public function run(): int
    {
        if (! self::isOn()) {
            return 0;
        }
        foreach (ShopRule::query()->where('is_on', true)->whereNotNull('on_since')->orderBy('id')->get() as $rule) {
            try {
                $this->look($rule);
            } catch (Throwable $e) {
                // One rule that cannot look never stops the others.
                report($e);
            }
        }
        $done = 0;
        $due = ShopRuleRun::query()->with('rule')->whereHas('rule', fn ($q) => $q->where('is_on', true))->where(fn ($q) => $q
            ->where(fn ($w) => $w->whereIn('state', [ShopRuleRun::WAITS, ShopRuleRun::RETRY])->where('next_at', '<=', now()))
            // The server stopped in the middle of it.
            ->orWhere(fn ($w) => $w->where('state', ShopRuleRun::DOING)->where('updated_at', '<', now()->subMinutes(15))))->orderBy('id')->limit(100)->get();
        foreach ($due as $run) {
            $done += $this->do($run) ? 1 : 0;
        }
        ShopRuleRun::query()->where('created_at', '<', now()->subMonthsNoOverflow(13))->whereNotNull('ended_at')->delete();

        return $done;
    }

    private function look(ShopRule $rule): void
    {
        $since = $rule->on_since?->max(now()->subDays(self::DAYS_BACK)) ?? now();
        $found = $this->watch->find($rule, $since);
        if ($found === null) {
            return;
        }
        $lasts = $rule->event->lasts();
        if ($lasts) {
            // What is over can be told again when it comes back.
            foreach (ShopRuleRun::query()->where('rule_id', $rule->id)->whereNull('ended_at')->whereNotIn('subject', array_column($found, 'subject'))->get() as $over) {
                $over->update(self::over($over));
            }
        }
        foreach ($found as $one) {
            ShopRuleRun::query()->createOrFirst(['rule_id' => $rule->id, 'subject' => mb_substr($one->subject, 0, 120)],
                ['event' => $rule->event, 'title' => mb_substr($one->title, 0, 250), 'body' => $one->body, 'url' => mb_substr($one->url, 0, 300), 'order_id' => $one->order, 'next_at' => now(), 'ended_at' => $lasts ? null : now()]);
        }
    }

    /** So that the same thing can be told again. @return array<string, mixed> */
    private static function over(ShopRuleRun $run): array
    {
        return ['subject' => mb_substr($run->subject, 0, 100).'#'.$run->id, 'ended_at' => now()];
    }

    /**
     * Another event starts anew: the rule goes off, and what was not done yet for the old one is never done. Those who are
     * told about the new event may not be allowed to read about the old one.
     *
     * @param  array<string, mixed>  $values
     */
    public function change(ShopRule $rule, array $values): void
    {
        DB::transaction(function () use ($rule, $values): void {
            $locked = ShopRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            $other = $values['event'] !== $locked->event->value;
            $locked->update($values + ($other ? ['is_on' => false, 'on_since' => null] : []));
            if ($other) {
                foreach (ShopRuleRun::query()->where('rule_id', $locked->id)->where(fn ($q) => $q->whereNull('ended_at')->orWhereNotIn('state', [ShopRuleRun::DONE, ShopRuleRun::ENDED]))->lazyById(200) as $run) {
                    $run->update(self::over($run) + ($run->state === ShopRuleRun::DONE ? [] : ['state' => ShopRuleRun::ENDED, 'next_at' => null]));
                }
            }
        }, 3);
        $rule->refresh();
    }

    /** Off: what was not done yet is never done. On: it counts from now. */
    public function turn(ShopRule $rule, bool $on): void
    {
        DB::transaction(function () use ($rule, $on): void {
            ShopRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail()->update(['is_on' => $on, 'on_since' => $on ? now() : null]);
            foreach (ShopRuleRun::query()->where('rule_id', $rule->id)->whereIn('state', [ShopRuleRun::WAITS, ShopRuleRun::RETRY])->lazyById(200) as $run) {
                $run->update(self::over($run) + ['state' => ShopRuleRun::ENDED, 'next_at' => null]);
            }
        }, 3);
        $rule->refresh();
    }

    /** What the rule would have done in the last 30 days, or for what lasts: now. Nothing is written or sent. @return list<Found> */
    public function trial(ShopRule $rule): array
    {
        return $this->watch->find($rule, now()->subDays(self::TRIAL_DAYS), true) ?? [];
    }

    /** Somebody pressed "Try again" after it was given up. */
    public function again(ShopRuleRun $run): bool
    {
        $mine = ShopRuleRun::query()->whereKey($run->id)->where('state', ShopRuleRun::GAVE_UP)->update(['state' => ShopRuleRun::WAITS, 'attempts' => 0, 'next_at' => now()]);

        return $mine === 1 && $this->do($run->refresh());
    }

    private function do(ShopRuleRun $run): bool
    {
        $rule = $this->claim($run);
        if ($rule === null) {
            return false;
        }
        $problem = null;
        foreach ($rule->stepList() as $step) {
            if (in_array($step->value, $run->steps_done, true)) {
                continue;
            }
            try {
                $this->step($step, $run, $rule);
                $run->update(['steps_done' => [...$run->steps_done, $step->value]]);
            } catch (Throwable $e) {
                $e instanceof RuleProblem ?: report($e);
                // The words of the error itself can hold an address, so only its kind is kept here.
                $problem ??= $step->label().': '.($e instanceof RuleProblem ? $e->getMessage() : 'it did not work ('.class_basename($e).').');
            }
        }
        if ($problem === null) {
            $run->update(['state' => ShopRuleRun::DONE, 'next_at' => null, 'problem' => null]);

            return true;
        }
        if ($run->attempts < self::TRIES) {
            $run->update(['state' => ShopRuleRun::RETRY, 'problem' => mb_substr($problem, 0, 200), 'next_at' => now()->addMinutes(self::FIRST_WAIT * 2 ** ($run->attempts - 1))]);

            return false;
        }
        $run->update(['state' => ShopRuleRun::GAVE_UP, 'problem' => mb_substr($problem, 0, 200), 'next_at' => null]);
        $this->notifier->toAbility('shop.settings', 'shop', 'Your rule “'.$rule->name.'” gave up: '.$run->title, route('admin.shop.rules.show', $run->rule_id));

        return false;
    }

    /** The rule as it is at this moment, for the one that gets the run. Null for everybody else, and when it waits for something else by now. */
    private function claim(ShopRuleRun $run): ?ShopRule
    {
        return DB::transaction(function () use ($run): ?ShopRule {
            // The same order as in change(): first the rule, then its runs.
            $rule = ShopRule::query()->whereKey($run->rule_id)->lockForUpdate()->first();
            $same = $rule !== null && $rule->event === $run->event;
            // Two at the same moment: only one of them gets it.
            $mine = ShopRuleRun::query()->whereKey($run->id)->where('state', $run->state)->where('attempts', $run->attempts)
                ->update($same ? ['state' => ShopRuleRun::DOING, 'attempts' => $run->attempts + 1, 'updated_at' => now()] : self::over($run) + ['state' => ShopRuleRun::ENDED, 'next_at' => null, 'updated_at' => now()]);
            $run->refresh();

            return $same && $mine === 1 ? $rule : null;
        }, 3);
    }

    private function step(RuleStep $step, ShopRuleRun $run, ShopRule $rule): void
    {
        match ($step) {
            RuleStep::Email => $this->email($run, $rule),
            RuleStep::Notice => $this->notifier->toAbility($run->event->ability(), 'shop', $run->title, $run->url),
            RuleStep::Tag => $this->tag($run, $rule),
        };
    }

    /** Only to the address the owner typed for orders. */
    private function email(ShopRuleRun $run, ShopRule $rule): void
    {
        $to = Setting::get('shop.notify_email') ?? Setting::get('notifications.enquiries_email');
        if (! is_string($to) || $to === '') {
            throw new RuleProblem('write an email address for new orders on the Shop page first.');
        }
        Mail::to($to)->send(new ShopRuleNotice($rule->name, $run->title, $run->url, $run->body));
    }

    /** Whose order it is, is read now and with a lock: forget() takes the same lock, so it is either before this or sees the tag. */
    private function tag(ShopRuleRun $run, ShopRule $rule): void
    {
        $tag = $rule->options['tag'] ?? '';
        if (! CustomerFile::ready() || $tag === '' || $run->order_id === null) {
            return;
        }
        DB::transaction(function () use ($run, $tag): void {
            // New pieces for a return are an order of their own, made from the address of the first. Where they came from never changes.
            $orders = [(int) $run->order_id];
            while (Returns::ready() && ($from = ShopReturn::query()->where('new_order_id', end($orders))->value('order_id')) !== null && ! in_array((int) $from, $orders, true)) {
                $orders[] = (int) $from;
            }
            $locked = DB::table('shop_orders')->whereIn('id', $orders)->orderBy('id')->lockForUpdate()->get(['id', 'email_hash', 'buyer_forgotten_at']);
            $order = $locked->firstWhere('id', $run->order_id);
            if ($order !== null && $locked->every(fn ($one) => $one->buyer_forgotten_at === null)) {
                DB::table('shop_customer_tags')->insertOrIgnore(['email_hash' => $order->email_hash, 'tag' => $tag, 'created_at' => now()]);
            }
        }, 3);
    }

    /**
     * A buyer asked to be forgotten. The books keep their orders, so each of these says that no rule may write about the buyer
     * again. An order they place later is a new one.
     */
    public static function forget(string $emailHash): void
    {
        if (self::ready()) {
            DB::transaction(function () use ($emailHash): void {
                $orders = DB::table('shop_orders')->where('email_hash', $emailHash)->orderBy('id')->lockForUpdate()->pluck('id')->all();
                foreach (array_chunk($orders, 500) as $some) {
                    DB::table('shop_orders')->whereIn('id', $some)->whereNull('buyer_forgotten_at')->update(['buyer_forgotten_at' => now()]);
                }
                CustomerFile::forget($emailHash);
            }, 3);
        }
    }
}
