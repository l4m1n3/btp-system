<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class Pointage extends Model
{
    protected $fillable = ['employe_id', 'chantier_id', 'date_pointage', 'present', 'heures_sup', 'observation', 'saisi_par'];

    protected function casts(): array
    {
        return ['date_pointage' => 'date', 'present' => 'boolean', 'heures_sup' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        // Règle placée ici pour valoir partout : écran, API et saisie hors ligne.
        static::saving(function (Pointage $p) {
            if ($p->isDirty(['employe_id', 'chantier_id', 'date_pointage', 'present', 'heures_sup'])) {
                PeriodePaie::verifierOuverte($p->date_pointage, $p->date_pointage, 'date');
            }
        });
        static::deleting(fn (Pointage $p) => PeriodePaie::verifierOuverte($p->date_pointage, $p->date_pointage, 'date'));
    }

    /**
     * Employés à pointer un jour donné sur un chantier (null = siège) : ceux déjà pointés là ce jour-là, et ceux
     * qui y sont affectés aujourd'hui sauf s'ils ont été pointés ailleurs ce jour-là (mutation depuis).
     *
     * @return Collection<int,Employe>
     */
    public static function employesDuJour(?int $chantierId, ?string $date): Collection
    {
        $date = $date && strtotime($date) ? date('Y-m-d', strtotime($date)) : now()->toDateString();
        $duJour = self::whereDate('date_pointage', $date)->get(['employe_id', 'chantier_id']);
        $ici = $duJour->where('chantier_id', $chantierId)->pluck('employe_id');

        return Employe::where(fn ($q) => $q->whereIn('id', $ici)
            ->orWhere(fn ($q) => $q->actifs()->where('chantier_id', $chantierId)->whereNotIn('id', $duJour->pluck('employe_id')->diff($ici))))
            ->orderBy('nom')->get();
    }

    /** Pointage existant d'un employé pour un jour donné, ou nouvelle instance (indépendant du format de date en base). */
    public static function pour(int $employeId, string $date): self
    {
        return self::where('employe_id', $employeId)->whereDate('date_pointage', $date)->first()
            ?? new self(['employe_id' => $employeId, 'date_pointage' => $date]);
    }

    public function employe(): BelongsTo
    {
        return $this->belongsTo(Employe::class);
    }

    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class);
    }
}
