<?php

namespace App\Services;

use App\Exports\SanctionModeleExport;
use App\Imports\AbsenceImport;
use App\Imports\FeuillesParClasseAdapter;
use App\Imports\SanctionImport;
use App\Models\AbsenceTrimestre;
use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\Eleve;
use App\Models\Presence;
use App\Models\Sanction;
use App\Models\Seance;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\Concerns\DetecteConflitsRemplacement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

class DisciplineService extends BaseService
{
    use DetecteConflitsRemplacement;

    /** Pointages valant présence : un élève en retard s'est bien présenté. */
    private const STATUTS_PRESENCE = ['present', 'retard'];

    /** Pointages valant absence au cours. */
    private const STATUTS_ABSENCE = ['absent', 'renvoye'];

    public function __construct(private readonly EmploiDuTempsService $emploiDuTemps) {}

    /**
     * Grille des absences de la classe pour le trimestre.
     *
     * Le primaire et la maternelle comptent des journées, déduites des
     * appels — {@see joursAbsence()}. Le secondaire compte des heures,
     * déduites des mêmes appels par durée réelle de séance
     * ({@see EmploiDuTempsService::cumulAbsences()}) : un
     * élève absent à un cours de 50 minutes voit ses heures non justifiées
     * augmenter de 50 minutes, quel que soit le motif — seul un motif
     * reconnu (hors « inconnu ») saisi à l'appel la justifie déjà à ce
     * moment-là (cf. `EmploiDuTempsService::enregistrerAppel()`).
     *
     * Le Surveillant Général garde la main pour corriger un élève en
     * particulier (erreur d'appel, cas rattrapé a posteriori) : dès qu'une
     * ligne `AbsenceTrimestre` existe pour lui sur ce trimestre, elle prime
     * sur le calcul et le remplace intégralement — {@see sauvegarderEnLot()}.
     *
     * @return Collection<int, array{eleve_id:int, matricule:?string, nom_complet:string, unite:string, justifiees:float, non_justifiees:float, calculee:bool}>
     */
    public function grille(Classe $classe, Trimestre $trimestre): Collection
    {
        $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->orderBy('nom_complet')->get();

        if (! $classe->school->estSecondaire()) {
            $jours = $this->joursAbsence($classe, $trimestre);

            return $eleves->map(fn (Eleve $eleve) => [
                'eleve_id' => $eleve->id,
                'matricule' => $eleve->matricule,
                'nom_complet' => $eleve->nom_complet,
                'unite' => 'jours',
                'justifiees' => (float) ($jours[$eleve->id]['jours_justifies'] ?? 0),
                'non_justifiees' => (float) ($jours[$eleve->id]['jours_non_justifies'] ?? 0),
                'calculee' => true,
            ]);
        }

        $calculees = $this->emploiDuTemps->cumulAbsences($classe, $trimestre)->keyBy('eleve_id');

        // Une correction manuelle du Surveillant Général (ligne existante,
        // forcément passée par sauvegarderEnLot()) prime sur le calcul.
        $corrections = AbsenceTrimestre::where('trimestre_id', $trimestre->id)
            ->whereIn('eleve_id', $eleves->pluck('id'))
            ->get()->keyBy('eleve_id');

        return $eleves->map(function (Eleve $eleve) use ($calculees, $corrections) {
            if ($correction = $corrections->get($eleve->id)) {
                return [
                    'eleve_id' => $eleve->id,
                    'matricule' => $eleve->matricule,
                    'nom_complet' => $eleve->nom_complet,
                    'unite' => 'heures',
                    'justifiees' => (float) $correction->heures_justifiees,
                    'non_justifiees' => (float) $correction->heures_non_justifiees,
                    'calculee' => false,
                ];
            }

            $calcul = $calculees->get($eleve->id);

            return [
                'eleve_id' => $eleve->id,
                'matricule' => $eleve->matricule,
                'nom_complet' => $eleve->nom_complet,
                'unite' => 'heures',
                'justifiees' => (float) ($calcul['heures_justifiees'] ?? 0),
                'non_justifiees' => (float) ($calcul['heures_non_justifiees'] ?? 0),
                'calculee' => true,
            ];
        });
    }

