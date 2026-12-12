<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Personnel;
use App\Models\Trimestre;
use App\Services\NotesEnseignantService;
use App\Support\ModeImportNotes;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class NotesEnseignantController extends Controller
{
    public function __construct(private readonly NotesEnseignantService $service) {}

    public function export(Request $request, int $personnelId): BinaryFileResponse
    {
        return $this->telecharger($request, $personnelId, false);
    }

    public function modele(Request $request, int $personnelId): BinaryFileResponse
    {
        return $this->telecharger($request, $personnelId, true);
    }

    private function telecharger(Request $request, int $personnelId, bool $modele): BinaryFileResponse
    {
        [$personnel, $affectations, $periode] = $this->contexte($request, $personnelId);

        return Excel::download(
            $this->service->exporter($affectations, $periode, $modele),
            ($modele ? 'modele-' : '').'notes-'.Str::slug($personnel->nom_complet.'-'.$periode->libelle).'.xlsx',
        );
    }

    public function import(Request $request, int $personnelId): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls', 'max:20480']]);
        [$personnel, $affectations, $periode] = $this->contexte($request, $personnelId);
        // Trois issues devant un conflit : renoncer, remplacer, ou ne
        // remplir que les cellules encore vides (cf. ModeImportNotes).
        $mode = ModeImportNotes::depuisRequete($request->string('mode')->toString(), $request->boolean('confirmer_remplacement'));

        $resultat = $this->service->importer($affectations, $periode, $request->user(),
            $request->file('file'), $mode);
        if ($resultat['confirmation_requise']) {
            return ApiResponse::error('Des notes existent déjà. Confirmez leur remplacement pour importer le classeur.',
                409, ['conflits' => $resultat['conflits'], 'failed' => $resultat['failed'], 'errors' => $resultat['errors']]);
        }

        return ApiResponse::success($resultat, "{$resultat['imported']} note(s) importée(s).");
    }

    private function contexte(Request $request, int $personnelId): array
    {
        $personnel = Personnel::forSchool(Tenant::schoolIds())->with('school')->findOrFail($personnelId);
        abort_unless(in_array($personnel->school?->type, ['secondaire', 'primaire', 'maternelle'], true), 422,
            "L'établissement de cet enseignant n'est pas renseigné.");
        $affectations = $this->service->affectations($personnel, $request->user());

        // Le classeur couvre tout le trimestre, au secondaire comme au
        // primaire : une colonne par séquence retenue. L'enseignant du
        // secondaire en tenait deux de front, un par séquence, alors que les
        // retouches de la première arrivent pendant la seconde.
        $request->validate(['trimestre_id' => ['required', 'integer']]);
        $periode = Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $personnel->school_id))
            ->findOrFail($request->integer('trimestre_id'));
        abort_if($periode->sequencesRetenues()->isEmpty(), 422, 'Aucune séquence configurée pour ce trimestre.');

        return [$personnel, $affectations, $periode];
    }
}
