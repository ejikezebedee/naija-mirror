<?php

namespace App\Models;

use App\Support\Accountability;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A reader's report about a public project or service, for independent checking by reporters.
 * Never published as submitted. Contact details are optional, encrypted, and removed after 90 days.
 *
 * @property int $id
 * @property string $reference
 * @property int|null $project_id
 * @property string $title
 * @property string $state
 * @property string|null $lga
 * @property string|null $place
 * @property string $description
 * @property string|null $reporter_name
 * @property string|null $contact
 * @property string $status
 * @property string|null $staff_note
 * @property int|null $handled_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read PublicProject|null $project
 * @property-read User|null $handler
 */
class CommunityReport extends Model
{
    /** Contact details are kept at most this long. */
    public const CONTACT_RETENTION_DAYS = 90;

    /** Reports that were not confirmed (or duplicates) are deleted after this long. */
    public const CLOSED_RETENTION_DAYS = 180;

    protected $fillable = ['reference', 'project_id', 'title', 'state', 'lga', 'place', 'description', 'reporter_name', 'contact', 'status', 'staff_note', 'handled_by', 'fingerprint'];

    protected $hidden = ['contact', 'fingerprint'];

    protected function casts(): array
    {
        return ['contact' => 'encrypted'];
    }

    /** @return BelongsTo<PublicProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(PublicProject::class);
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function statusLabel(): string
    {
        return Accountability::REPORT_STATUSES[$this->status] ?? $this->status;
    }

    /** Remove old contact details and old unconfirmed reports. @return array{contacts: int, deleted: int} */
    public static function prune(): array
    {
        $contacts = static::query()->whereNotNull('contact')->where('created_at', '<', now()->subDays(self::CONTACT_RETENTION_DAYS))->update(['contact' => null]);
        $deleted = static::query()->whereIn('status', ['rejected', 'duplicate'])->where('updated_at', '<', now()->subDays(self::CLOSED_RETENTION_DAYS))->delete();

        return ['contacts' => $contacts, 'deleted' => $deleted];
    }
}
