<?php

namespace App\Services;

use App\Models\AnneeScolaire;
use App\Models\Appreciation;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\Note;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\Concerns\EnregistreNotesEnLot;
use App\Support\ModeImportNotes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * Synthèse trimestrielle d'une classe : un seul tableau, toute la classe en
 * lignes et toutes les matières (ou compétences) en colonnes, chacune déclinée
 * en une sous-colonne par séquence plus la note de trimestre, et un bloc
 * « Moyenne » en fin de ligne.
 *
 * C'est la vue que les conseils de classe tiennent sur papier : là où le
 * bulletin isole un élève sur une page, la synthèse met toute la classe en
 * regard. Elle sert aussi de support de correction — le classeur Excel est
 * réimportable, mais sur les SEULES notes de séquence : trimestres et moyennes
 * en sont déduits et ne se saisissent pas.
 *
 * Deux cycles, un seul gabarit :
 *
 * - au secondaire l'unité est la matière, notée une fois par séquence ;
 * - au primaire elle est la compétence, notée volet par volet (oral, écrit,
 *   savoir-être, pratique) — le total de séquence est la somme des volets.
 *   Le PDF n'affiche que ce total, sinon la page déborde ; le classeur Excel,
 *   lui, déplie les volets, faute de quoi la correction serait impossible
 *   (on ne redescend pas d'un total vers les volets qui l'ont produit).
 *
 * La maternelle évalue par appréciation et non par note : elle a la même
 * synthèse, mais ses cases portent un NIVEAU du référentiel de l'école plutôt
 * qu'un chiffre. Pour qu'une grille de classe entière reste lisible, ce niveau
 * s'y écrit en nombre — 3 pour le plus favorable, puis 2, puis 1 — avec la
 * correspondance émoji rappelée sur le document lui-même. Elle n'a ni moyenne,
 * ni rang, ni classement : ces blocs sont simplement absents de son tableau.
 */
class SyntheseTrimestrielleService extends BaseService
{
    use EnregistreNotesEnLot;

    /** Clé de la sous-colonne portant la note de trimestre d'une unité. */
    public const COLONNE_TRIMESTRE = 'trim';

    /** Clés des deux colonnes de rang, dans le bloc final comme dans chaque unité. */
    public const RANG_CLASSE = 'classe';

    public const RANG_ECOLE = 'ecole';

    /**
     * Le bloc « Rang » qui clôt le tableau : le rang de l'élève dans sa
     * classe, puis dans l'école entière, tous niveaux confondus. Deux
     * colonnes calculées — elles ne se corrigent pas, et l'import les ignore
     * comme le reste de ce qui suit les matières.
     *
     * L'abrégé est ce qu'en imprime le PDF : la grille du conseil de classe
     * descend jusqu'à 1,5 mm de police, « Classe / Class » y déborderait.
     *
     * @var list<array{cle:string, libelle:string, libelle_en:string, abrege:string, abrege_en:string}>
     */
    /**
     * Les deux sous-colonnes de rang qui ferment CHAQUE matière (ou
     * compétence) : le rang de l'élève dans sa classe pour cette matière,
     * puis dans l'école — parmi tous les élèves qui suivent la même matière
     * du référentiel. Calculées, donc jamais réimportées : elles ferment le
     * bloc, après la note de trimestre qui les produit.
     *
     * @var list<array{cle:string, libelle:string, saisissable:bool, rang:bool}>
     */
    private const COLONNES_RANG_UNITE = [
        ['cle' => 'rang_'.self::RANG_CLASSE, 'libelle' => 'Rg cl.', 'saisissable' => false, 'rang' => true],
        ['cle' => 'rang_'.self::RANG_ECOLE, 'libelle' => 'Rg éc.', 'saisissable' => false, 'rang' => true],
    ];

    private const COLONNES_RANG = [
        ['cle' => self::RANG_CLASSE, 'libelle' => 'Classe', 'libelle_en' => 'Class', 'abrege' => 'Cl.', 'abrege_en' => 'Cl.'],
        ['cle' => self::RANG_ECOLE, 'libelle' => 'École', 'libelle_en' => 'School', 'abrege' => 'Éc.', 'abrege_en' => 'Sch.'],
    ];

    public function __construct(
        private readonly MoyenneService $moyennes,
        private readonly MoyennePrimaireService $moyennesPrimaire,
        private readonly AppreciationService $appreciations,
    ) {}

