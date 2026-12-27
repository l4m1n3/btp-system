<?php

namespace App\Livewire\Chantiers;

use App\Livewire\Concerns\Notifie;
use App\Models\Attachement as AttachementModel;
use App\Models\Chantier;
use App\Models\DevisLigne;
use App\Services\AvenantService;
use App\Services\DecompteService;
use App\Services\Devis\AttachementService;
use App\Services\Devis\CalculDevis;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Saisie d'un attachement : pour chaque poste du devis, la quantité réalisée CUMULÉE depuis le début
 * (ou un pourcentage pour les forfaits). Si le devis couvre plusieurs sites, la saisie se fait par site et le
 * cumul est leur somme ; il reste corrigeable (forfait commun à tous les sites). Montants, sous-totaux et avancement se calculent en direct.
 */
class Attachement extends Component
{
    use Notifie;

    public Chantier $chantier;

    public AttachementModel $attachement;

    public string $date_attachement = '';

    public string $controleur = '';

    public string $observations = '';

    public string $motif_depassement = '';

    /** @var array<int,string> devis_ligne_id => quantité cumulée saisie */
    public array $quantites = [];

    /** @var array<int,array<int,string>> devis_ligne_id => [devis_site_id => quantité cumulée du site] */
    public array $quantitesSites = [];

    /** @var array<int,string> devis_ligne_id => remarque du contrôleur */
    public array $remarques = [];

    public function mount(Chantier $chantier, ?AttachementModel $attachement = null): void
    {
        $this->authorize('chantier.voir', $chantier);
        $this->chantier = $chantier;

        if (! $attachement?->exists) {
            $this->authorize('chantier.suivre', $chantier);
            $attachement = app(AttachementService::class)->nouveau($chantier, auth()->user());
            $this->redirectRoute('chantiers.attachement', ['chantier' => $chantier, 'attachement' => $attachement], navigate: true);
        }
        abort_unless($attachement->chantier_id === $chantier->id, 404);

        $this->attachement = $attachement;
        $this->date_attachement = $attachement->date_attachement->toDateString();
        $this->controleur = (string) $attachement->controleur;
        $this->observations = (string) $attachement->observations;
        $this->motif_depassement = (string) $attachement->motif_depassement;
        $this->charger();
    }

    /** mount() ne s'exécute qu'à l'ouverture : le droit est revérifié à chaque action. */
    public function hydrate(): void
    {
        $this->authorize('chantier.voir', $this->chantier);
    }

    private function charger(): void
    {
        $details = $this->attachement->details();
        $devis = $this->chantier->devis;
        $sites = $devis?->sites()->pluck('id') ?? collect();
        $this->quantites = $this->quantitesSites = $this->remarques = [];
        foreach ($devis?->postes()->pluck('id') ?? [] as $id) {
            $d = $details[$id] ?? null;
            if ($d && $d['cumul'] != 0.0) {
                $this->quantites[$id] = self::format($d['cumul']);
            } elseif ($d && CalculDevis::sommeSites($d['sites'])) {
                $this->quantites[$id] = '0'; // cumul volontairement ramené à 0
            }
            $this->remarques[$id] = (string) ($d['observation'] ?? '');
            foreach ($sites as $s) {
                $this->quantitesSites[$id][$s] = self::format($d['sites'][$s] ?? null);
            }
        }
    }

    /** Quantité d'un site modifiée : le cumul du poste redevient la somme des sites. */
    public function updatedQuantitesSites($valeur, ?string $cle = null): void
    {
        if ($cle !== null) {
            $this->recalculerCumul((int) explode('.', $cle)[0]);
        }
    }

    /** Cumul vidé : on revient à la somme des sites. */
    public function updatedQuantites($valeur, ?string $cle = null): void
    {
        if ($cle !== null && trim((string) $valeur) === '') {
            $this->recalculerCumul((int) $cle);
        }
    }

    private function recalculerCumul(int $ligneId): void
    {
        $this->quantites[$ligneId] = self::format(CalculDevis::sommeSites($this->quantitesSites[$ligneId] ?? []));
    }

    private function peutModifier(): bool
    {
        return ! $this->attachement->estValide() && Gate::allows('chantier.suivre', $this->chantier);
    }

    /** Pourcentage saisi pour un poste (forfaits) → quantité correspondante. */
    public function fixerPourcentage(int $ligneId, $pct): void
    {
        abort_unless($this->peutModifier(), 403);
        $ligne = $this->chantier->devis->appliquerAvenants()->lignes->where('type', DevisLigne::POSTE)->firstWhere('id', $ligneId);
        $p = CalculDevis::nombre($pct);
        if (! $ligne || $ligne->quantite === null || $p === null) {
            return;
        }
        $this->quantites[$ligneId] = self::format(round((float) $ligne->quantite * max(0, $p) / 100, 3));
    }

    /** Reporte la quantité prévue (100 %) sur tous les postes d'un titre. */
    public function toutRealise(int $titreId): void
    {
        abort_unless($this->peutModifier(), 403);
        $lignes = $this->chantier->devis->appliquerAvenants()->lignes;
        $enfants = [$titreId];
        foreach ($lignes as $l) { // les lignes sont dans l'ordre : un enfant suit toujours son parent
            if (in_array($l->parent_id, $enfants, true)) {
                $enfants[] = $l->id;
                if ($l->estPoste() && $l->quantite !== null) {
                    $this->quantites[$l->id] = self::format((float) $l->quantite);
                }
            }
        }
    }

