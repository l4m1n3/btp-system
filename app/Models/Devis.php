<?php

namespace App\Models;

use App\Services\Devis\CalculDevis;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Devis quantitatif et estimatif (DQE) d'un chantier. */
class Devis extends Model
{
    protected $table = 'devis';

    private bool $avenantsAppliques = false;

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

    /** Sites d'exécution (vide = quantités saisies directement en cumul). */
    public function sites(): HasMany
    {
        return $this->hasMany(DevisSite::class)->orderBy('ordre')->orderBy('id');
    }

    /** TVA arrondie au franc sur un montant HT. */
    public function tva(float $ht): float
    {
        return round($ht * (float) $this->taux_tva / 100);
    }

    public function ttc(float $ht): float
    {
        return $ht + $this->tva($ht);
    }

    /** « 19 », « 19,5 ». */
    public function tauxTvaTexte(): string
    {
        return rtrim(rtrim(number_format((float) $this->taux_tva, 2, ',', ''), '0'), ',');
    }

    public function avenantLignes(): HasMany
    {
        return $this->hasMany(AvenantLigne::class);
    }

    /**
     * Charge les lignes du devis avec les quantités des avenants signés. Les modèles obtenus servent au calcul
     * et à l'affichage seulement : en base, le devis garde ses quantités initiales.
     *
     * @param  list<int>|null  $avenants  avenants à prendre en compte ; null = tous les avenants signés
     */
    public function appliquerAvenants(?array $avenants = null): self
    {
        $ajouts = $this->avenantLignes()->whereNotNull('devis_ligne_id')
            ->whereHas('avenant', fn ($q) => $q->signes())
            ->when($avenants !== null, fn ($q) => $q->whereIn('avenant_id', $avenants))
            ->get();
        $quantites = $ajouts->groupBy('devis_ligne_id')->map(fn ($g) => $g->sum(fn ($l) => (float) $l->quantite));
        $retenus = $ajouts->pluck('avenant_id')->unique()->all();

        $lignes = $this->lignes()->get()
            ->filter(fn (DevisLigne $l) => $l->avenant_id === null || in_array($l->avenant_id, $retenus, true))
            ->each(function (DevisLigne $l) use ($quantites) {
                if (isset($quantites[$l->id])) {
                    $l->quantite = round((float) $l->quantite + $quantites[$l->id], 3);
                    $l->modifiee_par_avenant = true;
                }
            })->values();
        $this->avenantsAppliques = true;

        return $this->setRelation('lignes', $lignes);
    }

    /** Taux de TVA du marché s'il diffère de celui du devis ; null si tout concorde. */
    public function tauxTvaMarcheDifferent(): ?float
    {
        $marche = $this->chantier->marche;

        return $marche && (float) $marche->taux_tva !== (float) $this->taux_tva ? (float) $marche->taux_tva : null;
    }

    /** Montant HT total du devis (somme quantité × prix unitaire des postes). */
    public function totalHt(): float
    {
        return $this->lignesCalcul()->where('type', DevisLigne::POSTE)->sum(fn (DevisLigne $l) => $l->montant);
    }

    /**
     * Calcule le tableau devis / réalisé.
     *
     * @param  array<int,float|string|null>  $quantites  devis_ligne_id => quantité cumulée réalisée
     * @param  array<int,float|string|null>  $precedentes  idem pour l'attachement validé précédent
     */
    public function calculer(array $quantites = [], array $precedentes = []): CalculDevis
    {
        return new CalculDevis($this->lignesCalcul(), $quantites, $precedentes);
    }

    private function lignesCalcul(): Collection
    {
        if (! $this->avenantsAppliques) {
            $this->appliquerAvenants();
        }

        return $this->lignes;
    }

    /** Le devis ne peut plus être remplacé ni modifié dès qu'un attachement est validé ou qu'un avenant est signé. */
    public function estVerrouille(): bool
    {
        return $this->chantier->attachements()->where('statut', 'valide')->exists()
            || $this->avenantLignes()->whereHas('avenant', fn ($q) => $q->signes())->exists();
    }
}
