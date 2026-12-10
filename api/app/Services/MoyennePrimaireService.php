<?php

namespace App\Services;

use App\Models\AbsenceTrimestre;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\Eleve;
use App\Models\Note;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use Illuminate\Support\Collection;

/**
 * Moteur de notation du primaire et de la maternelle, porté du projet archange
 * (`fr/admin/term_reports.php`, `fr/admin/calculate_marks.php`).
 *
 * Il diffère fondamentalement de celui du secondaire ({@see MoyenneService}) :
 *
 * - l'unité évaluée est la COMPÉTENCE, pas la matière : « Langue et
 *   communication » est ce que l'on note, la lecture et l'écriture ne sont que
 *   le contenu qu'elle recouvre ; le barème et les volets, eux, sont réglés
 *   sur son attribution à la classe ({@see ClasseCompetence}) ;
 * - chaque compétence est évaluée sur trois volets (oral, écrit, savoir-être),
 *   plus un volet pratique pour celles qui s'y prêtent ;
 * - le total d'une séquence est la SOMME des volets de cette séquence
 *   (`$tof1 = $m1_o + $m2_o + $m3_o [+ $m4_o]`) ;
 * - la note de la compétence pour le trimestre est la moyenne des totaux de
 *   séquence (`$tterm = ($tof1 + $tof2 + $tof3) / 3`) ;
 * - la compétence n'est pas notée sur 20 avec un coefficient mais sur un barème
 *   propre, réglé classe par classe (`classe_competences.notation`,
 *   `disciplines.cot` chez archange), et la
 *   moyenne générale ramène le total obtenu sur 20 :
 *   `$av = ($total * 20) / $sum` où `$sum = Σ barèmes`.
 *
 * Écart assumé avec archange : là où le legacy initialise toutes les notes à 0
 * en base et fait donc entrer chaque compétence au dénominateur dès le départ
 * (moyennes ininterprétables tant que la saisie n'est pas terminée), une
 * compétence sans aucune note saisie est ici exclue du numérateur ET du barème
 * total — même règle d'exemption que le secondaire.
 */
class MoyennePrimaireService extends BaseService
{
    public function __construct(private readonly MoyenneService $moyenneService) {}

    /**
     * Résultats déjà calculés, le temps d'un document.
     *
     * Une liasse de classe demande la même note de compétence un grand nombre
     * de fois : une fois pour le classement général, une fois pour le
     * classement de chaque séquence, une fois pour la ligne du bulletin, une
     * fois pour le taux de remplissage. Chacune de ces demandes relisait les
     * notes en base. Sur une classe de cinquante-quatre élèves et onze
     * compétences, cela faisait près de dix mille requêtes pour un seul PDF —
     * supportable sur une base locale, ruineux dès qu'un aller-retour réseau
     * s'y ajoute.
     *
     * Les notes ne bougent pas pendant qu'on imprime : on les garde.
     *
     * @var array<string, array{note: ?float, bareme: int, totaux_sequences: array<int, ?float>, volets: array<string, array<int, ?float>>}>
     */
    private array $memoNotes = [];

    /** @var array<string, int> */
    private array $memoSequencesEvaluees = [];

    /**
     * Toutes les notes d'une classe, lues d'un coup et rangées par élève et
     * par compétence.
     *
     * Même motif qu'au secondaire ({@see MoyenneService::precharger()}) et
     * que dans le legacy `_smapp`, qui tirait les notes d'une classe par un
     * seul `SELECT ... WHERE class_key = ?`. Sans lui, la synthèse d'une
     * classe de quarante-cinq élèves sur onze compétences posait près de mille
     * fois la même question, une par couple élève-compétence : supportable en
     * local, assez lent en production pour que la passerelle abandonne et
     * rende un 408 dès que la classe dépassait la trentaine d'élèves.
     *
     * @var array<string, Collection<int, Note>>
     */
    private array $registreNotes = [];

    /** Élèves couverts par le registre : hors de cette liste, on interroge la base. @var array<int, true> */
    private array $registreEleves = [];

    /** @var array<int, Collection<int, ClasseCompetence>> */
    private array $memoAffectations = [];

