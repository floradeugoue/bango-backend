<?php

namespace App\Console\Commands\Auth;

use Database\Seeders\ReviewerAccountSeeder;
use Illuminate\Console\Command;

class SeedReviewerAccountCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'app:seed-reviewer-account';

    /**
     * @var string
     */
    protected $description = 'Génère ou met à jour le compte de démonstration pour les vérificateurs Apple et Google à partir de REVIEWER_PASSWORD';

    public function handle(): int
    {
        $password = config('services.reviewer.password');
        if (! is_string($password) || trim($password) === '') {
            $this->error('La variable d\'environnement REVIEWER_PASSWORD doit être définie (sans valeur par défaut) avant d\'exécuter cette commande.');

            return self::FAILURE;
        }

        $this->info('Génération du compte de démonstration pour vérificateurs...');

        $seeder = new ReviewerAccountSeeder;
        $seeder->run();

        $this->info('Compte de démonstration vérificateur et compte officiel BANGO générés avec succès !');
        $this->line('  Email: reviewer@bangoapp.com');
        $this->line('  Mot de passe: [défini via REVIEWER_PASSWORD]');
        $this->line('  Nom: Kouamé N\'Dri (@kouame_bango)');

        return self::SUCCESS;
    }
}
