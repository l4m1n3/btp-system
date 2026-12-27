<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ligne d'avenant : quantité ajoutée à un poste du devis, ou prix nouveau. */
class AvenantLigne extends Model
{
    protected $fillable = [
        'avenant_id', 'devis_id', 'devis_ligne_id', 'parent_id', 'prix_nouveau', 'numero', 'designation', 'unite', 'quantite', 'prix_unitaire',
    ];

    protected function casts(): array
    {
        return ['quantite' => 'decimal:3', 'prix_unitaire' => 'decimal:2', 'prix_nouveau' => 'boolean'];
    }

    public function avenant(): BelongsTo
    {
        return $this->belongsTo(Avenant::class);
    }

    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class);
    }

    public function getMontantAttribute(): float
    {
        return round((float) $this->quantite * (float) $this->prix_unitaire, 2);
    }
}