    /** Séquences couvertes, pour ne pas servir un registre bâti sur un autre trimestre. */
    private string $registreSequences = '';

    /**
     * Charge en une requête les notes de toute une classe pour un trimestre.
     *
     * Facultatif : sans lui, chaque calcul interroge la base comme avant. Les
     * appelants qui parcourent une classe entière — bulletins, synthèse,
     * classements — ont tout intérêt à le faire.
     */
    public function precharger(Classe $classe, Trimestre $trimestre): void
    {
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');
        $eleveIds = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->pluck('id');

        $this->registreNotes = [];
        $this->registreEleves = [];
        $this->registreSequences = $sequenceIds->sort()->implode(',');

        if ($eleveIds->isEmpty()) {
            return;
        }

        $notes = Note::whereIn('eleve_id', $eleveIds)
            ->whereIn('sequence_id', $sequenceIds)
            ->whereNotNull('valeur')
            ->get();

        foreach ($notes as $note) {
            if ($note->classe_competence_id !== null) {
                $this->registreNotes[$note->eleve_id.':'.$note->classe_competence_id][] = $note;
            }
        }

        foreach ($eleveIds as $eleveId) {
            $this->registreEleves[$eleveId] = true;
        }
    }

    /**
     * Compétences de la classe de l'élève, lues une fois par classe.
     *
     * Chaque élève demandait les siennes, soit une requête de classe, une de
     * compétences attribuées et une de libellés par élève — pour une liste
     * identique d'un bout à l'autre de la classe.
     *
     * @return Collection<int, ClasseCompetence>
     */
    private function affectationsDeLaClasse(Eleve $eleve): Collection
    {
        $classeId = $eleve->classe_id;

        if ($classeId === null) {
            return collect();
        }

        return $this->memoAffectations[$classeId] ??= ClasseCompetence::where('classe_id', $classeId)
            ->where('statut', 'actif')->with('competence')->get();
    }

    /** Le registre couvre-t-il cet élève pour ces séquences ? */
    private function registreCouvre(Eleve $eleve, Collection $sequenceIds): bool
    {
        return isset($this->registreEleves[$eleve->id])
            && $this->registreSequences === $sequenceIds->sort()->implode(',');
    }

    /**
     * Oublie les résultats mémorisés.
     *
     * À appeler à l'entrée d'un document : la mémoire ne vaut que pour la
     * durée d'un rendu, et un processus qui vit longtemps (file d'attente,
     * serveur applicatif persistant) ne doit pas servir les notes de la
     * veille.
     */
    public function oublierCalculs(): void
    {
        $this->memoNotes = [];
        $this->memoSequencesEvaluees = [];
        $this->registreNotes = [];
        $this->registreEleves = [];
        $this->registreSequences = '';
        $this->memoAffectations = [];
    }

    /**
     * Note d'une compétence pour le trimestre : moyenne des totaux de séquence,
     * chaque total étant la somme des volets évalués.
     *
     * @return array{note: ?float, bareme: int, totaux_sequences: array<int, ?float>, volets: array<string, array<int, ?float>>}
     */
    public function noteCompetenceEleve(Eleve $eleve, ClasseCompetence $classeCompetence, Trimestre $trimestre): array
    {
        // Le mode de séquence vide entre dans la clé : il change le diviseur
        // de la moyenne ({@see MoyenneService::ignoreSequencesVides()}), donc
        // le résultat. Sans lui, une école qui bascule le réglage et recalcule
        // dans la même requête se verrait resservir l'ancien calcul.
        $mode = MoyenneService::ignoreSequencesVides($eleve->school_id) ? 'ignore' : 'zero';
        $cle = $eleve->id.':'.$classeCompetence->id.':'.$trimestre->id.':'.$mode;

        return $this->memoNotes[$cle] ??= $this->calculerNoteCompetence($eleve, $classeCompetence, $trimestre);
    }

