<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\EmploiDuTempsExport;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Imports\EmploiDuTempsImport;
use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\EmploiDuTemps;
use App\Models\Salle;
use App\Models\Trimestre;
use App\Models\TroncCommunGroupe;
use App\Services\BibliothequeService;
use App\Services\EmploiDuTempsService;
use App\Support\Pdf\EmploiDuTempsGenerator;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EmploiDuTempsController extends Controller
{
    public function __construct(
        private readonly EmploiDuTempsService $service,
        private readonly EmploiDuTempsGenerator $pdf,
        private readonly BibliothequeService $bibliotheque,
    ) {}

    public function index(int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);
        $perimetre = request()->user()->perimetre();
        $grille = $this->service->grille($classe);

        // Un enseignant qui n'est pas titulaire de la classe ne doit voir que
        // ses propres créneaux de matière ; les créneaux sans matière (vie
        // scolaire, événements) restent visibles à tous.
        if ($perimetre->matieresRestreintesDans($classe->id)) {
            $grille = $grille->filter(fn (EmploiDuTemps $creneau) => $creneau->classe_matiere_id === null
                || $creneau->classeMatiere?->personnel_id === $perimetre->personnelId());
        }

        return ApiResponse::success($grille->map(EmploiDuTempsService::presenter(...))->values());
    }

    public function classes(Request $request): JsonResponse
    {
        $classes = Classe::forSchool(Tenant::schoolIds())
            ->dansPerimetre($request->user())
            ->with('school:id,name,code,type')
            ->orderBy('nom')
            ->get();

        $comptes = [];
        $cours = EmploiDuTemps::forSchool(Tenant::schoolIds())
            ->where('type', 'cours')
            ->with('classesAssociees:id')
            ->get(['id', 'classe_id']);

        foreach ($cours as $creneau) {
            foreach ($creneau->classesAssociees->pluck('id')->push($creneau->classe_id)->unique() as $id) {
                $comptes[$id] = ($comptes[$id] ?? 0) + 1;
            }
        }

        return ApiResponse::success($classes->map(fn (Classe $classe) => [
            'id' => $classe->id,
            'nom' => $classe->nom,
            'school_id' => $classe->school_id,
            'school' => $classe->school,
            'cours_planifies' => $comptes[$classe->id] ?? 0,
        ]));
    }

    public function supprimerTout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'school_id' => ['required_without:classe_ids', Rule::prohibitedIf($request->has('classe_ids')), 'integer'],
            'classe_ids' => ['required_without:school_id', Rule::prohibitedIf($request->has('school_id')), 'array', 'min:1'],
            'classe_ids.*' => ['integer', 'distinct'],
        ]);

        if (isset($data['school_id'])) {
            $schoolId = Tenant::resolveWriteSchoolId((int) $data['school_id']);
            abort_unless($request->user()->perimetre()->classes() === null, 403);
            $classes = Classe::where('school_id', $schoolId)->pluck('id')->all();
        } else {
            $classes = Classe::forSchool(Tenant::schoolIds())
                ->dansPerimetre($request->user())
                ->whereIn('id', $data['classe_ids'])
                ->pluck('id')->all();
            abort_unless(count($classes) === count($data['classe_ids']), 403);
            foreach ($classes as $id) {
                abort_unless($request->user()->peutSurClasse('emploi_du_temps.delete', $id), 403);
            }
        }

        $deleted = DB::transaction(function () use ($classes, $data) {
            $deleted = 0;
            $query = EmploiDuTemps::forSchool(Tenant::schoolIds());
            isset($data['school_id'])
                ? $query->where('school_id', $data['school_id'])
                : $query->whereIn('classe_id', $classes);

            // Chaque suppression doit produire sa pierre tombale pour les mobiles.
            $query->chunkById(200, function ($creneaux) use (&$deleted) {
                foreach ($creneaux as $creneau) {
                    $creneau->delete();
                    $deleted++;
                }
            });

            // Une classe associee quitte le tronc commun sans effacer le cours des autres.
            if (! isset($data['school_id'])) {
                EmploiDuTemps::forSchool(Tenant::schoolIds())
                    ->whereHas('classesAssociees', fn ($q) => $q->whereIn('classes.id', $classes))
                    ->with('classesAssociees:id')
                    ->chunkById(200, function ($creneaux) use ($classes) {
                        foreach ($creneaux as $creneau) {
                            $creneau->synchroniserClassesAssociees(
                                $creneau->classesAssociees->pluck('id')->diff($classes)->values()->all(),
                            );
                        }
                    });
            }

            return $deleted;
        });

        return ApiResponse::success(['deleted' => $deleted], 'Emplois du temps supprimés.');
    }

    public function store(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);
        $data = $this->valider($request, $classe);
        $data['classes_associees'] = $this->ajouterClassesDuTroncCommun($data, $classe);

        $associees = $data['classes_associees'];
        unset($data['classes_associees']);
        $data = $this->resoudreSalle($data, $classe);

        if ($this->service->chevauche($classe, $data['jour'], $data['heure_debut'], $data['heure_fin'], null, $associees)) {
            return ApiResponse::error("Ce créneau en chevauche un autre pour l'une des classes concernées.", 422);
        }

        if ($data['type'] === 'cours') {
            $classeMatiere = ClasseMatiere::findOrFail($data['classe_matiere_id']);

            if ($erreurQuota = $this->service->depasseQuota($classeMatiere, $data['heure_debut'], $data['heure_fin'])) {
                return ApiResponse::error($erreurQuota, 422);
            }
        }

        $creneau = EmploiDuTemps::create([...$data, 'classe_id' => $classe->id, 'school_id' => $classe->school_id]);
        $creneau->synchroniserClassesAssociees($associees);

        return ApiResponse::created(
            EmploiDuTempsService::presenter($creneau->load('classeMatiere.matiere', 'classesAssociees')),
            'Créneau ajouté.',
        );
    }

    public function update(Request $request, int $classeId, int $id): JsonResponse
    {
        $classe = $this->classe($classeId);
        $creneau = EmploiDuTemps::where('classe_id', $classe->id)->findOrFail($id);
        $data = $this->valider($request, $classe);
        $data['classes_associees'] = $this->ajouterClassesDuTroncCommun($data, $classe);

        $associees = $data['classes_associees'];
        unset($data['classes_associees']);
        $data = $this->resoudreSalle($data, $classe);

        if ($this->service->chevauche($classe, $data['jour'], $data['heure_debut'], $data['heure_fin'], $creneau->id, $associees)) {
            return ApiResponse::error("Ce créneau en chevauche un autre pour l'une des classes concernées.", 422);
        }

        if ($data['type'] === 'cours') {
            $classeMatiere = ClasseMatiere::findOrFail($data['classe_matiere_id']);

            if ($erreurQuota = $this->service->depasseQuota($classeMatiere, $data['heure_debut'], $data['heure_fin'], $creneau->id)) {
                return ApiResponse::error($erreurQuota, 422);
            }
        }

        $creneau->update($data);
        $creneau->synchroniserClassesAssociees($associees);

        return ApiResponse::success(
            EmploiDuTempsService::presenter($creneau->fresh(['classeMatiere.matiere', 'classesAssociees'])),
            'Créneau mis à jour.',
        );
    }

    /** Copie une sélection de créneaux vers une autre classe, sans reprendre l'enseignant. */
    public function copier(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);

        $data = $request->validate([
            'creneau_ids' => ['required', 'array', 'min:1'],
            'creneau_ids.*' => ['integer'],
            'classe_id' => ['required', 'integer'],
        ]);

        abort_if((int) $data['classe_id'] === $classe->id, 422, 'La classe de destination doit être différente de la classe source.');

        $classeCible = Classe::forSchool(Tenant::schoolIds())->findOrFail($data['classe_id']);

        $creneaux = EmploiDuTemps::where('classe_id', $classe->id)
            ->whereIn('id', $data['creneau_ids'])
            ->with('classeMatiere')
            ->get();

        if ($creneaux->isEmpty()) {
            return ApiResponse::notFound();
        }

        [$copies, $ignores] = $this->service->copierVers($creneaux, $classeCible);

        return ApiResponse::success(['copies' => $copies, 'ignores' => $ignores], "{$copies} créneau(x) copié(s).");
    }

    public function destroy(int $classeId, int $id): JsonResponse
    {
        $classe = $this->classe($classeId);
        EmploiDuTemps::where('classe_id', $classe->id)->findOrFail($id)->delete();

        return ApiResponse::success(message: 'Créneau supprimé.');
    }

    /**
     * Supprime une sélection de créneaux d'un coup. Bornée aux créneaux
     * portés par cette classe, comme copier() : un créneau de tronc commun
     * venu d'ailleurs ne se supprime pas depuis ici.
     */
    public function batchDelete(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);

        $data = $request->validate([
            'creneau_ids' => ['required', 'array', 'min:1'],
            'creneau_ids.*' => ['integer'],
        ]);

        $deleted = EmploiDuTemps::where('classe_id', $classe->id)
            ->whereIn('id', $data['creneau_ids'])
            ->delete();

        return ApiResponse::success(['deleted' => $deleted], "{$deleted} créneau(x) supprimé(s).");
    }

    /** Matérialise les créneaux en séances datées sur une période. */
    public function genererSeances(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);

        $data = $request->validate([
            'date_debut' => ['required', 'date'],
            'date_fin' => ['required', 'date', 'after_or_equal:date_debut'],
            'trimestre_id' => ['nullable', 'integer'],
        ]);

        $trimestre = $data['trimestre_id'] ?? null
            ? Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $classe->school_id))
                ->find($data['trimestre_id'])
            : null;

        $creees = $this->service->genererSeances(
            $classe,
            Carbon::parse($data['date_debut']),
            Carbon::parse($data['date_fin']),
            $trimestre,
        );

        return ApiResponse::success(['creees' => $creees], "{$creees} séance(s) générée(s).");
    }

    /** Retire les séances (non effectuées) de cette classe sur une période. */
    public function supprimerSeances(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);

        $data = $request->validate([
            'date_debut' => ['required', 'date'],
            'date_fin' => ['required', 'date', 'after_or_equal:date_debut'],
            'trimestre_id' => ['nullable', 'integer'],
        ]);

        $trimestre = $data['trimestre_id'] ?? null
            ? Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $classe->school_id))
                ->find($data['trimestre_id'])
            : null;

        $supprimees = $this->service->supprimerSeances(
            $classe,
            Carbon::parse($data['date_debut']),
            Carbon::parse($data['date_fin']),
            $trimestre,
        );

        return ApiResponse::success(['supprimees' => $supprimees], "{$supprimees} séance(s) supprimée(s).");
    }

    /**
     * Import de l'emploi du temps de cette classe, dans la forme produite par
     * {@see export()} : les créneaux déjà en place restent (aucune purge
     * préalable), une ligne qui en chevauche un est simplement ignorée.
     */
    public function import(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);

        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv']]);

        $import = new EmploiDuTempsImport($classe, $this->service);
        Excel::import($import, $request->file('file'));

        return ApiResponse::success([
            'imported' => $import->importedCount,
            'ignored' => $import->ignoredCount,
            'failed' => count($import->erreurs),
            'erreurs' => $import->erreurs,
            'matieres_introuvables' => $import->matieresIntrouvables,
            'enseignants_introuvables' => $import->enseignantsIntrouvables,
            'classes_introuvables' => $import->classesIntrouvables,
        ], $import->importedCount.' créneau(x) importé(s).');
    }

    /** Export au format relu par import() : même fichier pour sauvegarder, corriger en masse et réimporter. */
    public function export(int $classeId): BinaryFileResponse
    {
        $classe = $this->classe($classeId);

        return Excel::download(
            new EmploiDuTempsExport($classe),
            'emploi-du-temps-'.Str::slug($classe->nom).'.xlsx',
        );
    }

    public function exportPdf(int $classeId)
    {
        $classe = $this->classe($classeId);
        [$annee, $creneaux] = $this->donneesPdf($classe);
        $filename = 'emploi-du-temps-'.Str::slug($classe->nom).'.pdf';

        return response($this->pdf->build($classe, $annee, $creneaux), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /** Génère puis archive le PDF dans la bibliothèque de l'école de la classe. */
    public function publierPdf(Request $request, int $classeId): JsonResponse
    {
        $classe = $this->classe($classeId);
        [$annee, $creneaux] = $this->donneesPdf($classe);
        $filename = 'emploi-du-temps-'.Str::slug($classe->nom).'.pdf';
        $chemin = storage_path('app/'.$filename);

        file_put_contents($chemin, $this->pdf->build($classe, $annee, $creneaux));
        try {
            $document = $this->bibliotheque->uploader(
                ['titre' => 'Emploi du temps / Timetable - '.$classe->nom.' - '.$annee->libelle, 'description' => 'Document généré automatiquement / Automatically generated document', 'school_ids' => [$classe->school_id]],
                new UploadedFile($chemin, $filename, 'application/pdf', null, true),
                $request->user()?->id,
            );
        } finally {
            @unlink($chemin);
        }

        return ApiResponse::created(['id' => $document->id], 'Emploi du temps ajouté à la bibliothèque.');
    }

    /** @return array{0: AnneeScolaire, 1: Collection} */
    private function donneesPdf(Classe $classe): array
    {
        $annee = AnneeScolaire::where('school_id', $classe->school_id)->where('is_active', true)->firstOrFail();

        return [$annee, $this->service->grille($classe)];
    }

    private function valider(Request $request, Classe $classe): array
    {
        $data = $request->validate([
            'classe_matiere_id' => ['nullable', 'integer'],
            'type' => ['sometimes', 'in:cours,pause,activite'],
            'libelle' => ['nullable', 'string', 'max:150'],
            'jour' => ['required', 'integer', 'min:1', 'max:7'],
            'heure_debut' => ['required', 'date_format:H:i'],
            'heure_fin' => ['required', 'date_format:H:i', 'after:heure_debut'],
            'salle' => ['nullable', 'string', 'max:50'],
            'salle_id' => ['nullable', 'integer'],
            // Tronc commun : les classes qui rejoignent celle-ci sur ce créneau.
            'classes_associees' => ['sometimes', 'array'],
            'classes_associees.*' => ['integer', 'distinct'],
        ]);

        $data['type'] ??= 'cours';
        if ($data['type'] === 'cours') {
            abort_unless(isset($data['classe_matiere_id']), 422, 'Une matière est obligatoire pour un cours.');
        } else {
            $data['classe_matiere_id'] = null;
            abort_unless(trim((string) ($data['libelle'] ?? '')) !== '', 422, 'Un libellé est obligatoire pour une pause ou une activité.');
        }

        $associees = collect($data['classes_associees'] ?? [])
            ->map(fn ($id) => (int) $id)
            // La classe porteuse n'a pas à figurer parmi celles qui la
            // rejoignent : elle y serait comptée deux fois à l'appel.
            ->reject(fn (int $id) => $id === $classe->id)
            ->unique()
            ->values();

        if ($associees->isNotEmpty()) {
            $valides = Classe::where('school_id', $classe->school_id)
                ->whereIn('id', $associees)
                ->pluck('id');

            abort_unless(
                $valides->count() === $associees->count(),
                422,
                "Une classe associée n'appartient pas à cet établissement.",
            );
        }

        if ($data['type'] === 'cours') {
            abort_unless(
                ClasseMatiere::where('classe_id', $classe->id)->whereKey($data['classe_matiere_id'])->exists(),
                422,
                "Cette matière n'est pas affectée à la classe."
            );
        }

        $data['classes_associees'] = $associees->all();

        return $data;
    }

    private function resoudreSalle(array $data, Classe $classe): array
    {
        if (! empty($data['salle_id'])) {
            $salle = Salle::forSchool($classe->school_id)->findOrFail($data['salle_id']);
            $data['salle_id'] = $salle->id;
            $data['salle'] = $salle->nom;

            return $data;
        }

        $nom = trim((string) ($data['salle'] ?? ''));
        if ($nom === '') {
            $data['salle'] = null;
            $data['salle_id'] = null;

            return $data;
        }

        $salle = Salle::firstOrCreate(
            ['school_id' => $classe->school_id, 'nom' => $nom],
            ['active' => true],
        );
        $data['salle'] = $salle->nom;
        $data['salle_id'] = $salle->id;

        return $data;
    }

    /** Les groupes confirmés lors de la création des affectations alimentent automatiquement le tronc commun horaire. */
    private function ajouterClassesDuTroncCommun(array $data, Classe $classe): array
    {
        if ($data['type'] !== 'cours' || empty($data['classe_matiere_id'])) {
            return $data['classes_associees'];
        }

        $affectation = ClasseMatiere::with('enseignant')->find($data['classe_matiere_id']);
        if ($affectation?->personnel_id === null) {
            return $data['classes_associees'];
        }

        $classesDuGroupe = TroncCommunGroupe::forSchool($classe->school_id)
            ->where('matiere_id', $affectation->matiere_id)
            ->where('personnel_id', $affectation->personnel_id)
            ->whereHas('classes', fn ($query) => $query->where('classes.id', $classe->id))
            ->with('classes:id')
            ->get()
            ->flatMap(fn (TroncCommunGroupe $groupe) => $groupe->classes->pluck('id'))
            ->reject(fn (int $id) => $id === $classe->id)
            ->values();

        return collect($data['classes_associees'])->concat($classesDuGroupe)->unique()->values()->all();
    }

    /**
     * La classe visée, bornée au périmètre du compte : `emploi_du_temps.view`
     * ouvre la route, mais un enseignant n'a affaire qu'aux classes où il
     * intervient — sans ce contrôle, l'identifiant d'une classe voisine
     * suffisait à lire son emploi du temps, que la liste ne propose pourtant
     * pas (cf. `classes()`, déjà filtrée par `dansPerimetre`).
     */
    private function classe(int $id): Classe
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($id);

        abort_unless(request()->user()->perimetre()->couvre($classe->id), 403);

        return $classe;
    }
}
