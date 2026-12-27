<?php

namespace App\Models;

use App\Enums\StatutAvenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Avenant à un marché : quantités en plus ou en moins, prix nouveaux, délai. Compte seulement une fois signé. */
class Avenant extends Model
{
    protected $fillable = ['marche_id', 'numero', 'date_avenant', 'objet', 'montant_ht', 'delai_jours', 'statut', 'cree_par', 'signe_par', 'signe_le'];

    protected function casts(): array
    {
        return [
            'statut' => StatutAvenant::class, 'date_avenant' => 'date', 'signe_le' => 'datetime',
            'montant_ht' => 'decimal:2', 'delai_jours' => 'integer',
        ];
    }

    public function marche(): BelongsTo
    {
        return $this->belongsTo(Marche::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(AvenantLigne::class)->orderBy('id');
    }

    public function scopeSignes(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('statut'), StatutAvenant::Signe);
    }

    public function estSigne(): bool
    {
        return $this->statut === StatutAvenant::Signe;
    }
}