    /**
     * Le calcul lui-même, sans la mémoire — {@see noteCompetenceEleve()}.
     *
     * @return array{note: ?float, bareme: int, totaux_sequences: array<int, ?float>, volets: array<string, array<int, ?float>>}
     */
    private function calculerNoteCompetence(Eleve $eleve, ClasseCompetence $classeCompetence, Trimestre $trimestre): array
    {
        $composantes = $classeCompetence->voletsNotes();
        $sequences = $trimestre->sequencesRetenues();

        $notes = $this->registreCouvre($eleve, $sequences->pluck('id'))
            ? collect($this->registreNotes[$eleve->id.':'.$classeCompetence->id] ?? [])
            : Note::where('eleve_id', $eleve->id)
                ->where('classe_competence_id', $classeCompetence->id)
                ->whereIn('sequence_id', $sequences->pluck('id'))
                ->whereNotNull('valeur')
                ->get();

        $volets = [];
        foreach ($composantes as $composante) {
            foreach ($sequences as $sequence) {
                $volets[$composante][$sequence->id] = $notes
                    ->firstWhere(fn (Note $n) => $n->composante === $composante && $n->sequence_id === $sequence->id)
                    ?->valeur;
                $volets[$composante][$sequence->id] = $volets[$composante][$sequence->id] !== null
                    ? (float) $volets[$composante][$sequence->id]
                    : null;
            }
        }

        // Aucune note du tout : compétence exclue (pas de 0 imposé, cf. en-tête).
        if ($notes->isEmpty()) {
            return [
                'note' => null,
                'bareme' => $classeCompetence->bareme(),
                'totaux_sequences' => $sequences->mapWithKeys(fn ($s) => [$s->id => null])->all(),
                'volets' => $volets,
            ];
        }

        $totauxSequences = [];
        foreach ($sequences as $sequence) {
            $total = 0.0;
            foreach ($composantes as $composante) {
                $total += $volets[$composante][$sequence->id] ?? 0.0;
            }
            $totauxSequences[$sequence->id] = round($total, 2);
        }

        // Seuls les totaux des séquences réellement notées entrent dans la
        // moyenne : une séquence vide ne traîne pas un 0 dans le numérateur.
        $sequencesNotees = $notes->pluck('sequence_id')->unique();
        $totauxNotes = array_values(array_intersect_key($totauxSequences, $sequencesNotees->flip()->all()));

        // Diviser par le nombre de séquences où l'élève a réellement été
        // évalué sur cette compétence, pas par le nombre fixe de séquences
        // du trimestre : sinon un élève qui n'a de notes que sur une
        // séquence (ex. arrivé en cours d'année) voit son total divisé par 2
        // ou 3 alors qu'une seule séquence compte (cf. retour client).
        //
        // Sauf si l'établissement a réglé `empty_cancel` sur « zéro » : la
        // séquence vide compte alors pour 0 dès lors que l'élève a été
        // évalué sur cette séquence par ailleurs — même règle qu'au
        // secondaire, portée par {@see MoyenneService}.
        $note = MoyenneService::ignoreSequencesVides($eleve->school_id)
            ? round(array_sum($totauxNotes) / max($sequencesNotees->count(), 1), 2)
            : MoyenneService::moyenneSurSequencesEvaluees($totauxNotes, $this->sequencesEvaluees($eleve, $sequences));

        return [
            'note' => $note,
            'bareme' => $classeCompetence->bareme(),
            'totaux_sequences' => $totauxSequences,
            'volets' => $volets,
        ];
    }

    /**
     * Nombre de séquences du trimestre où l'élève a été évalué, toutes
     * compétences confondues — le diviseur du mode « zéro »
     * ({@see MoyenneService::moyenneSurSequencesEvaluees()}).
     *
     * @param  Collection<int, Sequence>  $sequences
     */
    private function sequencesEvaluees(Eleve $eleve, Collection $sequences): int
    {
        $cle = $eleve->id.':'.$sequences->pluck('id')->sort()->implode(',');

        return $this->memoSequencesEvaluees[$cle] ??= $this->compterSequencesEvaluees($eleve, $sequences);
    }

    /** @param  Collection<int, Sequence>  $sequences */
    private function compterSequencesEvaluees(Eleve $eleve, Collection $sequences): int
    {
        return Note::where('eleve_id', $eleve->id)
            ->whereIn('sequence_id', $sequences->pluck('id'))
            ->whereNotNull('valeur')
            ->distinct('sequence_id')
            ->count('sequence_id');
    }