    /**
     * Journées d'absence par élève sur le trimestre, déduites des appels.
     *
     * Une journée est absente si l'élève n'a répondu présent à aucun des
     * cours de ce jour. Elle bascule en non justifiée dès qu'une seule des
     * absences de la journée ne l'est pas : au primaire le justificatif
     * couvre la journée entière, un seul cours non couvert la découvre donc.
     *
     * Une journée sans aucun pointage exploitable pour l'élève n'est pas
     * comptée : un enfant inscrit en cours de trimestre n'a pas à hériter
     * des journées antérieures à son arrivée.
     *
     * @return Collection<int, array{jours_justifies:int, jours_non_justifies:int}> indexée par eleve_id
     */
    public function joursAbsence(Classe $classe, Trimestre $trimestre): Collection
    {
        $seances = Seance::where('classe_id', $classe->id)
            ->where('trimestre_id', $trimestre->id)
            ->where('statut', 'effectuee')
            ->with('presences')
            ->get();

        $cumuls = [];

        // La règle porte sur la journée entière : on regroupe donc les
        // pointages par date avant de trancher, élève par élève.
        foreach ($seances->groupBy(fn (Seance $s) => $s->date_seance->toDateString()) as $seancesDuJour) {
            $parEleve = $seancesDuJour->flatMap(fn (Seance $s) => $s->presences)->groupBy('eleve_id');

            foreach ($parEleve as $eleveId => $pointages) {
                if ($pointages->whereIn('statut', self::STATUTS_PRESENCE)->isNotEmpty()) {
                    continue;
                }

                $absences = $pointages->whereIn('statut', self::STATUTS_ABSENCE);
                if ($absences->isEmpty()) {
                    continue;
                }

                $cumuls[$eleveId] ??= ['jours_justifies' => 0, 'jours_non_justifies' => 0];
                $cle = $absences->every(fn (Presence $p) => $p->justifie) ? 'jours_justifies' : 'jours_non_justifies';
                $cumuls[$eleveId][$cle]++;
            }
        }

        return collect($cumuls);
    }

    /**
     * Assiduité d'un élève, journée par journée, sur une année scolaire —
     * même convention que {@see joursAbsence()} : présent dès qu'il a
     * répondu présent à au moins un cours de la journée, sinon absent
     * (justifiée dès que la totalité des absences du jour le sont). Une
     * journée sans aucun pointage pour lui n'apparaît pas — l'élève peut
     * être arrivé en cours d'année, ou l'appel n'a pas encore eu lieu.
     *
     * Porte sur ses pointages quelle que soit sa classe au moment du cours :
     * un transfert ou un redoublement en cours d'année ne doit pas faire
     * disparaître l'historique déjà enregistré.
     *
     * @return Collection<int, array{date:string, statut:string}> triée par date croissante
     */
    public function assiduiteEleve(Eleve $eleve, AnneeScolaire $anneeScolaire): Collection
    {
        $presences = Presence::where('eleve_id', $eleve->id)
            ->whereHas('seance', fn ($q) => $q->where('statut', 'effectuee')
                ->whereHas('trimestre', fn ($q2) => $q2->where('annee_scolaire_id', $anneeScolaire->id)))
            ->with('seance:id,date_seance')
            ->get();

        $jours = [];
        foreach ($presences->groupBy(fn (Presence $p) => $p->seance->date_seance->toDateString()) as $date => $pointages) {
            if ($pointages->whereIn('statut', self::STATUTS_PRESENCE)->isNotEmpty()) {
                $jours[$date] = 'present';

                continue;
            }

            $absences = $pointages->whereIn('statut', self::STATUTS_ABSENCE);
            if ($absences->isEmpty()) {
                continue;
            }

            $jours[$date] = $absences->every(fn (Presence $p) => $p->justifie) ? 'absent_justifiee' : 'absent_non_justifiee';
        }

        ksort($jours);

        return collect($jours)->map(fn ($statut, $date) => ['date' => $date, 'statut' => $statut])->values();
    }

