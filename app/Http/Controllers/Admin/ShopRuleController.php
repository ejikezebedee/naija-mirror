<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ShopRule;
use App\Models\ShopRuleRun;
use App\Services\AuditLogger;
use App\Services\Shop\Rules\RuleEvent;
use App\Services\Shop\Rules\Rules;
use App\Services\Shop\Rules\RuleStep;
use App\Services\Shop\Rules\Tasks;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The owner's rules for the shop, their history and a trial, and the shop's regular work. */
final class ShopRuleController
{
    public function __construct(private readonly AuditLogger $audit, private readonly Rules $rules) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.rules', ['rules' => ShopRule::query()->withCount(['runs', 'runs as gave_up' => fn ($q) => $q->where('state', ShopRuleRun::GAVE_UP)])->withMax('runs', 'created_at')->orderBy('name')->get(), 'rule' => new ShopRule] + $this->choices());
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow();
        $rule = ShopRule::query()->create($this->typed($request) + ['is_on' => false, 'user_id' => $request->user()?->id]);
        $this->audit->record('shop.rule', $rule, ['name' => $rule->name, 'event' => $rule->event->value, 'steps' => $rule->steps]);

        return redirect()->route('admin.shop.rules.show', [$rule, 'trial' => 1])->with('message', 'Your rule is saved and still off. Below is what it would have done. Turn it on when that is right.');
    }

    public function show(Request $request, ShopRule $rule): View
    {
        $this->allow();

        return view('admin.shop.rule', ['rule' => $rule, 'trial' => $request->boolean('trial') ? $this->rules->trial($rule) : null, 'runs' => $rule->runs()->orderByDesc('id')->simplePaginate(50)->withQueryString()] + $this->choices());
    }

    public function update(Request $request, ShopRule $rule): RedirectResponse
    {
        $this->allow();
        $this->rules->change($rule, $this->typed($request));
        $this->audit->record('shop.rule', $rule, ['name' => $rule->name, 'event' => $rule->event->value, 'steps' => $rule->steps]);

        return redirect()->route('admin.shop.rules.show', $rule)->with('message', $rule->is_on ? 'Saved.' : 'Saved. The rule is off.');
    }

    /** From now on only: what happened while it was off stays as it is. */
    public function turn(Request $request, ShopRule $rule): RedirectResponse
    {
        $this->allow();
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        if ($on !== $rule->is_on) {
            $this->rules->turn($rule, $on);
            $this->audit->record('shop.rule_turned', $rule, ['name' => $rule->name, 'on' => $on]);
        }

        return redirect()->route('admin.shop.rules.show', $rule)->with('message', $on ? 'The rule is on. It counts from now.' : 'The rule is off.');
    }

    public function destroy(ShopRule $rule): RedirectResponse
    {
        $this->allow();
        $rule->delete();
        $this->audit->record('shop.rule_deleted', $rule, ['name' => $rule->name]);

        return redirect()->route('admin.shop.rules')->with('message', 'The rule and its history are deleted.');
    }

    public function again(ShopRuleRun $run): RedirectResponse
    {
        $this->allow();
        $done = $this->rules->again($run);
        $this->audit->record('shop.rule_again', $run->rule, ['name' => $run->rule->name, 'about' => $run->title]);

        return redirect()->route('admin.shop.rules.show', $run->rule_id)->with('message', $run->refresh()->state === ShopRuleRun::ENDED ? 'The rule waits for something else now, so this is not done any more.' : ($done ? 'Done.' : 'It still does not work. The site tries it again in a few minutes.'));
    }

    public function work(): View
    {
        $this->allow();

        return view('admin.shop.work', ['tasks' => Tasks::all()]);
    }

    /** Starts one part of the regular work now; the worker does it. Every part can run twice without doing anything twice. */
    public function start(Request $request): RedirectResponse
    {
        $this->allow();
        $task = $request->validate(['task' => ['required', Rule::in(array_keys(array_filter(Tasks::KNOWN, fn (array $t) => $t[2])))]])['task'];
        Artisan::queue($task);
        $this->audit->record('shop.work_started', $task);

        return redirect()->route('admin.shop.work')->with('message', 'Started. Load this page again in a minute.');
    }

    /** @return array{products: \Illuminate\Support\Collection<int, string>, currencies: list<string>} */
    private function choices(): array
    {
        return ['products' => Product::query()->whereNull('archived_at')->orderBy('name')->pluck('name', 'id'), 'currencies' => array_keys(Money::CURRENCIES)];
    }

    /** @return array{name: string, event: string, options: array<string, mixed>, steps: list<string>} */
    private function typed(Request $request): array
    {
        $event = RuleEvent::tryFrom((string) $request->string('event'));
        $asks = $event?->asks() ?? [];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'],
            'event' => ['required', Rule::enum(RuleEvent::class)],
            'steps' => ['required', 'array', 'min:1'],
            'steps.*' => ['required', Rule::enum(RuleStep::class)],
            'tag' => [Rule::requiredIf(in_array(RuleStep::Tag->value, (array) $request->input('steps'), true)), 'nullable', 'string', 'max:40', 'not_regex:/[\x00-\x1F\x7F]/'],
            'currency' => ['nullable', 'required_with:least', Rule::in(array_keys(Money::CURRENCIES))],
            'least' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999'],
            'product' => ['nullable', 'integer', Rule::exists('products', 'id')],
            'first' => ['nullable', 'boolean'],
            'days' => [Rule::requiredIf(in_array('days', $asks, true)), 'nullable', 'integer', 'min:1', 'max:60'],
            'hours' => [Rule::requiredIf(in_array('hours', $asks, true)), 'nullable', 'integer', 'min:1', 'max:720'],
        ], ['name.required' => 'Give the rule a name.', 'steps.required' => 'Choose at least one thing the rule does.', 'tag.required' => 'Write the tag.', 'currency.required_with' => 'Choose the currency of that amount.',
            'days.required' => 'Write after how many days.', 'hours.required' => 'Write after how many hours.']);
        /** @var RuleEvent $event */
        $steps = array_values(array_unique($data['steps']));
        if (in_array(RuleStep::Tag->value, $steps, true) && ! $event->hasBuyer()) {
            throw ValidationException::withMessages(['steps' => 'There is no buyer in “'.$event->label().'”, so a tag has nobody to go to.']);
        }
        $options = [];
        if (in_array('least', $asks, true) && isset($data['least'], $data['currency'])) {
            $options += ['currency' => $data['currency'], 'least' => (int) round((float) $data['least'] * 100)];
        }
        foreach (array_intersect($asks, ['product', 'days', 'hours']) as $number) {
            $options += isset($data[$number]) ? [$number => (int) $data[$number]] : [];
        }
        $options += in_array('first', $asks, true) && $request->boolean('first') ? ['first' => true] : [];
        $options += in_array(RuleStep::Tag->value, $steps, true) ? ['tag' => trim((string) preg_replace('/\s+/u', ' ', $data['tag']))] : [];

        return ['name' => $data['name'], 'event' => $event->value, 'options' => $options, 'steps' => $steps];
    }

    private function allow(): void
    {
        Gate::authorize('shop.settings');
        abort_unless(Rules::ready(), 404);
    }
}
