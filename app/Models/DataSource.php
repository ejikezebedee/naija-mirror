<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class DataSource extends Model
{
    protected $fillable = ['source_name', 'url', 'document_title', 'retrieved_on', 'note'];

    protected function casts(): array
    {
        return ['retrieved_on' => 'date'];
    }

    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }
}