    /**
     * Assemble le tableau complet.
     *
     * @param  bool  $deplierVolets  déplie les volets du primaire en sous-colonnes (classeur Excel) au lieu du seul total de séquence (PDF)
     * @return array{
     *     classe: Classe,
     *     school: School,
     *     trimestre: Trimestre,
     *     annee: ?AnneeScolaire,
     *     secondaire: bool,
     *     maternelle: bool,
     *     appreciations: list<array{id:int, numero:int, emoji: ?string, label_fr:string, label_en: ?string, couleur: ?string}>,
     *     sequences: Collection<int, Sequence>,
     *     unites: list<array{id:int, libelle:string, enseignant: ?string, bareme: float, colonnes: list<array{cle:string, libelle:string, saisissable:bool, rang:bool}>}>,
     *     colonnes_moyenne: list<array{cle:string, libelle:string, saisissable:bool, rang:bool}>,
     *     colonnes_rang: list<array{cle:string, libelle:string, libelle_en:string, abrege:string, abrege_en:string}>,
     *     eleves: list<array{numero:int, eleve_id:int, matricule: ?string, nom_complet:string, valeurs: array<int, array<string, ?float>>, moyennes: array<string, ?float>, rangs: array<string, ?int>}>
     * }
     */
    public function donnees(Classe $classe, Trimestre $trimestre, bool $deplierVolets = false): array
    {
        $maternelle = (bool) $classe->school?->estMaternelle();
        $secondaire = (bool) $classe->school?->estSecondaire();
        $sequences = $trimestre->sequencesRetenues()->values();
        abort_if($sequences->isEmpty(), 422, 'Aucune séquence configurée pour ce trimestre.');

        /*
         * Toutes les notes de la classe en une requête, plutôt qu'une par
         * élève et par unité. Sans cela, la synthèse d'une classe de
         * quarante-cinq élèves en posait près de mille, et la passerelle
         * abandonnait — le 408 constaté dès la trentaine d'élèves.
         */
        $moteur = $secondaire ? $this->moyennes : $this->moyennesPrimaire;
        $moteur->oublierCalculs();
        $moteur->precharger($classe, $trimestre);

        $affectations = $this->affectations($classe, $secondaire);
        abort_if($affectations->isEmpty(), 422, "Aucune matière n'est attribuée à cette classe.");

        // Le référentiel porte le sens des cases de la maternelle : sans lui,
        // le tableau n'est qu'une grille de 3, de 2 et de 1 que personne ne
        // sait relire.
        $niveaux = $maternelle ? $this->niveauxNumerotes($classe) : [];
        abort_if($maternelle && $niveaux === [], 422,
            "Aucun niveau d'appréciation n'est configuré pour cet établissement.");

        $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()
            ->orderBy('nom_complet')->get();

        $unites = $affectations->map(fn ($affectation) => [
            'id' => (int) $affectation->id,
            'libelle' => $secondaire ? $affectation->matiere?->nom : $affectation->competence?->label_fr,
            'enseignant' => $secondaire ? $affectation->enseignant?->nom_complet : $classe->titulaire?->nom_complet,
            // La maternelle ne note sur rien : son « barème » est le nombre de
            // niveaux du référentiel, qui est aussi le plus grand nombre
            // qu'une case accepte.
            'bareme' => match (true) {
                $secondaire => 20.0,
                $maternelle => (float) count($niveaux),
                default => (float) $affectation->bareme(),
            },
            'colonnes' => $maternelle
                ? $this->colonnesMaternelle($affectation, $sequences, $deplierVolets)
                : $this->colonnes($affectation, $sequences, $secondaire, $deplierVolets),
        ])->values()->all();

        // Ni moyenne, ni rang en maternelle : on n'appelle même pas les
        // services de classement, qui n'ont rien à classer là où aucune note
        // chiffrée n'existe.
        $service = $secondaire ? $this->moyennes : $this->moyennesPrimaire;

        $rangsClasse = $maternelle ? collect() : $service->classementGeneral($classe, $trimestre)
            ->keyBy(fn (array $ligne) => $ligne['eleve']->id);

        // Le rang d'école couvre tous les niveaux de l'établissement : il est
        // calculé en lot par le service, pas classe après classe.
        $rangsEcole = $classe->school && ! $maternelle
            ? $service->classementEcole($classe->school, $trimestre)->keyBy('eleve_id')
            : collect();

        $valeurs = match (true) {
            $secondaire => $this->valeursSecondaire($eleves, $affectations, $sequences, $trimestre),
            $maternelle => $this->valeursMaternelle($eleves, $affectations, $sequences, $niveaux, $deplierVolets),
            default => $this->valeursPrimaire($eleves, $affectations, $sequences, $trimestre),
        };

        if (! $maternelle) {
            $valeurs = $this->injecterRangsUnites($valeurs, $service->rangsParUnite($classe, $trimestre));
        }

        return [
            'classe' => $classe,
            'school' => $classe->school,
            'trimestre' => $trimestre,
            'annee' => $trimestre->anneeScolaire,
            'secondaire' => $secondaire,
            'maternelle' => $maternelle,
            'appreciations' => $niveaux,
            'sequences' => $sequences,
            'unites' => $unites,
            'colonnes_moyenne' => $maternelle ? [] : $this->colonnesPeriode($sequences),
            'colonnes_rang' => $maternelle ? [] : self::COLONNES_RANG,
            'eleves' => $eleves->values()->map(fn (Eleve $eleve, int $index) => [
                'numero' => $index + 1,
                'eleve_id' => (int) $eleve->id,
                'matricule' => $eleve->matricule,
                'nom_complet' => $eleve->nom_complet,
                'valeurs' => $valeurs[$eleve->id] ?? [],
                'moyennes' => $maternelle ? [] : $this->moyennesEleve($eleve, $sequences, $trimestre, $secondaire),
                'rangs' => $maternelle ? [] : [
                    self::RANG_CLASSE => $rangsClasse->get($eleve->id)['rang'] ?? null,
                    self::RANG_ECOLE => $rangsEcole->get($eleve->id)['rang'] ?? null,
                ],
            ])->all(),
        ];
    }

