<?php

namespace App\Models;

use App\Enums\StatutAttachement;
use App\Enums\StatutDecompte;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Attachement : constat des quantités réalisées (cumulées depuis le début) pour chaque poste du devis.
 * Une fois validé, il est figé et sert de base au décompte.
 */
class Attachement extends Model
{
    protected $fillable = [
        'chantier_id', 'numero', 'date_attachement', 'controleur', 'observations', 'motif_depassement', 'statut',
        'montant_cumule', 'montant_periode', 'avancement', 'avenants_ids', 'saisi_par', 'valide_par', 'valide_le',
    ];

    protected function casts(): array
    {
        return [
            'statut' => StatutAttachement::class,
            'date_attachement' => 'date',
            'valide_le' => 'datetime',
            'avenants_ids' => 'array',
            'montant_cumule' => 'decimal:2',
            'montant_periode' => 'decimal:2',
            'avancement' => 'decimal:2',
        ];
    }

    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(AttachementLigne::class);
    }

    public function decomptes(): HasMany
    {
        return $this->hasMany(Decompte::class);
    }

    /** Décompte en cours pour cet attachement (un décompte rejeté libère l'attachement). */
    public function decompteActif(): ?Decompte
    {
        return $this->decomptes->firstWhere(fn (Decompte $d) => $d->statut !== StatutDecompte::Rejete);
    }

    /** Avenants à prendre en compte : ceux de la validation si elle est faite, sinon tous les avenants signés. */
    public function avenantsPrisEnCompte(): ?array
    {
        return $this->estValide() ? ($this->avenants_ids ?? []) : null;
    }

    public function validePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'valide_par');
    }

    public function saisiPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }

    public function scopeValides(Builder $query): Builder
    {
        return $query->where('statut', StatutAttachement::Valide);
    }

    public function estValide(): bool
    {
        return $this->statut === StatutAttachement::Valide;
    }

    /** @return array<int,float> devis_ligne_id => quantité cumulée */
    public function quantites(): array
    {
        return $this->lignes()->pluck('quantite_cumulee', 'devis_ligne_id')->map(fn ($q) => (float) $q)->all();
    }

    /** @return array<int,array{cumul: float, sites: array<int,float>, observation: ?string}> devis_ligne_id => détail */
    public function details(): array
    {
        return $this->lignes()->get()->mapWithKeys(fn (AttachementLigne $l) => [$l->devis_ligne_id => [
            'cumul' => (float) $l->quantite_cumulee,
            'sites' => array_map('floatval', $l->quantites_sites ?? []),
            'observation' => $l->observation,
        ]])->all();
    }

    /** Dernier attachement validé antérieur à celui-ci (base de calcul de la période). */
    public function precedent(): ?self
    {
        return self::query()->valides()->where('chantier_id', $this->chantier_id)
            ->where('numero', '<', $this->numero)->orderByDesc('numero')->first();
    }
}
