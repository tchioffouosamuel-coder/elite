<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\NoteClasseurExport;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BulkSaveNotesPrimaireRequest;
use App\Models\ClasseCompetence;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Services\NotePrimaireService;
use App\Support\ModeImportNotes;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Saisie des notes au primaire et en maternelle : la grille couvre tout le
 * trimestre d'un coup — un bloc de colonnes par volet d'évaluation, une
 * colonne par séquence — au lieu d'une note par séquence comme au secondaire.
 *
 * L'unité saisie est la compétence : c'est elle que le bulletin note, et
 * l'enseignant renseigne un bloc plutôt qu'une dizaine de matières qui
 * aboutiraient toutes à la même ligne.
 */
class NotePrimaireController extends Controller
{
    public function __construct(private readonly NotePrimaireService $service) {}

    public function index(Request $request, int $classeCompetenceId): JsonResponse
    {
        $classeCompetence = ClasseCompetence::forSchool(Tenant::schoolIds())
            ->with(['classe.school', 'competence'])
            ->findOrFail($classeCompetenceId);

        $trimestre = $this->resoudreTrimestre($request, $classeCompetence->classe->school_id);

        if (! $trimestre) {
            return ApiResponse::error('Aucun trimestre actif pour cet établissement.', 422);
        }

        return ApiResponse::success($this->service->grille($classeCompetence, $trimestre));
    }

    public function bulkStore(BulkSaveNotesPrimaireRequest $request, int $classeCompetenceId): JsonResponse
    {
        $classeCompetence = ClasseCompetence::forSchool(Tenant::schoolIds())
            ->with(['classe.school', 'competence'])
            ->findOrFail($classeCompetenceId);

        if (! $this->service->estEnseignantAssigne($request->user(), $classeCompetence)) {
            return ApiResponse::forbidden("Vous n'êtes pas le titulaire de cette classe.");
        }

        // La grille couvre tout un trimestre d'un coup : chaque séquence visée
        // par le lot est verrouillée séparément — l'une peut encore manquer de
        // notes pendant qu'une autre, déjà complète, exige une dérogation.
        $sequenceIds = collect($request->input('notes'))->pluck('sequence_id')->unique();
        $sequencesTouchees = Sequence::whereIn('id', $sequenceIds)->with('trimestre')->get();

        foreach ($sequencesTouchees as $sequence) {
            if (! $this->service->peutModifierSequence($request->user(), $classeCompetence, $sequence)) {
                return ApiResponse::forbidden("Les notes de la séquence « {$sequence->libelle} » sont déjà complètes : demandez une autorisation de modification à la direction.");
            }
        }

        // Un enseignant ne note que le trimestre actif ; la direction peut
        // encore corriger un trimestre clos (cf. User::peutSaisirHorsTrimestreActif()).
        if (! $request->user()->peutSaisirHorsTrimestreActif()) {
            $toutesActives = $sequencesTouchees->every(fn (Sequence $s) => (bool) $s->trimestre?->is_active);

            if (! $toutesActives) {
                return ApiResponse::forbidden("Ce trimestre n'est plus actif : seule la direction peut encore y modifier des notes.");
            }
        }

        // Le plafond par volet ne concerne que la notation chiffrée : en
        // maternelle, le volet porte un niveau d'appréciation, pas un nombre.
        if (! $this->service->parAppreciation($classeCompetence)) {
            // Une note ne peut dépasser la part du barème allouée à son volet —
            // répartition propre à la compétence DANS CETTE CLASSE, pas le
            // barème divisé à parts égales.
            $repartition = $classeCompetence->repartitionVolets();

            foreach ($request->input('notes') as $index => $row) {
                $maxVolet = $repartition[$row['composante']] ?? 0;

                if (isset($row['valeur']) && $row['valeur'] !== null && (float) $row['valeur'] > $maxVolet) {
                    return ApiResponse::validationError(
                        ["notes.{$index}.valeur" => ['Ce volet est noté sur '.round($maxVolet, 2).' au maximum.']],
                    );
                }
            }
        }

        $count = $this->service->sauvegarderEnLot($classeCompetence, $request->input('notes'), $request->user());

        if ($request->user()->personnel) {
            foreach ($sequencesTouchees as $sequence) {
                $this->service->consommerAutorisation($classeCompetence, $sequence->id, $request->user()->personnel->id);
            }
        }

        return ApiResponse::success(['saved' => $count], "{$count} note(s) enregistrée(s).");
    }

    /** Export des notes d'une compétence pour tout le trimestre — colonnes alignées avec import(). */
    public function export(Request $request, int $classeCompetenceId): BinaryFileResponse
    {
        $classeCompetence = ClasseCompetence::forSchool(Tenant::schoolIds())
            ->with(['classe.school', 'competence'])->findOrFail($classeCompetenceId);

        if (! $this->service->peutSaisir($request->user(), $classeCompetence)) {
            abort(403, "Vous n'êtes pas le titulaire de cette classe.");
        }

        $trimestre = $this->resoudreTrimestre($request, $classeCompetence->classe->school_id);
        abort_unless($trimestre, 422, 'Aucun trimestre actif pour cet établissement.');

        $nomFichier = 'notes-'.Str::slug($classeCompetence->classe->nom.'-'.$classeCompetence->competence->label_fr).'.xlsx';

        return Excel::download(
            new NoteClasseurExport(
                $this->service->lignesExport($classeCompetence, $trimestre),
                $this->entetesCellules($classeCompetence, $trimestre),
                $this->service->libellesAppreciations($classeCompetence),
            ),
            $nomFichier,
        );
    }

