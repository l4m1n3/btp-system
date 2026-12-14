<?php

namespace App\Models;

use App\Services\Devis\CalculDevis;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Devis quantitatif et estimatif (DQE) d'un chantier. */
class Devis extends Model
{
    protected $table = 'devis';

    protected $fillable = ['chantier_id', 'intitule', 'taux_tva', 'fichier_source', 'total_fichier', 'importe_par'];

    protected function casts(): array
    {
        return ['taux_tva' => 'decimal:2', 'total_fichier' => 'decimal:2'];
    }

    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(DevisLigne::class)->orderBy('ordre');
    }

    public function postes(): HasMany
    {
        return $this->hasMany(DevisLigne::class)->where('type', DevisLigne::POSTE);
    }

    /** Montant HT total du devis (somme quantité × prix unitaire des postes). */
    public function totalHt(): float
    {
        $lignes = $this->relationLoaded('lignes') ? $this->lignes : $this->lignes()->get();

        return $lignes->where('type', DevisLigne::POSTE)->sum(fn (DevisLigne $l) => $l->montant);
    }

    /**
     * Calcule le tableau devis / réalisé.
     *
     * @param  array<int,float|string|null>  $quantites  devis_ligne_id => quantité cumulée réalisée
     * @param  array<int,float|string|null>  $precedentes  idem pour l'attachement validé précédent
     */
    public function calculer(array $quantites = [], array $precedentes = []): CalculDevis
    {
        $lignes = $this->relationLoaded('lignes') ? $this->lignes : $this->lignes()->get();

        return new CalculDevis($lignes, $quantites, $precedentes);
    }

    /** Le devis ne peut plus être remplacé ni modifié dès qu'un attachement a été validé. */
    public function estVerrouille(): bool
    {
        return $this->chantier->attachements()->where('statut', 'valide')->exists();
    }
}
