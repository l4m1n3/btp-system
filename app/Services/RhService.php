<?php

namespace App\Services;

use App\Enums\StatutConge;
use App\Enums\TypeConge;
use App\Models\Avance;
use App\Models\Conge;
use App\Models\PeriodePaie;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Congés et avances : règles communes à l'écran RH et à la saisie hors-ligne. */
class RhService
{
    public static function reglesConge(): array
    {
        return [
            'employe_id' => 'required|exists:employes,id',
            'type' => ['required', Rule::enum(TypeConge::class)],
            'date_debut' => 'required|date',
            'date_fin' => 'required|date|after_or_equal:date_debut',
            'motif' => 'nullable|string|max:255',
            'approuver' => 'boolean',
        ];
    }

    public static function reglesAvance(): array
    {
        return [
            'employe_id' => 'required|exists:employes,id',
            'date_avance' => 'required|date|before_or_equal:today',
            'montant' => 'required|numeric|min:1',
            'motif' => 'nullable|string|max:255',
            'periode_retenue' => ['required', 'date_format:Y-m'],
        ];
    }

    public function enregistrerConge(array $data, User $auteur): Conge
    {
        $chevauche = Conge::where('employe_id', $data['employe_id'])->where('statut', '!=', StatutConge::Refuse)
            ->whereDate('date_debut', '<=', $data['date_fin'])->whereDate('date_fin', '>=', $data['date_debut'])->exists();
        if ($chevauche) {
            throw ValidationException::withMessages(['date_debut' => 'Cette période chevauche un congé déjà enregistré pour cet employé.']);
        }

        $approuve = ! empty($data['approuver']) || $data['type'] === TypeConge::AbsenceInjustifiee->value;

        return Conge::create([
            ...collect($data)->only(['employe_id', 'type', 'date_debut', 'date_fin'])->all(),
            'motif' => ($data['motif'] ?? null) ?: null,
            'statut' => $approuve ? StatutConge::Approuve : StatutConge::Demande,
            'traite_par' => $approuve ? $auteur->id : null,
        ]);
    }

    public function traiterConge(Conge $conge, bool $approuve, User $auteur): void
    {
        if ($conge->statut !== StatutConge::Demande) {
            throw ValidationException::withMessages(['statut' => 'Cette demande de congé a déjà été traitée.']);
        }
        $conge->update(['statut' => $approuve ? StatutConge::Approuve : StatutConge::Refuse, 'traite_par' => $auteur->id]);
    }

    public function enregistrerAvance(array $data): Avance
    {
        if (PeriodePaie::where('mois', $data['periode_retenue'])->where('statut', 'cloturee')->exists()) {
            throw ValidationException::withMessages(['periode_retenue' => 'La paie de ce mois est clôturée : choisissez un mois suivant.']);
        }

        return Avance::create([
            ...collect($data)->only(['employe_id', 'date_avance', 'montant', 'periode_retenue'])->all(),
            'motif' => ($data['motif'] ?? null) ?: null,
        ]);
    }
}
