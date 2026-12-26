<?php

namespace App\Http\Controllers\Public;

use App\Models\Product;
use App\Models\ShopFileRight;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Shop\Files\FileRights;
use App\Support\Rooms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The files people bought (App\Services\Shop\Files\FileRights). They have no public address; only a paid order opens them. */
final class ShopFileController
{
    /** The buyer's file; null when it is closed for them, and the page of the order says why. */
    public static function send(Request $request, ShopOrder $order, ShopOrderItem $item, bool $byLink = false): ?BinaryFileResponse
    {
        $rights = app(FileRights::class);
        $access = $rights->of($order, $item);
        abort_if($access?->file === null || ! Storage::disk('local')->exists($access->file['file_path']), 404);
        $answer = self::answer($access->file);
        // What the answer will really be decides, not what the browser asked for: a range that is not understood gives the whole file.
        $ready = (clone $answer)->prepare($request);
        if (! $request->isMethod('HEAD') && $ready->getStatusCode() !== 416) {
            $access = $rights->take($order, $item, $byLink, $ready->getStatusCode() === 206 && ! str_starts_with((string) $ready->headers->get('Content-Range'), 'bytes 0-'));
            abort_if($access?->file === null, 404);
            // A new version that came in this moment is the one that was counted.
            $answer = self::answer($access->file);
        }

        return $access->isOpen() ? $answer : null;
    }

    /** @param  array{file_path: string, file_name: string, file_size: int}  $file */
    private static function answer(array $file): BinaryFileResponse
    {
        return response()->download(Storage::disk('local')->path($file['file_path']), $file['file_name'], ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The link for another device. It ends by itself and does not show the order. */
    public function file(Request $request, ShopFileRight $right): BinaryFileResponse
    {
        $order = ShopOrder::query()->findOrFail($right->item->order_id);

        return self::send($request, $order, $right->item, true) ?? abort(404);
    }

    public function link(ShopOrder $order, ShopOrderItem $item, FileRights $rights): RedirectResponse
    {
        abort_unless(FileRights::ready() && $rights->of($order, $item)?->isOpen() === true, 404);
        $until = now()->addHours(FileRights::LINK_HOURS);

        return redirect()->route('shop.order', $order->uuid)->with('file_link', ['item' => $item->id, 'until' => $until->format('j F Y, H:i').' UTC',
            'url' => URL::temporarySignedRoute('shop.file', $until, ['right' => $rights->right($item)->uuid])]);
    }

    /** Emails about new versions of this file: only when the buyer asks for them here, and until they say stop. */
    public function news(Request $request, ShopOrder $order, ShopOrderItem $item, FileRights $rights): RedirectResponse
    {
        $access = FileRights::ready() ? $rights->of($order, $item) : null;
        abort_if($access === null, 404);
        $tell = $request->validate(['tell' => ['required', 'boolean']])['tell'];
        abort_if($tell && (! FileRights::isOn() || ! $access->isOpen()), 404);
        // They have seen the version that is here now.
        $rights->right($item)->update($tell ? ['tell' => true, 'told_number' => $access->version?->number] : ['tell' => false]);

        return redirect()->route('shop.order', $order->uuid);
    }

    /** Some pages or a picture the owner chose. Everyone may open it, as long as the product is on show. */
    public function preview(string $slug): BinaryFileResponse
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $product = Product::query()->onSale()->where('slug', $slug)->firstOrFail();
        $rule = FileRights::rule($product);
        abort_if($rule?->preview_path === null || ! Storage::disk('local')->exists($rule->preview_path), 404);
        $type = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($rule->preview_path, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return response()->file(Storage::disk('local')->path($rule->preview_path), ['Content-Type' => $type, 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }
}
