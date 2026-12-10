<?php

namespace App\Services;

use App\Models\AbsenceTrimestre;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\Note;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use Illuminate\Support\Collection;

/**
 * Réplique l'algorithme de _smapp (calcul_process.php) sur un schéma normalisé :
 * moyenne matière = moyenne simple des notes de séquence saisies ; moyenne
 * générale = Σ(moyenne matière × coefficient) / Σ(coefficient) ; rangs en
 * classement sportif (ex-aequo => même rang, rang suivant décalé du nombre
 * d'ex-aequo). Rien n'est mis en cache d'une requête à l'autre : tout est
 * recalculé à la demande, pour éviter la double source de vérité observée
 * dans _smapp (job batch + requête RANK() en direct, parfois incohérents).
 *
 * Ce que le service garde, en revanche, c'est ce qu'il vient de calculer
 * pendant la requête en cours ({@see oublierCalculs()}). Une liasse de
 * bulletins demande la moyenne d'une même matière quatre ou cinq fois — pour
 * le classement général, pour le classement de la matière, pour la ligne du
 * bulletin — et la relisait en base à chaque fois. Ce n'est pas une seconde
 * source de vérité : c'est la même, à qui l'on évite de répondre deux fois à
 * la même question dans le même souffle.
 */
class MoyenneService extends BaseService
{
    /** @var array<string, ?float> */
    private array $memoMoyennes = [];

    /** @var array<string, int> */
    private array $memoSequencesEvaluees = [];

    /** @var array<int, Collection<int, ClasseMatiere>> */
    private array $memoAffectations = [];

    /**
     * Toutes les notes d'une classe, lues d'un coup et rangées en mémoire.
     *
     * `[eleve_id][classe_matiere_id] => list<float>` pour les moyennes, et
     * `[eleve_id] => nombre de séquences évaluées` pour le diviseur du mode
     * « zéro ». Le motif vient du legacy `_smapp`, qui chargeait les notes
     * d'une classe par un seul `SELECT ... WHERE class_key = ?` : c'est ce
     * qui le rendait rapide là où le portage interroge la base élève par
     * élève et matière par matière. Un aller-retour vers la base coûte le
     * même prix qu'on rapporte une note ou mille — c'est le trajet qui pèse.
     *
     * @var array<int, array<int, list<float>>>
     */
    private array $registreNotes = [];

    /** @var array<int, int> */
    private array $registreSequencesEvaluees = [];

    /** Élèves couverts par le registre : hors de cette liste, on interroge la base. @var array<int, true> */
    private array $registreEleves = [];

    /** Séquences couvertes, pour ne pas servir un registre bâti sur un autre trimestre. */
    private string $registreSequences = '';

    /**
     * Charge en une requête les notes de toute une classe pour un trimestre.
     *
     * Facultatif : sans lui, chaque calcul interroge la base comme avant. Les
     * appelants qui éditent un document entier — une liasse de bulletins —
     * ont tout intérêt à le faire ; un calcul isolé n'en a pas besoin.
     *
     * Les notes ne sont pas restreintes aux matières actives de la classe :
     * le diviseur du mode « zéro » compte les séquences évaluées TOUTES
     * matières confondues, y compris une affectation devenue inactive depuis.
     */
    public function precharger(Classe $classe, Trimestre $trimestre): void
    {
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');
        $eleveIds = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->pluck('id');

        $this->registreNotes = [];
        $this->registreSequencesEvaluees = [];
        $this->registreEleves = [];
        $this->registreSequences = $sequenceIds->sort()->implode(',');

        if ($eleveIds->isEmpty()) {
            return;
        }

        $sequencesVues = [];

        Note::whereIn('eleve_id', $eleveIds)
            ->whereIn('sequence_id', $sequenceIds)
            ->whereNotNull('valeur')
            ->select(['eleve_id', 'classe_matiere_id', 'sequence_id', 'valeur'])
            ->each(function (Note $note) use (&$sequencesVues) {
                if ($note->classe_matiere_id !== null) {
                    $this->registreNotes[$note->eleve_id][$note->classe_matiere_id][] = (float) $note->valeur;
                }

                $sequencesVues[$note->eleve_id][$note->sequence_id] = true;
            });

        foreach ($eleveIds as $eleveId) {
            $this->registreEleves[$eleveId] = true;
            $this->registreSequencesEvaluees[$eleveId] = count($sequencesVues[$eleveId] ?? []);
        }
    }

