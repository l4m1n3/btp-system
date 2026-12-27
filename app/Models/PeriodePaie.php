<?php

namespace App\Models;

use App\Enums\StatutPeriodePaie;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class PeriodePaie extends Model
{
    protected $table = 'periodes_paie';

    protected $fillable = ['mois', 'statut', 'cloturee_le', 'cloturee_par'];

    protected function casts(): array
    {
        return ['statut' => StatutPeriodePaie::class, 'cloturee_le' => 'datetime'];
    }

    public function bulletins(): HasMany
    {
        return $this->hasMany(Bulletin::class);
    }

    public function cloturePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cloturee_par');
    }

    /**
     * Refuse un changement qui toucherait un mois dont la paie est clôturée. Le verrou partagé fait attendre
     * une clôture en cours, pour qu'aucune saisie ne passe entre le calcul et la clôture.
     */
    public static function verifierOuverte(CarbonInterface $du, CarbonInterface $au, string $champ): void
    {
        $cloturee = self::whereBetween('mois', [$du->format('Y-m'), $au->format('Y-m')])->sharedLock()->get()->first(fn (self $p) => $p->estCloturee());
        if ($cloturee) {
            throw ValidationException::withMessages([$champ => "La paie de {$cloturee->libelle} est clôturée : cette modification n'est plus possible. Un administrateur peut rouvrir la période."]);
        }
    }

    public function debut(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->mois.'-01')->startOfDay();
    }

    public function fin(): Carbon
    {
        return $this->debut()->endOfMonth();
    }

    public function getLibelleAttribute(): string
    {
        return ucfirst($this->debut()->locale('fr')->translatedFormat('F Y'));
    }

    public function estCloturee(): bool
    {
        return $this->statut === StatutPeriodePaie::Cloturee;
    }
}
