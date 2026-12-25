<?php

namespace App\Services\Shop\Suppliers;

use App\Models\ProductionJob;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Support\Csv;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The order as a table for the supplier. It never holds a buyer's email address or what the buyer paid. */
final class SupplierOrderSheet
{
    /** @param  bool  $buyer  whether the person who asks may see where a parcel for a buyer goes */
    public function csv(SupplierOrder $order, bool $buyer): StreamedResponse
    {
        $to = str_replace("\n", ', ', (string) self::sendTo($order, $buyer));
        $rows = [['Order', 'Your code', 'Our code', 'Product', 'Size', 'Colour', 'Pieces', 'How', 'Printed where', 'Print it on', 'Neck label', 'Packing', 'Note', 'Send to']];
        foreach ($order->lines as $line) {
            $jobs = $order->jobs->filter(fn (ProductionJob $job) => $job->item_id === $line->item_id && $job->again_of === $line->again_of && $job->status !== 'cancelled');
            $rows[] = $this->row($order, $line, $jobs->first(), $to);
        }

        return Csv::download('order-'.$order->number().'.csv', $rows);
    }

    /** @return list<mixed> */
    private function row(SupplierOrder $order, SupplierOrderLine $line, ?ProductionJob $job, string $to): array
    {
        $where = $job === null ? '' : (implode('; ', $job->printed()) ?: (string) $job->positions);

        return [$order->number(), $line->their_code, $line->sku, $line->name, $line->option, $job->colour ?? $line->product?->colour, $line->quantity, $job?->method === null ? null : ProductionJob::METHODS[$job->method] ?? $job->method,
            $where, $job?->blank, $job?->neck_label, $job?->packaging, trim($order->note."\n".$job?->note), $to];
    }

    /** Null when nobody wrote an address yet, or the person may not see it. */
    public static function sendTo(SupplierOrder $order, bool $buyer): ?string
    {
        return $order->ship_to === 'buyer' ? ($buyer && $order->showsBuyer() ? $order->parcelTo() : null) : Supply::address();
    }
}
