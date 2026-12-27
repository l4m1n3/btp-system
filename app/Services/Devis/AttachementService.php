<?php

namespace App\Services\Devis;

use App\Enums\StatutAttachement;
use App\Models\Attachement;
use App\Models\Chantier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttachementService
{
    /** Prochain attachement : numéro suivant, quantités pré-remplies avec le dernier attachement validé. */
    public function nouveau(Chantier $chantier, User $auteur): Attachement
    {
        if (! $chantier->devis()->exists()) {
            throw ValidationException::withMessages(['devis' => "Importez d'abord le devis du chantier."]);
        }
        if ($brouillon = $chantier->attachements()->where('statut', StatutAttachement::Brouillon)->first()) {
            return $brouillon; // un seul attachement en cours à la fois
        }

        return DB::transaction(function () use ($chantier, $auteur) {
            $dernier = $chantier->attachements()->valides()->reorder()->orderByDesc('numero')->first();
            $att = $chantier->attachements()->create([
                'numero' => ((int) $chantier->attachements()->max('numero')) + 1,
                'date_attachement' => now()->toDateString(),
                'controleur' => $dernier?->controleur,
                'motif_depassement' => $dernier?->motif_depassement, // les quantités sont cumulées : le dépassement aussi
                'statut' => StatutAttachement::Brouillon,
                'saisi_par' => $auteur->id,
            ]);
            foreach ($dernier?->lignes ?? [] as $l) {
                // Les observations sont propres à chaque constat : elles ne sont pas reportées.
                if ((float) $l->quantite_cumulee != 0.0 || CalculDevis::sommeSites($l->quantites_sites ?? [])) {
                    $att->lignes()->create([
                        'devis_ligne_id' => $l->devis_ligne_id,
                        'quantite_cumulee' => $l->quantite_cumulee,
                        'quantites_sites' => $l->quantites_sites,
                    ]);
                }
            }

            return $att;
        });
    }

    /**
     * Le cumul saisi fait foi ; laissé vide, il vaut la somme des sites.
     *
     * @param  array<int,mixed>  $quantites  devis_ligne_id => quantité cumulée saisie
     * @param  array<int,array<int,mixed>>|null  $parSite  devis_ligne_id => [devis_site_id => quantité] ; null = ne pas toucher
     * @param  array<int,?string>|null  $observations  devis_ligne_id => remarque ; null = ne pas toucher
     */
    public function enregistrer(Attachement $att, array $quantites, array $entete, ?array $parSite = null, ?array $observations = null): void
    {
        $this->verifierModifiable($att);
        $devis = $att->chantier->devis;
        $postes = $devis->postes()->pluck('id')->flip();
        $sites = $devis->sites()->pluck('id')->flip();

        DB::transaction(function () use ($att, $quantites, $entete, $postes, $sites, $parSite, $observations) {
            $att->update($entete);
            $existantes = $att->lignes()->get()->keyBy('devis_ligne_id');
            foreach (array_unique([...array_keys($quantites), ...array_keys($parSite ?? []), ...array_keys($observations ?? [])]) as $id) {
                $id = (int) $id;
                if (! isset($postes[$id])) {
                    continue;
                }
                $ligne = $existantes[$id] ?? $att->lignes()->make(['devis_ligne_id' => $id]);
                if ($parSite !== null) {
                    $q = array_map(CalculDevis::nombre(...), array_intersect_key($parSite[$id] ?? [], $sites->all()));
                    $ligne->quantites_sites = array_map(fn ($v) => round($v, 3), array_filter($q, fn ($v) => $v !== null)) ?: null;
                }
                if ($observations !== null) {
                    $ligne->observation = trim((string) ($observations[$id] ?? '')) ?: null;
                }
                $somme = CalculDevis::sommeSites($ligne->quantites_sites ?? []);
                if (array_key_exists($id, $quantites) || $parSite !== null) {
                    $ligne->quantite_cumulee = round(CalculDevis::nombre($quantites[$id] ?? null) ?? $somme ?? 0, 3);
                }
                $vide = (float) $ligne->quantite_cumulee == 0.0 && ! $somme && $ligne->observation === null;
                if (! $vide) {
                    $ligne->save();
                } elseif ($ligne->exists) {
                    $ligne->delete();
                }
            }
        });
    }

    public function valider(Attachement $att, User $user): void
    {
        $this->verifierModifiable($att);
        $precedent = $att->precedent();
        if ($precedent && $att->date_attachement->lt($precedent->date_attachement)) {
            throw ValidationException::withMessages(['date_attachement' => "La date doit être postérieure à celle de l'attachement n°{$precedent->numero} (".$precedent->date_attachement->format('d/m/Y').').']);
        }
        $devis = $att->chantier->devis->appliquerAvenants();
        $calcul = $devis->calculer($att->quantites(), $precedent?->quantites() ?? []);
        if ($calcul->depassementsFermes && mb_strlen(trim((string) $att->motif_depassement)) < 10) {
            throw ValidationException::withMessages(['motif_depassement' => count($calcul->depassementsFermes).' poste(s) dépassent le devis : faites signer un avenant, ou indiquez le motif du dépassement (10 caractères minimum).']);
        }
        $avenants = $devis->avenantLignes()->whereHas('avenant', fn ($q) => $q->signes())->distinct()->pluck('avenant_id')->all();

        DB::transaction(function () use ($att, $user, $calcul, $avenants) {
            $att->update([
                'statut' => StatutAttachement::Valide,
                'montant_cumule' => round($calcul->totalRealise, 2),
                'montant_periode' => $calcul->totalPeriode(),
                'avancement' => $calcul->avancement(),
                'avenants_ids' => $avenants,
                'valide_par' => $user->id,
                'valide_le' => now(),
            ]);
            $att->chantier->update(['avancement_attachement' => $calcul->avancement()]);
        });
    }

    /** Annule la validation du dernier attachement (correction d'une erreur). */
    public function annulerValidation(Attachement $att): void
    {
        if (! $att->estValide()) {
            return;
        }
        if ($att->chantier->attachements()->where('numero', '>', $att->numero)->exists()) {
            throw ValidationException::withMessages(['statut' => 'Seul le dernier attachement peut être remis en brouillon.']);
        }
        if ($decompte = $att->decompteActif()) {
            throw ValidationException::withMessages(['statut' => "Le décompte n°{$decompte->numero} s'appuie sur cet attachement : supprimez-le ou rejetez-le d'abord."]);
        }
        DB::transaction(function () use ($att) {
            $att->update(['statut' => StatutAttachement::Brouillon, 'avenants_ids' => null, 'montant_cumule' => null, 'montant_periode' => null, 'avancement' => null, 'valide_par' => null, 'valide_le' => null]);
            $precedent = $att->precedent();
            $att->chantier->update(['avancement_attachement' => $precedent?->avancement]);
        });
    }

    public function supprimer(Attachement $att): void
    {
        $this->verifierModifiable($att);
        $att->decomptes()->update(['attachement_id' => null]); // seuls des décomptes rejetés peuvent encore y être liés
        $att->delete();
    }

    private function verifierModifiable(Attachement $att): void
    {
        if ($att->estValide()) {
            throw ValidationException::withMessages(['statut' => 'Cet attachement est validé : il ne peut plus être modifié.']);
        }
    }
}