    /** Le registre couvre-t-il cet élève pour ces séquences ? */
    private function registreCouvre(Eleve $eleve, Collection $sequenceIds): bool
    {
        return isset($this->registreEleves[$eleve->id])
            && $this->registreSequences === $sequenceIds->sort()->implode(',');
    }

    /**
     * Oublie ce qui a été calculé.
     *
     * À appeler à l'entrée d'un document : la mémoire ne vaut que pour la
     * durée d'un rendu, et un processus qui vit longtemps — file d'attente,
     * serveur applicatif persistant — ne doit pas servir les notes de la
     * veille.
     */
    public function oublierCalculs(): void
    {
        $this->memoMoyennes = [];
        $this->memoSequencesEvaluees = [];
        $this->memoAffectations = [];
        $this->registreNotes = [];
        $this->registreSequencesEvaluees = [];
        $this->registreEleves = [];
        $this->registreSequences = '';
    }

    public function moyenneMatiereEleve(Eleve $eleve, ClasseMatiere $classeMatiere, Trimestre $trimestre): ?float
    {
        // Le mode de séquence vide entre dans la clé : il change le diviseur,
        // donc le résultat. Sans lui, une école qui bascule le réglage et
        // recalcule dans la même requête se verrait resservir l'ancien calcul.
        $mode = self::ignoreSequencesVides($eleve->school_id) ? 'ignore' : 'zero';
        $cle = $eleve->id.':'.$classeMatiere->id.':'.$trimestre->id.':'.$mode;

        if (array_key_exists($cle, $this->memoMoyennes)) {
            return $this->memoMoyennes[$cle];
        }

        return $this->memoMoyennes[$cle] = $this->calculerMoyenneMatiere($eleve, $classeMatiere, $trimestre);
    }

    /** Le calcul lui-même, sans la mémoire — {@see moyenneMatiereEleve()}. */
    private function calculerMoyenneMatiere(Eleve $eleve, ClasseMatiere $classeMatiere, Trimestre $trimestre): ?float
    {
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');

        $notes = $this->registreCouvre($eleve, $sequenceIds)
            ? collect($this->registreNotes[$eleve->id][$classeMatiere->id] ?? [])
            : Note::where('eleve_id', $eleve->id)
                ->where('classe_matiere_id', $classeMatiere->id)
                ->whereIn('sequence_id', $sequenceIds)
                ->whereNotNull('valeur')
                ->pluck('valeur');

        if ($notes->isEmpty()) {
            return null; // aucune note saisie : matière exclue pour cet élève (pas de 0 imposé)
        }

        if (self::ignoreSequencesVides($eleve->school_id)) {
            return round((float) $notes->avg(), 2);
        }

        return self::moyenneSurSequencesEvaluees(
            $notes->map(fn ($v) => (float) $v)->all(),
            $this->sequencesEvaluees($eleve, $sequenceIds),
        );
    }

    /**
     * Nombre de séquences où l'élève a été évalué, toutes matières
     * confondues. Ne dépend que de lui et du trimestre : une matière de plus
     * ne change pas la réponse, inutile de la redemander à chacune.
     *
     * @param  Collection<int, int>  $sequenceIds
     */
    private function sequencesEvaluees(Eleve $eleve, $sequenceIds): int
    {
        if ($this->registreCouvre($eleve, $sequenceIds)) {
            return $this->registreSequencesEvaluees[$eleve->id] ?? 0;
        }

        $cle = $eleve->id.':'.$sequenceIds->sort()->implode(',');

        return $this->memoSequencesEvaluees[$cle] ??= Note::where('eleve_id', $eleve->id)
            ->whereIn('sequence_id', $sequenceIds)
            ->whereNotNull('valeur')
            ->distinct('sequence_id')
            ->count('sequence_id');
    }

    /**
     * Le réglage `empty_cancel` de l'établissement : « cancel » (défaut) ne
     * compte que les séquences réellement notées, « zero » fait compter pour
     * 0 une séquence laissée vide.
     */
    public static function ignoreSequencesVides(int $schoolId): bool
    {
        return Setting::get($schoolId, 'empty_cancel', 'cancel') === 'cancel';
    }

