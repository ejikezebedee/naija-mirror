<?php

namespace App\Enums;

/**
 * Newsroom roles. Permissions are declared once here and enforced through Gate
 * abilities (see AppServiceProvider) and model policies. 'reader' has no access.
 */
enum Role: string
{
    case Owner = 'owner';
    case Administrator = 'administrator';
    case Editor = 'editor';
    case Author = 'author';
    case FactChecker = 'fact_checker';
    case Analyst = 'analyst';
    case Reader = 'reader';

    /** @var array<string, list<string>> ability => roles */
    public const PERMISSIONS = [
        'newsroom.access' => ['owner', 'administrator', 'editor', 'author', 'fact_checker', 'analyst'],
        'articles.library' => ['owner', 'administrator', 'editor', 'fact_checker', 'analyst'],
        'articles.create' => ['owner', 'administrator', 'editor', 'author'],
        'articles.edit-any' => ['owner', 'administrator', 'editor'],
        'articles.approve' => ['owner', 'administrator', 'editor'],
        'articles.publish' => ['owner', 'administrator', 'editor'],
        'articles.fact-check' => ['owner', 'administrator', 'editor', 'fact_checker'],
        'articles.verify-sources' => ['owner', 'administrator', 'editor', 'fact_checker'],
        'articles.live' => ['owner', 'administrator', 'editor', 'author'],
        'media.upload' => ['owner', 'administrator', 'editor', 'author'],
        'media.approve' => ['owner', 'administrator', 'editor'],
        'taxonomy.manage' => ['owner', 'administrator', 'editor'],
        'politics.manage' => ['owner', 'administrator', 'editor'],
        'politics.verify' => ['owner', 'administrator', 'editor', 'fact_checker'],
        'analytics.view' => ['owner', 'administrator', 'editor', 'analyst'],
        'seo.manage' => ['owner', 'administrator', 'editor'],
        'audit.view' => ['owner', 'administrator'],
        'staff.manage' => ['owner', 'administrator'],
        'settings.manage' => ['owner', 'administrator'],
        'integrations.manage' => ['owner'],
        'audience.manage' => ['owner', 'administrator', 'editor'],
        'enquiries.manage' => ['owner', 'administrator', 'editor'],
    ];

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Administrator => 'Administrator',
            self::Editor => 'Editor',
            self::Author => 'Author',
            self::FactChecker => 'Fact-checker',
            self::Analyst => 'Analyst',
            self::Reader => 'No newsroom access',
        };
    }

    public function can(string $ability): bool
    {
        return in_array($this->value, self::PERMISSIONS[$ability] ?? [], true);
    }

    public function isStaff(): bool
    {
        return $this->can('newsroom.access');
    }

    /** Roles a given role may assign to others. Only owners may create owners or administrators. */
    public static function assignableBy(self $actor): array
    {
        return match ($actor) {
            self::Owner => [self::Owner, self::Administrator, self::Editor, self::Author, self::FactChecker, self::Analyst, self::Reader],
            self::Administrator => [self::Editor, self::Author, self::FactChecker, self::Analyst, self::Reader],
            default => [],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $role) => $role->value, self::cases());
    }
}