    private function regles(): array
    {
        $quantite = ['nullable', function ($attr, $v, $fail) {
            $n = CalculDevis::nombre($v);
            if ($v !== null && $v !== '' && ($n === null || $n < 0)) {
                $fail('Quantité invalide.');
            }
        }];

        return [
            'date_attachement' => 'required|date|before_or_equal:today',
            'controleur' => 'nullable|string|max:255',
            'observations' => 'nullable|string|max:5000',
            'motif_depassement' => 'nullable|string|max:500',
            'quantites.*' => $quantite,
            'quantitesSites.*.*' => $quantite,
            'remarques.*' => 'nullable|string|max:1000',
        ];
    }

    public function enregistrer(AttachementService $service): void
    {
        abort_unless($this->peutModifier(), 403);
        $this->validate($this->regles(), [], ['date_attachement' => 'date', 'controleur' => 'contrôleur']);
        $service->enregistrer($this->attachement, $this->quantites, $this->entete(), $this->quantitesSites, $this->remarques);
        $this->succes('Attachement enregistré.');
    }

    public function valider(AttachementService $service): void
    {
        $this->authorize('attachements.valider');
        abort_unless($this->peutModifier(), 403);
        $this->validate($this->regles(), [], ['date_attachement' => 'date', 'controleur' => 'contrôleur']);
        $service->enregistrer($this->attachement, $this->quantites, $this->entete(), $this->quantitesSites, $this->remarques);
        $service->valider($this->attachement->refresh(), auth()->user());
        $this->attachement->refresh();
        $this->succes("Attachement n°{$this->attachement->numero} validé : avancement ".number_format((float) $this->attachement->avancement, 1, ',', ' ').' %.');
    }

    public function annulerValidation(AttachementService $service): void
    {
        $this->authorize('attachements.valider');
        $service->annulerValidation($this->attachement);
        $this->attachement->refresh();
        $this->charger();
        $this->succes('Attachement remis en brouillon.');
    }

    /** Attachement validé → décompte du marché, au montant de la période. */
    public function genererDecompte(DecompteService $service)
    {
        $this->authorize('marches.manage');
        try {
            $decompte = $service->genererDepuisAttachement($this->attachement);
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());

            return null;
        }
        session()->flash('success', "Décompte n°{$decompte->numero} créé : ".fcfa($decompte->montant_ht).' HT.');

        return $this->redirectRoute('marches.show', $decompte->marche_id, navigate: true);
    }

    /** Enregistre la saisie puis prépare un avenant avec les quantités en dépassement. */
    public function preparerAvenant(AttachementService $service, AvenantService $avenants)
    {
        $this->authorize('marches.manage');
        abort_unless($this->peutModifier(), 403);
        $this->validate($this->regles());
        $service->enregistrer($this->attachement, $this->quantites, $this->entete(), $this->quantitesSites, $this->remarques);
        try {
            $avenant = $avenants->depuisDepassements($this->attachement->refresh(), auth()->user());
        } catch (ValidationException $e) {
            $this->erreur($e->validator->errors()->first());

            return null;
        }

        return $this->redirectRoute('marches.avenant', [$avenant->marche_id, $avenant], navigate: true);
    }

    public function supprimer(AttachementService $service)
    {
        abort_unless($this->peutModifier(), 403);
        $service->supprimer($this->attachement);
        session()->flash('success', 'Attachement supprimé.');

        return $this->redirectRoute('chantiers.show', ['chantier' => $this->chantier, 'onglet' => 'devis'], navigate: true);
    }

    private function entete(): array
    {
        return [
            'date_attachement' => $this->date_attachement,
            'controleur' => $this->controleur ?: null,
            'observations' => $this->observations ?: null,
            'motif_depassement' => trim($this->motif_depassement) ?: null,
        ];
    }

    /** Postes dont le cumul a été saisi à la main et diffère de la somme des sites. */
    private function cumulsCorriges(array $quantites): array
    {
        return array_keys(array_filter($this->quantitesSites, function ($parSite, $id) use ($quantites) {
            $somme = CalculDevis::sommeSites($parSite) ?? 0.0;

            return abs($somme - (CalculDevis::nombre($quantites[$id] ?? null) ?? 0.0)) > 1e-6;
        }, ARRAY_FILTER_USE_BOTH));
    }

    public static function format(float|int|null $q): string
    {
        if ($q === null) {
            return '';
        }

        return rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
    }

    public function render()
    {
        $devis = $this->chantier->devis()->firstOrFail()->appliquerAvenants($this->attachement->avenantsPrisEnCompte());
        $precedent = $this->attachement->precedent();
        $sites = $devis->sites;
        $quantites = $this->attachement->estValide() ? $this->attachement->quantites() : $this->quantites;
        $calcul = $devis->calculer($quantites, $precedent?->quantites() ?? []);

        return view('livewire.chantiers.attachement', [
            'devis' => $devis,
            'calcul' => $calcul,
            'sites' => $sites,
            'corriges' => $sites->isEmpty() ? [] : $this->cumulsCorriges($quantites),
            'precedent' => $precedent,
            'modifiable' => $this->peutModifier(),
            'decompte' => $this->attachement->estValide() ? $this->attachement->load('decomptes')->decompteActif() : null,
        ])->title("Attachement n°{$this->attachement->numero} — {$this->chantier->nom}");
    }
}