    /**
     * Corrige à la main les heures d'un ou plusieurs élèves — la ligne créée
     * remplace alors intégralement le calcul automatique pour cet élève sur
     * ce trimestre (cf. `grille()`). Un élève absent de `$absences` garde son
     * calcul automatique inchangé : seuls les élèves explicitement soumis
     * basculent en correction manuelle.
     *
     * @param  array<int, array{eleve_id:int, heures_justifiees?: ?float, heures_non_justifiees?: ?float}>  $absences
     */
    public function sauvegarderEnLot(Classe $classe, Trimestre $trimestre, array $absences, ?User $user): int
    {
        // Au primaire et en maternelle les journées se déduisent des appels :
        // accepter une saisie ici créerait un compteur d'heures que plus
        // personne n'affiche, en laissant croire qu'il fait autorité.
        if (! $classe->school->estSecondaire()) {
            return 0;
        }

        $personnelId = $user?->personnel?->id;
        $eleveIdsValides = $classe->eleves()->pluck('id')->flip();

        return $this->transaction(function () use ($trimestre, $absences, $personnelId, $eleveIdsValides) {
            $count = 0;
            foreach ($absences as $row) {
                if (! $eleveIdsValides->has($row['eleve_id'])) {
                    continue;
                }

                AbsenceTrimestre::updateOrCreate(
                    ['eleve_id' => $row['eleve_id'], 'trimestre_id' => $trimestre->id],
                    [
                        'heures_justifiees' => $row['heures_justifiees'] ?? 0,
                        'heures_non_justifiees' => $row['heures_non_justifiees'] ?? 0,
                        'mis_a_jour_par' => $personnelId,
                    ]
                );
                $count++;
            }

            return $count;
        });
    }

    /**
     * Matricule et nom des élèves actifs de la classe — modèle vide à
     * remplir hors ligne puis réimporter via {@see importerAbsencesDepuisExcel()}.
     *
     * @return Collection<int, array{matricule: ?string, nom_complet:string}>
     */
    public function lignesModele(Classe $classe): Collection
    {
        return $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->orderBy('nom_complet')->get()
            ->map(fn (Eleve $eleve) => ['matricule' => $eleve->matricule, 'nom_complet' => $eleve->nom_complet]);
    }