    /** @return Collection<int, ClasseMatiere|ClasseCompetence> */
    private function affectations(Classe $classe, bool $secondaire): Collection
    {
        return $secondaire
            ? $classe->classeMatieres()->where('statut', 'actif')->with(['matiere', 'enseignant'])
                ->orderBy('groupe')->orderBy('id')->get()
            : $classe->classeCompetences()->where('statut', 'actif')->with('competence')
                ->orderBy('id')->get();
    }

    /**
     * Sous-colonnes d'une unité. Seules les notes réellement saisies sont
     * marquées `saisissable` : les totaux de séquence et la note de trimestre
     * sont des calculs, ils se relisent mais ne se réimportent pas.
     *
     * @param  Collection<int, Sequence>  $sequences
     * @return list<array{cle:string, libelle:string, saisissable:bool, rang:bool}>
     */
    private function colonnes(ClasseMatiere|ClasseCompetence $affectation, Collection $sequences, bool $secondaire, bool $deplierVolets): array
    {
        if ($secondaire) {
            return [...$this->colonnesPeriode($sequences, saisissable: true), ...self::COLONNES_RANG_UNITE];
        }

        if (! $deplierVolets) {
            return [...$this->colonnesPeriode($sequences), ...self::COLONNES_RANG_UNITE];
        }

        $colonnes = [];
        foreach ($affectation->voletsNotes() as $volet) {
            foreach ($sequences as $i => $sequence) {
                $colonnes[] = [
                    'cle' => self::cleVolet($volet, $i + 1),
                    'libelle' => NotePrimaireService::colonne($volet, $i + 1),
                    'saisissable' => true,
                    'rang' => false,
                ];
            }
        }

        // Les totaux viennent après les volets : la personne qui corrige
        // saisit de gauche à droite et lit le résultat de sa correction au
        // bout de la ligne, pas au milieu. Les rangs ferment le bloc.
        return [...$colonnes, ...$this->colonnesPeriode($sequences), ...self::COLONNES_RANG_UNITE];
    }

    /**
     * Référentiel d'appréciations de l'école, numéroté pour la synthèse.
     *
     * Le référentiel est rangé du plus favorable au moins favorable
     * (`ordre` croissant) ; le NUMÉRO suit le sens inverse — le dernier
     * niveau vaut 1, le premier vaut autant qu'il y a de niveaux. Un 3 se lit
     * donc comme une bonne note et un 1 comme une difficulté, ce que l'ordre
     * brut du référentiel (1 = le meilleur) dirait exactement à l'envers sur
     * un tableau qu'on parcourt du regard.
     *
     * @return list<array{id:int, numero:int, emoji: ?string, label_fr:string, label_en: ?string, couleur: ?string}>
     */
    private function niveauxNumerotes(Classe $classe): array
    {
        if ($classe->school_id === null) {
            return [];
        }

        $referentiel = $this->appreciations->referentiel((int) $classe->school_id)->values();
        $total = $referentiel->count();

        return $referentiel->map(fn (Appreciation $a, int $index) => [
            'id' => (int) $a->id,
            'numero' => $total - $index,
            'emoji' => $a->emoji,
            'label_fr' => $a->label_fr,
            'label_en' => $a->label_en,
            'couleur' => $a->couleur,
        ])->all();
    }

