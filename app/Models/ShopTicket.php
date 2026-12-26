<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A conversation between a buyer and the shop. App\Services\Shop\Care\Tickets is the only place that writes it.
 *
 * @property int $id
 * @property string $uuid the secret part of the buyer's link
 * @property string $number
 * @property string $email_hash
 * @property string $email
 * @property string|null $name
 * @property string $subject
 * @property int|null $order_id only when the number and the email address belonged together
 * @property int|null $return_id
 * @property string $source form, order, return or staff
 * @property string $status
 * @property string $priority
 * @property int|null $user_id the person in charge
 * @property bool|null $was_solved what the buyer said
 * @property \Illuminate\Support\Carbon $opened_at
 * @property \Illuminate\Support\Carbon|null $first_answer_at
 * @property \Illuminate\Support\Carbon|null $solved_at
 * @property \Illuminate\Support\Carbon|null $escalated_at
 * @property \Illuminate\Support\Carbon $last_message_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ShopOrder|null $order
 * @property-read ShopReturn|null $return
 * @property-read User|null $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopTicketMessage> $messages
 */
class ShopTicket extends Model
{
    public const NEW = 'new';

    public const OPEN = 'open';

    public const WAITING = 'waiting';

    public const SOLVED = 'solved';

    public const STATUSES = [self::NEW => 'New', self::OPEN => 'Open', self::WAITING => 'Waiting for the buyer', self::SOLVED => 'Solved'];

    public const PRIORITIES = ['urgent' => 'Urgent', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'];

    protected $fillable = ['uuid', 'number', 'email_hash', 'email', 'name', 'subject', 'order_id', 'return_id', 'source', 'status', 'priority', 'user_id', 'was_solved', 'opened_at', 'first_answer_at', 'solved_at', 'escalated_at', 'last_message_at'];

    protected $hidden = ['uuid', 'email', 'name', 'subject'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'name' => 'encrypted', 'subject' => 'encrypted', 'order_id' => 'integer', 'return_id' => 'integer', 'user_id' => 'integer', 'was_solved' => 'boolean', 'opened_at' => 'datetime', 'first_answer_at' => 'datetime', 'solved_at' => 'datetime', 'escalated_at' => 'datetime', 'last_message_at' => 'datetime'];
    }

    public static function freeNumber(): string
    {
        do {
            $number = 'T-'.substr(str_shuffle(str_repeat('ACDEFGHJKLMNPQRTUVWXY34679', 3)), 0, 6);
        } while (self::query()->where('number', $number)->exists());

        return $number;
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return BelongsTo<ShopReturn, $this> */
    public function return(): BelongsTo
    {
        return $this->belongsTo(ShopReturn::class, 'return_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ShopTicketMessage, $this> with our notes: never hand this to a buyer's page */
    public function messages(): HasMany
    {
        return $this->hasMany(ShopTicketMessage::class, 'ticket_id')->orderBy('id');
    }

    /** @return HasMany<ShopTicketMessage, $this> what the buyer may read */
    public function talk(): HasMany
    {
        return $this->messages()->whereIn('kind', [ShopTicketMessage::CUSTOMER, ShopTicketMessage::STAFF]);
    }

    /** One question after it was solved, asked until it is answered once. */
    public function asksWhetherSolved(): bool
    {
        return $this->status === self::SOLVED && $this->was_solved === null;
    }

    /** Where it stands, for the buyer. */
    public function said(): string
    {
        return match ($this->status) {
            self::SOLVED => 'Solved', self::WAITING => 'We answered', default => 'We are looking at it',
        };
    }
}
