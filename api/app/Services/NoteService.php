<?php

namespace App\Services;

use App\Imports\NoteImport;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\Note;
use App\Models\NoteAutorisation;
use App\Models\ObservationEvaluation;
use App\Models\Sequence;
use App\Models\User;
use App\Services\Concerns\DetecteConflitsRemplacement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

class NoteService extends BaseService
{
    use DetecteConflitsRemplacement;

    /**
     * Grille de saisie : un élève actif de la classe par ligne, avec sa note
     * existante pour cette séquence si elle existe.
     *
     * @return Collection<int, array{eleve_id:int, nom_complet:string, note_id: ?int, valeur: ?float}>
     */
    public function grille(ClasseMatiere $classeMatiere, int $sequenceId): Collection
    {
        $trimestreId = Sequence::whereKey($sequenceId)->value('trimestre_id');
        $notes = Note::where('classe_matiere_id', $classeMatiere->id)
            ->where('sequence_id', $sequenceId)
            ->where('composante', 'unique')
            ->get()
            ->keyBy('eleve_id');
        $observations = ObservationEvaluation::where('classe_matiere_id', $classeMatiere->id)
            ->where('trimestre_id', $trimestreId)
            ->pluck('texte', 'eleve_id');

        return $classeMatiere->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->orderBy('nom_complet')->get()
            ->map(fn ($eleve) => [
                'eleve_id' => $eleve->id,
                'nom_complet' => $eleve->nom_complet,
                'note_id' => $notes->get($eleve->id)?->id,
                'valeur' => $notes->get($eleve->id)?->valeur !== null ? (float) $notes->get($eleve->id)->valeur : null,
                'observation' => $observations->get($eleve->id),
            ]);
    }

    /**
     * @param  array<int, array{eleve_id:int, valeur: ?float}>  $notes
     */
    public function sauvegarderEnLot(ClasseMatiere $classeMatiere, int $sequenceId, array $notes, ?User $user): int
    {
        $personnelId = $user?->personnel?->id;
        $sequence = Sequence::with('trimestre')->findOrFail($sequenceId);

        $eleveIdsValides = $classeMatiere->classe->eleves()->pluck('id')->flip();

        return $this->transaction(function () use ($classeMatiere, $sequenceId, $sequence, $notes, $user, $personnelId, $eleveIdsValides) {
            if ($user) {
                Sequence::with('trimestre.anneeScolaire')->lockForUpdate()->findOrFail($sequenceId)
                    ->verifierSaisieNotes($user, $classeMatiere->classe->school_id);
            }
            $count = 0;
            foreach ($notes as $row) {
                // L'école est déjà garantie par la validation scopée de la requête ;
                // ce filtre couvre le cas plus fin d'un élève d'une autre classe
                // de la même école glissé dans le lot.
                if (! $eleveIdsValides->has($row['eleve_id'])) {
                    continue;
                }

                Note::updateOrCreate(
                    [
                        'eleve_id' => $row['eleve_id'],
                        'classe_matiere_id' => $classeMatiere->id,
                        'sequence_id' => $sequenceId,
                        // Le secondaire n'a qu'une note par séquence : les volets
                        // (oral, écrit…) sont propres au primaire.
                        'composante' => 'unique',
                    ],
                    ['valeur' => $row['valeur'] ?? null, 'saisi_par' => $personnelId]
                );

                if (array_key_exists('observation', $row)) {
                    ObservationEvaluation::updateOrCreate(
                        [
                            'eleve_id' => $row['eleve_id'],
                            'trimestre_id' => $sequence->trimestre_id,
                            'classe_matiere_id' => $classeMatiere->id,
                            'classe_competence_id' => null,
                        ],
                        ['texte' => $row['observation'] === '' ? null : $row['observation']],
                    );
                }

                $count++;
            }

            return $count;
        });
    }

    /**
     * Notes et matricules d'une affectation/séquence, dans l'ordre et le
     * format attendus par {@see NoteImport} — pour l'export et le modèle
     * vide d'import (`$pourModele`), qui partagent donc exactement les
     * mêmes colonnes qu'un aller-retour n'a pas à adapter.
     *
     * @return Collection<int, array{matricule: ?string, nom_complet:string, note: ?float}>
     */
    public function lignesExport(ClasseMatiere $classeMatiere, int $sequenceId, bool $pourModele = false): Collection
    {
        $notes = $pourModele ? collect() : Note::where('classe_matiere_id', $classeMatiere->id)
            ->where('sequence_id', $sequenceId)->where('composante', 'unique')
            ->get()->keyBy('eleve_id');

        return $classeMatiere->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->orderBy('nom_complet')->get()
            ->map(fn (Eleve $eleve) => [
                'matricule' => $eleve->matricule,
                'nom_complet' => $eleve->nom_complet,
                'note' => $notes->get($eleve->id)?->valeur !== null ? (float) $notes->get($eleve->id)->valeur : null,
            ]);
    }

