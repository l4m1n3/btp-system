<?php

namespace App\Services;

use App\Enums\StatutDecompte;
use App\Models\Attachement;
use App\Models\Decompte;
use App\Models\Encaissement;
use App\Models\Marche;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Encaissements d'un décompte : le statut et le cumul payé découlent toujours des paiements enregistrés. */
class DecompteService
{
    /** Crée le décompte d'un attachement validé : montant de la période, net selon les taux du marché. */
    public function genererDepuisAttachement(Attachement $att): Decompte
    {
        return DB::transaction(function () use ($att) {
            $att = Attachement::with('chantier.devis')->findOrFail($att->id);
            if (! $att->chantier->marche_id) {
                $this->refuser('attachement', "Rattachez d'abord le chantier à un marché.");
            }
            $marche = Marche::lockForUpdate()->findOrFail($att->chantier->marche_id); // une facturation à la fois par marché
            if (($taux = $att->chantier->devis?->tauxTvaMarcheDifferent()) !== null) {
                $this->refuser('attachement', 'La TVA du devis ('.$att->chantier->devis->tauxTvaTexte()." %) diffère de celle du marché ($taux %) : corrigez-la dans l'onglet Devis du chantier.");
            }
            $montant = (float) $att->montant_periode;
            if ($montant <= 0) {
                $this->refuser('attachement', 'Cet attachement ne contient aucun montant à facturer sur la période.');
            }
            $this->verifier($marche, $montant, $att->id);

            return $marche->decomptes()->create([
                'attachement_id' => $att->id, 'numero' => (int) $marche->decomptes()->max('numero') + 1,
                'date_decompte' => now()->toDateString(), 'montant_ht' => $montant, 'net_a_payer' => $marche->netAPayer($montant),
                'statut' => StatutDecompte::Soumis, 'observations' => "Attachement n°{$att->numero} — {$att->chantier->code}",
            ]);
        });
    }

    /** Plafond du marché et cohérence avec l'attachement. $existant : décompte en cours de modification. */
    public function verifier(Marche $marche, float $montant, ?int $attachementId = null, ?Decompte $existant = null): void
    {
        $memeMontant = $existant && $existant->statut !== StatutDecompte::Rejete && (float) $existant->montant_ht >= $montant;
        if (! $memeMontant) { // baisser ou garder un montant reste toujours possible
            $dejaFacture = (float) $marche->decomptes()->where('statut', '!=', StatutDecompte::Rejete)
                ->when($existant, fn ($q) => $q->whereKeyNot($existant->id))->sum('montant_ht');
            if ($dejaFacture + $montant > $marche->montant_total_ht + 0.5) {
                $this->refuser('montant_ht', 'Le total facturé ('.fcfa($dejaFacture + $montant).') dépasserait le marché, avenants signés compris ('.fcfa($marche->montant_total_ht).'). Il faut un avenant.');
            }
        }
        if ($attachementId) {
            $att = Attachement::valides()->whereKey($attachementId)->whereHas('chantier', fn ($q) => $q->where('marche_id', $marche->id))->first();
            if (! $att) {
                $this->refuser('attachement_id', 'Choisissez un attachement validé de ce marché.');
            }
            $autre = $att->decomptes()->where('statut', '!=', StatutDecompte::Rejete)->when($existant, fn ($q) => $q->whereKeyNot($existant->id))->first();
            if ($autre) {
                $this->refuser('attachement_id', "Cet attachement est déjà facturé par le décompte n°{$autre->numero}.");
            }
            // Un ancien décompte peut être rattaché tel quel ; sinon le montant est celui de l'attachement.
            $inchange = $existant && abs((float) $existant->montant_ht - $montant) < 0.5;
            if (! $inchange && abs((float) $att->montant_periode - $montant) >= 0.5) {
                $this->refuser('montant_ht', "Le montant doit être celui de l'attachement : ".fcfa($att->montant_periode).'.');
            }
        }
    }

    private function refuser(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    public function encaisser(Decompte $decompte, array $data, User $auteur): Encaissement
    {
        return DB::transaction(function () use ($decompte, $data, $auteur) {
            $decompte = Decompte::lockForUpdate()->findOrFail($decompte->id);
            if ($decompte->statut === StatutDecompte::Rejete) {
                throw ValidationException::withMessages(['montant' => 'Ce décompte est rejeté : il ne peut pas recevoir de paiement.']);
            }
            if ((float) $data['montant'] > $decompte->reste_a_encaisser + 0.5) {
                throw ValidationException::withMessages(['montant' => 'Le montant dépasse le reste à encaisser ('.fcfa($decompte->reste_a_encaisser).'). Corrigez le net à payer du décompte si besoin.']);
            }
            $encaissement = $decompte->encaissements()->create([
                'date_encaissement' => $data['date_encaissement'], 'montant' => $data['montant'],
                'mode_paiement' => ($data['mode_paiement'] ?? null) ?: null, 'reference' => ($data['reference'] ?? null) ?: null,
                'saisi_par' => $auteur->id,
            ]);
            $this->synchroniser($decompte);

            return $encaissement;
        });
    }

    public function annulerEncaissement(Encaissement $encaissement): void
    {
        DB::transaction(function () use ($encaissement) {
            $decompte = Decompte::lockForUpdate()->findOrFail($encaissement->decompte_id);
            $encaissement->delete();
            $this->synchroniser($decompte);
        });
    }

    public function synchroniser(Decompte $decompte): void
    {
        $paye = (float) $decompte->encaissements()->sum('montant');
        $statut = $decompte->statut;
        if ($statut !== StatutDecompte::Rejete) {
            $statut = match (true) {
                $paye > 0 && $paye + 0.5 >= $decompte->net_du => StatutDecompte::Paye,
                $paye > 0 => StatutDecompte::PartiellementPaye,
                in_array($statut, [StatutDecompte::Paye, StatutDecompte::PartiellementPaye], true) => StatutDecompte::Valide,
                default => $statut,
            };
        }
        $decompte->update([
            'montant_paye' => $paye,
            'date_paiement' => $decompte->encaissements()->max('date_encaissement'),
            'statut' => $statut,
        ]);
    }
}