    /**
     * Moyenne générale du trimestre, ramenée sur 20 :
     * `(Σ notes compétences × 20) / Σ barèmes`.
     *
     * @return array{moyenne: ?float, total_obtenu: float, total_bareme: int}
     */
    public function moyenneGeneraleEleve(Eleve $eleve, Trimestre $trimestre): array
    {
        $affectations = $this->affectationsDeLaClasse($eleve);

        $totalObtenu = 0.0;
        $totalBareme = 0;

        foreach ($affectations as $classeCompetence) {
            $resultat = $this->noteCompetenceEleve($eleve, $classeCompetence, $trimestre);

            if ($resultat['note'] === null) {
                continue;
            }

            $totalObtenu += $resultat['note'];
            $totalBareme += $resultat['bareme'];
        }

        return [
            'moyenne' => $totalBareme > 0 ? round($totalObtenu * 20 / $totalBareme, 2) : null,
            'total_obtenu' => round($totalObtenu, 2),
            'total_bareme' => $totalBareme,
        ];
    }

    /**
     * Moyenne d'une seule séquence, ramenée sur 20 comme
     * {@see moyenneGeneraleEleve()} mais à partir du seul total de séquence
     * de chaque compétence (`totaux_sequences[$sequence->id]`) plutôt que de
     * la moyenne des trois séquences du trimestre. Sert à la « liste
     * personnalisée de classe » quand l'utilisateur veut la moyenne d'une
     * séquence précise plutôt que du trimestre entier.
     */
    public function moyenneSequenceEleve(Eleve $eleve, Sequence $sequence): ?float
    {
        $affectations = $this->affectationsDeLaClasse($eleve);

        $totalObtenu = 0.0;
        $totalBareme = 0;

        foreach ($affectations as $classeCompetence) {
            $resultat = $this->noteCompetenceEleve($eleve, $classeCompetence, $sequence->trimestre);
            $total = $resultat['totaux_sequences'][$sequence->id] ?? null;

            if ($total === null) {
                continue;
            }

            $totalObtenu += $total;
            $totalBareme += $resultat['bareme'];
        }

        return $totalBareme > 0 ? round($totalObtenu * 20 / $totalBareme, 2) : null;
    }

    /**
     * Classement de la classe sur une seule séquence, à partir de
     * {@see moyenneSequenceEleve()} — équivalent du `classementSequence` du
     * secondaire : sert au rang de séquence intermédiaire montré au parent
     * (`ParentEspaceController::notes()`), là où le rang du trimestre reste
     * celui du bulletin officiel.
     *
     * @return Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>
     */
    public function classementSequence(Classe $classe, Sequence $sequence): Collection
    {
        $rows = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->map(fn (Eleve $eleve) => [
            'eleve_id' => $eleve->id,
            'moyenne' => $this->moyenneSequenceEleve($eleve, $sequence),
        ]);

        return $this->moyenneService->classer($rows);
    }

    /**
     * Classement de la classe pour CHAQUE séquence du trimestre, en une seule
     * passe sur les notes — indexé par identifiant de séquence.
     *
     * {@see classementSequence()} répond déjà à la question, mais une séquence
     * à la fois : l'appeler en boucle relisait les notes de toute la classe
     * autant de fois qu'il y a de séquences, pour un document qu'on édite par
     * liasses de cinquante élèves. `noteCompetenceEleve()` rapporte de toute
     * façon le total de chaque séquence d'un seul coup ; on les accumule.
     *
     * La moyenne de séquence est celle qu'imprime le bulletin
     * ({@see BulletinPrimaireService}) : total de la séquence
     * ramené sur 20 par le barème du trimestre. Rang et moyenne lus sur la même
     * ligne du récapitulatif doivent sortir du même calcul.
     *
     * @return array<int, Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>>
     */
    public function classementsSequences(Classe $classe, Trimestre $trimestre): array
    {
        $sequences = $trimestre->sequencesRetenues();
        $affectations = $classe->classeCompetences()->where('statut', 'actif')->with('competence')->get();

        $lignes = [];

        foreach ($classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get() as $eleve) {
            $totaux = $sequences->mapWithKeys(fn (Sequence $sequence) => [$sequence->id => 0.0])->all();
            $bareme = 0;

            foreach ($affectations as $classeCompetence) {
                $resultat = $this->noteCompetenceEleve($eleve, $classeCompetence, $trimestre);

                // Compétence sans la moindre note : hors barème, comme dans
                // {@see moyenneGeneraleEleve()}.
                if ($resultat['note'] === null) {
                    continue;
                }

                $bareme += $resultat['bareme'];

                foreach ($sequences as $sequence) {
                    $totaux[$sequence->id] += $resultat['totaux_sequences'][$sequence->id] ?? 0.0;
                }
            }

            foreach ($sequences as $sequence) {
                $lignes[$sequence->id][] = [
                    'eleve_id' => $eleve->id,
                    'moyenne' => $bareme > 0 ? round($totaux[$sequence->id] * 20 / $bareme, 2) : null,
                ];
            }
        }

        return collect($lignes)
            ->map(fn (array $rows) => $this->moyenneService->classer(collect($rows)))
            ->all();
    }