    /**
     * Mode « zéro » : une séquence sans note compte pour 0, mais seulement si
     * l'élève a bien été évalué sur cette séquence (une note dans au moins
     * une matière, d'où `$sequencesEvaluees`) — sinon un élève arrivé en
     * cours d'année, qui n'a jamais eu cours sur les séquences précédentes,
     * se verrait imposer des zéros sur des séquences où il n'était pas encore
     * inscrit, au lieu d'être simplement noté sur ce qu'il a réellement passé.
     *
     * Partagé avec {@see MoyennePrimaireService::noteCompetenceEleve()} et
     * avec les classements calculés en lot, pour que le réglage donne le même
     * chiffre quel que soit le chemin qui y mène.
     *
     * @param  list<float>  $valeurs  notes de la matière, ou totaux de séquence de la compétence
     */
    public static function moyenneSurSequencesEvaluees(array $valeurs, int $sequencesEvaluees): ?float
    {
        if ($valeurs === []) {
            return null;
        }

        return round(array_sum($valeurs) / max($sequencesEvaluees, count($valeurs), 1), 2);
    }

    /**
     * Matières de la classe de l'élève, lues une fois par classe.
     *
     * Chaque élève demandait les siennes, soit une requête de classe et une
     * de matières par élève, pour une liste identique d'un bout à l'autre de
     * la classe.
     *
     * @return Collection<int, ClasseMatiere>
     */
    private function affectationsDeLaClasse(Eleve $eleve): Collection
    {
        $classeId = $eleve->classe_id;

        if ($classeId === null) {
            return collect();
        }

        return $this->memoAffectations[$classeId] ??= ClasseMatiere::where('classe_id', $classeId)
            ->where('statut', 'actif')->get();
    }

    /**
     * @return array{moyenne: ?float, total_points: float, total_coef: float}
     */
    public function moyenneGeneraleEleve(Eleve $eleve, Trimestre $trimestre): array
    {
        $affectations = $this->affectationsDeLaClasse($eleve);

        $totalPoints = 0.0;
        $totalCoef = 0.0;

        foreach ($affectations as $classeMatiere) {
            $moyenne = $this->moyenneMatiereEleve($eleve, $classeMatiere, $trimestre);

            if ($moyenne === null) {
                continue; // exemption par élève, comme les "classes spéciales" de _smapp
            }

            $totalPoints += $moyenne * (float) $classeMatiere->coefficient;
            $totalCoef += (float) $classeMatiere->coefficient;
        }

        return [
            'moyenne' => $totalCoef > 0 ? round($totalPoints / $totalCoef, 2) : null,
            'total_points' => round($totalPoints, 2),
            'total_coef' => $totalCoef,
        ];
    }

    /**
     * Moyenne d'une seule séquence (pas tout le trimestre) : même pondération
     * par coefficient que {@see moyenneGeneraleEleve()}, mais la note de
     * chaque matière est celle de CETTE séquence, pas la moyenne des séquences
     * du trimestre. Sert à la « liste personnalisée de classe » quand
     * l'utilisateur veut la moyenne d'une séquence précise plutôt que du
     * trimestre entier.
     */
    public function moyenneSequenceEleve(Eleve $eleve, Sequence $sequence): ?float
    {
        $affectations = $this->affectationsDeLaClasse($eleve);

        $totalPoints = 0.0;
        $totalCoef = 0.0;

        foreach ($affectations as $classeMatiere) {
            $note = Note::where('eleve_id', $eleve->id)
                ->where('classe_matiere_id', $classeMatiere->id)
                ->where('sequence_id', $sequence->id)
                ->whereNotNull('valeur')
                ->value('valeur');

            if ($note === null) {
                continue;
            }

            $totalPoints += (float) $note * (float) $classeMatiere->coefficient;
            $totalCoef += (float) $classeMatiere->coefficient;
        }

        return $totalCoef > 0 ? round($totalPoints / $totalCoef, 2) : null;
    }

    /**
     * Classement de la classe sur une seule séquence, à partir de
     * {@see moyenneSequenceEleve()} — même classement sportif que
     * {@see classementGeneral()}, mais borné à la séquence : sert au rang de
     * séquence intermédiaire montré au parent (`ParentEspaceController::notes()`),
     * là où le rang du trimestre reste celui du bulletin officiel.
     *
     * @return Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>
     */
    public function classementSequence(Classe $classe, Sequence $sequence): Collection
    {
        $rows = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->map(fn (Eleve $eleve) => [
            'eleve_id' => $eleve->id,
            'moyenne' => $this->moyenneSequenceEleve($eleve, $sequence),
        ]);

        return $this->attribuerRangs($rows);
    }

