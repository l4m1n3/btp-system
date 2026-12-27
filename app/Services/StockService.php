<?php

namespace App\Services;

use App\Enums\PorteeDepense;
use App\Enums\StatutDepense;
use App\Enums\TypeMouvement;
use App\Models\Article;
use App\Models\CategorieDepense;
use App\Models\Depense;
use App\Models\MouvementStock;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tient le stock à jour avec un coût moyen unitaire pondéré (CMUP).
 * Toute écriture de mouvement passe par ici pour garder stock_actuel cohérent.
 */
class StockService
{
    public function entree(Article $article, float $quantite, float $prixUnitaire, array $attributs = []): MouvementStock
    {
        $this->verifierQuantite($quantite);

        return DB::transaction(function () use ($article, $quantite, $prixUnitaire, $attributs) {
            $article = Article::lockForUpdate()->findOrFail($article->id);
            $stock = (float) $article->stock_actuel;
            $nouveauStock = $stock + $quantite;
            $article->cout_moyen = $nouveauStock > 0
                ? round(($stock * (float) $article->cout_moyen + $quantite * $prixUnitaire) / $nouveauStock, 2)
                : $prixUnitaire;
            $article->stock_actuel = $nouveauStock;
            $article->save();

            return $article->mouvements()->create([
                ...$attributs,
                'type' => TypeMouvement::Entree,
                'quantite' => $quantite,
                'prix_unitaire' => $prixUnitaire,
                'chantier_id' => null,
            ]);
        });
    }

    /**
     * Réception d'un achat. $achat :
     *  - « nouveau » : crée la dépense d'achat (interne, à valider) ;
     *  - « existant » : rattache l'entrée à une dépense déjà saisie ($depenseId) ;
     *  - « aucun » : pas d'achat (stock initial, don, transfert).
     */
    public function receptionner(Article $article, float $quantite, float $prixUnitaire, array $attributs, User $auteur, string $achat = 'aucun', ?int $depenseId = null): MouvementStock
    {
        return DB::transaction(function () use ($article, $quantite, $prixUnitaire, $attributs, $auteur, $achat, $depenseId) {
            $mouvement = $this->entree($article, $quantite, $prixUnitaire, $attributs);
            if ($achat === 'existant') {
                $this->rattacherAchat($mouvement, (int) $depenseId);
            } elseif ($achat === 'nouveau' && $mouvement->valeur > 0) {
                $categorie = CategorieDepense::firstOrCreate(['nom' => 'Achats matériaux pour stock', 'portee' => PorteeDepense::Interne->value]);
                $depense = Depense::create([
                    'portee' => PorteeDepense::Interne, 'categorie_id' => $categorie->id,
                    'fournisseur_id' => $attributs['fournisseur_id'] ?? null, 'date_depense' => $attributs['date_mouvement'],
                    'libelle' => mb_strimwidth('Achat stock : '.$article->designation, 0, 255, '…'), 'montant' => $mouvement->valeur,
                    'mode_paiement' => 'especes', 'reference_piece' => $attributs['reference'] ?? null,
                    'statut' => StatutDepense::EnAttente, 'saisi_par' => $auteur->id,
                ]);
                $mouvement->update(['depense_id' => $depense->id]);
            }

            return $mouvement;
        });
    }

    /** Relie une entrée à son achat, pour que les matériaux ne soient comptés qu'à leur sortie. */
    public function rattacherAchat(MouvementStock $mouvement, int $depenseId): void
    {
        if ($mouvement->type !== TypeMouvement::Entree || $mouvement->depense_id) {
            throw ValidationException::withMessages(['depense_id' => 'Seule une entrée sans achat peut être rattachée.']);
        }
        if (! $this->achatsRattachables()->contains('id', $depenseId)) {
            throw ValidationException::withMessages(['depense_id' => 'Choisissez un achat de matériaux de la liste.']);
        }
        $mouvement->update(['depense_id' => $depenseId]);
    }

    /** Achats de matériaux (hors rejetés) pas encore entièrement entrés en stock. */
    public function achatsRattachables(): Collection
    {
        return Depense::with(['chantier', 'entreesStock'])
            ->where('statut', '!=', StatutDepense::Rejetee)->whereNull('source_type')
            ->whereHas('categorie', fn ($q) => $q->whereLike('nom', '%matériaux%'))
            ->latest('date_depense')->latest('id')->limit(300)->get()
            ->filter(fn (Depense $d) => (float) $d->montant - $d->part_stock > 0.5)->values();
    }

    /** Sortie de matériaux vers un chantier, valorisée au coût moyen. */
    public function sortie(Article $article, float $quantite, int $chantierId, array $attributs = []): MouvementStock
    {
        $this->verifierQuantite($quantite);

        return DB::transaction(function () use ($article, $quantite, $chantierId, $attributs) {
            $article = Article::lockForUpdate()->findOrFail($article->id);
            if ($quantite > (float) $article->stock_actuel) {
                throw ValidationException::withMessages([
                    'quantite' => "Stock insuffisant : {$article->stock_actuel} {$article->unite} disponible(s).",
                ]);
            }
            $article->stock_actuel = (float) $article->stock_actuel - $quantite;
            $article->save();

            return $article->mouvements()->create([
                ...$attributs,
                'type' => TypeMouvement::Sortie,
                'quantite' => $quantite,
                'prix_unitaire' => $article->cout_moyen,
                'chantier_id' => $chantierId,
                'fournisseur_id' => null,
            ]);
        });
    }

    /** Ajustement d'inventaire : $ecart positif (surplus) ou négatif (manquant). */
    public function ajustement(Article $article, float $ecart, array $attributs = []): MouvementStock
    {
        if ($ecart == 0.0) {
            throw ValidationException::withMessages(['quantite' => "L'écart d'inventaire ne peut pas être nul."]);
        }

        return DB::transaction(function () use ($article, $ecart, $attributs) {
            $article = Article::lockForUpdate()->findOrFail($article->id);
            if ((float) $article->stock_actuel + $ecart < 0) {
                throw ValidationException::withMessages(['quantite' => 'Le stock ne peut pas devenir négatif.']);
            }
            $article->stock_actuel = (float) $article->stock_actuel + $ecart;
            $article->save();

            return $article->mouvements()->create([
                ...$attributs,
                'type' => TypeMouvement::Ajustement,
                'quantite' => $ecart,
                'prix_unitaire' => $article->cout_moyen,
                'chantier_id' => null,
            ]);
        });
    }

    private function verifierQuantite(float $quantite): void
    {
        if ($quantite <= 0) {
            throw ValidationException::withMessages(['quantite' => 'La quantité doit être supérieure à 0.']);
        }
    }
}
