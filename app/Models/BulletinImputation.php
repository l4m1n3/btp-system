<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jours d'un bulletin imputés à un chantier (chantier vide = siège). */
class BulletinImputation extends Model
{
    protected $fillable = ['bulletin_id', 'chantier_id', 'jours'];

    protected function casts(): array
    {
        return ['jours' => 'decimal:2'];
    }

    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class);
    }
}
