<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tag extends Model
{
    protected $fillable = ['name', 'slug', 'description'];

    public function articles(): BelongsToMany
    {
        return $this->belongsToMany(Article::class);
    }

    public function url(): string
    {
        // A topic named after a place the site follows is that place's country page (config/coverage.php).
        if (\App\Support\Coverage::isCountry($this->slug)) {
            return route('country', $this->slug);
        }

        return route('tag', $this->slug);
    }
}