    /**
     * Sous-colonnes d'une compétence de maternelle.
     *
     * Le classeur déplie volet × séquence, comme au primaire : c'est le
     * document de correction, il doit montrer chaque case saisie. Le PDF, lui,
     * n'affiche qu'une colonne par volet — celle du niveau retenu, c'est-à-dire
     * de la DERNIÈRE séquence renseignée, exactement ce que le bulletin
     * communique à la famille ({@see BulletinPrimaireService}). Déplier les
     * séquences y multiplierait les colonnes par trois pour répéter trois fois
     * la même trajectoire.
     *
     * @param  Collection<int, Sequence>  $sequences
     * @return list<array{cle:string, libelle:string, saisissable:bool, rang:bool}>
     */
    private function colonnesMaternelle(ClasseCompetence $affectation, Collection $sequences, bool $deplierVolets): array
    {
        $colonnes = [];

        foreach ($affectation->volets() as $volet) {
            if (! $deplierVolets) {
                $colonnes[] = [
                    'cle' => self::cleVoletRetenu($volet),
                    'libelle' => NotePrimaireService::LIBELLES_COMPOSANTES[$volet] ?? ucfirst($volet),
                    'saisissable' => false,
                    'rang' => false,
                ];

                continue;
            }

            foreach ($sequences as $i => $sequence) {
                $colonnes[] = [
                    'cle' => self::cleVolet($volet, $i + 1),
                    'libelle' => NotePrimaireService::colonne($volet, $i + 1),
                    'saisissable' => true,
                    'rang' => false,
                ];
            }
        }

        return $colonnes;
    }

    /** Clé de la colonne « niveau retenu » d'un volet, hors séquence (PDF de la maternelle). */
    public static function cleVoletRetenu(string $volet): string
    {
        return 'niveau_'.Str::slug($volet, '_');
    }

    /**
     * Cases de la maternelle : le NUMÉRO du niveau atteint, jamais une note.
     *
     * @param  Collection<int, Eleve>  $eleves
     * @param  Collection<int, ClasseCompetence>  $affectations
     * @param  Collection<int, Sequence>  $sequences
     * @param  list<array{id:int, numero:int}>  $niveaux
     * @return array<int, array<int, array<string, ?float>>>
     */
    private function valeursMaternelle(Collection $eleves, Collection $affectations, Collection $sequences, array $niveaux, bool $deplierVolets): array
    {
        $numeros = collect($niveaux)->pluck('numero', 'id');

        $notes = Note::whereIn('eleve_id', $eleves->pluck('id'))
            ->whereIn('classe_competence_id', $affectations->pluck('id'))
            ->whereIn('sequence_id', $sequences->pluck('id'))
            ->whereNotNull('appreciation_id')
            ->get();

        // Rang de chaque séquence : c'est lui qui désigne la dernière
        // renseignée, celle que le PDF retient.
        $rangSequence = $sequences->values()->pluck('id')->flip();

        $valeurs = [];
        foreach ($eleves as $eleve) {
            foreach ($affectations as $affectation) {
                $cellules = [];
                $parUnite = $notes->where('eleve_id', $eleve->id)->where('classe_competence_id', $affectation->id);

                foreach ($affectation->volets() as $volet) {
                    $parVolet = $parUnite->where('composante', $volet);

                    if ($deplierVolets) {
                        foreach ($sequences as $i => $sequence) {
                            $note = $parVolet->firstWhere('sequence_id', $sequence->id);
                            $cellules[self::cleVolet($volet, $i + 1)] = $note
                                ? (float) $numeros->get($note->appreciation_id)
                                : null;
                        }

                        continue;
                    }

                    $retenue = $parVolet
                        ->sortByDesc(fn (Note $note) => $rangSequence[$note->sequence_id] ?? -1)
                        ->first();

                    $cellules[self::cleVoletRetenu($volet)] = $retenue
                        ? (float) $numeros->get($retenue->appreciation_id)
                        : null;
                }

                $valeurs[$eleve->id][(int) $affectation->id] = $cellules;
            }
        }

        return $valeurs;
    }

    /**
     * Bloc « une colonne par séquence, puis le trimestre » — l'ossature du
     * document, reprise telle quelle par la colonne Moyenne.
     *
     * @param  Collection<int, Sequence>  $sequences
     * @return list<array{cle:string, libelle:string, saisissable:bool, rang:bool}>
     */
    private function colonnesPeriode(Collection $sequences, bool $saisissable = false): array
    {
        $colonnes = $sequences->values()->map(fn (Sequence $sequence, int $i) => [
            'cle' => self::cleSequence($i + 1),
            'libelle' => 'S'.($i + 1),
            'saisissable' => $saisissable,
            'rang' => false,
        ])->all();

        return [...$colonnes, ['cle' => self::COLONNE_TRIMESTRE, 'libelle' => 'Trim.', 'saisissable' => false, 'rang' => false]];
    }

