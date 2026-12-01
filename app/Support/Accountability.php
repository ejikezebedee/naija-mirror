<?php

namespace App\Support;

/** Shared lists and formatting for the Government Accountability Centre. */
final class Accountability
{
    public const STATES = [
        'Federal' => 'Federal Government', 'FCT' => 'Federal Capital Territory', 'Abia' => 'Abia', 'Adamawa' => 'Adamawa',
        'Akwa Ibom' => 'Akwa Ibom', 'Anambra' => 'Anambra', 'Bauchi' => 'Bauchi', 'Bayelsa' => 'Bayelsa', 'Benue' => 'Benue',
        'Borno' => 'Borno', 'Cross River' => 'Cross River', 'Delta' => 'Delta', 'Ebonyi' => 'Ebonyi', 'Edo' => 'Edo',
        'Ekiti' => 'Ekiti', 'Enugu' => 'Enugu', 'Gombe' => 'Gombe', 'Imo' => 'Imo', 'Jigawa' => 'Jigawa', 'Kaduna' => 'Kaduna',
        'Kano' => 'Kano', 'Katsina' => 'Katsina', 'Kebbi' => 'Kebbi', 'Kogi' => 'Kogi', 'Kwara' => 'Kwara', 'Lagos' => 'Lagos',
        'Nasarawa' => 'Nasarawa', 'Niger' => 'Niger', 'Ogun' => 'Ogun', 'Ondo' => 'Ondo', 'Osun' => 'Osun', 'Oyo' => 'Oyo',
        'Plateau' => 'Plateau', 'Rivers' => 'Rivers', 'Sokoto' => 'Sokoto', 'Taraba' => 'Taraba', 'Yobe' => 'Yobe', 'Zamfara' => 'Zamfara',
    ];

    public const SECTORS = [
        'roads' => 'Roads and bridges', 'education' => 'Education', 'health' => 'Health', 'water' => 'Water and sanitation',
        'power' => 'Power and energy', 'housing' => 'Housing', 'agriculture' => 'Agriculture', 'transport' => 'Transport',
        'security' => 'Security', 'social' => 'Social welfare', 'governance' => 'Governance', 'other' => 'Other',
    ];

    /** The three sector trackers named in the plan. */
    public const TRACKERS = ['roads' => 'Road infrastructure', 'education' => 'Education tracker', 'health' => 'Healthcare tracker'];

    public const PROJECT_STATUSES = [
        'announced' => 'Announced', 'awarded' => 'Contract awarded', 'ongoing' => 'Work ongoing', 'stalled' => 'Stalled',
        'completed' => 'Completed', 'abandoned' => 'Abandoned', 'unknown' => 'Status unclear',
    ];

    public const COMMITMENT_STATUSES = [
        'not_started' => 'Not started', 'in_progress' => 'In progress', 'kept' => 'Kept', 'partly_kept' => 'Partly kept',
        'broken' => 'Broken', 'unverifiable' => 'Cannot be verified yet',
    ];

    public const REPORT_STATUSES = [
        'new' => 'New', 'checking' => 'Being checked', 'verified' => 'Verified by our reporters', 'rejected' => 'Not confirmed', 'duplicate' => 'Duplicate',
    ];

    /** "₦1.2bn", "₦450m", "₦75,000" (or "—"). */
    public static function naira(?int $amount): string
    {
        if ($amount === null) {
            return '—';
        }

        return match (true) {
            $amount >= 1_000_000_000_000 => '₦'.self::trim($amount / 1_000_000_000_000).'trn',
            $amount >= 1_000_000_000 => '₦'.self::trim($amount / 1_000_000_000).'bn',
            $amount >= 1_000_000 => '₦'.self::trim($amount / 1_000_000).'m',
            default => '₦'.number_format($amount),
        };
    }

    /** Share of $part in $whole as a whole percentage, or null when it cannot be computed. */
    public static function percent(?int $part, ?int $whole): ?int
    {
        return $part !== null && $whole ? (int) round(100 * $part / $whole) : null;
    }

    private static function trim(float $value): string
    {
        return rtrim(rtrim(number_format($value, $value < 10 ? 2 : 1), '0'), '.');
    }
}
