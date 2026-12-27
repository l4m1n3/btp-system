<?php

namespace App\Models;

use App\Enums\ModeRemuneration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Bulletin extends Model
{
    protected $fillable = [
        'periode_paie_id', 'employe_id', 'chantier_id', 'imputation_manuelle', 'mode_remuneration', 'salaire_base',
        'jours_travailles', 'jours_absence', 'salaire_du', 'heures_sup', 'montant_heures_sup',
        'total_primes', 'salaire_brut', 'total_avances', 'total_retenues', 'net_a_payer',
        'paye', 'date_paiement',
    ];

    protected function casts(): array
    {
        return [
            'mode_remuneration' => ModeRemuneration::class,
            'paye' => 'boolean',
            'imputation_manuelle' => 'boolean',
            'date_paiement' => 'date',
            'salaire_base' => 'decimal:2',
            'salaire_du' => 'decimal:2',
            'montant_heures_sup' => 'decimal:2',
            'total_primes' => 'decimal:2',
            'salaire_brut' => 'decimal:2',
            'total_avances' => 'decimal:2',
            'total_retenues' => 'decimal:2',
            'net_a_payer' => 'decimal:2',
        ];
    }

    public function periode(): BelongsTo
    {
        return $this->belongsTo(PeriodePaie::class, 'periode_paie_id');
    }

    public function employe(): BelongsTo
    {
        return $this->belongsTo(Employe::class);
    }

    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class);
    }

    public function imputations(): HasMany
    {
        return $this->hasMany(BulletinImputation::class)->orderBy('id');
    }

    /**
     * Salaire brut réparti entre les chantiers au prorata des jours, au franc près (l'arrondi va au plus gros poste).
     * Sans jour pointé, tout va à l'affectation du bulletin.
     *
     * @return Collection<int,array{chantier_id:?int,nom:string,jours:?float,montant:float}>
     */
    public function ventilation(): Collection
    {
        $brut = (float) $this->salaire_brut;
        $parts = $this->imputations->filter(fn (BulletinImputation $i) => (float) $i->jours > 0)->sortByDesc(fn ($i) => (float) $i->jours)->values();
        $total = $parts->sum(fn ($i) => (float) $i->jours);
        if ($total <= 0) {
            return collect([['chantier_id' => $this->chantier_id, 'nom' => $this->chantier?->nom ?? 'Siège', 'jours' => null, 'montant' => $brut]]);
        }
        $lignes = $parts->map(fn ($i) => [
            'chantier_id' => $i->chantier_id, 'nom' => $i->chantier?->nom ?? 'Siège', 'jours' => (float) $i->jours,
            'montant' => round($brut * (float) $i->jours / $total),
        ])->all();
        $lignes[0]['montant'] = round($lignes[0]['montant'] + $brut - array_sum(array_column($lignes, 'montant')), 2);

        return collect($lignes);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(BulletinLigne::class);
    }

    public function avances(): HasMany
    {
        return $this->hasMany(Avance::class);
    }
}
