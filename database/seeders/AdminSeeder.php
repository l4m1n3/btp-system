<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Premier administrateur. Aucun mot de passe par défaut : il doit être défini dans .env (ADMIN_PASSWORD). */
class AdminSeeder extends Seeder
{
    /** Mots de passe déjà publiés dans le dépôt : refusés. */
    private const INTERDITS = ['password', 'ChangezMoi2026!'];

    public function run(): void
    {
        $email = config('btp.admin.email');
        $password = (string) config('btp.admin.password');

        if (User::where('email', $email)->exists()) {
            return;
        }
        if (mb_strlen($password) < 12 || in_array($password, self::INTERDITS, true)) {
            throw new RuntimeException('Définissez ADMIN_PASSWORD dans .env (12 caractères minimum, différent des anciens exemples), puis relancez la commande.');
        }

        User::create([
            'email' => $email,
            'name' => 'Administrateur',
            'role' => Role::Admin,
            'actif' => true,
            'password' => $password,
        ]);
        $this->command?->info("Administrateur créé : $email.");
    }
}