    /**
     * Classement de la classe pour une compétence donnée, équivalent du
     * `classementMatiere` du secondaire (sert au rang affiché par compétence).
     *
     * @return Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>
     */
    public function classementCompetence(ClasseCompetence $classeCompetence, Trimestre $trimestre): Collection
    {
        $eleves = $classeCompetence->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get();

        $rows = $eleves->map(fn (Eleve $eleve) => [
            'eleve_id' => $eleve->id,
            'moyenne' => $this->noteCompetenceEleve($eleve, $classeCompetence, $trimestre)['note'],
        ]);

        return $this->moyenneService->classer($rows);
    }

    /**
     * Notes de compétence de TOUTE l'école sur le trimestre, calculées en
     * lot — l'équivalent primaire de
     * {@see MoyenneService::moyennesMatieresEcole()}, avec ses trois requêtes
     * pour l'établissement entier.
     *
     * Mêmes règles que le bulletin : total de séquence = somme des volets
     * saisis, note de compétence = moyenne des totaux des séquences notées
     * (ou de toutes les séquences évaluées si le réglage `empty_cancel` vaut
     * « zéro »). La moyenne portée par chaque ligne est RAMENÉE SUR 20 par le
     * barème de l'attribution : c'est la seule façon de comparer deux classes
     * qui notent la même compétence sur 50 et sur 40, et elle ne change pas
     * l'ordre à l'intérieur d'une classe, où le barème est commun.
     *
     * @return array{0: Collection<int, Eleve>, 1: Collection<int, array{eleve_id:int, classe_id:int, classe_competence_id:int, competence_id:int, bareme:int, note:float, moyenne:float}>}
     *                                                                                                                                                                                      les élèves classables de l'école, et une ligne par compétence notée
     */
    private function notesCompetencesEcole(School $school, Trimestre $trimestre): array
    {
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');
        $classeIds = Classe::where('school_id', $school->id)->pluck('id');

        $affectations = ClasseCompetence::whereIn('classe_id', $classeIds)->where('statut', 'actif')
            ->get()
            ->groupBy('classe_id');

        $notes = Note::whereIn('classe_competence_id', $affectations->collapse()->pluck('id'))
            ->whereIn('sequence_id', $sequenceIds)
            ->whereNotNull('valeur')
            ->get(['eleve_id', 'classe_competence_id', 'sequence_id', 'composante', 'valeur'])
            ->groupBy('eleve_id');

        $ignoreVides = MoyenneService::ignoreSequencesVides($school->id);

        $eleves = Eleve::whereIn('classe_id', $classeIds)->where('statut', 'actif')->inscritAnneeActive()
            ->get(['id', 'classe_id']);

        $lignes = collect();

        foreach ($eleves as $eleve) {
            $notesEleve = $notes->get($eleve->id) ?? collect();
            $sequencesEvaluees = $notesEleve->pluck('sequence_id')->unique()->count();
            $parCompetence = $notesEleve->groupBy('classe_competence_id');

            foreach ($affectations->get($eleve->classe_id) ?? collect() as $classeCompetence) {
                $notesCompetence = $parCompetence->get($classeCompetence->id) ?? collect();

                // Compétence sans la moindre note : exclue du numérateur ET
                // du barème, comme dans noteCompetenceEleve().
                if ($notesCompetence->isEmpty()) {
                    continue;
                }

                $totaux = $this->totauxSequences($notesCompetence, $classeCompetence->voletsNotes());

                $note = (float) ($ignoreVides
                    ? round(array_sum($totaux) / max(count($totaux), 1), 2)
                    : MoyenneService::moyenneSurSequencesEvaluees($totaux, $sequencesEvaluees));

                $bareme = $classeCompetence->bareme();

                $lignes->push([
                    'eleve_id' => (int) $eleve->id,
                    'classe_id' => (int) $eleve->classe_id,
                    'classe_competence_id' => (int) $classeCompetence->id,
                    'competence_id' => (int) $classeCompetence->competence_id,
                    'bareme' => $bareme,
                    'note' => $note,
                    'moyenne' => $bareme > 0 ? round($note * 20 / $bareme, 2) : 0.0,
                ]);
            }
        }

        return [$eleves, $lignes];
    }

