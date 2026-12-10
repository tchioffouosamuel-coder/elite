<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\GenererLiasseBulletins;
use App\Models\Classe;
use App\Models\Eleve;
use App\Models\Trimestre;
use App\Services\BulletinPrimaireService;
use App\Services\LiasseBulletinsService;
use App\Support\Pdf\BulletinPrimaireGenerator;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulletins du primaire et de la maternelle : même découpage que le
 * secondaire (un élève ou toute la classe dans un document unique), mais
 * grille par volets d'évaluation et notation sur barème.
 */
class BulletinPrimaireController extends Controller
{
    public function __construct(
        private readonly BulletinPrimaireService $service,
        private readonly LiasseBulletinsService $liasses,
    ) {}

    public function show(Request $request, int $eleveId): Response
    {
        $eleve = Eleve::forSchool(Tenant::schoolIds())
            ->dansPerimetre($request->user())
            ->with('classe.school', 'classe.niveauScolaire', 'classe.titulaire')
            ->findOrFail($eleveId);

        if (! $eleve->classe) {
            return ApiResponse::error("Cet élève n'est affecté à aucune classe.", 422);
        }

        $trimestre = $this->trimestre($request, $eleve->classe->school_id);
        $donnees = $this->service->donneesClasse($eleve->classe, $trimestre, [$eleve->id]);

        return $this->pdf($donnees, 'bulletin-'.Str::slug($eleve->nom_complet).'-'.Str::slug($trimestre->libelle));
    }

    /**
     * Demande la liasse de la classe, et rend de quoi la suivre.
     *
     * La génération ne tient plus dans la requête : une grande section de
     * cinquante-quatre enfants demande une trentaine de secondes à mPDF,
     * assez pour dépasser le délai de la passerelle et faire tuer le
     * conteneur par sa sonde de vivacité. Ici on rend un identifiant en
     * quelques millisecondes, et le fichier se fabrique derrière
     * ({@see GenererLiasseBulletins}).
     */
    public function demander(Request $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);
        $trimestre = $this->resoudreTrimestre($request, $classe->school_id);
        abort_unless($trimestre, 422, 'Aucun trimestre actif pour cet établissement.');

        $document = $this->liasses->demander(
            $classe,
            $trimestre,
            $request->user(),
            primaire: true,
            forcer: $request->boolean('forcer'),
        );

        return ApiResponse::success(
            DocumentGenereController::etat($document),
            $document->estPret()
                ? 'Liasse déjà disponible.'
                : 'Génération lancée : la liasse sera disponible dans un instant.',
        );
    }

    public function classe(Request $request, int $classeId): Response
    {
        $classe = Classe::forSchool(Tenant::schoolIds())
            ->with('school', 'niveauScolaire', 'titulaire')
            ->findOrFail($classeId);

        $trimestre = $this->trimestre($request, $classe->school_id);
        $donnees = $this->service->donneesClasse($classe, $trimestre);

        return $this->pdf($donnees, 'bulletins-'.Str::slug($classe->nom).'-'.Str::slug($trimestre->libelle));
    }

    private function trimestre(Request $request, int $schoolId): Trimestre
    {
        $query = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->where('school_id', $schoolId)
        );

        return ($id = $request->integer('trimestre_id'))
            ? $query->findOrFail($id)
            : $query->where('is_active', true)->firstOrFail();
    }

    private function pdf(array $donnees, string $nom): Response
    {
        return response((new BulletinPrimaireGenerator)->build($donnees), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$nom.'.pdf"',
        ]);
    }
}
