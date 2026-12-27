<?php

namespace App\Services;

use App\Enums\StatutAvenant;
use App\Models\Attachement;
use App\Models\Avenant;
use App\Models\AvenantLigne;
use App\Models\Chantier;
use App\Models\Devis;
use App\Models\DevisLigne;
use App\Models\Marche;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AvenantService
{
    public function creer(Marche $marche, User $auteur, ?string $objet = null): Avenant
    {
        return DB::transaction(function () use ($marche, $auteur, $objet) {
            Marche::lockForUpdate()->findOrFail($marche->id);

            return $marche->avenants()->create([
                'numero' => (int) $marche->avenants()->max('numero') + 1, 'date_avenant' => now()->toDateString(),
                'objet' => $objet, 'montant_ht' => 0, 'delai_jours' => 0, 'statut' => StatutAvenant::Brouillon, 'cree_par' => $auteur->id,
            ]);
        });
    }

    /** Prépare un avenant avec les quantités d'un attachement qui dépassent le devis. */
    public function depuisDepassements(Attachement $att, User $auteur): Avenant
    {
        $marche = $att->chantier->marche;
        if (! $marche) {
            $this->refuser('avenant', "Rattachez d'abord le chantier à un marché.");
        }
        $devis = $att->chantier->devis;
        $calcul = $devis->calculer($att->quantites());

        return DB::transaction(function () use ($att, $marche, $auteur, $devis, $calcul) {
            // Dépassements déjà repris dans un avenant en préparation : on y retourne au lieu d'en créer un autre.
            $dejaRepris = AvenantLigne::where('devis_id', $devis->id)->whereHas('avenant', fn ($q) => $q->where('statut', StatutAvenant::Brouillon))->get();
            $lignes = $devis->lignes->whereIn('id', $calcul->depassementsFermes)->reject(fn ($l) => $dejaRepris->contains('devis_ligne_id', $l->id));
            if ($lignes->isEmpty()) {
                if ($dejaRepris->isNotEmpty()) {
                    return Avenant::findOrFail($dejaRepris->first()->avenant_id);
                }
                $this->refuser('avenant', 'Aucune quantité ne dépasse le devis.');
            }
            $avenant = $this->creer($marche, $auteur, "Quantités supplémentaires — attachement n°{$att->numero}, {$att->chantier->code}");
            foreach ($lignes as $l) {
                $this->ajouterQuantite($avenant, $l, $calcul->ligne($l->id)['qte'] - (float) $l->quantite);
            }

            return $avenant;
        });
    }

    public function ajouterQuantite(Avenant $avenant, DevisLigne $poste, float $quantite): AvenantLigne
    {
        $this->verifierBrouillon($avenant);
        $this->verifierDevis($avenant, $poste->devis_id);
        if (! $poste->estPoste() || $poste->prix_unitaire === null) {
            $this->refuser('ligne.devis_ligne_id', 'Choisissez un poste avec un prix unitaire.');
        }
        if ($quantite == 0.0) {
            $this->refuser('ligne.quantite', 'La quantité ne peut pas être nulle.');
        }

        return $this->ajouter($avenant, [
            'devis_id' => $poste->devis_id, 'devis_ligne_id' => $poste->id, 'numero' => $poste->numero, 'designation' => $poste->designation,
            'unite' => $poste->unite, 'quantite' => $quantite, 'prix_unitaire' => $poste->prix_unitaire,
        ]);
    }

    /** @param array{devis_id:int, parent_id:?int, numero:?string, designation:string, unite:?string, quantite:float, prix_unitaire:float} $data */
    public function ajouterPrixNouveau(Avenant $avenant, array $data): AvenantLigne
    {
        $this->verifierBrouillon($avenant);
        $this->verifierDevis($avenant, $data['devis_id']);
        if ($data['parent_id'] && ! DevisLigne::where('devis_id', $data['devis_id'])->where('type', DevisLigne::TITRE)->whereKey($data['parent_id'])->exists()) {
            $this->refuser('ligne.parent_id', "Ce chapitre n'appartient pas au devis choisi.");
        }

        return $this->ajouter($avenant, ['prix_nouveau' => true] + $data);
    }

    public function supprimerLigne(Avenant $avenant, int $ligneId): void
    {
        $this->verifierBrouillon($avenant);
        $avenant->lignes()->whereKey($ligneId)->delete();
        if (! $avenant->lignes()->exists()) {
            $avenant->update(['montant_ht' => 0]);
        }
        $this->recalculer($avenant);
    }

    public function signer(Avenant $avenant, User $user): void
    {
        DB::transaction(function () use ($avenant, $user) {
            $marche = Marche::lockForUpdate()->findOrFail($avenant->marche_id);
            $avenant->refresh();
            $this->verifierBrouillon($avenant);
            $this->recalculer($avenant);
            $lignes = $avenant->lignes()->get();
            if ($lignes->isEmpty() && (float) $avenant->montant_ht == 0.0 && $avenant->delai_jours === 0) {
                $this->refuser('avenant', 'Cet avenant est vide : ajoutez des lignes, un montant ou un délai.');
            }
            if ($marche->montant_total_ht + (float) $avenant->montant_ht + 0.5 < $marche->montant_facture) {
                $this->refuser('avenant', 'Le marché deviendrait inférieur au montant déjà facturé ('.fcfa($marche->montant_facture).').');
            }

            foreach ($lignes->groupBy('devis_id') as $devisId => $groupe) {
                $devis = Devis::findOrFail($devisId)->appliquerAvenants();
                foreach ($groupe->where('prix_nouveau', false)->groupBy('devis_ligne_id') as $id => $g) {
                    $poste = $devis->lignes->firstWhere('id', $id);
                    if (! $poste) {
                        $this->refuser('avenant', "Un poste de l'avenant n'existe plus dans le devis : retirez sa ligne.");
                    }
                    if ((float) $poste->quantite + $g->sum(fn ($l) => (float) $l->quantite) < -1e-6) {
                        $this->refuser('avenant', "Le poste « {$poste->designation} » aurait une quantité négative.");
                    }
                }
                foreach ($groupe->where('prix_nouveau', true) as $l) {
                    $l->update(['devis_ligne_id' => $this->creerPoste($avenant, $l)->id]);
                }
            }
            $avenant->update(['statut' => StatutAvenant::Signe, 'signe_par' => $user->id, 'signe_le' => now()]);
            $this->actualiserAvancements($lignes->pluck('devis_id')->unique()->all());
        });
        $avenant->refresh();
    }

    /** Possible tant qu'aucun attachement validé ni décompte ne s'appuie sur l'avenant. */
    public function annulerSignature(Avenant $avenant): void
    {
        DB::transaction(function () use ($avenant) {
            $marche = Marche::lockForUpdate()->findOrFail($avenant->marche_id);
            $avenant->refresh();
            if (! $avenant->estSigne()) {
                return;
            }
            $devisIds = $avenant->lignes()->pluck('devis_id')->unique()->all();
            $chantiers = Devis::whereIn('id', $devisIds)->pluck('chantier_id');
            if (Attachement::valides()->whereIn('chantier_id', $chantiers)->get()->contains(fn ($a) => in_array($avenant->id, $a->avenants_ids ?? [], true))) {
                $this->refuser('avenant', 'Un attachement validé tient compte de cet avenant : remettez-le d\'abord en brouillon.');
            }
            if ($marche->montant_total_ht - (float) $avenant->montant_ht + 0.5 < $marche->montant_facture) {
                $this->refuser('avenant', 'Des décomptes dépassent déjà le marché sans cet avenant.');
            }
            $postes = DevisLigne::where('avenant_id', $avenant->id)->get();
            foreach ($postes as $p) {
                if (DB::table('attachement_lignes')->where('devis_ligne_id', $p->id)->where('quantite_cumulee', '!=', 0)->exists()
                    || AvenantLigne::where('devis_ligne_id', $p->id)->where('avenant_id', '!=', $avenant->id)->exists()) {
                    $this->refuser('avenant', "Le prix nouveau « {$p->designation} » est déjà utilisé dans un attachement ou un autre avenant.");
                }
            }
            $avenant->lignes()->where('prix_nouveau', true)->update(['devis_ligne_id' => null]);
            DevisLigne::where('avenant_id', $avenant->id)->delete();
            $avenant->update(['statut' => StatutAvenant::Brouillon, 'signe_par' => null, 'signe_le' => null]);
            $this->actualiserAvancements($devisIds);
        });
        $avenant->refresh();
    }

    public function supprimer(Avenant $avenant): void
    {
        $this->verifierBrouillon($avenant);
        $avenant->delete();
    }

    private function ajouter(Avenant $avenant, array $data): AvenantLigne
    {
        $ligne = $avenant->lignes()->create($data);
        $this->recalculer($avenant);

        return $ligne;
    }

    /** Avec des lignes, le montant est leur somme ; sans ligne, c'est le montant saisi. */
    private function recalculer(Avenant $avenant): void
    {
        $lignes = $avenant->lignes()->get();
        if ($lignes->isNotEmpty()) {
            $avenant->update(['montant_ht' => round($lignes->sum(fn (AvenantLigne $l) => $l->montant), 2)]);
        }
    }

    /** Ajoute le prix nouveau à la fin de son chapitre ; sa quantité vient de l'avenant. */
    private function creerPoste(Avenant $avenant, AvenantLigne $l): DevisLigne
    {
        $lignes = DevisLigne::where('devis_id', $l->devis_id)->orderBy('ordre')->get();
        $parent = $l->parent_id ? $lignes->firstWhere('id', $l->parent_id) : null;
        $ordre = (int) $lignes->max('ordre');
        if ($parent) {
            $branche = [$parent->id];
            $ordre = $parent->ordre;
            foreach ($lignes as $x) {
                if (in_array($x->parent_id, $branche, true)) {
                    $branche[] = $x->id;
                    $ordre = $x->ordre;
                }
            }
        }
        DevisLigne::where('devis_id', $l->devis_id)->where('ordre', '>', $ordre)->increment('ordre');

        return DevisLigne::create([
            'devis_id' => $l->devis_id, 'avenant_id' => $avenant->id, 'parent_id' => $parent?->id, 'type' => DevisLigne::POSTE,
            'niveau' => $parent ? $parent->niveau + 1 : 1, 'numero' => $l->numero, 'designation' => $l->designation, 'unite' => $l->unite,
            'quantite' => 0, 'prix_unitaire' => $l->prix_unitaire, 'ordre' => $ordre + 1,
        ]);
    }

    /** Le montant du devis change : l'avancement (réalisé / prévu) des chantiers concernés aussi. */
    private function actualiserAvancements(array $devisIds): void
    {
        foreach (Devis::whereIn('id', $devisIds)->get() as $devis) {
            $dernier = Attachement::valides()->where('chantier_id', $devis->chantier_id)->orderByDesc('numero')->first();
            if ($dernier) {
                Chantier::whereKey($devis->chantier_id)->update(['avancement_attachement' => $devis->calculer($dernier->quantites())->avancement()]);
            }
        }
    }

    private function verifierBrouillon(Avenant $avenant): void
    {
        if ($avenant->estSigne()) {
            $this->refuser('avenant', 'Cet avenant est signé : il ne peut plus être modifié.');
        }
    }

    private function verifierDevis(Avenant $avenant, int $devisId): void
    {
        if (! Devis::whereKey($devisId)->whereHas('chantier', fn ($q) => $q->where('marche_id', $avenant->marche_id))->exists()) {
            $this->refuser('ligne.devis_id', "Ce devis n'appartient pas au marché.");
        }
    }

    private function refuser(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }
}