    /**
     * Classement général de la classe pour le trimestre, trié par moyenne
     * décroissante avec rangs ex-aequo (classement sportif).
     *
     * @return Collection<int, array{eleve: Eleve, moyenne: ?float, rang: ?int}>
     */
    public function classementGeneral(Classe $classe, Trimestre $trimestre): Collection
    {
        $rows = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->map(function (Eleve $eleve) use ($trimestre) {
            return ['eleve' => $eleve, 'moyenne' => $this->moyenneGeneraleEleve($eleve, $trimestre)['moyenne']];
        });

        return $this->attribuerRangs($rows);
    }

    /**
     * Moyennes de matière de TOUTE l'école sur le trimestre, calculées en
     * lot : trois requêtes pour l'établissement entier, là où un appel par
     * élève et par matière rendrait les documents de conseil de classe
     * injouables sur un gros effectif.
     *
     * Le calcul lui-même reste celui du bulletin — même règle de séquence
     * vide ({@see moyenneSurSequencesEvaluees()}), même exemption d'une
     * matière sans la moindre note — et des tests le vérifient élève par
     * élève face à {@see moyenneMatiereEleve()}.
     *
     * @return array{0: Collection<int, Eleve>, 1: Collection<int, array{eleve_id:int, classe_id:int, classe_matiere_id:int, matiere_id:int, coefficient:float, moyenne:float}>}
     *                                                                                                                                                                           les élèves classables de l'école, et une ligne par matière notée
     */
    private function moyennesMatieresEcole(School $school, Trimestre $trimestre): array
    {
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');
        $classeIds = Classe::where('school_id', $school->id)->pluck('id');

        $affectations = ClasseMatiere::whereIn('classe_id', $classeIds)->where('statut', 'actif')
            ->get(['id', 'classe_id', 'matiere_id', 'coefficient'])
            ->groupBy('classe_id');

        // Les notes se repèrent par leur affectation, pas par l'élève : la
        // liste des `classe_matiere_id` tient en quelques dizaines d'entrées
        // quand celle des élèves en compte des milliers.
        $notes = Note::whereIn('classe_matiere_id', $affectations->collapse()->pluck('id'))
            ->whereIn('sequence_id', $sequenceIds)
            ->whereNotNull('valeur')
            ->get(['eleve_id', 'classe_matiere_id', 'sequence_id', 'valeur'])
            ->groupBy('eleve_id');

        $ignoreVides = self::ignoreSequencesVides($school->id);

        $eleves = Eleve::whereIn('classe_id', $classeIds)->where('statut', 'actif')->inscritAnneeActive()
            ->get(['id', 'classe_id']);

        $lignes = collect();

        foreach ($eleves as $eleve) {
            $notesEleve = $notes->get($eleve->id) ?? collect();
            $sequencesEvaluees = $notesEleve->pluck('sequence_id')->unique()->count();
            $parMatiere = $notesEleve->groupBy('classe_matiere_id');

            foreach ($affectations->get($eleve->classe_id) ?? collect() as $classeMatiere) {
                $valeurs = ($parMatiere->get($classeMatiere->id) ?? collect())
                    ->map(fn (Note $note) => (float) $note->valeur)->all();

                // Matière sans la moindre note : exemptée, comme dans
                // moyenneGeneraleEleve() — ni moyenne, ni rang, ni coefficient.
                if ($valeurs === []) {
                    continue;
                }

                $lignes->push([
                    'eleve_id' => (int) $eleve->id,
                    'classe_id' => (int) $eleve->classe_id,
                    'classe_matiere_id' => (int) $classeMatiere->id,
                    'matiere_id' => (int) $classeMatiere->matiere_id,
                    'coefficient' => (float) $classeMatiere->coefficient,
                    'moyenne' => $ignoreVides
                        ? round(array_sum($valeurs) / count($valeurs), 2)
                        : (float) self::moyenneSurSequencesEvaluees($valeurs, $sequencesEvaluees),
                ]);
            }
        }

        return [$eleves, $lignes];
    }

