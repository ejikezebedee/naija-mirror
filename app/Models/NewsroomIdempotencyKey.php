<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Idempotency-Key used by one token: the request it belongs to (route and body hash) and, once finished, the
 * stored response that a retry with the same key and body gets back.
 *
 * @property int $id
 * @property int $newsroom_token_id
 * @property string $idempotency_key
 * @property string $route
 * @property string $request_hash
 * @property int|null $status_code
 * @property string|null $response_body
 * @property Carbon|null $created_at
 * @property Carbon $expires_at
 */
class NewsroomIdempotencyKey extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['newsroom_token_id', 'idempotency_key', 'route', 'request_hash', 'status_code', 'response_body', 'expires_at'];

    protected function casts(): array
    {
        return ['status_code' => 'integer', 'expires_at' => 'datetime'];
    }
}
