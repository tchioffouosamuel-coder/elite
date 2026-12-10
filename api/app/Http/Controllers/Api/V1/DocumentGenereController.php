<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DocumentGenere;
use App\Support\LienSigne;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suivi et retrait des documents fabriqués en arrière-plan.
 *
 * L'écran demande une liasse, reçoit un identifiant, puis interroge cet état
 * jusqu'à ce qu'il se fixe. Le fichier lui-même se retire par un lien signé
 * et temporaire : le navigateur l'ouvre directement, sans jeton
 * d'authentification à porter dans un en-tête — ce qui évite d'avoir à
 * charger le PDF en mémoire côté client pour le réafficher ensuite.
 */
class DocumentGenereController extends Controller
{
    /** Durée de validité d'un lien de retrait. */
    private const LIEN_MINUTES = 30;

    public function show(Request $request, string $id): JsonResponse
    {
        $document = DocumentGenere::forSchool(Tenant::schoolIds())->findOrFail($id);

        return ApiResponse::success($this->etat($document));
    }

    /**
     * Le fichier, servi sur signature.
     *
     * Pas de `auth:sanctum` ici : c'est la signature qui autorise, et elle a
     * été remise à un compte qui voyait déjà ce document. Sans cela, le
     * navigateur ne pourrait pas ouvrir l'URL lui-même.
     */
    public function fichier(Request $request, string $id): Response
    {
        $document = DocumentGenere::findOrFail($id);

        abort_unless($document->estPret(), 409, "Ce document n'est pas encore prêt.");
        abort_if(
            $document->expire_le !== null && $document->expire_le->isPast(),
            410,
            'Ce document a expiré : relancez la génération.',
        );

        return response($document->contenu, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$document->nom_fichier.'"',
            'Content-Length' => (string) strlen((string) $document->contenu),
            // Le lien est signé et temporaire : un cache partagé n'a rien à
            // faire de cette réponse.
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    /**
     * État remis à l'écran. Le lien de retrait n'apparaît qu'une fois le
     * document prêt — un lien vers un fichier inexistant n'aiderait personne.
     *
     * @return array<string, mixed>
     */
    public static function etat(DocumentGenere $document): array
    {
        return [
            'id' => $document->id,
            'statut' => $document->statut,
            'progression' => $document->progression,
            'libelle' => $document->libelle,
            'nom_fichier' => $document->nom_fichier,
            'taille' => $document->taille,
            'erreur' => $document->statut === DocumentGenere::ECHOUE
                // Le détail technique reste dans la table pour le diagnostic ;
                // l'écran reçoit de quoi agir, pas une trace d'exception.
                ? "La génération a échoué. Réessayez, et prévenez l'administrateur si cela se reproduit."
                : null,
            'lien' => $document->estPret() ? self::lienDeRetrait($document) : null,
        ];
    }

    /**
     * Le lien de retrait.
     *
     * Signe sur le chemin seul : le schema et l'hote ne sont pas maitrises
     * par le serveur derriere un proxy qui termine le TLS
     * ({@see LienSigne}).
     */
    private static function lienDeRetrait(DocumentGenere $document): string
    {
        return LienSigne::temporaire(
            'api.v1.documents-generes.fichier',
            now()->addMinutes(self::LIEN_MINUTES),
            ['id' => $document->id],
        );
    }
}
