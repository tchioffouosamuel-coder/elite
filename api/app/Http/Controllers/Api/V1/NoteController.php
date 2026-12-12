<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\NoteClasseurExport;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BulkSaveNotesRequest;
use App\Models\ClasseMatiere;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Services\NoteService;
use App\Support\ModeImportNotes;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class NoteController extends Controller
{
    public function __construct(private readonly NoteService $service) {}

    public function index(Request $request, int $classeMatiereId): JsonResponse
    {
        $classeMatiere = ClasseMatiere::forSchool(Tenant::schoolIds())->with('classe')->findOrFail($classeMatiereId);
        $sequenceId = $request->integer('sequence_id');

        if (! $sequenceId) {
            return ApiResponse::error('Le paramètre sequence_id est requis.', 422);
        }

        if ($request->user()->perimetre()->matieresRestreintesDans($classeMatiere->classe_id)
            && ! $this->service->peutSaisir($request->user(), $classeMatiere)) {
            return ApiResponse::forbidden("Vous n'êtes pas l'enseignant assigné à cette matière pour cette classe.");
        }

        return ApiResponse::success($this->service->grille($classeMatiere, $sequenceId)->values());
    }

    public function bulkStore(BulkSaveNotesRequest $request, int $classeMatiereId): JsonResponse
    {
        $classeMatiere = ClasseMatiere::forSchool(Tenant::schoolIds())->with('classe')->findOrFail($classeMatiereId);
        $sequenceId = $request->integer('sequence_id');

        if (! $this->service->estEnseignantAssigne($request->user(), $classeMatiere)) {
            return ApiResponse::forbidden("Vous n'êtes pas l'enseignant assigné à cette matière pour cette classe.");
        }

        if (! $this->service->peutModifierSequence($request->user(), $classeMatiere, $sequenceId)) {
            return ApiResponse::forbidden('Les notes de cette séquence sont déjà complètes : demandez une autorisation de modification à la direction.');
        }

        // Un enseignant ne note que le trimestre actif ; la direction peut
        // encore corriger un trimestre clos (cf. User::peutSaisirHorsTrimestreActif()).
        if (! $request->user()->peutSaisirHorsTrimestreActif()) {
            $sequence = Sequence::with('trimestre')->find($sequenceId);

            if (! $sequence?->trimestre?->is_active) {
                return ApiResponse::forbidden("Ce trimestre n'est plus actif : seule la direction peut encore y modifier des notes.");
            }
        }

        $count = $this->service->sauvegarderEnLot(
            $classeMatiere,
            $sequenceId,
            $request->input('notes'),
            $request->user(),
        );

        if ($request->user()->personnel) {
            $this->service->consommerAutorisation($classeMatiere, $sequenceId, $request->user()->personnel->id);
        }

        return ApiResponse::success(['saved' => $count], "{$count} note(s) enregistrée(s).");
    }

    public function import(Request $request, int $classeMatiereId): JsonResponse
    {
        // Le stockage de l'import (NoteImport) exige une école unique ; la
        // consultation, elle, doit voir tout le périmètre agrégé du compte
        // — c'est ce qui distingue `Tenant::schoolId()` de `schoolIds()` ici.
        $classeMatiere = ClasseMatiere::forSchool(Tenant::schoolIds())->with('classe')->findOrFail($classeMatiereId);

        if (! $this->service->estEnseignantAssigne($request->user(), $classeMatiere)) {
            return ApiResponse::forbidden("Vous n'êtes pas l'enseignant assigné à cette matière pour cette classe.");
        }

        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv']]);

        $trimestre = $this->resoudreTrimestre($request, $classeMatiere->classe->school_id);

        if (! $trimestre) {
            return ApiResponse::error('Aucun trimestre actif pour cet établissement.', 422);
        }

        // Le classeur couvre tout le trimestre : le verrou de séquence et la
        // dérogation sont appliqués colonne par colonne dans le service, qui
        // seul sait lesquelles le fichier renseigne.
        // Trois issues devant un conflit : renoncer, remplacer, ou ne
        // remplir que les cellules encore vides (cf. ModeImportNotes).
        $mode = ModeImportNotes::depuisRequete($request->string('mode')->toString(), $request->boolean('confirmer_remplacement'));

        $result = $this->service->importerClasseurTrimestre(
            $classeMatiere, $trimestre, $request->user(), $request->file('file'),
            $mode,
        );

        // Au moins une ligne valide remplacerait une note déjà saisie et
        // différente : rien n'a été écrit, l'écran doit faire confirmer
        // explicitement avant de renvoyer la même requête avec le drapeau.
        if ($result['confirmation_requise']) {
            return ApiResponse::error(
                'Cet import remplacerait des notes déjà saisies : ajoutez confirmer_remplacement=1 pour confirmer.',
                409,
                ['conflits' => $result['conflits'], 'failed' => $result['failed'], 'errors' => $result['errors']],
            );
        }

        return ApiResponse::success($result, "{$result['imported']} note(s) importée(s).");
    }

    /**
     * La direction accorde une dérogation à l'enseignant assigné pour
     * ressaisir les notes d'une séquence déjà complète — elle ne les modifie
     * jamais elle-même (cf. {@see NoteService::accorderAutorisation()}).
     */
    public function autoriser(Request $request, int $classeMatiereId): JsonResponse
    {
        $classeMatiere = ClasseMatiere::forSchool(Tenant::schoolIds())->with('classe')->findOrFail($classeMatiereId);

        $data = $request->validate(['sequence_id' => ['required', 'integer']]);

        $sequence = Sequence::whereHas(
            'trimestre.anneeScolaire',
            fn ($q) => $q->whereIn('school_id', Tenant::schoolIds())
        )->findOrFail($data['sequence_id']);

        $this->service->accorderAutorisation($classeMatiere, $sequence, $request->user());

        return ApiResponse::success(message: "L'enseignant assigné peut de nouveau modifier les notes de cette séquence.");
    }

    /**
     * Classeur de notes d'une matière pour tout le trimestre — une colonne par
     * séquence, colonnes alignées avec l'import.
     */
    public function export(Request $request, int $classeMatiereId): BinaryFileResponse
    {
        return $this->classeur($request, $classeMatiereId, pourModele: false);
    }

    /** Modèle vide (matricule + nom déjà remplis, notes à saisir) à téléverser via import(). */
    public function modele(Request $request, int $classeMatiereId): BinaryFileResponse
    {
        return $this->classeur($request, $classeMatiereId, pourModele: true);
    }

    private function classeur(Request $request, int $classeMatiereId, bool $pourModele): BinaryFileResponse
    {
        $classeMatiere = ClasseMatiere::forSchool(Tenant::schoolIds())->with(['classe', 'matiere'])->findOrFail($classeMatiereId);

        if (! $this->service->peutSaisir($request->user(), $classeMatiere)) {
            abort(403, "Vous n'êtes pas l'enseignant assigné à cette matière pour cette classe.");
        }

        $trimestre = $this->resoudreTrimestre($request, $classeMatiere->classe->school_id);
        abort_unless($trimestre, 422, 'Aucun trimestre actif pour cet établissement.');

        $nomFichier = ($pourModele ? 'modele-' : '')
            .'notes-'.Str::slug($classeMatiere->classe->nom.'-'.$classeMatiere->matiere->nom.'-'.$trimestre->libelle).'.xlsx';

        return Excel::download(
            new NoteClasseurExport(
                $this->service->lignesExportTrimestre($classeMatiere, $trimestre, $pourModele),
                $this->service->entetesClasseur($trimestre),
            ),
            $nomFichier,
        );
    }

    /** Le trimestre demandé, ou l'actif à défaut — même résolution qu'au primaire. */
    private function resoudreTrimestre(Request $request, int $schoolId): ?Trimestre
    {
        $query = Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $schoolId));

        return $request->integer('trimestre_id')
            ? (clone $query)->find($request->integer('trimestre_id'))
            : (clone $query)->where('is_active', true)->first();
    }
}