    public static function cleSequence(int $ordre): string
    {
        return 's'.$ordre;
    }

    public static function cleVolet(string $volet, int $ordre): string
    {
        return Str::slug(NotePrimaireService::colonne($volet, $ordre), '_');
    }

    /**
     * @param  Collection<int, Eleve>  $eleves
     * @param  Collection<int, ClasseMatiere>  $affectations
     * @param  Collection<int, Sequence>  $sequences
     * @return array<int, array<int, array<string, ?float>>>
     */
    private function valeursSecondaire(Collection $eleves, Collection $affectations, Collection $sequences, Trimestre $trimestre): array
    {
        // Une seule requête pour toute la grille : la note de séquence est une
        // lecture brute, inutile d'interroger la base matière par matière.
        $notes = Note::whereIn('eleve_id', $eleves->pluck('id'))
            ->whereIn('classe_matiere_id', $affectations->pluck('id'))
            ->whereIn('sequence_id', $sequences->pluck('id'))
            ->whereNotNull('valeur')
            ->get()
            ->keyBy(fn (Note $note) => "{$note->eleve_id}:{$note->classe_matiere_id}:{$note->sequence_id}");

        $valeurs = [];
        foreach ($eleves as $eleve) {
            foreach ($affectations as $affectation) {
                $cellules = [];
                foreach ($sequences as $i => $sequence) {
                    $note = $notes->get("{$eleve->id}:{$affectation->id}:{$sequence->id}")?->valeur;
                    $cellules[self::cleSequence($i + 1)] = $note !== null ? (float) $note : null;
                }
                // La moyenne de matière passe par le service : elle dépend du
                // réglage `empty_cancel` (séquence vide ignorée ou comptée 0),
                // qu'une moyenne recalculée ici trahirait face au bulletin.
                $cellules[self::COLONNE_TRIMESTRE] = $this->moyennes->moyenneMatiereEleve($eleve, $affectation, $trimestre);
                $valeurs[$eleve->id][(int) $affectation->id] = $cellules;
            }
        }

        return $valeurs;
    }

    /**
     * @param  Collection<int, Eleve>  $eleves
     * @param  Collection<int, ClasseCompetence>  $affectations
     * @param  Collection<int, Sequence>  $sequences
     * @return array<int, array<int, array<string, ?float>>>
     */
    private function valeursPrimaire(Collection $eleves, Collection $affectations, Collection $sequences, Trimestre $trimestre): array
    {
        $valeurs = [];
        foreach ($eleves as $eleve) {
            foreach ($affectations as $affectation) {
                $resultat = $this->moyennesPrimaire->noteCompetenceEleve($eleve, $affectation, $trimestre);
                $cellules = [];

                foreach ($affectation->voletsNotes() as $volet) {
                    foreach ($sequences as $i => $sequence) {
                        $cellules[self::cleVolet($volet, $i + 1)] = $resultat['volets'][$volet][$sequence->id] ?? null;
                    }
                }

                foreach ($sequences as $i => $sequence) {
                    $cellules[self::cleSequence($i + 1)] = $resultat['totaux_sequences'][$sequence->id] ?? null;
                }

                $cellules[self::COLONNE_TRIMESTRE] = $resultat['note'];
                $valeurs[$eleve->id][(int) $affectation->id] = $cellules;
            }
        }

        return $valeurs;
    }

    /**
     * Pose, sur chaque matière (ou compétence) de chaque élève, son rang dans
     * la classe et son rang dans l'école — les deux colonnes qui ferment le
     * bloc de l'unité.
     *
     * Une case reste vide quand l'élève n'a aucune note dans cette matière :
     * il en est exempté, donc absent du classement, et un rang y serait un
     * chiffre inventé.
     *
     * @param  array<int, array<int, array<string, ?float>>>  $valeurs
     * @param  array<int, array<int, array{classe: ?int, ecole: ?int}>>  $rangs
     * @return array<int, array<int, array<string, ?float>>>
     */
    private function injecterRangsUnites(array $valeurs, array $rangs): array
    {
        foreach ($valeurs as $eleveId => $parAffectation) {
            foreach ($parAffectation as $affectationId => $cellules) {
                $valeurs[$eleveId][$affectationId]['rang_'.self::RANG_CLASSE] = $rangs[$affectationId][$eleveId]['classe'] ?? null;
                $valeurs[$eleveId][$affectationId]['rang_'.self::RANG_ECOLE] = $rangs[$affectationId][$eleveId]['ecole'] ?? null;
            }
        }

        return $valeurs;
    }

