<?php

namespace App\Services;

use App\Models\AnneeScolaire;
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
 * La maternelle évalue par appréciation et non par note : elle n'a ni moyenne
 * ni synthèse chiffrée, et le document lui est refusé.
 */
class SyntheseTrimestrielleService extends BaseService
{
    use EnregistreNotesEnLot;

    /** Clé de la sous-colonne portant la note de trimestre d'une unité. */
    public const COLONNE_TRIMESTRE = 'trim';

    public function __construct(
        private readonly MoyenneService $moyennes,
        private readonly MoyennePrimaireService $moyennesPrimaire,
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
     *     sequences: Collection<int, Sequence>,
     *     unites: list<array{id:int, libelle:string, enseignant: ?string, bareme: float, colonnes: list<array{cle:string, libelle:string, saisissable:bool}>}>,
     *     colonnes_moyenne: list<array{cle:string, libelle:string, saisissable:bool}>,
     *     eleves: list<array{numero:int, eleve_id:int, matricule: ?string, nom_complet:string, valeurs: array<int, array<string, ?float>>, moyennes: array<string, ?float>, rang: ?int}>
     * }
     */
    public function donnees(Classe $classe, Trimestre $trimestre, bool $deplierVolets = false): array
    {
        abort_if((bool) $classe->school?->estMaternelle(), 422,
            "La maternelle évalue par appréciation : elle n'a pas de synthèse chiffrée.");

        $secondaire = (bool) $classe->school?->estSecondaire();
        $sequences = $trimestre->sequencesRetenues()->values();
        abort_if($sequences->isEmpty(), 422, 'Aucune séquence configurée pour ce trimestre.');

        $affectations = $this->affectations($classe, $secondaire);
        abort_if($affectations->isEmpty(), 422, "Aucune matière n'est attribuée à cette classe.");

        $eleves = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()
            ->orderBy('nom_complet')->get();

        $unites = $affectations->map(fn ($affectation) => [
            'id' => (int) $affectation->id,
            'libelle' => $secondaire ? $affectation->matiere?->nom : $affectation->competence?->label_fr,
            'enseignant' => $secondaire ? $affectation->enseignant?->nom_complet : $classe->titulaire?->nom_complet,
            'bareme' => $secondaire ? 20.0 : (float) $affectation->bareme(),
            'colonnes' => $this->colonnes($affectation, $sequences, $secondaire, $deplierVolets),
        ])->values()->all();

        $rangs = ($secondaire ? $this->moyennes : $this->moyennesPrimaire)
            ->classementGeneral($classe, $trimestre)
            ->keyBy(fn (array $ligne) => $ligne['eleve']->id);

        $valeurs = $secondaire
            ? $this->valeursSecondaire($eleves, $affectations, $sequences, $trimestre)
            : $this->valeursPrimaire($eleves, $affectations, $sequences, $trimestre);

        return [
            'classe' => $classe,
            'school' => $classe->school,
            'trimestre' => $trimestre,
            'annee' => $trimestre->anneeScolaire,
            'secondaire' => $secondaire,
            'sequences' => $sequences,
            'unites' => $unites,
            'colonnes_moyenne' => $this->colonnesPeriode($sequences),
            'eleves' => $eleves->values()->map(fn (Eleve $eleve, int $index) => [
                'numero' => $index + 1,
                'eleve_id' => (int) $eleve->id,
                'matricule' => $eleve->matricule,
                'nom_complet' => $eleve->nom_complet,
                'valeurs' => $valeurs[$eleve->id] ?? [],
                'moyennes' => $this->moyennesEleve($eleve, $sequences, $trimestre, $secondaire),
                'rang' => $rangs->get($eleve->id)['rang'] ?? null,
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
     * @return list<array{cle:string, libelle:string, saisissable:bool}>
     */
    private function colonnes(ClasseMatiere|ClasseCompetence $affectation, Collection $sequences, bool $secondaire, bool $deplierVolets): array
    {
        if ($secondaire) {
            return $this->colonnesPeriode($sequences, saisissable: true);
        }

        if (! $deplierVolets) {
            return $this->colonnesPeriode($sequences);
        }

        $colonnes = [];
        foreach ($affectation->voletsNotes() as $volet) {
            foreach ($sequences as $i => $sequence) {
                $colonnes[] = [
                    'cle' => self::cleVolet($volet, $i + 1),
                    'libelle' => NotePrimaireService::colonne($volet, $i + 1),
                    'saisissable' => true,
                ];
            }
        }

        // Les totaux viennent après les volets : la personne qui corrige
        // saisit de gauche à droite et lit le résultat de sa correction au
        // bout de la ligne, pas au milieu.
        return [...$colonnes, ...$this->colonnesPeriode($sequences)];
    }

    /**
     * Bloc « une colonne par séquence, puis le trimestre » — l'ossature du
     * document, reprise telle quelle par la colonne Moyenne.
     *
     * @param  Collection<int, Sequence>  $sequences
     * @return list<array{cle:string, libelle:string, saisissable:bool}>
     */
    private function colonnesPeriode(Collection $sequences, bool $saisissable = false): array
    {
        $colonnes = $sequences->values()->map(fn (Sequence $sequence, int $i) => [
            'cle' => self::cleSequence($i + 1),
            'libelle' => 'S'.($i + 1),
            'saisissable' => $saisissable,
        ])->all();

        return [...$colonnes, ['cle' => self::COLONNE_TRIMESTRE, 'libelle' => 'Trim.', 'saisissable' => false]];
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
    public function importer(Classe $classe, Trimestre $trimestre, User $user, UploadedFile $fichier, bool $confirmer): array
    {
        $donnees = $this->donnees($classe, $trimestre, deplierVolets: true);
        $secondaire = $donnees['secondaire'];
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

        $groupes = array_shift($lignes) ?? [];
        $colonnes = array_shift($lignes) ?? [];
        $this->verifierEntetes($groupes);

        $affectations = $this->affectations($classe, $secondaire)->keyBy('id');
        $cellules = $this->reperageColonnes($groupes, $colonnes, $donnees, $affectations);
        abort_if($cellules === [], 422, 'Aucune colonne de note à corriger n\'a été reconnue dans ce fichier.');

        $eleves = $classe->eleves()->whereNotNull('matricule')->pluck('id', 'matricule')
            ->mapWithKeys(fn ($id, $matricule) => [NotePrimaireService::normaliser((string) $matricule) => $id]);

        [$lots, $erreurs] = $this->lireLignes($lignes, $cellules, $eleves, $affectations, $sequences, $secondaire);

        // Un fichier dont AUCUNE ligne n'est retenue n'est pas une erreur de
        // format : ce sont ses valeurs qui ont été refusées une à une, et
        // c'est ce rapport-là que l'utilisateur doit lire.
        if ($lots === []) {
            return ['imported' => 0, 'failed' => count($erreurs), 'errors' => $erreurs,
                'confirmation_requise' => false, 'conflits' => []];
        }

        return $this->enregistrerLots($lots, $sequences, $user, $confirmer, $erreurs);
    }

    /** @param  list<mixed>  $groupes */
    private function verifierEntetes(array $groupes): void
    {
        foreach ([0 => 'n', 1 => 'matricule', 2 => 'nom_complet'] as $index => $attendu) {
            if (Str::slug((string) ($groupes[$index] ?? ''), '_') !== $attendu) {
                $this->erreurFichier('Les trois premières colonnes doivent rester N°, Matricule et Nom complet.');
            }
        }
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
     * @return array{0: list<array{affectation: ClasseMatiere|ClasseCompetence, lignes: list<array<string, mixed>>}>, 1: list<string>}
     */
    private function lireLignes(array $lignes, array $cellules, Collection $eleves, Collection $affectations, Collection $sequences, bool $secondaire): array
    {
        $parAffectation = [];
        $erreurs = [];
        $matriculesVus = [];

        foreach ($lignes as $index => $ligne) {
            $numeroLigne = $index + 3; // deux lignes d'en-tête, indices à partir de 1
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
                [$sequenceId, $composante] = $this->cibleColonne($cellule['cle'], $affectation, $sequences, $secondaire);
                $plafond = $secondaire ? 20.0 : (float) ($affectation->repartitionVolets()[$composante] ?? $affectation->bareme());

                if (! is_numeric($brut) || (float) $brut < 0 || (float) $brut > $plafond) {
                    $libelle = $secondaire ? $affectation->matiere?->nom : $affectation->competence?->label_fr;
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
    private function cibleColonne(string $cle, ClasseMatiere|ClasseCompetence $affectation, Collection $sequences, bool $secondaire): array
    {
        if ($secondaire) {
            $ordre = (int) ltrim($cle, 's');

            return [(int) $sequences[$ordre - 1]->id, 'unique'];
        }

        foreach ($affectation->voletsNotes() as $volet) {
            foreach ($sequences as $i => $sequence) {
                if (self::cleVolet($volet, $i + 1) === $cle) {
                    return [(int) $sequence->id, $volet];
                }
            }
        }

        $this->erreurFichier("Volet ou séquence non reconnu : {$cle}.");
    }

    private function erreurFichier(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