    /**
     * Classement de TOUTE l'école sur le trimestre, tous niveaux confondus —
     * le « rang dans l'école » de la synthèse trimestrielle, équivalent du
     * {@see MoyenneService::classementEcole()} du secondaire.
     *
     * @return Collection<int, array{eleve_id: int, moyenne: ?float, rang: ?int}>
     */
    public function classementEcole(School $school, Trimestre $trimestre): Collection
    {
        [$eleves, $lignes] = $this->notesCompetencesEcole($school, $trimestre);
        $parEleve = $lignes->groupBy('eleve_id');

        $rows = $eleves->map(function (Eleve $eleve) use ($parEleve) {
            $competences = $parEleve->get($eleve->id) ?? collect();
            $totalBareme = (int) $competences->sum('bareme');

            return [
                'eleve_id' => (int) $eleve->id,
                'moyenne' => $totalBareme > 0
                    ? round($competences->sum('note') * 20 / $totalBareme, 2)
                    : null,
            ];
        });

        return $this->moyenneService->classer($rows);
    }

    /**
     * Rang de chaque élève COMPÉTENCE PAR COMPÉTENCE : dans sa classe, et
     * dans l'école — parmi tous les élèves de l'établissement évalués sur la
     * même compétence du référentiel, quelle que soit leur classe.
     * L'équivalent primaire de {@see MoyenneService::rangsParUnite()}.
     *
     * @return array<int, array<int, array{classe: ?int, ecole: ?int}>> indexé par classe_competence_id, puis par eleve_id
     */
    public function rangsParUnite(Classe $classe, Trimestre $trimestre): array
    {
        if (! $classe->school) {
            return [];
        }

        [, $lignes] = $this->notesCompetencesEcole($classe->school, $trimestre);

        return $this->moyenneService->rangsParUniteDepuisLignes(
            $lignes,
            (int) $classe->id,
            'competence_id',
            'classe_competence_id',
        );
    }

    /**
     * Total de chaque séquence NOTÉE d'une compétence : la somme de ses
     * volets saisis (un volet manquant compte 0 dans sa séquence, une
     * séquence entièrement vide n'apparaît pas).
     *
     * @param  Collection<int, Note>  $notes  notes d'un élève pour une seule compétence
     * @param  list<string>  $volets
     * @return list<float>
     */
    private function totauxSequences(Collection $notes, array $volets): array
    {
        return $notes->groupBy('sequence_id')
            ->map(fn (Collection $sequence) => round(
                $sequence->whereIn('composante', $volets)->sum(fn (Note $note) => (float) $note->valeur),
                2,
            ))
            ->values()->all();
    }

