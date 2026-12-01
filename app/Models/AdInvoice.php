<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An invoice record for an advertiser. The site does not take payments: an invoice is issued, and marked
 * paid with the bank or payment reference when the money arrives.
 *
 * @property int $id
 * @property string $number
 * @property int $advertiser_id
 * @property int|null $campaign_id
 * @property Carbon|null $period_from
 * @property Carbon|null $period_to
 * @property string $description
 * @property int $amount_kobo
 * @property string $vat_percent
 * @property string $currency
 * @property string $status
 * @property Carbon|null $issued_on
 * @property Carbon|null $due_on
 * @property Carbon|null $paid_on
 * @property string|null $payment_reference
 * @property-read Advertiser $advertiser
 * @property-read AdCampaign|null $campaign
 */
class AdInvoice extends Model
{
    public const STATUSES = ['draft' => 'Draft', 'issued' => 'Issued', 'paid' => 'Paid', 'void' => 'Cancelled'];

    protected $fillable = ['number', 'advertiser_id', 'campaign_id', 'period_from', 'period_to', 'description', 'amount_kobo',
        'vat_percent', 'currency', 'due_on', 'created_by'];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'issued_on' => 'date', 'due_on' => 'date', 'paid_on' => 'date', 'amount_kobo' => 'integer'];
    }

    /** @return BelongsTo<Advertiser, $this> */
    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class);
    }

    /** @return BelongsTo<AdCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class, 'campaign_id');
    }

    public function vatKobo(): int
    {
        return (int) round($this->amount_kobo * ((float) $this->vat_percent) / 100);
    }

    public function totalKobo(): int
    {
        return $this->amount_kobo + $this->vatKobo();
    }

    /** "NM-2026-0001": sequential per year. Call inside a transaction. */
    public static function nextNumber(): string
    {
        $prefix = 'NM-'.now()->format('Y').'-';
        $last = DB::table('ad_invoices')->where('number', 'like', $prefix.'%')->lockForUpdate()->orderByDesc('number')->value('number');
        $next = $last ? ((int) substr((string) $last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /** "₦1,250,000.00" from kobo. */
    public static function money(int $kobo): string
    {
        return '₦'.number_format($kobo / 100, 2);
    }
}