    /**
     * Valide puis écrit un fichier de notes — jamais les deux à moitié : les
     * lignes dont le matricule ou la note sont invalides sont rapportées
     * sans bloquer les autres (même stratégie que les autres imports de
     * l'application), mais si au moins une ligne valide remplacerait une
     * note déjà saisie et différente, RIEN n'est écrit tant que le client
     * n'a pas explicitement confirmé via `$confirmerRemplacement` — l'appel
     * renvoie alors la liste des conflits pour que l'écran puisse les
     * montrer avant de renvoyer la même requête confirmée.
     *
     * @return array{imported: int, failed: int, errors: mixed, confirmation_requise: bool, conflits: array}
     */
    public function importFromExcel(int $schoolId, ClasseMatiere $classeMatiere, int $sequenceId, ?User $user, UploadedFile $file, bool $confirmerRemplacement = false): array
    {
        $import = new NoteImport($schoolId, $classeMatiere->classe->eleves()->pluck('id')->flip());

        return $this->transaction(function () use ($import, $file, $user, $schoolId, $sequenceId, $classeMatiere, $confirmerRemplacement) {
            if ($user) {
                Sequence::with('trimestre.anneeScolaire')->lockForUpdate()->findOrFail($sequenceId)
                    ->verifierSaisieNotes($user, $schoolId);
            }

            Excel::import($import, $file);

            $existantes = Note::where('classe_matiere_id', $classeMatiere->id)
                ->where('sequence_id', $sequenceId)->where('composante', 'unique')
                ->whereNotNull('valeur')->get()->keyBy('eleve_id');
            $noms = Eleve::whereIn('id', collect($import->lignes)->pluck('eleve_id'))->pluck('nom_complet', 'id');

            $conflits = $this->detecterConflits(
                $import->lignes,
                $existantes,
                fn (array $l) => $l['eleve_id'],
                fn (array $l, Note $existante) => (float) $existante->valeur !== $l['valeur'],
                fn (array $l, Note $existante) => [
                    'eleve_id' => $l['eleve_id'],
                    'nom_complet' => $noms->get($l['eleve_id']),
                    'valeur_actuelle' => (float) $existante->valeur,
                    'valeur_fichier' => $l['valeur'],
                ],
            );

            if ($conflits !== [] && ! $confirmerRemplacement) {
                return [
                    'imported' => 0,
                    'failed' => count($import->failures()),
                    'errors' => $import->failures(),
                    'confirmation_requise' => true,
                    'conflits' => $conflits,
                ];
            }

            $personnelId = $user?->personnel?->id;
            $count = 0;
            foreach ($import->lignes as $ligne) {
                Note::updateOrCreate(
                    ['eleve_id' => $ligne['eleve_id'], 'classe_matiere_id' => $classeMatiere->id, 'sequence_id' => $sequenceId, 'composante' => 'unique'],
                    ['valeur' => $ligne['valeur'], 'saisi_par' => $personnelId]
                );
                $count++;
            }

            return [
                'imported' => $count,
                'failed' => count($import->failures()),
                'errors' => $import->failures(),
                'confirmation_requise' => false,
                'conflits' => [],
            ];
        });
    }

    /**
     * Qui a accès en lecture à cette affectation (consultation, export,
     * modèle d'import) au-delà du simple `notes.view` : l'enseignant assigné,
     * ou la direction en supervision. Ce bypass de lecture n'autorise rien en
     * écriture — {@see estEnseignantAssigne()} et {@see peutModifierSequence()}
     * s'en chargent séparément, sans lui.
     */
    public function peutSaisir(User $user, ClasseMatiere $classeMatiere): bool
    {
        if ($user->hasAnyRole(['super_admin', 'admin_ecole', 'admin_college', 'censeur_sg'])) {
            return true;
        }

        return $this->estEnseignantAssigne($user, $classeMatiere);
    }

