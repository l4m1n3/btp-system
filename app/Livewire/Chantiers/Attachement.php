<?php

namespace App\Livewire\Chantiers;

use App\Livewire\Concerns\Notifie;
use App\Models\Attachement as AttachementModel;
use App\Models\Chantier;
use App\Services\Devis\AttachementService;
use App\Services\Devis\CalculDevis;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Saisie d'un attachement : pour chaque poste du devis, la quantité réalisée CUMULÉE depuis le début
 * (ou un pourcentage pour les forfaits). Montants, sous-totaux et avancement se calculent en direct.
 */
class Attachement extends Component
{
    use Notifie;

    public Chantier $chantier;

    public AttachementModel $attachement;

    public string $date_attachement = '';

    public string $controleur = '';

    public string $observations = '';

    /** @var array<int,string> devis_ligne_id => quantité cumulée saisie */
    public array $quantites = [];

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
        $this->quantites = collect($attachement->quantites())->map(fn ($q) => self::format($q))->all();
    }

    private function peutModifier(): bool
    {
        return ! $this->attachement->estValide() && Gate::allows('chantier.suivre', $this->chantier);
    }

    /** Pourcentage saisi pour un poste (forfaits) → quantité correspondante. */
    public function fixerPourcentage(int $ligneId, $pct): void
    {
        abort_unless($this->peutModifier(), 403);
        $ligne = $this->chantier->devis->postes()->find($ligneId);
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
        $lignes = $this->chantier->devis->lignes()->get();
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
        return [
            'date_attachement' => 'required|date|before_or_equal:today',
            'controleur' => 'nullable|string|max:255',
            'observations' => 'nullable|string|max:5000',
            'quantites.*' => ['nullable', function ($attr, $v, $fail) {
                $n = CalculDevis::nombre($v);
                if ($v !== null && $v !== '' && ($n === null || $n < 0)) {
                    $fail('Quantité invalide.');
                }
            }],
        ];
    }

    public function enregistrer(AttachementService $service): void
    {
        abort_unless($this->peutModifier(), 403);
        $this->validate($this->regles(), [], ['date_attachement' => 'date', 'controleur' => 'contrôleur']);
        $service->enregistrer($this->attachement, $this->quantites, $this->entete());
        $this->succes('Attachement enregistré.');
    }

    public function valider(AttachementService $service): void
    {
        $this->authorize('attachements.valider');
        abort_unless($this->peutModifier(), 403);
        $this->validate($this->regles(), [], ['date_attachement' => 'date', 'controleur' => 'contrôleur']);
        $service->enregistrer($this->attachement, $this->quantites, $this->entete());
        $service->valider($this->attachement->refresh(), auth()->user());
        $this->attachement->refresh();
        $this->succes("Attachement n°{$this->attachement->numero} validé : avancement ".number_format((float) $this->attachement->avancement, 1, ',', ' ').' %.');
    }

    public function annulerValidation(AttachementService $service): void
    {
        $this->authorize('attachements.valider');
        $service->annulerValidation($this->attachement);
        $this->attachement->refresh();
        $this->succes('Attachement remis en brouillon.');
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
        ];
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
        $devis = $this->chantier->devis()->with('lignes')->firstOrFail();
        $precedent = $this->attachement->precedent();
        $quantites = $this->attachement->estValide() ? $this->attachement->quantites() : $this->quantites;
        $calcul = $devis->calculer($quantites, $precedent?->quantites() ?? []);

        return view('livewire.chantiers.attachement', [
            'devis' => $devis,
            'calcul' => $calcul,
            'precedent' => $precedent,
            'modifiable' => $this->peutModifier(),
        ])->title("Attachement n°{$this->attachement->numero} — {$this->chantier->nom}");
    }
}
