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
                'statut' => StatutAttachement::Brouillon,
                'saisi_par' => $auteur->id,
            ]);
            foreach ($dernier?->lignes ?? [] as $l) {
                $att->lignes()->create(['devis_ligne_id' => $l->devis_ligne_id, 'quantite_cumulee' => $l->quantite_cumulee]);
            }

            return $att;
        });
    }

    /** @param array<int,mixed> $quantites devis_ligne_id => quantité cumulée saisie */
    public function enregistrer(Attachement $att, array $quantites, array $entete): void
    {
        $this->verifierModifiable($att);
        $postes = $att->chantier->devis->postes()->pluck('id')->flip();

        DB::transaction(function () use ($att, $quantites, $entete, $postes) {
            $att->update($entete);
            foreach ($quantites as $id => $q) {
                $id = (int) $id;
                if (! isset($postes[$id])) {
                    continue;
                }
                $v = CalculDevis::nombre($q);
                if ($v === null || $v == 0.0) {
                    $att->lignes()->where('devis_ligne_id', $id)->delete();
                } else {
                    $att->lignes()->updateOrCreate(['devis_ligne_id' => $id], ['quantite_cumulee' => round($v, 3)]);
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
        $calcul = $att->chantier->devis->calculer($att->quantites(), $precedent?->quantites() ?? []);

        DB::transaction(function () use ($att, $user, $calcul) {
            $att->update([
                'statut' => StatutAttachement::Valide,
                'montant_cumule' => round($calcul->totalRealise, 2),
                'montant_periode' => $calcul->totalPeriode(),
                'avancement' => $calcul->avancement(),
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
        DB::transaction(function () use ($att) {
            $att->update(['statut' => StatutAttachement::Brouillon, 'montant_cumule' => null, 'montant_periode' => null, 'avancement' => null, 'valide_par' => null, 'valide_le' => null]);
            $precedent = $att->precedent();
            $att->chantier->update(['avancement_attachement' => $precedent?->avancement]);
        });
    }

    public function supprimer(Attachement $att): void
    {
        $this->verifierModifiable($att);
        $att->delete();
    }

    private function verifierModifiable(Attachement $att): void
    {
        if ($att->estValide()) {
            throw ValidationException::withMessages(['statut' => 'Cet attachement est validé : il ne peut plus être modifié.']);
        }
    }
}