    /**
     * Classement de TOUTE l'école sur le trimestre, tous niveaux confondus —
     * le « rang dans l'école » de la synthèse trimestrielle, à côté du rang
     * de classe.
     *
     * @return Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>
     */
    public function classementEcole(School $school, Trimestre $trimestre): Collection
    {
        [$eleves, $lignes] = $this->moyennesMatieresEcole($school, $trimestre);
        $parEleve = $lignes->groupBy('eleve_id');

        $rows = $eleves->map(function (Eleve $eleve) use ($parEleve) {
            $matieres = $parEleve->get($eleve->id) ?? collect();
            $totalCoef = (float) $matieres->sum('coefficient');

            return [
                'eleve_id' => (int) $eleve->id,
                'moyenne' => $totalCoef > 0
                    ? round($matieres->sum(fn (array $ligne) => $ligne['moyenne'] * $ligne['coefficient']) / $totalCoef, 2)
                    : null,
            ];
        });

        return $this->attribuerRangs($rows);
    }

    /**
     * Rang de chaque élève MATIÈRE PAR MATIÈRE : dans sa classe, et dans
     * l'école — c'est-à-dire parmi tous les élèves de l'établissement qui
     * suivent la même matière du référentiel, quelle que soit leur classe.
     * Les deux 6e comparent ainsi leurs maths entre elles ; une matière
     * enseignée dans une seule classe voit son rang d'école se confondre
     * avec son rang de classe, ce qui est la vérité du classement.
     *
     * Le rang de classe est celui du bulletin ({@see classementMatiere()}) :
     * même périmètre d'élèves, même moyenne, même classement sportif — seul
     * le chemin de calcul diffère, en lot.
     *
     * @return array<int, array<int, array{classe: ?int, ecole: ?int}>> indexé par classe_matiere_id, puis par eleve_id
     */
    public function rangsParUnite(Classe $classe, Trimestre $trimestre): array
    {
        if (! $classe->school) {
            return [];
        }

        [, $lignes] = $this->moyennesMatieresEcole($classe->school, $trimestre);

        return $this->rangsParUniteDepuisLignes($lignes, (int) $classe->id, 'matiere_id', 'classe_matiere_id');
    }

    /**
     * Ossature commune aux deux cycles : pour chaque unité de la classe
     * visée, le classement de ses élèves, puis celui de tous les élèves de
     * l'école qui suivent la même unité du référentiel.
     *
     * @param  Collection<int, array<string, mixed>>  $lignes  une ligne par (élève, unité notée), avec une clé `moyenne`
     * @param  string  $cleReferentiel  `matiere_id` ou `competence_id` : ce qui identifie l'unité d'une classe à l'autre
     * @param  string  $cleAffectation  `classe_matiere_id` ou `classe_competence_id` : ce qui l'identifie dans CETTE classe
     * @return array<int, array<int, array{classe: ?int, ecole: ?int}>>
     */
    public function rangsParUniteDepuisLignes(Collection $lignes, int $classeId, string $cleReferentiel, string $cleAffectation): array
    {
        $parReferentiel = $lignes->groupBy($cleReferentiel);
        $rangs = [];

        foreach ($lignes->where('classe_id', $classeId)->groupBy($cleAffectation) as $affectationId => $lignesClasse) {
            $referentiel = $lignesClasse->first()[$cleReferentiel];

            $rangsEcole = $this->classer($parReferentiel->get($referentiel) ?? collect())->keyBy('eleve_id');
            $rangsClasse = $this->classer($lignesClasse)->keyBy('eleve_id');

            foreach ($lignesClasse as $ligne) {
                $rangs[(int) $affectationId][$ligne['eleve_id']] = [
                    'classe' => $rangsClasse[$ligne['eleve_id']]['rang'] ?? null,
                    'ecole' => $rangsEcole[$ligne['eleve_id']]['rang'] ?? null,
                ];
            }
        }

        return $rangs;
    }

    /**
     * Moyenne annuelle : moyenne des moyennes trimestrielles renseignées —
     * même calcul que {@see MoyennePrimaireService::moyenneAnnuelleEleve()},
     * sans compter les trimestres encore vides comme des zéros.
     */
    public function moyenneAnnuelleEleve(Eleve $eleve, int $anneeScolaireId): ?float
    {
        $trimestres = Trimestre::where('annee_scolaire_id', $anneeScolaireId)->orderBy('ordre')->get();

        $moyennes = $trimestres
            ->map(fn (Trimestre $t) => $this->moyenneGeneraleEleve($eleve, $t)['moyenne'])
            ->filter(fn ($m) => $m !== null);

        return $moyennes->isEmpty() ? null : round($moyennes->avg(), 2);
    }

