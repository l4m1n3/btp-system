<?php

namespace App\Services;

use App\Enums\ModeRemuneration;
use App\Enums\PorteeDepense;
use App\Enums\StatutConge;
use App\Enums\StatutDepense;
use App\Enums\StatutEmploye;
use App\Enums\StatutPeriodePaie;
use App\Enums\TypeConge;
use App\Enums\TypeLignePaie;
use App\Models\Avance;
use App\Models\Bulletin;
use App\Models\CategorieDepense;
use App\Models\Chantier;
use App\Models\Depense;
use App\Models\Employe;
use App\Models\PeriodePaie;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paie simple :
 *  - mensuel   : salaire dû = base − (base / 30) × jours d'absence non payés
 *  - journalier: salaire dû = jours pointés présents × taux journalier
 *  - heures sup: heures × taux horaire × majoration (config/btp.php)
 *  - brut = salaire dû + heures sup + primes/indemnités
 *  - net  = brut − avances du mois − retenues
 * Une embauche ou une fin de contrat dans le mois est proratisée aux jours calendaires sous contrat.
 * À la clôture, la masse salariale (brut) est enregistrée en dépenses validées, répartie entre les
 * chantiers au prorata des jours pointés sur chacun ; le siège va en dépense interne.
 */
class PaieService
{
    public function ouvrirPeriode(string $mois): PeriodePaie
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            throw ValidationException::withMessages(['mois' => 'Format attendu : AAAA-MM.']);
        }

        return PeriodePaie::firstOrCreate(['mois' => $mois], ['statut' => StatutPeriodePaie::Brouillon]);
    }

    /** Crée ou recalcule les bulletins de tous les employés concernés (lignes manuelles conservées). */
    public function generer(PeriodePaie $periode): int
    {
        return DB::transaction(function () use ($periode) {
            $this->verrouiller($periode);
            $employes = $this->employesConcernes($periode);
            foreach ($employes as $employe) {
                $bulletin = Bulletin::firstOrNew(['periode_paie_id' => $periode->id, 'employe_id' => $employe->id]);
                if (! $bulletin->exists) {
                    $bulletin->chantier_id = $employe->chantier_id;
                }
                $this->calculer($bulletin, $employe, $periode);
            }

            // Employés qui ne sont plus concernés (contrat terminé, sortie…) : bulletin retiré, sauf s'il porte des lignes saisies à la main.
            foreach ($periode->bulletins()->whereNotIn('employe_id', $employes->pluck('id'))->with('employe')->withCount('lignes')->get() as $b) {
                if ($b->lignes_count > 0) {
                    $this->calculer($b, $b->employe, $periode);
                } else {
                    $b->avances()->update(['bulletin_id' => null]);
                    $b->delete();
                }
            }

            return $employes->count();
        });
    }

    /**
     * Actifs dont le contrat couvre au moins un jour du mois, contrats terminés dans le mois (même déjà « Sorti »),
     * et tout employé pointé présent dans le mois.
     */
    private function employesConcernes(PeriodePaie $periode): Collection
    {
        [$debut, $fin] = [$periode->debut(), $periode->fin()];

        return Employe::query()
            ->whereDate('date_embauche', '<=', $fin)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('statut', StatutEmploye::Actif)
                    ->where(fn ($q) => $q->whereNull('date_fin_contrat')->orWhereDate('date_fin_contrat', '>=', $debut)))
                ->orWhere(fn ($q) => $q->where('statut', StatutEmploye::Sorti)
                    ->whereDate('date_fin_contrat', '>=', $debut)->whereDate('date_fin_contrat', '<=', $fin))
                ->orWhereHas('pointages', fn ($p) => $p->where('present', true)->whereBetween('date_pointage', [$debut, $fin])))
            ->get();
    }

    public function calculer(Bulletin $bulletin, ?Employe $employe = null, ?PeriodePaie $periode = null): Bulletin
    {
        $employe ??= $bulletin->employe;
        $periode ??= $bulletin->periode;
        $cfg = config('btp.paie');
        $debut = $periode->debut();
        $fin = $periode->fin();

        $pointages = $employe->pointages()->whereBetween('date_pointage', [$debut, $fin])->get();

        if ($employe->mode_remuneration === ModeRemuneration::Journalier) {
            $jours = $pointages->where('present', true)->count();
            $absences = 0;
            $taux = (float) $employe->taux_journalier;
            $salaireDu = $jours * $taux;
            $tauxHoraire = $taux / $cfg['heures_par_jour'];
            $base = $taux;
        } else {
            // Seule la partie du mois couverte par le contrat est payée.
            $du = $employe->date_embauche->copy()->startOfDay()->max($debut);
            $au = $employe->date_fin_contrat ? $employe->date_fin_contrat->copy()->startOfDay()->min($fin->copy()->startOfDay()) : $fin->copy()->startOfDay();
            $pointages = $pointages->filter(fn ($p) => $p->date_pointage->betweenIncluded($du, $au));
            $calendaires = $au->lt($du) ? 0 : (int) $du->diffInDays($au) + 1;
            $absences = $calendaires > 0 ? $this->joursAbsenceNonPayes($employe, $du, $au, $pointages) : 0;
            $base = (float) $employe->salaire_base;
            $joursMois = $cfg['jours_par_mois'];
            // Mois complet = 30 jours quel que soit le mois ; mois incomplet = jours calendaires sous contrat.
            $joursContrat = $calendaires === $fin->day ? $joursMois : min($joursMois, $calendaires);
            $jours = $absences >= $calendaires ? 0 : max(0, $joursContrat - $absences);
            $salaireDu = round($base / $joursMois * $jours, 0);
            $tauxHoraire = $base / $cfg['heures_par_mois'];
        }
        $heuresSup = (float) $pointages->sum('heures_sup');

        $montantHs = round($heuresSup * $tauxHoraire * $cfg['majoration_heures_sup'], 0);

        $bulletin->fill([
            'mode_remuneration' => $employe->mode_remuneration,
            'salaire_base' => $base,
            'jours_travailles' => $jours,
            'jours_absence' => $absences,
            'salaire_du' => $salaireDu,
            'heures_sup' => $heuresSup,
            'montant_heures_sup' => $montantHs,
        ]);
        $bulletin->save();
        if (! $bulletin->imputation_manuelle) {
            $this->imputerSelonPointage($bulletin, $pointages);
        }

        // Rattache les avances du mois non encore retenues.
        Avance::where('employe_id', $employe->id)
            ->where('periode_retenue', $periode->mois)
            ->whereNull('bulletin_id')
            ->update(['bulletin_id' => $bulletin->id]);

        return $this->totaliser($bulletin);
    }

    /** Un nombre de jours par chantier où l'employé a été pointé présent. */
    private function imputerSelonPointage(Bulletin $bulletin, Collection $pointages): void
    {
        $bulletin->imputations()->delete();
        foreach ($pointages->where('present', true)->groupBy(fn ($p) => $p->chantier_id ?? 0) as $chantierId => $groupe) {
            $bulletin->imputations()->create(['chantier_id' => $chantierId ?: null, 'jours' => $groupe->count()]);
        }
        $bulletin->unsetRelation('imputations');
    }

    /** Répartition saisie à la main ; conservée aux recalculs. @param list<array{chantier_id:?int,jours:float}> $lignes */
    public function imputer(Bulletin $bulletin, array $lignes): void
    {
        DB::transaction(function () use ($bulletin, $lignes) {
            $this->verrouiller($bulletin->periode);
            $bulletin->imputations()->delete();
            foreach ($lignes as $l) {
                $bulletin->imputations()->create($l);
            }
            $bulletin->update(['imputation_manuelle' => true]);
        });
        $bulletin->unsetRelation('imputations');
    }

    public function revenirAuPointage(Bulletin $bulletin): void
    {
        DB::transaction(function () use ($bulletin) {
            $this->verrouiller($bulletin->periode);
            $bulletin->update(['imputation_manuelle' => false]);
            $this->calculer($bulletin);
        });
    }

    /** Situations à vérifier avant de clôturer. @return list<string> */
    public function avertissements(PeriodePaie $periode): array
    {
        [$debut, $fin] = [$periode->debut(), $periode->fin()];
        $messages = [];
        $employes = Employe::whereDate('date_fin_contrat', '<=', $fin)->whereDate('date_fin_contrat', '<', now())
            ->with(['pointages' => fn ($q) => $q->where('present', true)->whereBetween('date_pointage', [$debut, $fin])])->orderBy('nom')->get();
        foreach ($employes as $e) {
            $apres = $e->pointages->filter(fn ($p) => $p->date_pointage->gt($e->date_fin_contrat))->count();
            $date = $e->date_fin_contrat->format('d/m/Y');
            if ($apres > 0) {
                $messages[] = "{$e->nom_complet} : {$apres} jour(s) pointé(s) après la fin de contrat du {$date} — ".($e->mode_remuneration === ModeRemuneration::Journalier ? 'payés (journalier)' : 'non payés').'. Corrigez la date de fin si le contrat a été prolongé.';
            } elseif ($e->statut === StatutEmploye::Actif) {
                $messages[] = "{$e->nom_complet} : contrat terminé le {$date}, encore « Actif ». Prolongez le contrat ou passez l'employé en « Sorti ».";
            }
        }
        $sansFin = Employe::where('statut', '!=', StatutEmploye::Actif)->where('mode_remuneration', ModeRemuneration::Mensuel)->whereNull('date_fin_contrat')
            ->whereHas('bulletins', fn ($q) => $q->where('periode_paie_id', $periode->id))->orderBy('nom')->get();
        foreach ($sansFin as $e) {
            $messages[] = "{$e->nom_complet} : « {$e->statut->label()} » sans date de fin de contrat — le mois entier est compté.";
        }

        return $messages;
    }

    /** Recalcule brut / net à partir des montants et des lignes du bulletin. */
    public function totaliser(Bulletin $bulletin): Bulletin
    {
        $lignes = $bulletin->lignes()->get();
        $primes = (float) $lignes->whereIn('type', [TypeLignePaie::Prime, TypeLignePaie::Indemnite])->sum('montant');
        $retenues = (float) $lignes->where('type', TypeLignePaie::Retenue)->sum('montant');
        $avances = (float) $bulletin->avances()->sum('montant');
        $brut = (float) $bulletin->salaire_du + (float) $bulletin->montant_heures_sup + $primes;

        $bulletin->update([
            'total_primes' => $primes,
            'salaire_brut' => $brut,
            'total_avances' => $avances,
            'total_retenues' => $retenues,
            'net_a_payer' => $brut - $avances - $retenues,
        ]);

        return $bulletin;
    }

    public function ajouterLigne(Bulletin $bulletin, TypeLignePaie $type, string $libelle, float $montant): void
    {
        if ($montant <= 0) {
            throw ValidationException::withMessages(['montant' => 'Le montant doit être positif.']);
        }
        DB::transaction(function () use ($bulletin, $type, $libelle, $montant) {
            $this->verrouiller($bulletin->periode);
            $bulletin->lignes()->create(['type' => $type, 'libelle' => $libelle, 'montant' => $montant]);
            $this->totaliser($bulletin);
        });
    }

    public function supprimerLigne(Bulletin $bulletin, int $ligneId): void
    {
        DB::transaction(function () use ($bulletin, $ligneId) {
            $this->verrouiller($bulletin->periode);
            $bulletin->lignes()->whereKey($ligneId)->delete();
            $this->totaliser($bulletin);
        });
    }

    public function cloturer(PeriodePaie $periode, User $user): void
    {
        DB::transaction(function () use ($periode, $user) {
            $this->verrouiller($periode); // une deuxième clôture simultanée attend ici, puis est refusée

            // Pointage, congés ou avances changés depuis le dernier calcul : on ne clôture pas des bulletins périmés.
            $avant = $this->empreinte($periode);
            if ($avant === []) {
                throw ValidationException::withMessages(['periode' => 'Aucun bulletin à clôturer : générez la paie d\'abord.']);
            }
            $this->generer($periode);
            if ($this->empreinte($periode) !== $avant) {
                throw ValidationException::withMessages(['periode' => 'Des pointages, congés, avances ou fiches employés ont changé depuis le dernier calcul : cliquez sur « Recalculer », vérifiez, puis clôturez.']);
            }

            $bulletins = $periode->bulletins()->with(['imputations.chantier', 'chantier'])->get();
            if ($bulletins->contains(fn ($b) => (float) $b->net_a_payer < 0)) {
                throw ValidationException::withMessages(['periode' => 'Un ou plusieurs bulletins ont un net à payer négatif. Corrigez-les avant de clôturer.']);
            }

            $dateDepense = $periode->fin()->isFuture() ? Carbon::today() : $periode->fin();
            $parts = $bulletins->flatMap(fn (Bulletin $b) => $b->ventilation());
            foreach ($parts->groupBy(fn ($p) => $p['chantier_id'] ?? 0) as $chantierId => $groupe) {
                $montant = round($groupe->sum('montant'), 2);
                if ($montant <= 0) {
                    continue;
                }
                $portee = $chantierId ? PorteeDepense::Chantier : PorteeDepense::Interne;
                Depense::create([
                    'portee' => $portee,
                    'chantier_id' => $chantierId ?: null,
                    'categorie_id' => CategorieDepense::salaires($portee)->id,
                    'date_depense' => $dateDepense,
                    'libelle' => mb_strimwidth('Salaires '.$periode->libelle.' — '.($chantierId ? $groupe->first()['nom'] : 'personnel du siège'), 0, 225, '…').' ('.$groupe->count().' employé(s))',
                    'montant' => $montant,
                    'mode_paiement' => 'virement',
                    'statut' => StatutDepense::Validee,
                    'saisi_par' => $user->id,
                    'valide_par' => $user->id,
                    'valide_le' => now(),
                    'source_type' => PeriodePaie::class,
                    'source_id' => $periode->id,
                    'cle_source' => 'paie:'.$periode->id.':'.($chantierId ?: 'siege'),
                ]);
            }
            $periode->update(['statut' => StatutPeriodePaie::Cloturee, 'cloturee_le' => now(), 'cloturee_par' => $user->id]);
        });
    }

    /** Montants et répartition de chaque bulletin, pour détecter un calcul périmé. */
    private function empreinte(PeriodePaie $periode): array
    {
        return $periode->bulletins()->with(['imputations.chantier', 'chantier'])->orderBy('employe_id')->get()->map(fn (Bulletin $b) => [
            $b->employe_id, (float) $b->salaire_brut, (float) $b->net_a_payer,
            $b->ventilation()->map(fn ($v) => [$v['chantier_id'], $v['montant']])->sortBy(fn ($v) => $v[0] ?? 0)->values()->all(),
        ])->all();
    }

    /** Réouverture (administrateur) : supprime les dépenses générées. */
    public function rouvrir(PeriodePaie $periode): void
    {
        DB::transaction(function () use ($periode) {
            PeriodePaie::lockForUpdate()->findOrFail($periode->id);
            Depense::where('source_type', PeriodePaie::class)->where('source_id', $periode->id)->delete();
            $periode->update(['statut' => StatutPeriodePaie::Brouillon, 'cloturee_le' => null, 'cloturee_par' => null]);
        });
    }

    /**
     * Jours non payés d'un mensuel : jours pointés « absent » non couverts par un congé payé approuvé,
     * plus les absences injustifiées enregistrées par les RH (sans double comptage).
     */
    private function joursAbsenceNonPayes(Employe $employe, Carbon $debut, Carbon $fin, $pointages): int
    {
        $conges = $employe->conges()
            ->where('statut', StatutConge::Approuve)
            ->whereDate('date_debut', '<=', $fin)->whereDate('date_fin', '>=', $debut)
            ->get();

        $joursPayes = [];
        $joursNonPayes = [];
        foreach ($conges as $conge) {
            $d = $conge->date_debut->max($debut)->copy();
            $f = $conge->date_fin->min($fin);
            for (; $d->lte($f); $d->addDay()) {
                if ($conge->type === TypeConge::AbsenceInjustifiee) {
                    $joursNonPayes[$d->toDateString()] = true;
                } else {
                    $joursPayes[$d->toDateString()] = true;
                }
            }
        }
        foreach ($pointages->where('present', false) as $p) {
            $jour = $p->date_pointage->toDateString();
            if (! isset($joursPayes[$jour])) {
                $joursNonPayes[$jour] = true;
            }
        }

        return count($joursNonPayes);
    }

    /** Verrouille la période et relit son état : l'instance reçue peut dater d'avant une clôture. */
    private function verrouiller(PeriodePaie $periode): void
    {
        $periode->setRawAttributes(PeriodePaie::lockForUpdate()->findOrFail($periode->id)->getAttributes(), true);
        if ($periode->estCloturee()) {
            throw ValidationException::withMessages(['periode' => 'Cette période de paie est clôturée.']);
        }
    }
}
