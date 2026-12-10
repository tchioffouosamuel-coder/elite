<?php

namespace App\Console\Commands;

use App\Models\DocumentGenere;
use Illuminate\Console\Command;

/**
 * Efface les documents fabriqués en arrière-plan dont la date d'expiration
 * est passée.
 *
 * Leur contenu vit en base, faute de disque partagé entre les pods : une
 * liasse pèse environ un mégaoctet, et une école qui en édite une par classe
 * et par trimestre en accumulerait des centaines. On garde le document — sa
 * trace, qui l'a demandé, quand — et on relâche le blob.
 */
class PurgerDocumentsGeneres extends Command
{
    protected $signature = 'documents:purger
        {--tout : Efface aussi les contenus non expirés}';

    protected $description = 'Relâche le contenu des documents générés arrivés à expiration';

    public function handle(): int
    {
        $requete = DocumentGenere::whereNotNull('contenu');

        if (! $this->option('tout')) {
            $requete->whereNotNull('expire_le')->where('expire_le', '<=', now());
        }

        // `update()` plutôt qu'une suppression : l'écran d'un utilisateur qui
        // revient sur un vieux lien doit pouvoir lui dire que le document a
        // expiré, plutôt que de ne rien trouver du tout.
        $relaches = $requete->update(['contenu' => null, 'taille' => null]);

        $this->info("{$relaches} document(s) relâché(s).");

        return self::SUCCESS;
    }
}