    /**
     * Classement général de la classe sur l'année, à partir des moyennes
     * annuelles — sert au conseil de classe de fin d'année.
     *
     * @return Collection<int, array{eleve: Eleve, moyenne: ?float, rang: ?int}>
     */
    public function classementAnnuel(Classe $classe, int $anneeScolaireId): Collection
    {
        $rows = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->map(fn (Eleve $eleve) => [
            'eleve' => $eleve,
            'moyenne' => $this->moyenneAnnuelleEleve($eleve, $anneeScolaireId),
        ]);

        return $this->attribuerRangs($rows);
    }

    /**
     * Classement de la classe pour une matière donnée (sert au rang/min/max
     * affichés sur le bulletin, équivalent de RankOfNote/MinNote/MaxNote).
     *
     * @return Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>
     */
    public function classementMatiere(ClasseMatiere $classeMatiere, Trimestre $trimestre): Collection
    {
        $eleves = $classeMatiere->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get();

        $rows = $eleves->map(fn (Eleve $eleve) => [
            'eleve_id' => $eleve->id,
            'moyenne' => $this->moyenneMatiereEleve($eleve, $classeMatiere, $trimestre),
        ]);

        return $this->attribuerRangs($rows);
    }

    public function tauxRemplissage(ClasseMatiere $classeMatiere, Trimestre $trimestre): float
    {
        $nbEleves = $classeMatiere->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->count();
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');
        $nbSequences = $sequenceIds->count();

        if ($nbEleves === 0 || $nbSequences === 0) {
            return 0.0;
        }

        $attendu = $nbEleves * $nbSequences;
        // Scopé aux élèves actuellement actifs, comme $nbEleves : sinon un
        // élève parti après avoir eu ses notes saisies gonfle le numérateur
        // sans plus compter au dénominateur, et le taux dépasse 100 %.
        $saisi = Note::where('classe_matiere_id', $classeMatiere->id)
            ->whereIn('sequence_id', $sequenceIds)
            ->whereNotNull('valeur')
            ->whereHas('eleve', fn ($q) => $q->where('statut', 'actif'))
            ->count();

        return round($saisi / $attendu * 100, 1);
    }

    /**
     * @return Collection<int, array{classe_matiere_id:int, matiere:string, enseignant: ?string, taux: float}>
     */
    public function remplissageClasse(Classe $classe, Trimestre $trimestre): Collection
    {
        return $classe->classeMatieres()->where('statut', 'actif')->with(['matiere', 'enseignant'])->get()
            ->map(fn (ClasseMatiere $cm) => [
                'classe_matiere_id' => $cm->id,
                'matiere' => $cm->matiere->nom,
                'enseignant' => $cm->enseignant?->nom_complet,
                'taux' => $this->tauxRemplissage($cm, $trimestre),
            ]);
    }

    /**
     * Élèves dont la moyenne générale du trimestre franchit le seuil
     * `honour_roll` ET dont les heures d'absence non justifiées restent
     * sous `honour_attendance_max` — double condition de _smapp
     * (honor_roll_single_fr.php), pas un simple "top N".
     *
     * @return Collection<int, array{eleve: Eleve, moyenne: float, heures_non_justifiees: float}>
     */
    public function palmares(int $schoolId, Trimestre $trimestre, ?int $classeId = null, ?int $sousSystemeId = null): Collection
    {
        $seuilMoyenne = (float) Setting::get($schoolId, 'honour_roll', 14);
        $seuilAbsences = (float) Setting::get($schoolId, 'honour_attendance_max', 20);

        $eleves = Eleve::forSchool($schoolId)->where('statut', 'actif')->inscritAnneeActive()
            ->when($classeId, fn ($q, $id) => $q->where('classe_id', $id))
            ->when($sousSystemeId, fn ($q, $id) => $q->whereHas('classe', fn ($qq) => $qq->where('sous_systeme_id', $id)))
            // L'école est lue sur chaque ligne d'un palmarès de complexe
            // (plusieurs établissements dans le même tableau).
            ->with('classe.school')
            ->get();

        return $eleves
            ->map(function (Eleve $eleve) use ($trimestre) {
                $absence = AbsenceTrimestre::where('eleve_id', $eleve->id)->where('trimestre_id', $trimestre->id)->first();

                return [
                    'eleve' => $eleve,
                    'moyenne' => $this->moyenneGeneraleEleve($eleve, $trimestre)['moyenne'],
                    'heures_non_justifiees' => $absence ? (float) $absence->heures_non_justifiees : 0.0,
                ];
            })
            ->filter(fn ($row) => $row['moyenne'] !== null
                && $row['moyenne'] >= $seuilMoyenne
                && $row['heures_non_justifiees'] < $seuilAbsences)
            ->sortByDesc('moyenne')
            ->values();
    }

