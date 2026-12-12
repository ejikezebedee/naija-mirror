<?php

namespace App\Services\Comments;

use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentReport;

/** Retention rules for reader comments (scheduled daily as comments:prune). */
final class CommentRetention
{
    /** @return array{comments: int, reports: int, bans: int} */
    public static function prune(): array
    {
        $cutoff = now()->subDays(max(1, (int) config('comments.ip_retention_days', 90)));

        return [
            // fingerprint: the daily network code on comments sent through the earlier form (no longer written).
            'comments' => Comment::query()->where(fn ($q) => $q->whereNotNull('ip_hash')->orWhereNotNull('net_hash')->orWhereNotNull('fingerprint'))
                ->where('created_at', '<', $cutoff)->update(['ip_hash' => null, 'net_hash' => null, 'fingerprint' => null]),
            // A report keeps its reason; only the code that stopped one reader reporting twice goes.
            'reports' => CommentReport::query()->whereNotNull('reporter_hash')->where('created_at', '<', $cutoff)->update(['reporter_hash' => null]),
            'bans' => CommentBan::query()->whereNotNull('expires_at')->where('expires_at', '<', now())->delete(),
        ];
    }
}
