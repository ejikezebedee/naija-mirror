<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * External data provider connection (Search Console, GA4). Credentials are
 * encrypted with APP_KEY and hidden from serialisation.
 *
 * @property array<string, string>|null $credentials
 * @property \Illuminate\Support\Carbon|null $data_through
 * @property \Illuminate\Support\Carbon|null $last_synced_at
 * @property \Illuminate\Support\Carbon|null $connected_at
 */
class Integration extends Model
{
    protected $fillable = ['provider', 'status', 'credentials', 'property', 'account_label', 'connected_by', 'connected_at', 'last_synced_at', 'data_through', 'last_error'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'connected_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'data_through' => 'date',
        ];
    }

    public static function for(string $provider): self
    {
        return static::firstOrNew(['provider' => $provider], ['status' => 'disconnected']);
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected' && ! empty($this->credentials['refresh_token']);
    }
}
