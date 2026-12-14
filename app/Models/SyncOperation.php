<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Saisie hors-ligne déjà synchronisée (garantit qu'elle n'est traitée qu'une fois). */
class SyncOperation extends Model
{
    protected $fillable = ['uuid', 'user_id', 'type', 'resultat', 'saisi_le'];

    protected function casts(): array
    {
        return ['resultat' => 'array', 'saisi_le' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