    public function lettreCote(?float $moyenne): string
    {
        return match (true) {
            $moyenne === null => '—',
            $moyenne >= 18 => 'A+',
            $moyenne >= 16 => 'A',
            $moyenne >= 15 => 'B+',
            $moyenne >= 14 => 'B',
            $moyenne >= 12 => 'C+',
            $moyenne >= 10 => 'C',
            default => 'D',
        };
    }

    public function appreciation(?float $moyenne): string
    {
        return match (true) {
            $moyenne === null => '—',
            $moyenne >= 16 => 'tres_bien',
            $moyenne >= 14 => 'bien',
            $moyenne >= 12 => 'assez_bien',
            $moyenne >= 10 => 'passable',
            default => 'insuffisant',
        };
    }

    /**
     * Mention "travail" (distinction/avertissement) selon les seuils
     * configurables de l'école — dans _smapp ces réglages existaient déjà
     * (`preferences.php`) mais n'étaient en réalité câblés nulle part sur
     * le bulletin. Ici ils pilotent réellement la mention affichée.
     */
    public function mentionTravail(int $schoolId, ?float $moyenne): ?string
    {
        if ($moyenne === null) {
            return null;
        }

        $felicitations = (float) Setting::get($schoolId, 'felicitations_min', 16);
        $encouragements = (float) Setting::get($schoolId, 'encouragements_min', 14);
        $avertMin = (float) Setting::get($schoolId, 'avertissement_travail_min', 8);
        $avertMax = (float) Setting::get($schoolId, 'avertissement_travail_max', 10);
        $blameMax = (float) Setting::get($schoolId, 'blame_travail_max', 8);

        return match (true) {
            $moyenne >= $felicitations => 'felicitations',
            $moyenne >= $encouragements => 'encouragements',
            $moyenne <= $blameMax => 'blame_travail',
            $moyenne >= $avertMin && $moyenne <= $avertMax => 'avertissement_travail',
            default => null,
        };
    }

    /** Mention "conduite" selon les heures d'absence non justifiées cumulées du trimestre. */
    public function mentionConduite(int $schoolId, float $heuresNonJustifiees): ?string
    {
        $blameMin = (float) Setting::get($schoolId, 'blame_conduite_min', 20);
        $avertMin = (float) Setting::get($schoolId, 'avertissement_conduite_min', 10);
        $avertMax = (float) Setting::get($schoolId, 'avertissement_conduite_max', 20);

        return match (true) {
            $heuresNonJustifiees >= $blameMin => 'blame_conduite',
            $heuresNonJustifiees >= $avertMin && $heuresNonJustifiees < $avertMax => 'avertissement_conduite',
            default => null,
        };
    }

    /**
     * Classement sportif : ex-aequo partagent le même rang, le suivant
     * reprend à la position 1-indexée (1, 2, 2, 4, ...). $rows doit contenir
     * une clé 'moyenne' ; les valeurs null sont laissées sans rang, en fin
     * de liste.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    public function classer(Collection $rows): Collection
    {
        return $this->attribuerRangs($rows);
    }

    private function attribuerRangs(Collection $rows): Collection
    {
        $classes = $rows->partition(fn ($row) => $row['moyenne'] !== null);
        $ranked = $classes[0]->sortByDesc('moyenne')->values();
        $unranked = $classes[1]->map(fn ($row) => [...$row, 'rang' => null]);

        $result = $ranked->values()->map(function ($row, $i) use ($ranked) {
            $previous = $i > 0 ? $ranked[$i - 1] : null;
            $row['rang'] = ($previous && $previous['moyenne'] == $row['moyenne']) ? null : $i + 1;

            return $row;
        });

        // Deuxième passe : propager le rang des ex-aequo (celui du premier de la série).
        $lastRang = null;
        $result = $result->map(function ($row) use (&$lastRang) {
            $row['rang'] = $row['rang'] ?? $lastRang;
            $lastRang = $row['rang'];

            return $row;
        });

        return $result->concat($unranked);
    }
}