    /** Modèle vide (matricule + nom déjà remplis, cellules à saisir) à téléverser via import(). */
    public function modele(Request $request, int $classeCompetenceId): BinaryFileResponse
    {
        $classeCompetence = ClasseCompetence::forSchool(Tenant::schoolIds())
            ->with(['classe.school', 'competence'])->findOrFail($classeCompetenceId);

        if (! $this->service->peutSaisir($request->user(), $classeCompetence)) {
            abort(403, "Vous n'êtes pas le titulaire de cette classe.");
        }

        $trimestre = $this->resoudreTrimestre($request, $classeCompetence->classe->school_id);
        abort_unless($trimestre, 422, 'Aucun trimestre actif pour cet établissement.');

        $nomFichier = 'modele-notes-'.Str::slug($classeCompetence->classe->nom.'-'.$classeCompetence->competence->label_fr).'.xlsx';

        return Excel::download(
            new NoteClasseurExport(
                $this->service->lignesExport($classeCompetence, $trimestre, pourModele: true),
                $this->entetesCellules($classeCompetence, $trimestre),
                $this->service->libellesAppreciations($classeCompetence),
            ),
            $nomFichier,
        );
    }

    public function import(Request $request, int $classeCompetenceId): JsonResponse
    {
        $classeCompetence = ClasseCompetence::forSchool(Tenant::schoolIds())
            ->with(['classe.school', 'competence'])->findOrFail($classeCompetenceId);

        if (! $this->service->estEnseignantAssigne($request->user(), $classeCompetence)) {
            return ApiResponse::forbidden("Vous n'êtes pas le titulaire de cette classe.");
        }

        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv']]);

        $trimestre = $this->resoudreTrimestre($request, $classeCompetence->classe->school_id);
        if (! $trimestre) {
            return ApiResponse::error('Aucun trimestre actif pour cet établissement.', 422);
        }

        // L'import couvre tout le trimestre : chaque séquence retenue est
        // verrouillée séparément, comme sur bulkStore().
        $sequences = $trimestre->sequencesRetenues()->values();
        foreach ($sequences as $sequence) {
            if (! $this->service->peutModifierSequence($request->user(), $classeCompetence, $sequence)) {
                return ApiResponse::forbidden("Les notes de la séquence « {$sequence->libelle} » sont déjà complètes : demandez une autorisation de modification à la direction.");
            }
        }

        // Trois issues devant un conflit : renoncer, remplacer, ou ne
        // remplir que les cellules encore vides (cf. ModeImportNotes).
        $mode = ModeImportNotes::depuisRequete($request->string('mode')->toString(), $request->boolean('confirmer_remplacement'));

        $result = $this->service->importerDepuisExcel(
            $classeCompetence, $trimestre, $request->user(), $request->file('file'),
            $mode,
        );

        if ($result['confirmation_requise']) {
            return ApiResponse::error(
                'Cet import remplacerait des notes déjà saisies : ajoutez confirmer_remplacement=1 pour confirmer.',
                409,
                ['conflits' => $result['conflits'], 'failed' => $result['failed'], 'errors' => $result['errors']],
            );
        }

        if ($request->user()->personnel) {
            foreach ($sequences as $sequence) {
                $this->service->consommerAutorisation($classeCompetence, $sequence->id, $request->user()->personnel->id);
            }
        }

        return ApiResponse::success($result, "{$result['imported']} note(s) importée(s).");
    }

    /**
     * La direction accorde une dérogation au titulaire/enseignant assigné
     * pour ressaisir les notes d'une séquence déjà complète — elle ne les
     * modifie jamais elle-même (cf. {@see NotePrimaireService::accorderAutorisation()}).
     */
    public function autoriser(Request $request, int $classeCompetenceId): JsonResponse
    {
        $classeCompetence = ClasseCompetence::forSchool(Tenant::schoolIds())
            ->with(['classe.school', 'competence'])->findOrFail($classeCompetenceId);

        $data = $request->validate(['sequence_id' => ['required', 'integer']]);

        $sequence = Sequence::whereHas(
            'trimestre.anneeScolaire',
            fn ($q) => $q->where('school_id', $classeCompetence->classe->school_id)
        )->findOrFail($data['sequence_id']);

        $this->service->accorderAutorisation($classeCompetence, $sequence, $request->user());

        return ApiResponse::success(message: "L'enseignant assigné peut de nouveau modifier les notes de cette séquence.");
    }

    /** @return list<string> noms de colonnes « {Volet} S{ordre} », dans l'ordre volet puis séquence. */
    private function entetesCellules(ClasseCompetence $classeCompetence, Trimestre $trimestre): array
    {
        $composantes = $classeCompetence->voletsNotes();
        $sequences = $trimestre->sequencesRetenues()->values();

        $entetes = [];
        foreach ($composantes as $composante) {
            foreach ($sequences as $i => $sequence) {
                $entetes[] = NotePrimaireService::colonne($composante, $i + 1);
            }
        }

        return $entetes;
    }

    /**
     * L'école du trimestre est celle de la classe consultée, pas le repli
     * générique du périmètre : en mode agrégé (super admin sans école
     * choisie), `Tenant::schoolId()` vaudrait l'école "par défaut" du compte,
     * pas forcément celle de cette classe-compétence.
     */
    private function resoudreTrimestre(Request $request, int $schoolId): ?Trimestre
    {
        $query = Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $schoolId));

        return $request->integer('trimestre_id')
            ? (clone $query)->find($request->integer('trimestre_id'))
            : (clone $query)->where('is_active', true)->first();
    }
}
