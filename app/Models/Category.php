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

        return $this->isPoliticsTopic() ? route('politics.topic', $this->slug) : route('section', $this->slug);
    }
}