    /**
     * Valide puis écrit un fichier de corrections d'assiduité — même
     * garantie que {@see NoteService::importFromExcel()} :
     * les lignes invalides sont rapportées sans bloquer les autres, mais si
     * au moins une ligne valide remplacerait une correction déjà saisie et
     * différente, RIEN n'est écrit tant que le client n'a pas confirmé via
     * `$confirmerRemplacement`.
     *
     * Réservé au secondaire : au primaire et en maternelle l'assiduité se
     * déduit des appels (cf. {@see sauvegarderEnLot()}), il n'y a donc rien
     * à importer ici.
     *
     * @return array{imported: int, failed: int, errors: mixed, confirmation_requise: bool, conflits: array}
     */
    public function importerAbsencesDepuisExcel(int $schoolId, Classe $classe, Trimestre $trimestre, UploadedFile $file, ?User $user, bool $confirmerRemplacement = false): array
    {
        abort_if(
            ! $classe->school->estSecondaire(),
            422,
            "Au primaire et en maternelle, l'assiduité se déduit des appels : il n'y a rien à importer ici."
        );

        $import = new AbsenceImport($schoolId, $classe->eleves()->pluck('id')->flip());

        return $this->transaction(function () use ($import, $file, $trimestre, $user, $confirmerRemplacement) {
            Excel::import($import, $file);

            $existantes = AbsenceTrimestre::where('trimestre_id', $trimestre->id)
                ->whereIn('eleve_id', collect($import->lignes)->pluck('eleve_id'))
                ->get()->keyBy('eleve_id');
            $noms = Eleve::whereIn('id', collect($import->lignes)->pluck('eleve_id'))->pluck('nom_complet', 'id');

            $conflits = $this->detecterConflits(
                $import->lignes,
                $existantes,
                fn (array $l) => $l['eleve_id'],
                fn (array $l, AbsenceTrimestre $existante) => (float) $existante->heures_justifiees !== $l['heures_justifiees']
                    || (float) $existante->heures_non_justifiees !== $l['heures_non_justifiees'],
                fn (array $l, AbsenceTrimestre $existante) => [
                    'eleve_id' => $l['eleve_id'],
                    'nom_complet' => $noms->get($l['eleve_id']),
                    'heures_actuelles' => ['justifiees' => (float) $existante->heures_justifiees, 'non_justifiees' => (float) $existante->heures_non_justifiees],
                    'heures_fichier' => ['justifiees' => $l['heures_justifiees'], 'non_justifiees' => $l['heures_non_justifiees']],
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
                AbsenceTrimestre::updateOrCreate(
                    ['eleve_id' => $ligne['eleve_id'], 'trimestre_id' => $trimestre->id],
                    [
                        'heures_justifiees' => $ligne['heures_justifiees'],
                        'heures_non_justifiees' => $ligne['heures_non_justifiees'],
                        'mis_a_jour_par' => $personnelId,
                    ]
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
     * Classes du secondaire que les modèles groupés (assiduité, sanctions)
     * couvrent : celles du périmètre de l'utilisateur, réduites à une seule
     * si l'écran en a choisi une. Le primaire et la maternelle en sont
     * exclus — l'assiduité s'y déduit des appels et aucune sanction n'y est
     * prononcée.
     *
     * @return Collection<int, Classe>
     */
    public function classesPourModele(array|int $schoolIds, ?User $user, ?int $classeId = null): Collection
    {
        return Classe::forSchool($schoolIds)
            ->dansPerimetre($user)
            ->whereHas('school', fn ($q) => $q->where('type', 'secondaire'))
            ->when($classeId, fn ($q, $id) => $q->where('id', $id))
            ->with('school')
            ->get()
            ->sortBy(fn (Classe $classe) => $classe->school->name.' '.$classe->nom)
            ->values();
    }

    /**
     * Rapproche chaque feuille d'un classeur groupé de sa classe, par l'id en
     * préfixe du titre (« {id} Nom », posé par les feuilles de modèle) : une
     * feuille renommée, réordonnée ou supprimée entre le téléchargement et le
     * renvoi retombe quand même sur la bonne classe, et une feuille sans id
     * reconnu (feuille d'aide, onglet ajouté à la main) est écartée.
     *
     * @param  Collection<int, Classe>  $classes  classes autorisées, indexées par id
     * @return array{0: array<int, Classe>, 1: list<string>} positions de feuille → classe, puis titres écartés
     */
    public function feuillesParClasse(UploadedFile $file, Collection $classes): array
    {
        $lecteur = IOFactory::createReaderForFile($file->getRealPath());
        $lecteur->setReadDataOnly(true);

        $parClasse = [];
        $ignorees = [];

        foreach ($lecteur->listWorksheetInfo($file->getRealPath()) as $index => $info) {
            $titre = $info['worksheetName'];
            $classe = preg_match('/^(\d+)\b/', $titre, $m) ? $classes->get((int) $m[1]) : null;

            if ($classe === null) {
                $ignorees[] = $titre;

                continue;
            }

            $parClasse[$index] = $classe;
        }

        return [$parClasse, $ignorees];
    }

    /**
     * Import groupé de l'assiduité : un seul classeur, une feuille par classe
     * — même garantie de non-écrasement que la version classe par classe
     * ({@see importerAbsencesDepuisExcel()}), appliquée cette fois à toutes
     * les feuilles d'un coup : si une seule ligne remplacerait une correction
     * déjà saisie et différente, RIEN n'est écrit tant que le client n'a pas
     * confirmé.
     *
     * @param  Collection<int, Classe>  $classes  classes autorisées, indexées par id
     * @return array{imported: int, failed: int, errors: mixed, classes: int, feuilles_ignorees: list<string>, confirmation_requise: bool, conflits: array}
     */
    public function importerAbsencesGroupeDepuisExcel(Collection $classes, Trimestre $trimestre, UploadedFile $file, ?User $user, bool $confirmerRemplacement = false): array
    {
        [$parFeuille, $ignorees] = $this->feuillesParClasse($file, $classes);

        abort_if(
            $parFeuille === [],
            422,
            'Aucune feuille de ce classeur ne correspond à une classe : téléchargez le modèle et remplissez-le sans renommer les feuilles.'
        );

        $imports = [];
        foreach ($parFeuille as $index => $classe) {
            $imports[$index] = new AbsenceImport($classe->school_id, $classe->eleves()->pluck('id')->flip());
        }

        return $this->transaction(function () use ($imports, $file, $trimestre, $user, $confirmerRemplacement, $parFeuille, $ignorees) {
            Excel::import(new FeuillesParClasseAdapter($imports), $file);

            $lignes = [];
            $echecs = [];
            foreach ($imports as $import) {
                $lignes = [...$lignes, ...$import->lignes];
                $echecs = [...$echecs, ...$import->failures()];
            }

            $existantes = AbsenceTrimestre::where('trimestre_id', $trimestre->id)
                ->whereIn('eleve_id', collect($lignes)->pluck('eleve_id'))
                ->get()->keyBy('eleve_id');
            $noms = Eleve::whereIn('id', collect($lignes)->pluck('eleve_id'))->pluck('nom_complet', 'id');

            $conflits = $this->detecterConflits(
                $lignes,
                $existantes,
                fn (array $l) => $l['eleve_id'],
                fn (array $l, AbsenceTrimestre $existante) => (float) $existante->heures_justifiees !== $l['heures_justifiees']
                    || (float) $existante->heures_non_justifiees !== $l['heures_non_justifiees'],
                fn (array $l, AbsenceTrimestre $existante) => [
                    'eleve_id' => $l['eleve_id'],
                    'nom_complet' => $noms->get($l['eleve_id']),
                    'heures_actuelles' => ['justifiees' => (float) $existante->heures_justifiees, 'non_justifiees' => (float) $existante->heures_non_justifiees],
                    'heures_fichier' => ['justifiees' => $l['heures_justifiees'], 'non_justifiees' => $l['heures_non_justifiees']],
                ],
            );

            $base = [
                'failed' => count($echecs),
                'errors' => $echecs,
                'classes' => count($parFeuille),
                'feuilles_ignorees' => $ignorees,
            ];

            if ($conflits !== [] && ! $confirmerRemplacement) {
                return [...$base, 'imported' => 0, 'confirmation_requise' => true, 'conflits' => $conflits];
            }

            $personnelId = $user?->personnel?->id;
            $count = 0;
            foreach ($lignes as $ligne) {
                AbsenceTrimestre::updateOrCreate(
                    ['eleve_id' => $ligne['eleve_id'], 'trimestre_id' => $trimestre->id],
                    [
                        'heures_justifiees' => $ligne['heures_justifiees'],
                        'heures_non_justifiees' => $ligne['heures_non_justifiees'],
                        'mis_a_jour_par' => $personnelId,
                    ]
                );
                $count++;
            }

            return [...$base, 'imported' => $count, 'confirmation_requise' => false, 'conflits' => []];
        });
    }

    /**
     * Import groupé des sanctions : un classeur, une feuille par classe, une
     * ligne par sanction (cf. {@see SanctionModeleExport}).
     *
     * Les sanctions importées arrivent « en attente », comme celles saisies à
     * l'écran : c'est le conseil de discipline qui tranche, pas un fichier.
     * Une sanction déjà enregistrée pour le même élève, le même jour et du
     * même type n'est pas recréée — réimporter deux fois le même fichier ne
     * double le casier de personne.
     *
     * @param  Collection<int, Classe>  $classes  classes autorisées, indexées par id
     * @return array{imported: int, ignored: int, failed: int, erreurs: list<array>, classes: int, feuilles_ignorees: list<string>}
     */
    public function importerSanctionsDepuisExcel(Collection $classes, Trimestre $trimestre, UploadedFile $file, ?User $user): array
    {
        [$parFeuille, $ignorees] = $this->feuillesParClasse($file, $classes);

        abort_if(
            $parFeuille === [],
            422,
            'Aucune feuille de ce classeur ne correspond à une classe : téléchargez le modèle et remplissez-le sans renommer les feuilles.'
        );

        $imports = [];
        foreach ($parFeuille as $index => $classe) {
            $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->keyBy('id');
            $imports[$index] = new SanctionImport($eleves, $classe->nom);
        }

        return $this->transaction(function () use ($imports, $file, $trimestre, $user, $parFeuille, $ignorees) {
            Excel::import(new FeuillesParClasseAdapter($imports), $file);

            $personnelId = $user?->personnel?->id;
            $importees = 0;
            $doublons = 0;
            $erreurs = [];

            foreach ($imports as $index => $import) {
                $classe = $parFeuille[$index];
                $erreurs = [...$erreurs, ...$import->erreurs];

                foreach ($import->lignes as $ligne) {
                    $dejaLa = Sanction::where('eleve_id', $ligne['eleve_id'])
                        ->where('type', $ligne['type'])
                        ->whereDate('date_sanction', $ligne['date_sanction'])
                        ->exists();

                    if ($dejaLa) {
                        $doublons++;

                        continue;
                    }

                    $donnees = [
                        'eleve_id' => $ligne['eleve_id'],
                        'classe_id' => $classe->id,
                        'trimestre_id' => $trimestre->id,
                        'type' => $ligne['type'],
                        'duree_jours' => $ligne['duree_jours'],
                        'motif' => $ligne['motif'],
                        'commentaire' => $ligne['commentaire'],
                        'date_sanction' => $ligne['date_sanction'],
                        'statut' => 'en_attente',
                        'enregistre_par' => $personnelId,
                    ];

                    // Même règle qu'à la saisie : une exclusion temporaire se
                    // borne à partir de sa seule durée — personne n'a à
                    // ressaisir « du X au Y » dans le fichier.
                    if ($ligne['type'] === 'exclusion_temporaire') {
                        $debut = Carbon::parse($ligne['date_sanction']);
                        $donnees['date_debut'] = $debut->toDateString();
                        $donnees['date_fin'] = $debut->copy()->addDays($ligne['duree_jours'] - 1)->toDateString();
                    }

                    Sanction::create($donnees);
                    $importees++;
                }
            }

            return [
                'imported' => $importees,
                'ignored' => $doublons,
                'failed' => count($erreurs),
                'erreurs' => $erreurs,
                'classes' => count($parFeuille),
                'feuilles_ignorees' => $ignorees,
            ];
        });
    }

    /**
     * Détail par élève (justifiées + non justifiées) pour l'export PDF —
     * bilanClasse() n'expose que les agrégats.
     *
     * @return Collection<int, array{eleve: Eleve, hj: float, hnj: float}>
     */
    public function lignesDetail(Classe $classe, Trimestre $trimestre): Collection
    {
        $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->keyBy('id');

        // `hj`/`hnj` gardent leur nom d'origine (heures) : au primaire ils
        // portent des journées, et c'est `unite` du bilan qui l'annonce.
        return $this->grille($classe, $trimestre)
            ->map(fn (array $ligne) => [
                'eleve' => $eleves->get($ligne['eleve_id']),
                'hj' => $ligne['justifiees'],
                'hnj' => $ligne['non_justifiees'],
            ]);
    }

    /**
     * Bilan disciplinaire d'une classe : total/moyenne d'absences non
     * justifiées par genre, élève le plus absent — même logique que
     * bilan_disciplinaire.php (basée sur les absences, pas sur le nombre de
     * sanctions).
     *
     * `unite` dit en quoi comptent les totaux : des heures au secondaire, des
     * journées au primaire et en maternelle. Les clés gardent leur préfixe
     * `hnj` d'origine, tout ce qui les affiche s'appuyant sur `unite`.
     */
    public function bilanClasse(Classe $classe, Trimestre $trimestre): array
    {
        $rows = $this->lignesDetail($classe, $trimestre);
        $eleves = $rows->pluck('eleve');

        $garcons = $rows->filter(fn ($r) => $r['eleve']->sexe === 'M');
        $filles = $rows->filter(fn ($r) => $r['eleve']->sexe === 'F');
        $plusAbsent = $rows->sortByDesc('hnj')->first();

        return [
            'effectif' => $eleves->count(),
            'unite' => $classe->school->estSecondaire() ? 'heures' : 'jours',
            'total_hj' => round((float) $rows->sum('hj'), 1),
            'total_hnj' => round((float) $rows->sum('hnj'), 1),
            'moyenne_hnj' => $eleves->count() > 0 ? round($rows->sum('hnj') / $eleves->count(), 1) : 0,
            'total_hnj_garcons' => round((float) $garcons->sum('hnj'), 1),
            'moyenne_hnj_garcons' => $garcons->count() > 0 ? round($garcons->sum('hnj') / $garcons->count(), 1) : 0,
            'total_hnj_filles' => round((float) $filles->sum('hnj'), 1),
            'moyenne_hnj_filles' => $filles->count() > 0 ? round($filles->sum('hnj') / $filles->count(), 1) : 0,
            'eleve_plus_absent' => $plusAbsent && $plusAbsent['hnj'] > 0 ? [
                'nom_complet' => $plusAbsent['eleve']->nom_complet,
                'heures_non_justifiees' => $plusAbsent['hnj'],
            ] : null,
        ];
    }

    /**
     * Taux de fréquentation trimestriel par sexe — rubrique « Taux de
     * fréquentation trimestriel par cours et par sexe » du rapport de fin de
     * trimestre MINEDUB.
     *
     * Réutilise `grille()` (déjà normalisée jours/heures selon le cycle, et
     * déjà consciente des corrections manuelles du Surveillant Général) plutôt
     * que de refaire l'agrégation : le numérateur d'absence est donc
     * exactement celui affiché à l'écran de discipline.
     *
     * @return array{unite: string, garcons: array, filles: array, total: array}
     */
    public function tauxFrequentation(Classe $classe, Trimestre $trimestre): array
    {
        $lignes = $this->grille($classe, $trimestre);
        $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->keyBy('id');
        $prevu = $this->joursOuHeuresPrevus($classe, $trimestre);

        return [
            'unite' => $classe->school->estSecondaire() ? 'heures' : 'jours',
            'garcons' => $this->tauxSousEnsemble($lignes->filter(fn (array $l) => $eleves->get($l['eleve_id'])?->sexe === 'M'), $prevu),
            'filles' => $this->tauxSousEnsemble($lignes->filter(fn (array $l) => $eleves->get($l['eleve_id'])?->sexe === 'F'), $prevu),
            'total' => $this->tauxSousEnsemble($lignes, $prevu),
        ];
    }

    /**
     * Même taux, ventilé par catégorie de nationalité/minorité — rubrique
     * « Taux de fréquentation des minorités » du canevas. Mêmes champs que
     * `EleveService::rapportMinorites()`/`effectifsDesagregesParClasse()`
     * pour identifier chaque catégorie (nationalite, refugie, deplace_interne,
     * bororo, baka).
     *
     * @return array<string, array{garcons: array, filles: array, total: array}>
     */
    public function tauxFrequentationMinorites(Classe $classe, Trimestre $trimestre): array
    {
        $lignes = $this->grille($classe, $trimestre)->keyBy('eleve_id');
        $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get();
        $prevu = $this->joursOuHeuresPrevus($classe, $trimestre);

        $categories = [
            'camerounais' => fn (Eleve $e) => str_contains(mb_strtolower((string) $e->nationalite), 'camerounais'),
            'deplaces_internes' => fn (Eleve $e) => $e->deplace_interne === 'Oui',
            'refugies' => fn (Eleve $e) => $e->refugie === 'Oui',
            'bororo' => fn (Eleve $e) => $e->bororo === 'Oui',
            'baka' => fn (Eleve $e) => $e->baka === 'Oui',
        ];

        $lignesDe = fn (Collection $sousEnsemble) => $sousEnsemble
            ->map(fn (Eleve $e) => $lignes->get($e->id) ?? ['eleve_id' => $e->id, 'justifiees' => 0.0, 'non_justifiees' => 0.0]);

        $resultat = [];
        foreach ($categories as $cle => $filtre) {
            $sousEnsemble = $eleves->filter($filtre);

            $resultat[$cle] = [
                'garcons' => $this->tauxSousEnsemble($lignesDe($sousEnsemble->where('sexe', 'M')), $prevu),
                'filles' => $this->tauxSousEnsemble($lignesDe($sousEnsemble->where('sexe', 'F')), $prevu),
                'total' => $this->tauxSousEnsemble($lignesDe($sousEnsemble), $prevu),
            ];
        }

        return $resultat;
    }

    /**
     * Nombre de jours (primaire/maternelle) ou d'heures (secondaire) prévus
     * sur le trimestre pour la classe — même filtre de séances que
     * `joursAbsence()`/`cumulAbsences()` (`statut = 'effectuee'`), pour que le
     * dénominateur compte exactement ce que compte le numérateur d'absence.
     */
    private function joursOuHeuresPrevus(Classe $classe, Trimestre $trimestre): float
    {
        $seances = Seance::where('classe_id', $classe->id)
            ->where('trimestre_id', $trimestre->id)
            ->where('statut', 'effectuee')
            ->get();

        if (! $classe->school->estSecondaire()) {
            return $seances->pluck('date_seance')->map(fn ($d) => $d->toDateString())->unique()->count();
        }

        return round($seances->sum(fn (Seance $s) => $s->dureeHeures()), 2);
    }

    /**
     * Effectif, absences cumulées et taux de fréquentation d'un sous-ensemble
     * de lignes `grille()` (déjà filtrées par sexe et/ou catégorie).
     *
     * @param  Collection<int, array{justifiees: float, non_justifiees: float}>  $lignes
     */
    private function tauxSousEnsemble(Collection $lignes, float $prevu): array
    {
        $effectif = $lignes->count();
        $absences = (float) $lignes->sum(fn (array $l) => $l['justifiees'] + $l['non_justifiees']);
        $presencesMax = $effectif * $prevu;
        $presents = max($presencesMax - $absences, 0.0);

        return [
            'effectif' => $effectif,
            'prevu' => $prevu,
            'absences' => round($absences, 1),
            'taux' => $presencesMax > 0 ? round($presents / $presencesMax * 100, 1) : 0.0,
        ];
    }
}