    /**
     * @param  Collection<int, Sequence>  $sequences
     * @return array<string, ?float>
     */
    private function moyennesEleve(Eleve $eleve, Collection $sequences, Trimestre $trimestre, bool $secondaire): array
    {
        $service = $secondaire ? $this->moyennes : $this->moyennesPrimaire;

        $moyennes = [];
        foreach ($sequences as $i => $sequence) {
            $moyennes[self::cleSequence($i + 1)] = $service->moyenneSequenceEleve($eleve, $sequence);
        }
        $moyennes[self::COLONNE_TRIMESTRE] = $service->moyenneGeneraleEleve($eleve, $trimestre)['moyenne'];

        return $moyennes;
    }

    // ------------------------------------------------------- Import de correction

    /**
     * Relit un classeur produit par l'export et réécrit les notes de séquence
     * qu'il porte. Les colonnes calculées (totaux, trimestre, moyennes) sont
     * ignorées : on ne remonte pas d'une moyenne vers les notes qui la font.
     *
     * @return array{imported: int, failed: int, errors: list<string>, confirmation_requise: bool, conflits: array}
     */
    public function importer(Classe $classe, Trimestre $trimestre, User $user, UploadedFile $fichier, ModeImportNotes $mode): array
    {
        $donnees = $this->donnees($classe, $trimestre, deplierVolets: true);
        $secondaire = $donnees['secondaire'];
        $maternelle = $donnees['maternelle'];
        $sequences = $donnees['sequences'];

        try {
            $classeur = IOFactory::load($fichier->getRealPath());
        } catch (Throwable) {
            $this->erreurFichier('Le fichier Excel est illisible. Téléchargez la synthèse puis réessayez.');
        }

        try {
            // Valeurs brutes : une formule laissée dans le fichier ne devient
            // jamais une note à notre insu.
            $lignes = $classeur->getSheet(0)->toArray(null, false, false, false);
        } finally {
            $classeur->disconnectWorksheets();
        }

        [$groupes, $colonnes, $lignes, $premiereLigne] = $this->isolerEntetes($lignes);

        $affectations = $this->affectations($classe, $secondaire)->keyBy('id');
        $cellules = $this->reperageColonnes($groupes, $colonnes, $donnees, $affectations);
        abort_if($cellules === [], 422, 'Aucune colonne de note à corriger n\'a été reconnue dans ce fichier.');

        $eleves = $classe->eleves()->whereNotNull('matricule')->pluck('id', 'matricule')
            ->mapWithKeys(fn ($id, $matricule) => [NotePrimaireService::normaliser((string) $matricule) => $id]);

        [$lots, $erreurs] = $this->lireLignes(
            $lignes, $cellules, $eleves, $affectations, $sequences, $secondaire, $premiereLigne,
            $maternelle ? $donnees['appreciations'] : [],
        );

        // Un fichier dont AUCUNE ligne n'est retenue n'est pas une erreur de
        // format : ce sont ses valeurs qui ont été refusées une à une, et
        // c'est ce rapport-là que l'utilisateur doit lire.
        if ($lots === []) {
            return ['imported' => 0, 'failed' => count($erreurs), 'errors' => $erreurs,
                'confirmation_requise' => false, 'conflits' => []];
        }

        return $this->enregistrerLots($lots, $sequences, $user, $mode, $erreurs);
    }

    /**
     * Sépare le cartouche d'en-tête du tableau lui-même.
     *
     * Le classeur s'ouvre sur l'en-tête de l'établissement et le titre du
     * document : on ne compte donc pas un nombre fixe de lignes à sauter, on
     * CHERCHE la ligne qui ouvre le tableau — celle dont les trois premières
     * cellules sont N°, Matricule et Nom complet. Un fichier exporté avant
     * l'ajout du cartouche se relit ainsi sans traitement particulier, et une
     * ligne ajoutée à la main au-dessus ne casse rien.
     *
     * @param  list<list<mixed>>  $lignes
     * @return array{0: list<mixed>, 1: list<mixed>, 2: list<list<mixed>>, 3: int}
     *                                                                             groupes, sous-colonnes, données, et le numéro (1-indexé) de la
     *                                                                             première ligne de données — pour que les erreurs désignent la
     *                                                                             ligne telle qu'Excel la numérote.
     */
    private function isolerEntetes(array $lignes): array
    {
        foreach ($lignes as $index => $ligne) {
            $entete = array_map(
                fn (int $colonne) => Str::slug((string) ($ligne[$colonne] ?? ''), '_'),
                [0, 1, 2],
            );

            if ($entete === ['n', 'matricule', 'nom_complet']) {
                return [
                    $ligne,
                    $lignes[$index + 1] ?? [],
                    array_values(array_slice($lignes, $index + 2)),
                    $index + 3,
                ];
            }
        }

        $this->erreurFichier(
            "Tableau introuvable : la ligne d'en-tête « N° | Matricule | Nom complet » a été supprimée ou renommée. "
            .'Téléchargez à nouveau la synthèse puis reportez-y vos corrections.'
        );
    }

