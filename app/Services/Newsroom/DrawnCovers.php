<?php

namespace App\Services\Newsroom;

use App\Models\Media;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Media\MalwareScanner;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Support\StoryCover;
use Illuminate\Http\UploadedFile;

/**
 * POST /media/cover: a cover drawn by this server (StoryCover) for a story without a free photo. The caller sends only
 * the headline and the desk, never a picture. The drawing goes through the normal image pipeline (scan, re-encoding,
 * approval). The same headline and desk give the same picture, which is stored once; one an editor rejected is not
 * offered again.
 */
class DrawnCovers
{
    public function __construct(
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
        private readonly MalwareScanner $scanner,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{media: Media, created: bool}
     *
     * @throws NewsroomRefusal
     */
    public function make(string $headline, string $desk, User $system): array
    {
        if (($problem = TextChecks::plainTextProblem($headline)) !== null) {
            throw new NewsroomRefusal('The headline is shown as plain text, but '.$problem.'.', 'text_refused');
        }
        if (! StoryCover::drawable($headline)) {
            throw new NewsroomRefusal('This headline has letters the cover cannot show.', 'not_drawable');
        }
        $bytes = StoryCover::png($headline, $desk);
        $same = Media::query()->where('sha256', hash('sha256', $bytes))->where('uploaded_by', $system->id)->oldest('id')->get();
        if ($same->contains('status', Media::REJECTED)) {
            throw new NewsroomRefusal('An editor rejected this cover before; it is not offered again.', 'previously_rejected', 409);
        }

        $path = tempnam(sys_get_temp_dir(), 'nm-cover-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException('Could not write a temporary file for the cover.');
        }
        try {
            $media = $same->first();
            $created = $media === null;
            if ($created) {
                $media = $this->ingestor->ingest(new UploadedFile($path, 'cover-'.$desk.'.png', 'image/png', null, true), $system,
                    ['alt' => StoryCover::alt($desk), 'credit' => 'The Naija Mirror', 'license' => StoryCover::LICENCE]);
                $this->audit->record('newsroom.cover_drawn', $media, ['desk' => $desk], $system);
            } elseif ($media->status === Media::STAGING && $media->scan_status !== 'clean') {
                $scan = $this->scanner->scan($path);
                $media->forceFill(['scan_status' => $scan['status'], 'scan_detail' => $scan['detail']])->save();
            }
        } finally {
            @unlink($path);
        }
        if ($media->status === Media::STAGING && $media->canBeApproved()) {
            $media = $this->publisher->approve($media, $system);
        }

        return ['media' => $media, 'created' => $created];
    }

    /** Whether this picture is one of our own drawings (the gates accept its licence only then). */
    public static function isOurs(Media $media): bool
    {
        return $media->license === StoryCover::LICENCE && blank($media->source_url) && $media->mime === 'image/png';
    }
}