    /**
     * Moyenne annuelle : moyenne des moyennes trimestrielles renseignées
     * (`$av4 = (av1 + av2 + av3) / 3` chez archange, mais sans compter les
     * trimestres encore vides comme des zéros).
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

        return $this->moyenneService->classer($rows);
    }

    /**
     * Appréciation par compétence, calculée sur le pourcentage du barème
     * atteint — logique d'archange (`$perc = ($tterm / $no) * 100`), dont les
     * conditions se chevauchaient dans le legacy et sont ici remises à plat.
     *
     * Les sigles sont ceux du système camerounais, déjà portés par le
     * bulletin du secondaire (`BulletinGenerator::legendeSigles()`) :
     * CNA = Competency Not Acquired, CBA = Competency Being Acquired,
     * CA = Competency Acquired, EXPERT au-delà. Le primaire s'en écartait
     * avec des abréviations françaises maison (NA, ECA, A, A+) que l'école
     * a signalées : deux jeux de sigles rendent incomparables deux bulletins
     * de la même maison. Ils ne se traduisent pas — c'est le code qui relie
     * la cellule à la légende du bas de page.
     */
    public function appreciationCompetence(?float $note, int $bareme): string
    {
        if ($note === null || $bareme <= 0) {
            return '—';
        }

        $pourcentage = $note / $bareme * 100;

        return match (true) {
            $pourcentage >= 80 => 'EXPERT',
            $pourcentage >= 60 => 'CA',
            $pourcentage >= 50 => 'CBA',
            default => 'CNA',
        };
    }

    /**
     * Classement de la classe pour le trimestre, rangs ex-aequo en classement
     * sportif (règle partagée avec le secondaire).
     *
     * @return Collection<int, array{eleve: Eleve, moyenne: ?float, rang: ?int}>
     */
    public function classementGeneral(Classe $classe, Trimestre $trimestre): Collection
    {
        $rows = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->map(fn (Eleve $eleve) => [
            'eleve' => $eleve,
            'moyenne' => $this->moyenneGeneraleEleve($eleve, $trimestre)['moyenne'],
        ]);

        return $this->moyenneService->classer($rows);
    }

    /**
     * Décision de fin d'année : passage en classe supérieure si la moyenne
     * annuelle atteint le seuil configuré, redoublement sinon
     * (`decision.php` : `av4 > minav` → promu, sinon statut 'R').
     *
     * @return Collection<int, array{eleve: Eleve, moyenne_annuelle: ?float, decision: string}>
     */
    public function decisionsAnnuelles(Classe $classe, int $anneeScolaireId): Collection
    {
        $seuil = (float) Setting::get($classe->school_id, 'passage_moyenne_min', 10);

        return $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->get()->map(function (Eleve $eleve) use ($anneeScolaireId, $seuil) {
            $moyenne = $this->moyenneAnnuelleEleve($eleve, $anneeScolaireId);

            return [
                'eleve' => $eleve,
                'moyenne_annuelle' => $moyenne,
                'decision' => match (true) {
                    $moyenne === null => 'en_attente',
                    $moyenne >= $seuil => 'admis',
                    default => 'redouble',
                },
            ];
        });
    }

    /**
     * Taux de remplissage des notes d'une compétence : rapport entre les notes
     * réellement saisies et celles attendues (volets × séquences × élèves).
     */
    public function tauxRemplissage(ClasseCompetence $classeCompetence, Trimestre $trimestre): float
    {
        $nbEleves = $classeCompetence->classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->count();
        $sequences = $trimestre->sequencesRetenues();
        $nbComposantes = count($classeCompetence->voletsNotes());

        $attendu = $nbEleves * $sequences->count() * $nbComposantes;

        if ($attendu === 0) {
            return 0.0;
        }

        // Scopé aux élèves actuellement actifs, comme $nbEleves : sinon un
        // élève parti après avoir eu ses notes saisies gonfle le numérateur
        // sans plus compter au dénominateur, et le taux dépasse 100 %.
        $saisi = Note::where('classe_competence_id', $classeCompetence->id)
            ->whereIn('sequence_id', $sequences->pluck('id'))
            ->whereNotNull('valeur')
            ->whereHas('eleve', fn ($q) => $q->where('statut', 'actif'))
            ->count();

        return round($saisi / $attendu * 100, 1);
    }

    /**
     * Palmarès du primaire/maternelle, même règle que le secondaire
     * ({@see MoyenneService::palmares()}) : moyenne générale au-dessus du
     * seuil `honour_roll` ET absences non justifiées sous
     * `honour_attendance_max` — absent jusqu'ici pour ces écoles, qui
     * n'avaient donc jamais de palmarès du tout (demande client).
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
}
