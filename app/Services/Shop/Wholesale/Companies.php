<?php

namespace App\Services\Shop\Wholesale;

use App\Mail\ShopCompanyNews;
use App\Models\Setting;
use App\Models\ShopCompany;
use App\Models\ShopCompanyOrder;
use App\Models\ShopCompanyPerson;
use App\Models\ShopQuote;
use App\Models\ShopQuoteLine;
use App\Services\NewsroomNotifier;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Who buys for which company. A person is always the session's own account, never something a form sent. */
final class Companies
{
    /** The owner's words for companies. Without them no buyer sees any of this. */
    public const WORDS = 'shop.wholesale.words';

    /** People in one company. */
    public const PEOPLE = 20;

    public function __construct(private readonly NewsroomNotifier $notifier) {}

    public static function ready(): bool
    {
        return Tables::ready('shop_company_orders');
    }

    public static function isOpen(): bool
    {
        return self::ready() && ShopSwitch::Wholesale->isOn() && self::words() !== null && Shop::enabled();
    }

    public static function words(): ?string
    {
        $words = Setting::get(self::WORDS);

        return is_string($words) && trim($words) !== '' ? $words : null;
    }

    public static function person(?string $reader): ?ShopCompanyPerson
    {
        return $reader === null || ! self::ready() ? null : ShopCompanyPerson::query()->with('company')->where('email_hash', $reader)->first();
    }

    /** Company prices have no points on top. */
    public static function isOrder(int $order): bool
    {
        return self::ready() && ShopCompanyOrder::query()->where('order_id', $order)->exists();
    }

    /**
     * Once for each account, however often it is sent. Somebody who was refused can ask again.
     *
     * @param  array<string, string>  $details
     * @return bool whether this is a new request
     */
    public function ask(string $reader, string $email, string $person, string $company, array $details): bool
    {
        $new = DB::transaction(function () use ($reader, $email, $person, $company, $details): ?ShopCompany {
            $known = ShopCompanyPerson::query()->where('email_hash', $reader)->lockForUpdate()->first();
            if ($known !== null && ! ($known->is_main && $known->company->status === ShopCompany::REFUSED)) {
                return null;
            }
            $values = ['name' => $company, 'details' => $details, 'status' => ShopCompany::ASKED, 'answer' => null, 'answered_at' => null];
            if ($known !== null) {
                $known->update(['name' => $person]);
                $known->company->update($values);

                return $known->company;
            }
            $one = ShopCompany::query()->create($values);
            $one->people()->create(['email_hash' => $reader, 'email' => $email, 'name' => $person, 'is_main' => true, 'may_order' => true]);

            return $one;
        }, 3);
        if ($new !== null) {
            rescue(fn () => $this->notifier->toAbility('shop.settings', 'shop', 'A company asks to buy many pieces: '.$new->name, route('admin.shop.company', $new)));
        }

        return $new !== null;
    }

    public function askedForPrice(ShopQuote $quote): void
    {
        rescue(fn () => $this->notifier->toAbility('shop.settings', 'shop', $quote->company->name.' asks for a price: '.$quote->number(), route('admin.shop.quote', $quote)));
    }

    /** An answer to something they asked. Nothing is ever sent to them otherwise. */
    public static function tell(?ShopCompanyPerson $person, string $subject, string $text, ?string $answer, string $url): bool
    {
        return $person !== null && rescue(function () use ($person, $subject, $text, $answer, $url): bool {
            Mail::to($person->email)->send(new ShopCompanyNews($subject, $text, $answer, $url));

            return true;
        }, false);
    }

    /** Somebody deletes their account. The company stays while it has other people; the last one takes it along. The orders stay in the books. */
    public static function forgetBuyer(string $reader): void
    {
        if (! self::ready()) {
            return;
        }
        DB::transaction(function () use ($reader): void {
            $person = ShopCompanyPerson::query()->where('email_hash', $reader)->lockForUpdate()->first();
            if ($person === null) {
                return;
            }
            $company = ShopCompany::query()->whereKey($person->company_id)->lockForUpdate()->firstOrFail();
            ShopQuote::query()->where('person_id', $person->id)->update(['words' => null]);
            if ($person->is_main) {
                // Their phone number and their own words. Numbers and address are those of the company.
                $company->update(['details' => array_diff_key($company->details ?? [], ['phone' => 1, 'words' => 1])]);
            }
            $person->delete();
            $next = $company->people()->reorder()->orderByDesc('may_order')->orderBy('id')->first();
            if ($next === null) {
                $company->delete();
            } elseif ($person->is_main) {
                $next->update(['is_main' => true]);
            }
        }, 3);
    }

    /** @return array<string, mixed>|null for the download in their account */
    public static function exported(string $reader): ?array
    {
        $person = self::person($reader);

        return $person === null ? null : ['name' => $person->name, 'email' => $person->email, 'you_look_after_the_people' => $person->is_main, 'you_may_order' => $person->may_order,
            'company' => $person->company->name, 'status' => $person->company->status, 'what_the_company_told_us' => $person->is_main ? $person->company->details : null, 'our_answer' => $person->company->answer,
            'offers_you_asked_for' => ShopQuote::query()->with('lines')->where('person_id', $person->id)->orderBy('id')->get()->map(fn (ShopQuote $q) => ['number' => $q->number(), 'asked' => $q->created_at->toAtomString(), 'words' => $q->words, 'status' => $q->status,
                'pieces' => $q->lines->map(fn (ShopQuoteLine $l) => ['name' => $l->name, 'size' => $l->option, 'quantity' => $l->quantity])->all()])->all()];
    }

    /** What a company told us goes 13 months after we said no, closed its account, or got a request nobody answered. */
    public static function prune(): void
    {
        if (self::ready()) {
            $before = now()->subMonthsNoOverflow(13);
            ShopCompany::query()->where(fn ($q) => $q->whereIn('status', [ShopCompany::REFUSED, ShopCompany::CLOSED])->where('answered_at', '<', $before))
                ->orWhere(fn ($q) => $q->where('status', ShopCompany::ASKED)->where('updated_at', '<', $before))->delete();
        }
    }
}
