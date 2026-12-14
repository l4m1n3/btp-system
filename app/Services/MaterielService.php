<?php

namespace App\Services;

use App\Enums\EtatMateriel;
use App\Enums\PorteeDepense;
use App\Enums\StatutDepense;
use App\Models\CategorieDepense;
use App\Models\Depense;
use App\Models\Maintenance;
use App\Models\Materiel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Matériel et engins : règles communes à l'écran Logistique et à la saisie hors-ligne. */
class MaterielService
{
    public function __construct(private DepenseService $depenses) {}

    public static function reglesMaintenance(): array
    {
        return [
            'date_maintenance' => 'required|date|before_or_equal:today',
            'type' => 'required|in:preventive,corrective',
            'description' => 'required|string|max:255',
            'cout' => 'required|numeric|min:0',
            'etat_apres' => ['nullable', Rule::enum(EtatMateriel::class)],
            'creer_depense' => 'boolean',
        ];
    }

    public function affecter(Materiel $materiel, int $chantierId, string $dateDebut): void
    {
        if (in_array($materiel->etat, [EtatMateriel::EnPanne, EtatMateriel::HorsService, EtatMateriel::EnMaintenance])) {
            throw ValidationException::withMessages(['chantier_id' => 'Ce matériel n\'est pas en état d\'être affecté ('.$materiel->etat->label().').']);
        }
        DB::transaction(function () use ($materiel, $chantierId, $dateDebut) {
            $this->cloturerAffectation($materiel, $dateDebut);
            $materiel->affectations()->create(['chantier_id' => $chantierId, 'date_debut' => $dateDebut]);
            $materiel->update(['chantier_id' => $chantierId, 'etat' => EtatMateriel::Affecte]);
        });
    }

    public function liberer(Materiel $materiel, ?string $date = null): void
    {
        DB::transaction(function () use ($materiel, $date) {
            $this->cloturerAffectation($materiel, $date ?? now()->toDateString());
            $materiel->update(['chantier_id' => null, 'etat' => $materiel->etat === EtatMateriel::Affecte ? EtatMateriel::Disponible : $materiel->etat]);
        });
    }

    public function changerEtat(Materiel $materiel, EtatMateriel $etat): EtatMateriel
    {
        if ($etat === EtatMateriel::Disponible && $materiel->chantier_id) {
            $etat = EtatMateriel::Affecte; // réparé et toujours sur le chantier
        }
        $materiel->update(['etat' => $etat]);

        return $etat;
    }

    /**
     * Le coût de l'entretien est enregistré comme dépense (soumise à validation),
     * imputée au chantier si l'engin y est affecté, sinon en frais généraux.
     */
    public function maintenance(Materiel $materiel, array $data, User $auteur): Maintenance
    {
        return DB::transaction(function () use ($data, $materiel, $auteur) {
            $depenseId = null;
            if (! empty($data['creer_depense']) && (float) $data['cout'] > 0) {
                $portee = $materiel->chantier_id ? PorteeDepense::Chantier : PorteeDepense::Interne;
                $categorie = CategorieDepense::firstOrCreate(['nom' => 'Entretien et réparation matériel', 'portee' => $portee->value]);
                $depense = Depense::create([
                    'portee' => $portee, 'chantier_id' => $materiel->chantier_id, 'categorie_id' => $categorie->id,
                    'date_depense' => $data['date_maintenance'], 'libelle' => 'Maintenance '.$materiel->code.' : '.$data['description'],
                    'montant' => $data['cout'], 'mode_paiement' => 'especes', 'statut' => StatutDepense::EnAttente,
                    'saisi_par' => $auteur->id,
                ]);
                if (Gate::forUser($auteur)->allows('depenses.valider')) {
                    $this->depenses->valider($depense, $auteur);
                }
                $depenseId = $depense->id;
            }
            $maintenance = $materiel->maintenances()->create([...collect($data)->only(['date_maintenance', 'type', 'description', 'cout'])->all(), 'depense_id' => $depenseId]);
            if (! empty($data['etat_apres'])) {
                $this->changerEtat($materiel, EtatMateriel::from($data['etat_apres']));
            }

            return $maintenance;
        });
    }

    private function cloturerAffectation(Materiel $materiel, string $date): void
    {
        $materiel->affectations()->whereNull('date_fin')->update(['date_fin' => $date]);
    }
}
