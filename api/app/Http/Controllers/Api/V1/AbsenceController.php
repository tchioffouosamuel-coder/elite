<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\AbsenceModeleClassesExport;
use App\Exports\AbsenceModeleExport;
use App\Exports\AbsenceReleveExport;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BulkSaveAbsencesRequest;
use App\Models\Classe;
use App\Models\Trimestre;
use App\Services\DisciplineService;
use App\Services\EmploiDuTempsService;
use App\Support\Pdf\FicheAppelHebdomadaireGenerator;
use App\Support\Pdf\MpdfFactory;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class AbsenceController extends Controller
{
    public function __construct(
        private readonly DisciplineService $service,
        private readonly EmploiDuTempsService $emploiDuTemps,
    ) {}

    public function index(Request $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($request->integer('trimestre_id'));

        return ApiResponse::success($this->service->grille($classe, $trimestre));
    }

    public function bulkStore(BulkSaveAbsencesRequest $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($request->integer('trimestre_id'));

        $count = $this->service->sauvegarderEnLot($classe, $trimestre, $request->input('absences'), $request->user());

        return ApiResponse::success(['saved' => $count], "{$count} enregistrement(s) mis à jour.");
    }

    /** Modèle vide (matricule + nom déjà remplis) à téléverser via import(). */
    public function modele(int $classeId): BinaryFileResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);

        abort_if(
            ! $classe->school->estSecondaire(),
            422,
            "Au primaire et en maternelle, l'assiduité se déduit des appels : il n'y a rien à importer ici."
        );

        $nomFichier = 'modele-absences-'.Str::slug($classe->nom).'.xlsx';

        return Excel::download(new AbsenceModeleExport($this->service->lignesModele($classe)), $nomFichier);
    }

    public function import(Request $request, int $classeId): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv'], 'trimestre_id' => ['required', 'integer']]);

        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($request->integer('trimestre_id'));

        $result = $this->service->importerAbsencesDepuisExcel(
            $classe->school_id, $classe, $trimestre, $request->file('file'), $request->user(),
            $request->boolean('confirmer_remplacement'),
        );

        // Au moins une ligne valide remplacerait une correction déjà
        // saisie et différente : rien n'a été écrit, l'écran doit faire
        // confirmer explicitement avant de renvoyer la même requête.
        if ($result['confirmation_requise']) {
            return ApiResponse::error(
                'Cet import remplacerait des corrections déjà saisies : ajoutez confirmer_remplacement=1 pour confirmer.',
                409,
                ['conflits' => $result['conflits'], 'failed' => $result['failed'], 'errors' => $result['errors']],
            );
        }

        return ApiResponse::success($result, "{$result['imported']} correction(s) importée(s).");
    }

    /**
     * Modèle d'assiduité de tout l'établissement : une feuille de calcul par
     * classe du secondaire, à remplir hors ligne puis renvoyer d'un bloc via
     * {@see importClasses()} — le pendant « toutes classes » de
     * {@see modele()}, pour ne pas enchaîner vingt allers-retours un trimestre
     * entier d'absences.
     */
    public function modeleClasses(Request $request): BinaryFileResponse
    {
        $classes = $this->service->classesPourModele(
            Tenant::schoolIds(),
            $request->user(),
            $request->integer('classe_id') ?: null,
        );

        abort_if(
            $classes->isEmpty(),
            404,
            "Aucune classe du secondaire à exporter : au primaire et en maternelle, l'assiduité se déduit des appels."
        );

        return Excel::download(
            new AbsenceModeleClassesExport($classes, fn (Classe $classe) => $this->service->lignesModele($classe)),
            'modele-absences-'.now()->toDateString().'.xlsx',
        );
    }

    /** Renvoi du classeur rempli par {@see modeleClasses()} : toutes les feuilles d'un coup. */
    public function importClasses(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:20480'],
            'trimestre_id' => ['required', 'integer'],
        ]);

        // Le trimestre appartient à une seule école : c'est lui qui désigne
        // celle dont les classes seront reconnues dans le classeur, même en
        // mode agrégé.
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->with('anneeScolaire')->findOrFail($request->integer('trimestre_id'));

        $classes = $this->service
            ->classesPourModele($trimestre->anneeScolaire->school_id, $request->user())
            ->keyBy('id');

        $result = $this->service->importerAbsencesGroupeDepuisExcel(
            $classes, $trimestre, $request->file('file'), $request->user(),
            $request->boolean('confirmer_remplacement'),
        );

        if ($result['confirmation_requise']) {
            return ApiResponse::error(
                'Cet import remplacerait des corrections déjà saisies : ajoutez confirmer_remplacement=1 pour confirmer.',
                409,
                ['conflits' => $result['conflits'], 'failed' => $result['failed'], 'errors' => $result['errors']],
            );
        }

        return ApiResponse::success($result, "{$result['imported']} correction(s) importée(s) sur {$result['classes']} classe(s).");
    }

    /**
     * Relevé d'assiduité de la classe en tableur — l'état réel, à distinguer
     * de {@see modele()} qui ne produit qu'un gabarit vide à remplir.
     *
     * Ouvert à tous les niveaux, contrairement au couple modèle/import :
     * exporter ce que les appels ont produit a du sens au primaire et en
     * maternelle, alors que réimporter des journées y entrerait en conflit
     * avec le calcul (cf. {@see \App\Services\DisciplineService::grille()}).
     */
    public function excel(Request $request, int $classeId): BinaryFileResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($request->integer('trimestre_id'));

        $lignes = $this->service->grille($classe, $trimestre);
        $unite = $classe->school->estSecondaire() ? 'heures' : 'jours';

        return Excel::download(
            new AbsenceReleveExport($lignes, $classe->nom, $unite),
            'assiduite-'.Str::slug($classe->nom).'-'.Str::slug($trimestre->libelle).'.xlsx',
        );
    }

    public function bilan(Request $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($request->integer('trimestre_id'));

        return ApiResponse::success($this->service->bilanClasse($classe, $trimestre));
    }

    /**
     * Taux de fréquentation trimestriel (par sexe) et taux de fréquentation
     * des minorités — rubriques du rapport de fin de trimestre MINEDUB.
     */
    public function frequentation(Request $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($request->integer('trimestre_id'));

        return ApiResponse::success([
            'par_sexe' => $this->service->tauxFrequentation($classe, $trimestre),
            'par_minorite' => $this->service->tauxFrequentationMinorites($classe, $trimestre),
        ]);
    }

    public function bilanPdf(Request $request, int $classeId): Response
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);
        $trimestre = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->with('anneeScolaire')->findOrFail($request->integer('trimestre_id'));

        return MpdfFactory::streamFromView('pdf.bilan-disciplinaire', [
            'classe' => $classe,
            'trimestre' => $trimestre,
            'bilan' => $this->service->bilanClasse($classe, $trimestre),
            'eleves' => $this->service->lignesDetail($classe, $trimestre),
        ], "bilan-disciplinaire-{$classe->nom}.pdf", school: $classe->school);
    }

    /**
     * Fiche d'appel hebdomadaire remplie (une colonne par période, croix
     * rouge sur les absences relevées à l'appel) — `semaine` est une date
     * quelconque de la semaine visée, ramenée à son lundi.
     */
    public function ficheHebdomadairePdf(Request $request, int $classeId): Response
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->with('school')->findOrFail($classeId);

        $semaine = $request->date('semaine') ?? now();
        $lundi = Carbon::parse($semaine)->startOfWeek(Carbon::MONDAY);

        $grille = $this->emploiDuTemps->ficheAppelHebdomadaire($classe, $lundi);

        return response(
            (new FicheAppelHebdomadaireGenerator)->build($classe, $grille),
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="fiche-appel-'.$classe->nom.'-'.$lundi->toDateString().'.pdf"',
            ]
        );
    }
}
