<?php

namespace App\Models;

use App\Enums\StatutAttachement;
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
        'chantier_id', 'numero', 'date_attachement', 'controleur', 'observations', 'statut',
        'montant_cumule', 'montant_periode', 'avancement', 'saisi_par', 'valide_par', 'valide_le',
    ];

    protected function casts(): array
    {
        return [
            'statut' => StatutAttachement::class,
            'date_attachement' => 'date',
            'valide_le' => 'datetime',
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

    /** Dernier attachement validé antérieur à celui-ci (base de calcul de la période). */
    public function precedent(): ?self
    {
        return self::query()->valides()->where('chantier_id', $this->chantier_id)
            ->where('numero', '<', $this->numero)->orderByDesc('numero')->first();
    }
}
