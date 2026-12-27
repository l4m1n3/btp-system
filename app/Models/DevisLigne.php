<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ligne de devis : un titre (chapitre / sous-chapitre) ou un poste (prix). */
class DevisLigne extends Model
{
    public const TITRE = 'titre';

    public const POSTE = 'poste';

    protected $table = 'devis_lignes';

    protected $fillable = [
        'devis_id', 'avenant_id', 'parent_id', 'type', 'niveau', 'numero', 'designation', 'description',
        'unite', 'quantite', 'prix_unitaire', 'ordre',
    ];

    protected function casts(): array
    {
        return ['quantite' => 'decimal:3', 'prix_unitaire' => 'decimal:2', 'niveau' => 'integer'];
    }

    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function estPoste(): bool
    {
        return $this->type === self::POSTE;
    }

    /** Quantité « pour mémoire » : non chiffrée au devis, payée seulement si réalisée. */
    public function estPm(): bool
    {
        return $this->estPoste() && $this->quantite === null;
    }

    public function getMontantAttribute(): float
    {
        return $this->estPoste() ? round((float) $this->quantite * (float) $this->prix_unitaire, 2) : 0.0;
    }
}