    /**
     * Repère, pour chaque colonne du fichier, l'unité et la note qu'elle
     * porte. L'identifiant de l'affectation est lu dans l'en-tête de groupe
     * (`Mathématiques [42]`) : un intitulé renommé à la main ne suffit donc
     * pas à détourner une colonne vers une autre matière.
     *
     * @param  list<mixed>  $groupes
     * @param  list<mixed>  $colonnes
     * @param  Collection<int, ClasseMatiere|ClasseCompetence>  $affectations
     * @return list<array{index:int, affectation_id:int, cle:string}>
     */
    private function reperageColonnes(array $groupes, array $colonnes, array $donnees, Collection $affectations): array
    {
        $saisissables = [];
        foreach ($donnees['unites'] as $unite) {
            foreach ($unite['colonnes'] as $colonne) {
                if ($colonne['saisissable']) {
                    $saisissables[$unite['id']][Str::slug($colonne['libelle'], '_')] = $colonne['cle'];
                }
            }
        }

        $cellules = [];
        $uniteId = null;
        $vues = [];

        for ($i = 3; $i < max(count($groupes), count($colonnes)); $i++) {
            $groupe = trim((string) ($groupes[$i] ?? ''));

            if ($groupe !== '') {
                // Le bloc « Moyenne » clôt le tableau : tout ce qui suit est
                // calculé, plus rien n'y est corrigeable.
                if (! preg_match('/\[(\d+)\]\s*$/u', $groupe, $match)) {
                    $uniteId = null;

                    continue;
                }
                $uniteId = (int) $match[1];
                if (! $affectations->has($uniteId) || isset($vues[$uniteId])) {
                    $this->erreurFichier("Colonne inconnue, étrangère à cette classe ou en double : {$groupe}.");
                }
                $vues[$uniteId] = true;
            }

            if ($uniteId === null) {
                continue;
            }

            $cle = $saisissables[$uniteId][Str::slug((string) ($colonnes[$i] ?? ''), '_')] ?? null;
            if ($cle !== null) {
                $cellules[] = ['index' => $i, 'affectation_id' => $uniteId, 'cle' => $cle];
            }
        }

        return $cellules;
    }

