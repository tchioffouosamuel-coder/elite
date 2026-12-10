<?php

namespace App\Jobs;

use App\Models\Classe;
use App\Models\DocumentGenere;
use App\Models\Trimestre;
use App\Services\BulletinPrimaireService;
use App\Services\BulletinService;
use App\Support\Pdf\BulletinGenerator;
use App\Support\Pdf\BulletinPrimaireGenerator;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Fabrique une liasse de bulletins hors de la requête HTTP.
 *
 * Une classe de cinquante-quatre élèves demande une trentaine de secondes à
 * mPDF. Tenue dans la requête, elle dépassait le délai de la passerelle et
 * faisait tuer le conteneur par sa sonde de vivacité : toute l'école perdait
 * l'application le temps qu'un pod redémarre. Ici, rien ne surveille la
 * durée — le travail prend le temps qu'il lui faut.
 *
 * Le fichier produit est rangé dans {@see DocumentGenere}, en base, parce que
 * les pods ne partagent pas de disque : ce que ce processus écrirait sur le
 * sien serait illisible depuis le pod qui doit le servir.
 */
class GenererLiasseBulletins implements ShouldQueue
{
    use Queueable;

    /**
     * Une liasse de cinquante pages ne se reprend pas indéfiniment : deux
     * tentatives, puis l'échec est montré à l'utilisateur plutôt que laissé
     * en file.
     */
    public int $tries = 2;

    /**
     * Sans limite, un travail qui part en boucle occupe le worker pour de
     * bon. Dix minutes couvrent très largement la plus grosse des classes.
     */
    public int $timeout = 600;

    public function __construct(
        public readonly string $documentId,
        public readonly int $classeId,
        public readonly int $trimestreId,
        public readonly bool $primaire,
    ) {}

    public function handle(BulletinService $secondaire, BulletinPrimaireService $primaire): void
    {
        $document = DocumentGenere::find($this->documentId);

        if ($document === null || $document->statut === DocumentGenere::PRET) {
            return;
        }

        $document->forceFill(['statut' => DocumentGenere::EN_COURS, 'progression' => 5])->save();

        /*
         * Le job tourne hors requête : le périmètre d'établissement n'est pas
         * posé par l'en-tête HTTP. On le rétablit depuis le document, sans
         * quoi les requêtes scopées ne verraient aucune classe.
         */
        Tenant::poser([(int) $document->school_id]);

        $classe = Classe::with('school')->findOrFail($this->classeId);
        $trimestre = Trimestre::findOrFail($this->trimestreId);

        $donnees = $this->primaire
            ? $primaire->donneesClasse($classe, $trimestre)
            : $secondaire->donneesClasse($classe, $trimestre);

        $document->forceFill(['progression' => 40])->save();

        $pdf = $this->primaire
            ? (new BulletinPrimaireGenerator)->build($donnees)
            : (new BulletinGenerator)->build($donnees);

        $document->marquerPret($pdf);
    }

    /**
     * L'utilisateur attend devant un écran : un travail qui meurt doit le dire,
     * pas le laisser interroger un état qui ne changera plus.
     */
    public function failed(?Throwable $exception): void
    {
        DocumentGenere::find($this->documentId)
            ?->marquerEchoue($exception?->getMessage() ?? 'Échec inconnu de la génération.');
    }
}
