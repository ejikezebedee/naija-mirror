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
        // A topic that stands for a place the site follows is that place's country page (config/coverage.php); a
        // topic that only shares the slug keeps its own page (Coverage::countryOfTag).
        $country = \App\Support\Coverage::countryOfTag($this);
        if ($country !== null) {
            return route('country', $country);
        }
        // A topic that cross-lists stories on Igbo News ("Igbo", "Igbo politics", ...) is that section's page.
        $igbo = \App\Support\IgboSection::sectionOfTag($this);
        if ($igbo !== null) {
            return route('section', $igbo);
        }
        // A topic that stands for a Nigerian state or the FCT is that state's page (config/nigeria.php).
        $state = \App\Support\NigerianStates::stateOfTag($this);
        if ($state !== null) {
            return route('nigeria.state', $state);
        }

        return route('tag', $this->slug);
    }
}
