<?php

namespace App\Console\Commands\Square;

use Illuminate\Console\Command;

class SimulateCommunityEngagementCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'square:simulate-engagement
                            {--limit=20 : Ignoré (commande désactivée)}
                            {--force : Ignoré (commande désactivée)}';

    /**
     * @var string
     */
    protected $description = '[DÉSACTIVÉ] Les J\'aime et commentaires automatiques sont interdits par les règles Apple/Google';

    public function handle(): int
    {
        $this->error('Cette commande est définitivement désactivée : aucun J\'aime ni commentaire automatique n\'est autorisé. Utilisez le Studio BANGO (studio:publish) pour publier du contenu depuis les comptes maison.');

        return self::FAILURE;
    }
}