    /**
     * @param  list<list<mixed>>  $lignes
     * @param  list<array{index:int, affectation_id:int, cle:string}>  $cellules
     * @param  Collection<string, int>  $eleves
     * @param  Collection<int, ClasseMatiere|ClasseCompetence>  $affectations
     * @param  Collection<int, Sequence>  $sequences
     * @param  int  $premiereLigne  numéro Excel de la première ligne de données
     * @param  list<array{id:int, numero:int, label_fr:string}>  $niveaux  référentiel numéroté ; non vide en maternelle, où la case porte un niveau et non une note
     * @return array{0: list<array{affectation: ClasseMatiere|ClasseCompetence, lignes: list<array<string, mixed>>}>, 1: list<string>}
     */
    private function lireLignes(array $lignes, array $cellules, Collection $eleves, Collection $affectations, Collection $sequences, bool $secondaire, int $premiereLigne, array $niveaux = []): array
    {
        $maternelle = $niveaux !== [];
        $parAffectation = [];
        $erreurs = [];
        $matriculesVus = [];

        foreach ($lignes as $index => $ligne) {
            $numeroLigne = $premiereLigne + $index;
            $matricule = NotePrimaireService::normaliser((string) ($ligne[1] ?? ''));
            $remplie = collect($cellules)->contains(fn (array $c) => ($ligne[$c['index']] ?? '') !== '' && $ligne[$c['index']] !== null);

            if (! $remplie) {
                continue;
            }

            if ($matricule === '') {
                $erreurs[] = "Ligne {$numeroLigne} : matricule obligatoire.";

                continue;
            }

            if (isset($matriculesVus[$matricule])) {
                $this->erreurFichier("Matricule en double dans le fichier ({$matricule}).");
            }
            $matriculesVus[$matricule] = true;

            $eleveId = $eleves->get($matricule);
            if ($eleveId === null) {
                $erreurs[] = "Ligne {$numeroLigne} ({$matricule}) : matricule inconnu dans cette classe.";

                continue;
            }

            foreach ($cellules as $cellule) {
                $brut = $ligne[$cellule['index']] ?? null;
                if ($brut === null || $brut === '') {
                    continue;
                }

                $affectation = $affectations->get($cellule['affectation_id']);
                [$sequenceId, $composante] = $this->cibleColonne($cellule['cle'], $affectation, $sequences, $secondaire, $maternelle);
                $libelle = $secondaire ? $affectation->matiere?->nom : $affectation->competence?->label_fr;

                if ($maternelle) {
                    $niveau = $this->niveauSaisi($brut, $niveaux);

                    if ($niveau === null) {
                        $erreurs[] = "Ligne {$numeroLigne} ({$matricule}) — {$libelle} : niveau inconnu « {$brut} » "
                            .'('.$this->rappelNiveaux($niveaux).').';

                        continue;
                    }

                    $parAffectation[$cellule['affectation_id']][] = [
                        'eleve_id' => $eleveId,
                        'sequence_id' => $sequenceId,
                        'composante' => $composante,
                        'valeur' => null,
                        'appreciation_id' => $niveau['id'],
                    ];

                    continue;
                }

                $plafond = $secondaire ? 20.0 : (float) ($affectation->repartitionVolets()[$composante] ?? $affectation->bareme());

                if (! is_numeric($brut) || (float) $brut < 0 || (float) $brut > $plafond) {
                    $maximum = rtrim(rtrim(number_format($plafond, 2, ',', ''), '0'), ',');
                    $erreurs[] = "Ligne {$numeroLigne} ({$matricule}) — {$libelle} : note hors barème (0 à {$maximum}).";

                    continue;
                }

                $parAffectation[$cellule['affectation_id']][] = [
                    'eleve_id' => $eleveId,
                    'sequence_id' => $sequenceId,
                    'composante' => $composante,
                    'valeur' => (float) $brut,
                    'appreciation_id' => null,
                ];
            }
        }

        $lots = [];
        foreach ($parAffectation as $affectationId => $notes) {
            $lots[] = ['affectation' => $affectations->get($affectationId), 'lignes' => $notes];
        }

        return [$lots, $erreurs];
    }

    /**
     * Séquence et volet visés par une clé de colonne : `s2` au secondaire,
     * `ecrit_s2` au primaire.
     *
     * @param  Collection<int, Sequence>  $sequences
     * @return array{0: int, 1: string}
     */
    private function cibleColonne(string $cle, ClasseMatiere|ClasseCompetence $affectation, Collection $sequences, bool $secondaire, bool $maternelle = false): array
    {
        if ($secondaire) {
            $ordre = (int) ltrim($cle, 's');

            return [(int) $sequences[$ordre - 1]->id, 'unique'];
        }

        // La maternelle n'alloue aucun point à ses volets : `voletsNotes()`,
        // qui écarte ceux à zéro, y retirerait des colonnes pourtant
        // exportées (cf. colonnesMaternelle()).
        $volets = $maternelle ? $affectation->volets() : $affectation->voletsNotes();

        foreach ($volets as $volet) {
            foreach ($sequences as $i => $sequence) {
                if (self::cleVolet($volet, $i + 1) === $cle) {
                    return [(int) $sequence->id, $volet];
                }
            }
        }

        $this->erreurFichier("Volet ou séquence non reconnu : {$cle}.");
    }

    /**
     * Niveau désigné par une case du classeur de maternelle : son numéro
     * (3, 2, 1 — ce que le document imprime), ou à défaut son libellé, qui
     * est ce que les autres exports de maternelle écrivent
     * ({@see NotePrimaireService::lignesExport()}). Accepter les deux évite
     * qu'une personne habituée à taper « Acquis » voie sa ligne refusée.
     *
     * @param  list<array{id:int, numero:int, label_fr:string}>  $niveaux
     * @return array{id:int, numero:int, label_fr:string}|null
     */
    private function niveauSaisi(mixed $brut, array $niveaux): ?array
    {
        if (is_numeric($brut)) {
            $numero = (int) $brut;

            return collect($niveaux)->firstWhere('numero', $numero);
        }

        $cherche = NotePrimaireService::normaliser((string) $brut);

        return collect($niveaux)->first(
            fn (array $niveau) => NotePrimaireService::normaliser($niveau['label_fr']) === $cherche,
        );
    }

    /** @param  list<array{numero:int, label_fr:string}>  $niveaux */
    private function rappelNiveaux(array $niveaux): string
    {
        return collect($niveaux)
            ->map(fn (array $niveau) => "{$niveau['numero']} = {$niveau['label_fr']}")
            ->implode(', ');
    }

    private function erreurFichier(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
