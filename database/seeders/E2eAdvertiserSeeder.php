<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\AdCampaign;
use App\Models\Advertiser;
use App\Models\User;
use App\Services\Security\Totp;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A throw-away advertiser account for the browser checks of the advertiser portal (tests/e2e/advertiser.spec.js).
 * Only on a local or testing installation: it refuses to run anywhere else. The password and authenticator secret
 * are generated fresh on every run and written to storage/framework/testing/e2e-advertiser.json (outside git) for the
 * Playwright sign-in; nothing is kept in code.
 */
class E2eAdvertiserSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The e2e advertiser account is only for local or testing installations.');
        }
        $advertiser = Advertiser::firstOrCreate(['name' => 'E2E Example Advertiser'], ['contact_email' => 'e2e-advertiser@example.invalid']);
        $password = Str::random(32);
        $secret = app(Totp::class)->generateSecret();
        $user = User::updateOrCreate(['email' => 'e2e-advertiser@example.invalid'], ['name' => 'E2E Advertiser', 'password' => $password, 'role' => Role::Advertiser->value]);
        $user->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => now(), 'mfa_last_used_step' => null, 'is_active' => true])->save();
        DB::table('advertiser_users')->updateOrInsert(['user_id' => $user->id], ['advertiser_id' => $advertiser->id, 'created_at' => now(), 'updated_at' => now()]);
        if (! AdCampaign::query()->where('advertiser_id', $advertiser->id)->exists()) {
            $campaign = new AdCampaign(['advertiser_id' => $advertiser->id, 'name' => 'E2E draft campaign', 'budget_kobo' => 5000000, 'weight' => 1, 'pricing' => 'cpm', 'rate_kobo' => 0, 'created_by' => $user->id]);
            $campaign->forceFill(['status' => 'draft', 'source' => 'portal'])->save();
        }

        $dir = storage_path('framework/testing');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($dir.'/e2e-advertiser.json', json_encode(['email' => $user->email, 'password' => $password, 'totp_secret' => $secret]));
        @chmod($dir.'/e2e-advertiser.json', 0600);
    }
}
