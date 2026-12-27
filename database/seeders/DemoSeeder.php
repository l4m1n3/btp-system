<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Enums\StatutDepense;
use App\Models\Article;
use App\Models\CategorieDepense;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Conge;
use App\Models\Employe;
use App\Models\Fournisseur;
use App\Models\Marche;
use App\Models\Materiel;
use App\Models\Pointage;
use App\Models\RapportJournalier;
use App\Models\User;
use App\Services\PaieService;
use App\Services\StockService;
use Illuminate\Database\Seeder;

/**
 * Jeu de données de démonstration (fictif) : php artisan db:seed --class=DemoSeeder
 * Tous les comptes de démo ont le mot de passe « password ».
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('Les comptes de démonstration (mot de passe « password ») sont interdits en production.');
        }
        mt_srand(2026);
        $this->call(ReferentielSeeder::class);

        // ── Utilisateurs ───────────────────────────────────────────────
        $u = fn(string $nom, string $email, Role $role) => User::firstOrCreate(['email' => $email], ['name' => $nom, 'role' => $role, 'password' => 'password', 'actif' => true]);
        $admin = $u('Administrateur démo', 'admin@demo.local', Role::Admin);
        $direction = $u('Aïchatou Mahamadou', 'direction@demo.local', Role::Direction);
        $comptable = $u('Ibrahim Moussa', 'comptable@demo.local', Role::Comptable);
        $chef1 = $u('Abdoulaye Hamani', 'chef1@demo.local', Role::ChefChantier);
        $chef2 = $u('Ramatou Issoufou', 'chef2@demo.local', Role::ChefChantier);
        $u('Mariama Garba', 'rh@demo.local', Role::Rh);
        $logisticien = $u('Oumarou Seydou', 'logistique@demo.local', Role::Logistique);

        // ── Clients, fournisseurs ──────────────────────────────────────

    }
}
