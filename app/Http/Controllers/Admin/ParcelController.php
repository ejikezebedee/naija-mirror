<?php

namespace App\Http\Controllers\Admin;

use App\Models\ProductParcel;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Services\AuditLogger;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\Shipping\Parcels;
use App\Support\Money;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Packing and sending: the parcels of an order, their papers, and what happened to them. */
final class ParcelController
{
    public function __construct(private readonly Parcels $parcels, private readonly AuditLogger $audit) {}

    public function store(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['pieces' => ['required', 'array', 'max:100'], 'pieces.*' => ['nullable', 'integer', 'min:0', 'max:1000'], 'do' => ['required', Rule::in(['prepare', 'send'])], 'form' => ['required', 'uuid']]);
        $done = $this->parcels->pack($order, array_map(intval(...), $data['pieces']), $this->typed($request), $request->user(), $data['do'] === 'send', $data['form']);
        abort_if($done === null, 409);
        [$parcel, $told, $new] = $done;
        if (! $new) {
            return $this->back($order, 'Parcel '.$parcel->number.' was saved already.');
        }
        $this->audit->record($data['do'] === 'send' ? 'shop.parcel_sent' : 'shop.parcel_packed', $order, ['parcel' => $parcel->number]);

        return $this->back($order, $data['do'] === 'send' ? $this->said($order, (bool) $told) : 'Parcel '.$parcel->number.' is packed. Print its papers below, then say when it leaves.');
    }

    public function update(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->allow();
        abort_if($shipment->status === Shipment::CANCELLED, 409);
        $this->parcels->correct($shipment, $this->typed($request), $request->user());
        $this->audit->record('shop.parcel_changed', $shipment->order, ['parcel' => $shipment->number]);

        return $this->back($shipment->order, 'Saved.');
    }

    public function status(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(Shipment::NEXT))], 'reason' => ['nullable', Rule::in(array_keys(Shipment::REASONS))], 'put_back' => ['nullable', 'boolean']]);
        $typed = $data['status'] === Shipment::SENT && $request->hasAny(['carrier_name', 'tracking']) ? $this->typed($request) : [];
        $done = $this->parcels->move($shipment, $data['status'], $data['reason'] ?? null, $request->boolean('put_back') && Gate::allows('shop.stock'), $typed, $request->user());
        abort_if($done === null, 409);
        $this->audit->record('shop.parcel_status', $shipment->order, ['parcel' => $shipment->number, 'status' => $data['status']]);

        return $this->back($shipment->order, $data['status'] === Shipment::SENT ? $this->said($shipment->order, $done) : 'Saved.');
    }

    /** A page to print. The packing list goes to people who may not see the buyer too, without the address. */
    public function paper(Shipment $shipment, string $paper): View
    {
        abort_unless(Parcels::isOn(), 404);
        Gate::authorize('shop.orders');
        if ($paper !== 'packing') {
            Gate::authorize('shop.customers');
            Gate::authorize('shop.send');
        }
        $order = $shipment->order;
        $delivery = $order->delivery;
        abort_if($shipment->status === Shipment::CANCELLED || ($paper !== 'packing' && ($delivery === null || $order->pickup !== null)) || ($paper === 'customs' && ($delivery['country'] ?? 'NG') === 'NG'), 404);
        $shipment->load('items.line');

        return view('admin.shop.papers.'.$paper, ['parcel' => $shipment, 'order' => $order, 'sender' => Setting::get('shop.sender'), 'to' => Gate::allows('shop.customers') ? $this->address($order) : null,
            'of' => $order->shipments()->where('status', '!=', Shipment::CANCELLED)->count(), 'about' => $paper === 'customs' ? ProductParcel::query()->whereIn('product_id', $shipment->items->pluck('line.product_id')->filter()->all())->get()->keyBy('product_id') : collect()]);
    }

    private function address(ShopOrder $order): ?string
    {
        $to = $order->delivery;

        return $to === null ? null : collect([$to['name'], $to['street'] ?? '', trim(($to['postcode'] ?? '').' '.($to['city'] ?? '')), $to['region'] ?? '', $order->pickup === null ? \Locale::getDisplayRegion('-'.$to['country'], 'en') : ''])->filter()->join("\n");
    }

    /** @return array{carrier_name: string|null, tracking: string|null, weight_grams?: int|null, cost_minor?: int|null, cost_currency?: string|null} */
    private function typed(Request $request): array
    {
        $request->merge(['cost' => Money::typed($request->input('cost'), (string) (is_string($in = $request->input('cost_currency')) ? $in : ''))]);
        $line = ['nullable', 'string', 'not_regex:/[\x00-\x1F\x7F]/'];
        $data = $request->validate(['carrier_name' => ['max:80', ...$line], 'tracking' => ['max:200', ...$line], 'weight' => ['nullable', function (string $at, mixed $value, Closure $fail): void {
            if (! Load::typed($value)) {
                $fail('Write the weight in kilograms, like 0.5 or 2.');
            }
        }], 'cost' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'], 'cost_currency' => ['nullable', Rule::in(array_keys(Money::WORLD))]], ['cost.*' => 'Write the price like 39.99.']);
        $cost = isset($data['cost'], $data['cost_currency']) ? Money::minor($data['cost']) : null;

        // What a form did not ask for stays as it is.
        return ['carrier_name' => $data['carrier_name'] ?? null, 'tracking' => $data['tracking'] ?? null] + ($request->has('weight') ? ['weight_grams' => Load::typed($data['weight'] ?? '')] : [])
            + ($request->has('cost_currency') && Gate::allows('shop.money') ? ['cost_minor' => $cost, 'cost_currency' => $cost === null ? null : $data['cost_currency']] : []);
    }

    private function said(ShopOrder $order, bool $told): string
    {
        return ($order->pickup === null ? 'Sent.' : 'Ready to collect.').' '.($told ? 'We emailed the buyer.' : 'But the email to the buyer did not leave. Tell them yourself.');
    }

    private function allow(): void
    {
        abort_unless(Parcels::isOn(), 404);
        Gate::authorize('shop.send');
    }

    private function back(ShopOrder $order, string $message): RedirectResponse
    {
        return (Gate::allows('shop.orders') ? redirect()->route('admin.shop.order', $order) : redirect()->back())->with('message', $message);
    }
}
