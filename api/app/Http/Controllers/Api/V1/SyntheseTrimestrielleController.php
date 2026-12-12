<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\SyntheseTrimestrielleExport;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Classe;
use App\Models\Trimestre;
use App\Services\SyntheseTrimestrielleService;
use App\Support\ModeImportNotes;
use App\Support\Pdf\SyntheseTrimestrielleGenerator;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Synthèse trimestrielle d'une classe : le tableau d'ensemble du conseil de
 * classe, en PDF pour la séance et en classeur Excel pour la correction.
 *
 * La correction est une écriture sur les notes de toute une classe, matières
 * comprises dont l'utilisateur n'est pas l'enseignant : elle relève de la
 * direction (`notes.corriger`), pas du droit de saisie ordinaire.
 */
class SyntheseTrimestrielleController extends Controller
{
    public function __construct(private readonly SyntheseTrimestrielleService $service) {}

    public function pdf(Request $request, int $classeId): Response
    {
        [$classe, $trimestre] = $this->contexte($request, $classeId);
        $donnees = $this->service->donnees($classe, $trimestre);

        return response((new SyntheseTrimestrielleGenerator)->build($donnees), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="synthese-'.Str::slug($classe->nom.'-'.$trimestre->libelle).'.pdf"',
        ]);
    }

    public function export(Request $request, int $classeId): BinaryFileResponse
    {
        [$classe, $trimestre] = $this->contexte($request, $classeId);

        return Excel::download(
            new SyntheseTrimestrielleExport($this->service->donnees($classe, $trimestre, deplierVolets: true)),
            'synthese-'.Str::slug($classe->nom.'-'.$trimestre->libelle).'.xlsx',
        );
    }

    public function import(Request $request, int $classeId): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls', 'max:20480']]);
        [$classe, $trimestre] = $this->contexte($request, $classeId);

        // Trois issues devant un conflit : renoncer, remplacer, ou ne
        // remplir que les cellules encore vides (cf. ModeImportNotes).
        $mode = ModeImportNotes::depuisRequete($request->string('mode')->toString(), $request->boolean('confirmer_remplacement'));

        $resultat = $this->service->importer(
            $classe, $trimestre, $request->user(), $request->file('file'), $mode,
        );

        if ($resultat['confirmation_requise']) {
            return ApiResponse::error(
                'Des notes existent déjà. Confirmez leur remplacement pour importer le classeur.',
                409,
                ['conflits' => $resultat['conflits'], 'failed' => $resultat['failed'], 'errors' => $resultat['errors']],
            );
        }

        return ApiResponse::success($resultat, "{$resultat['imported']} note(s) corrigée(s).");
    }

    /** @return array{0: Classe, 1: Trimestre} */
    private function contexte(Request $request, int $classeId): array
    {
        $classe = Classe::forSchool(Tenant::schoolIds())
            ->with(['school', 'sousSysteme', 'niveau.sousSysteme', 'titulaire'])
            ->findOrFail($classeId);

        $query = Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $classe->school_id));
        $trimestre = $request->integer('trimestre_id')
            ? $query->findOrFail($request->integer('trimestre_id'))
            : $query->where('is_active', true)->firstOrFail();

        return [$classe, $trimestre];
    }
}
