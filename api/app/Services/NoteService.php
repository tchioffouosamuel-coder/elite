<?php

namespace App\Services;

use App\Imports\NoteClasseurImport;
use App\Imports\NoteImport;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\Note;
use App\Models\NoteAutorisation;
use App\Models\ObservationEvaluation;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\Concerns\DetecteConflitsRemplacement;
use App\Services\Concerns\EnregistreNotesEnLot;
use App\Support\ModeImportNotes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

class NoteService extends BaseService
{
    use DetecteConflitsRemplacement;
    use EnregistreNotesEnLot;

    /**
     * Nom de colonne Excel d'une séquence (1-indexée) — partagé entre l'export
     * et l'import du classeur, comme {@see NotePrimaireService::colonne()}.
     */
    public static function colonne(int $ordreSequence): string
    {
        return "Note S{$ordreSequence}";
    }

    /**
     * En-têtes de colonnes du classeur d'un trimestre, dans l'ordre.
     *
     * @return list<string>
     */
    public function entetesClasseur(Trimestre $trimestre): array
    {
        return $trimestre->sequencesRetenues()->values()
            ->map(fn ($sequence, int $rang) => self::colonne($rang + 1))->all();
    }

    /**
     * Une ligne par élève, une colonne « Note S{ordre} » par séquence retenue
     * du trimestre — colonnes alignées avec {@see NoteClasseurImport}.
     *
     * Le classeur du secondaire ne couvrait qu'une séquence à la fois, celui
     * du primaire tout le trimestre. L'école a demandé le second partout : les
     * retouches de la séquence 1 arrivent encore pendant la séquence 2, et
     * l'enseignant devait tenir deux fichiers de front.
     *
     * @return Collection<int, array{matricule: ?string, nom_complet: string, cellules: array<string, ?float>}>
     */
    public function lignesExportTrimestre(ClasseMatiere $classeMatiere, Trimestre $trimestre, bool $pourModele = false): Collection
    {
        $sequences = $trimestre->sequencesRetenues()->values();

        $notes = $pourModele ? collect() : Note::where('classe_matiere_id', $classeMatiere->id)
            ->whereIn('sequence_id', $sequences->pluck('id'))
            ->where('composante', 'unique')
            ->get();

        return $classeMatiere->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->orderBy('nom_complet')->get()
            ->map(function (Eleve $eleve) use ($notes, $sequences) {
                $cellules = [];

                foreach ($sequences as $rang => $sequence) {
                    $note = $notes->first(
                        fn (Note $n) => $n->eleve_id === $eleve->id && $n->sequence_id === $sequence->id
                    );

                    $cellules[self::colonne($rang + 1)] = $note?->valeur !== null ? (float) $note->valeur : null;
                }

                return [
                    'matricule' => $eleve->matricule,
                    'nom_complet' => $eleve->nom_complet,
                    'cellules' => $cellules,
                ];
            });
    }

    /**
     * Import du classeur d'une matière pour tout le trimestre.
     *
     * Seules les séquences effectivement renseignées dans le fichier sont
     * verrouillées et vérifiées : une séquence dont la saisie est fermée
     * n'empêche pas de déposer les notes d'une autre, alors que verrouiller
     * tout le trimestre d'office ferait refuser le classeur entier pour une
     * colonne qu'on ne touchait même pas.
     *
     * @return array{imported: int, ignorees: int, failed: int, errors: list<string>, confirmation_requise: bool, conflits: array}
     */
    public function importerClasseurTrimestre(
        ClasseMatiere $classeMatiere,
        Trimestre $trimestre,
        User $user,
        UploadedFile $file,
        ModeImportNotes $mode = ModeImportNotes::Demander,
    ): array {
        $sequences = $trimestre->sequencesRetenues()->values();
        abort_if($sequences->isEmpty(), 422, 'Aucune séquence configurée pour ce trimestre.');

        $import = new NoteClasseurImport(
            $classeMatiere->classe->eleves()->whereNotNull('matricule')->pluck('id', 'matricule'),
            $sequences,
        );

        Excel::import($import, $file);

        $lignes = $import->lignes;
        $erreurs = $import->erreurs;

        // Une séquence déjà complète reste protégée par la dérogation de la
        // direction ({@see peutModifierSequence()}), mais elle ne fait plus
        // refuser tout le classeur : ses colonnes sont écartées et signalées,
        // les autres séquences passent. Refuser le fichier entier pour une
        // colonne qu'on ne touchait peut-être même pas était le défaut du
        // classeur par séquence que ce format remplace.
        $verrouillees = $sequences->reject(
            fn (Sequence $sequence) => $this->peutModifierSequence($user, $classeMatiere, $sequence->id)
        );

        if ($verrouillees->isNotEmpty()) {
            $interdites = $verrouillees->pluck('id')->flip();
            $touchees = collect($lignes)->pluck('sequence_id')->unique();

            foreach ($verrouillees as $sequence) {
                if ($touchees->contains($sequence->id)) {
                    $erreurs[] = "Séquence « {$sequence->libelle} » : notes déjà complètes, "
                        .'demandez une autorisation de modification à la direction.';
                }
            }

            $lignes = array_values(array_filter($lignes, fn (array $ligne) => ! $interdites->has($ligne['sequence_id'])));
        }

        $renseignees = collect($lignes)->pluck('sequence_id')->unique();
        $aVerrouiller = $renseignees->isEmpty()
            ? $sequences->reject(fn (Sequence $sequence) => $verrouillees->contains('id', $sequence->id))->values()
            : $sequences->whereIn('id', $renseignees)->values();

        if ($aVerrouiller->isEmpty()) {
            return ['imported' => 0, 'ignorees' => 0, 'failed' => count($erreurs), 'errors' => $erreurs,
                'confirmation_requise' => false, 'conflits' => []];
        }

        $resultat = $this->enregistrerLots(
            [['affectation' => $classeMatiere, 'lignes' => $lignes]],
            $aVerrouiller,
            $user,
            $mode,
            $erreurs,
        );

        // La dérogation ne vaut que pour la ressaisie qu'elle a permise :
        // elle se consomme sur chaque séquence réellement réécrite.
        if (! $resultat['confirmation_requise'] && $user->personnel) {
            foreach ($renseignees as $sequenceId) {
                $this->consommerAutorisation($classeMatiere, $sequenceId, $user->personnel->id);
            }
        }

        return $resultat;
    }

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

        if (! self::verrouSequenceComplete((int) $classeMatiere->classe->school_id)) {
            return true;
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
     * L'établissement verrouille-t-il une séquence dès qu'elle est complète ?
     *
     * Oui par défaut — c'est le comportement historique. Une école qui le
     * désactive s'en remet à la validation du trimestre, qui ferme la saisie
     * pour tout le monde hors direction ({@see Sequence::verifierSaisieNotes()}) :
     * ses enseignants ajustent librement jusque-là, sans quémander une
     * dérogation à chaque retouche. Partagé avec le primaire
     * ({@see NotePrimaireService::peutModifierSequence()}), le réglage étant
     * porté par l'école et non par le sous-système.
     */
    public static function verrouSequenceComplete(int $schoolId): bool
    {
        return Setting::get(
            $schoolId,
            'verrou_sequence_complete',
            SettingsCatalog::default('verrou_sequence_complete'),
        ) !== 'non';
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
