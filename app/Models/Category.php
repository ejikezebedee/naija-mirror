<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $fillable = ['parent_id', 'name', 'slug', 'description', 'position'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position');
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }

    public function isPolitics(): bool
    {
        return $this->slug === 'politics';
    }

    public function isPoliticsTopic(): bool
    {
        return $this->parent_id !== null && $this->parent?->slug === 'politics';
    }

    public function url(): string
    {
        if ($this->isPolitics()) {
            return route('politics');
        }
        // The Podcast section has its own hub with players and the podcast feed.
        if ($this->slug === 'podcast' && $this->parent_id === null) {
            return route('podcast');
        }
        // The Autonomist Movements section has its own hub with the reference list of movements (global coverage).
        if ($this->slug === \App\Support\Coverage::MOVEMENTS_SECTION && $this->parent_id === null) {
            return route('movements');
        }
        // The Accountability section is the Government Accountability Centre's hub.
        if ($this->slug === 'accountability' && $this->parent_id === null) {
            return route('accountability');
        }

        // Transfer Mirror has its own pages at /football; while it is switched off, its links lead to Sport.
        if (\App\Support\TransferMirror::covers($this)) {
            $parent = $this->parent;

            return \App\Support\TransferMirror::enabled() || ! $parent instanceof self ? route('football') : $parent->url();
        }

        return $this->isPoliticsTopic() ? route('politics.topic', $this->slug) : route('section', $this->slug);
    }
}