    /**
     * Est-ce littéralement l'enseignant assigné à cette matière — sans le
     * bypass de supervision de {@see peutSaisir()}. C'est la seule personne
     * habilitée à y écrire des notes : la direction (admin_ecole,
     * admin_college, censeur_sg) ne les modifie plus à sa place, elle lui
     * accorde au besoin une dérogation ({@see accorderAutorisation()}). Seul
     * `super_admin` garde un accès direct en écriture, pour le support
     * technique.
     */
    public function estEnseignantAssigne(User $user, ClasseMatiere $classeMatiere): bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        return $user->personnel && $classeMatiere->personnel_id === $user->personnel->id;
    }

    /**
     * Au-delà d'être l'enseignant assigné ({@see estEnseignantAssigne()}),
     * peut-il encore écrire sur CETTE séquence ? Oui tant qu'il reste des
     * notes manquantes — la saisie initiale n'est jamais bloquée. Une fois la
     * séquence complète, seule une dérogation accordée par la direction pour
     * cette matière et cette séquence précises rouvre la saisie — et se
     * consomme à cet usage ({@see consommerAutorisation()}).
     */
    public function peutModifierSequence(User $user, ClasseMatiere $classeMatiere, int $sequenceId): bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        if (! $this->estEnseignantAssigne($user, $classeMatiere)) {
            return false;
        }

        $remplissage = $this->remplissage($classeMatiere, $sequenceId);

        // Rien d'attendu (classe sans élève inscrit sur l'année active) :
        // il n'y a rien à considérer « complet », donc rien à verrouiller.
        if ($remplissage['attendues'] === 0 || $remplissage['manquantes'] > 0) {
            return true;
        }

        return NoteAutorisation::where('classe_matiere_id', $classeMatiere->id)
            ->where('sequence_id', $sequenceId)
            ->where('personnel_id', $user->personnel->id)
            ->whereNull('consommee_le')
            ->exists();
    }

    /**
     * Consomme la dérogation ayant permis cette ressaisie — à appeler après
     * un enregistrement réussi sur une séquence déjà complète. Sans effet si
     * aucune dérogation active n'existe (saisie normale, séquence pas encore
     * complète) : rien à consommer dans ce cas.
     */
    public function consommerAutorisation(ClasseMatiere $classeMatiere, int $sequenceId, int $personnelId): void
    {
        NoteAutorisation::where('classe_matiere_id', $classeMatiere->id)
            ->where('sequence_id', $sequenceId)
            ->where('personnel_id', $personnelId)
            ->whereNull('consommee_le')
            ->latest('id')
            ->first()
            ?->update(['consommee_le' => now()]);
    }

    /**
     * La direction accorde la dérogation — elle ne modifie jamais les notes
     * elle-même. Toujours au bénéfice de l'enseignant assigné à l'affectation,
     * jamais d'un tiers de son choix.
     */
    public function accorderAutorisation(ClasseMatiere $classeMatiere, Sequence $sequence, User $accordeePar): NoteAutorisation
    {
        abort_if($classeMatiere->personnel_id === null, 422, "Cette matière n'a pas d'enseignant assigné.");

        return NoteAutorisation::create([
            'classe_matiere_id' => $classeMatiere->id,
            'sequence_id' => $sequence->id,
            'personnel_id' => $classeMatiere->personnel_id,
            'accordee_par_id' => $accordeePar->id,
        ]);
    }

    /**
     * Volume de saisie d'une affectation pour une séquence : une note
     * attendue par élève actif, celles déjà saisies, et le reste à faire.
     *
     * Le compte de ce qui manque, et pas seulement le taux, parce que
     * l'écran « Mes notes » du mobile le montre tel quel à l'enseignant :
     * « 12 à saisir » lui dit quoi faire, « 65 % » le lui laisse calculer.
     *
     * @return array{attendues:int, saisies:int, manquantes:int}
     */
    public function remplissage(ClasseMatiere $classeMatiere, int $sequenceId): array
    {
        $attendues = $classeMatiere->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->count();

        // Scopé aux mêmes élèves que le dénominateur : sinon la note d'un
        // élève parti compterait sans qu'il compte, et le reste à saisir
        // passerait sous le vrai chiffre (cf. MoyenneService::tauxRemplissage).
        $saisies = $attendues === 0 ? 0 : Note::where('classe_matiere_id', $classeMatiere->id)
            ->where('sequence_id', $sequenceId)
            ->where('composante', 'unique')
            ->whereNotNull('valeur')
            ->whereHas('eleve', fn ($q) => $q->where('statut', 'actif')->inscritAnneeActive())
            ->count();

        $saisies = min($saisies, $attendues);

        return [
            'attendues' => $attendues,
            'saisies' => $saisies,
            'manquantes' => $attendues - $saisies,
        ];
    }

    /** Part des élèves actifs de la classe ayant déjà une note pour cette séquence. */
    public function tauxRemplissage(ClasseMatiere $classeMatiere, int $sequenceId): int
    {
        ['attendues' => $attendues, 'saisies' => $saisies] = $this->remplissage($classeMatiere, $sequenceId);

        return $attendues === 0 ? 0 : (int) round($saisies / $attendues * 100);
    }
}
