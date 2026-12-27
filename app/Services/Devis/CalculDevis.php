<?php

namespace App\Services\Devis;

use App\Models\DevisLigne;
use Illuminate\Support\Collection;

/**
 * Tableau « devis / réalisé » : montants prévus, réalisés (cumul et période) par poste,
 * sous-totaux par titre et avancement global pondéré par les montants.
 *
 *   montant réalisé d'un poste = quantité réalisée cumulée × prix unitaire
 *   avancement = Σ montants réalisés / Σ montants prévus
 */
class CalculDevis
{
    /** @var array<int,array<string,mixed>> devis_ligne_id => valeurs calculées */
    public array $lignes = [];

    public float $totalPrevu = 0;

    public float $totalRealise = 0;

    public float $totalPrecedent = 0;

    /** Postes dont la quantité réalisée dépasse la quantité prévue (ou PM réalisés). */
    public array $depassements = [];

    /** Parmi eux, ceux qui ont une quantité au devis (hors « PM ») : ils demandent un avenant ou un motif. */
    public array $depassementsFermes = [];

    /** Postes dont la quantité cumulée recule par rapport à l'attachement précédent. */
    public array $reculs = [];

    /**
     * @param  Collection<int,DevisLigne>  $lignes  lignes du devis, dans l'ordre
     * @param  array<int,mixed>  $quantites  devis_ligne_id => quantité cumulée
     * @param  array<int,mixed>  $precedentes  devis_ligne_id => quantité cumulée de l'attachement précédent
     */
    public function __construct(public Collection $modeles, array $quantites = [], array $precedentes = [])
    {
        $parents = $modeles->pluck('parent_id', 'id')->all();

        foreach ($modeles as $l) {
            $this->lignes[$l->id] = ['prevu' => 0.0, 'realise' => 0.0, 'precedent' => 0.0, 'qte' => null, 'qte_prec' => null, 'pct' => null];
        }

        foreach ($modeles as $l) {
            if (! $l->estPoste()) {
                continue;
            }
            $pu = (float) $l->prix_unitaire;
            $q = self::nombre($quantites[$l->id] ?? null) ?? 0.0;
            $qp = self::nombre($precedentes[$l->id] ?? null) ?? 0.0;
            $prevu = $l->montant;
            $realise = round($q * $pu, 2);
            $precedent = round($qp * $pu, 2);

            $this->lignes[$l->id] = [
                'prevu' => $prevu, 'realise' => $realise, 'precedent' => $precedent,
                'qte' => $q, 'qte_prec' => $qp,
                'pct' => $l->quantite !== null && (float) $l->quantite > 0 ? round($q / (float) $l->quantite * 100, 1) : null,
            ];
            if (($l->quantite === null && $q > 0) || ($l->quantite !== null && $q > (float) $l->quantite + 1e-9)) {
                $this->depassements[] = $l->id;
                if ($l->quantite !== null) {
                    $this->depassementsFermes[] = $l->id;
                }
            }
            if ($q + 1e-9 < $qp) {
                $this->reculs[] = $l->id;
            }

            $this->totalPrevu += $prevu;
            $this->totalRealise += $realise;
            $this->totalPrecedent += $precedent;

            // Remonte les montants dans les sous-totaux des titres parents.
            $p = $l->parent_id;
            $garde = 0;
            while ($p && isset($this->lignes[$p]) && $garde++ < 20) {
                $this->lignes[$p]['prevu'] += $prevu;
                $this->lignes[$p]['realise'] += $realise;
                $this->lignes[$p]['precedent'] += $precedent;
                $p = $parents[$p] ?? null;
            }
        }

        foreach ($modeles as $l) {
            if (! $l->estPoste() && $this->lignes[$l->id]['prevu'] > 0) {
                $this->lignes[$l->id]['pct'] = round($this->lignes[$l->id]['realise'] / $this->lignes[$l->id]['prevu'] * 100, 1);
            }
        }
    }

    public function avancement(): float
    {
        return $this->totalPrevu > 0 ? round($this->totalRealise / $this->totalPrevu * 100, 2) : 0.0;
    }

    public function totalPeriode(): float
    {
        return round($this->totalRealise - $this->totalPrecedent, 2);
    }

    public function ligne(int $id): array
    {
        return $this->lignes[$id] ?? [];
    }

    /** Somme des quantités par site ; null si aucune n'est renseignée. */
    public static function sommeSites(array $quantites): ?float
    {
        $valeurs = array_filter(array_map(self::nombre(...), $quantites), fn ($v) => $v !== null);

        return $valeurs === [] ? null : round(array_sum($valeurs), 3);
    }

    /** Convertit une saisie (« 12,5 », « 1 200 », nombre) en float ; null si vide ou invalide. */
    public static function nombre(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim((string) $v));
        $s = str_replace(',', '.', $s);

        return is_numeric($s) ? (float) $s : null;
    }
}
