<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Shop\ShopFigures;
use App\Services\Shop\Today;
use App\Support\ShopSwitch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** The first page of a day in the shop. */
final class ShopTodayController
{
    public function __invoke(Request $request, Today $today, ShopFigures $figures): View
    {
        abort_unless(ShopSwitch::Today->isOn(), 404);
        abort_unless(Gate::any(['shop.orders', 'shop.manage']), 403);
        /** @var User $user */
        $user = $request->user();
        $day = now('UTC');

        return view('admin.shop.today', ['lines' => $today->lines($user),
            'sales' => Gate::allows('shop.money') ? ['Today' => $figures->totals($day->copy(), $day->copy()), 'Last 7 days' => $figures->totals($day->copy()->subDays(6), $day->copy())] : null,
            'did' => Gate::allows('audit.view') ? AuditLog::query()->with('user:id,name')->where('event', 'like', 'shop.%')->latest('id')->limit(15)->get() : null]);
    }
}
