<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Moves approved derivatives (never the original) from private staging to the public disk. */
class MediaPublisher
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    /**
     * Single-editor mode (NEWSROOM_INDEPENDENT_APPROVAL=false): an editor's own action on an image
     * (uploading it with full details, completing its details, choosing it as a cover) counts as approval,
     * so a one-person newsroom is not asked to approve itself in a separate step.
     */
    public static function singleEditorApproves(User $user): bool
    {
        return ! config('newsroom.independent_approval') && $user->canAccess('media.approve');
    }

    public function approve(Media $media, User $approver): Media
    {
        if (! $media->canBeApproved()) {
            $reasons = [];
            if ($media->status !== Media::STAGING) {
                $reasons[] = 'it is not awaiting approval';
            }
            if (! in_array($media->scan_status, ['clean'], true) && ! ($media->scan_status === 'unavailable' && config('media.allow_unscanned'))) {
                $reasons[] = 'it has not passed a malware scan ('.$media->scan_status.')';
            }
            foreach (['alt' => 'alt text', 'credit' => 'a credit', 'license' => 'licence/rights information'] as $field => $label) {
                if (blank($media->{$field})) {
                    $reasons[] = 'it needs '.$label;
                }
            }
            throw ValidationException::withMessages(['media' => 'This image cannot be approved: '.implode('; ', $reasons).'.']);
        }

        $private = Storage::disk('local');
        $public = Storage::disk('public');
        $published = [];
        foreach ($media->variants as $variant) {
            $target = 'media/'.$media->uuid.'/'.basename($variant['path']);
            $public->put($target, $private->get($variant['path']), 'public');
            $published[] = array_merge($variant, ['path' => $target]);
        }

        $media->forceFill([
            'status' => Media::APPROVED,
            'variants' => $published,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ])->save();

        $this->audit->record('media.approved', $media, [], $approver);
        $this->cache->bump();

        return $media;
    }

    public function reject(Media $media, User $actor, string $reason): void
    {
        Storage::disk('local')->deleteDirectory($media->stagingPath());
        $media->forceFill(['status' => Media::REJECTED, 'rejection_reason' => $reason, 'variants' => []])->save();
        $this->audit->record('media.rejected', $media, ['reason' => mb_substr($reason, 0, 200)], $actor);
    }
}
