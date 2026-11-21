<?php

namespace App\Services;

use App\Models\AnneeScolaire;
use App\Models\ChampPersonnalise;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\EmploiDuTemps;
use App\Models\ProgressionItem;
use App\Models\RegleValidationSeance;
use App\Models\Seance;
use App\Models\Trimestre;
use App\Models\User;
use App\Support\PreuvePresence;
use App\Support\Progression\ResolveurFicheProgression;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Journée de l'enseignant : ce qu'il a enseigné et qui était là.
 *
 * Uniforme sur tous les cycles : l'emploi du temps fait foi partout. « Ma
 * journée » ne propose donc que les créneaux réellement prévus ce jour-là, à
 * leur horaire réel — jamais un cours ou un horaire inventé, que ce soit en
 * maternelle, au primaire ou au secondaire.
 */
class MaJourneeService extends BaseService
{
    /** Rôles notifiés à chaque validation de leçon — cf. User::estPersonnelDirection(). */
    private const ROLES_DIRECTION = ['super_admin', 'admin_ecole', 'admin_college', 'censeur_sg'];

    public function __construct(
        private readonly EmploiDuTempsService $emploiDuTemps,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Affectations sur lesquelles l'enseignant peut travailler à la date
     * donnée (aujourd'hui par défaut) — uniquement celles prévues ce jour-là
     * dans l'emploi du temps.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function mesAffectations(User $user, int $schoolId, ?string $date = null): Collection
    {
        $personnelId = $user->personnel?->id;

        if ($personnelId === null) {
            return collect();
        }

        $classeMatieres = ClasseMatiere::forSchool($schoolId)
            ->where('statut', 'actif')
            ->where(fn ($q) => $q
                ->where('personnel_id', $personnelId)
                // Le titulaire du primaire enseigne toutes les matières de sa
                // classe sans être nommé sur chaque affectation.
                ->orWhereHas('classe', fn ($c) => $c->where('titulaire_id', $personnelId)))
            ->with(['classe', 'matiere'])
            ->get();

        $jour = Carbon::parse($date ?? now())->dayOfWeekIso;

        // Le premier créneau du jour par affectation : « Ma journée » ne garde
        // qu'une séance par (classe_matiere, date) quel que soit le nombre de
        // périodes ce jour-là — lister chaque période séparément ferait
        // croire à des séances distinctes qui n'existeraient pas.
        $creneaux = EmploiDuTemps::whereIn('classe_matiere_id', $classeMatieres->pluck('id'))
            ->where('jour', $jour)
            ->orderBy('heure_debut')
            ->get()
            ->groupBy('classe_matiere_id')
            ->map(fn ($groupe) => $groupe->first());

        return $classeMatieres
            ->filter(fn (ClasseMatiere $cm) => $creneaux->has($cm->id))
            ->map(function (ClasseMatiere $cm) use ($creneaux) {
                $creneau = $creneaux->get($cm->id);

                return [
                    'classe_matiere_id' => $cm->id,
                    'classe_id' => $cm->classe->id,
                    'classe' => $cm->classe->nom,
                    'matiere' => $cm->matiere->nom,
                    'heure_debut' => substr((string) $creneau->heure_debut, 0, 5),
                    'heure_fin' => substr((string) $creneau->heure_fin, 0, 5),
                ];
            })
            ->sortBy('heure_debut')
            ->values();
    }

    /**
     * Séance du jour pour une affectation, créée à la volée si l'enseignant
     * n'en a pas encore ouvert une : il déclare ce qu'il vient de faire, il
     * n'a pas à planifier d'abord. L'horaire vient toujours du créneau réel
     * de l'emploi du temps — jamais d'un horaire par défaut inventé, qui
     * rendrait la déclaration incohérente avec la grille.
     */
    public function seanceDuJour(ClasseMatiere $classeMatiere, string $date): Seance
    {
        $classe = $classeMatiere->classe;

        $creneau = EmploiDuTemps::where('classe_matiere_id', $classeMatiere->id)
            ->where('jour', Carbon::parse($date)->dayOfWeekIso)
            ->orderBy('heure_debut')
            ->first();

        if (! $creneau) {
            throw new RuntimeException(
                "Aucun créneau n'est prévu pour {$classeMatiere->matiere->nom} ce jour-là dans l'emploi du temps."
            );
        }

        // whereDate plutôt que firstOrCreate() : le cast `date` écrit
        // « Y-m-d H:i:s », qu'une égalité stricte sur « Y-m-d » ne retrouve pas
        // hors MySQL — chaque enregistrement recréerait alors une séance.
        $existante = Seance::where('classe_matiere_id', $classeMatiere->id)
            ->whereDate('date_seance', $date)
            ->first();

        return $existante ?? Seance::create(
            [
                'classe_matiere_id' => $classeMatiere->id,
                'date_seance' => $date,
                'school_id' => $classe->school_id,
                'classe_id' => $classe->id,
                'trimestre_id' => $this->trimestreDe($classe, $date)?->id,
                'heure_debut' => $creneau->heure_debut,
                'heure_fin' => $creneau->heure_fin,
                'statut' => 'prevue',
            ]
        );
    }

    /**
     * Vue globale, pour l'administration : tous les cours prévus dans l'école
     * à une date donnée, avec leur statut réel — le pendant transverse de
     * `mesAffectations()`, qui ne montre que celles de l'utilisateur
     * connecté. Sert la page de consultation quotidienne de la direction,
     * qui peut ensuite ouvrir n'importe lequel via `feuilleDuJour()` /
     * `enregistrer()` ci-dessus (cf. `peutIntervenir()`, déjà ouvert à ces
     * rôles pour toute affectation).
     *
     * Un seul créneau par affectation ce jour-là, comme `mesAffectations()` :
     * lister chaque période séparément ferait croire à des cours distincts
     * qui n'existeraient pas.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function coursDuJour(int $schoolId, string $date): Collection
    {
        $jour = Carbon::parse($date)->dayOfWeekIso;

        $creneaux = EmploiDuTemps::forSchool($schoolId)
            ->where('jour', $jour)
            ->whereNotNull('classe_matiere_id')
            ->with(['classe.titulaire', 'classeMatiere.matiere', 'classeMatiere.enseignant'])
            ->orderBy('heure_debut')
            ->get()
            ->groupBy('classe_matiere_id')
            ->map(fn (Collection $groupe) => $groupe->first());

        $seances = Seance::forSchool($schoolId)
            ->whereDate('date_seance', $date)
            ->whereIn('classe_matiere_id', $creneaux->pluck('classe_matiere_id'))
            ->withCount(['lecons', 'presences'])
            ->get()
            ->keyBy('classe_matiere_id');

        $estAujourdhui = Carbon::parse($date)->isToday();
        $estPasse = Carbon::parse($date)->endOfDay()->isPast();
        $maintenant = Carbon::now()->format('H:i:s');

        return $creneaux
            ->map(function (EmploiDuTemps $creneau) use ($schoolId, $date, $seances, $estAujourdhui, $estPasse, $maintenant) {
                // Un seul créneau mal formé (donnée orpheline, relation
                // inattendue) ne doit pas faire échouer toute la vue
                // transverse de la direction — on l'écarte et on garde une
                // trace exploitable plutôt que de laisser planter la requête.
                try {
                    $classeMatiere = $creneau->classeMatiere;
                    $classe = $creneau->classe;
                    $seance = $seances->get($creneau->classe_matiere_id);
                    $enseignant = $classeMatiere?->enseignant ?? $classe?->titulaire;

                    // Un cours reste « prévu » jusqu'à son heure de fin, après
                    // quoi il est en retard tant qu'il n'a pas été déclaré. La
                    // séance peut déjà exister sans rien dire de plus : elles
                    // sont pré-générées à l'ouverture d'un trimestre
                    // (cf. EmploiDuTempsService::genererSeances()), donc son
                    // seul statut « prevue » ne vaut pas couverture. Même
                    // raisonnement pour une date passée, dont tous les
                    // créneaux non déclarés sont en retard.
                    $statutSeance = $seance?->statut ?? 'prevue';
                    $heureFin = (string) ($seance?->heure_fin ?? $creneau->heure_fin);
                    $enRetard = $statutSeance === 'prevue'
                        && ($estAujourdhui ? $maintenant > $heureFin : $estPasse);

                    return [
                        'classe_matiere_id' => $creneau->classe_matiere_id,
                        'classe_id' => $classe?->id,
                        'classe' => $classe?->nom,
                        'matiere' => $classeMatiere?->matiere?->nom,
                        'enseignant' => $enseignant?->nom_complet,
                        'heure_debut' => substr((string) $creneau->heure_debut, 0, 5),
                        'heure_fin' => substr((string) $creneau->heure_fin, 0, 5),
                        'salle' => $creneau->salle,
                        'seance_id' => $seance?->id,
                        'statut' => $enRetard ? 'en_retard' : $statutSeance,
                        'lecons_traitees' => $seance?->lecons_count ?? 0,
                        'contenu' => $seance?->contenu,
                        'eleves_pointes' => $seance?->presences_count ?? 0,
                        'verrouille' => $seance?->appelVerrouille() ?? false,
                    ];
                } catch (Throwable $e) {
                    Log::error('ma-journee.ecole : créneau ignoré après erreur', [
                        'school_id' => $schoolId,
                        'date' => $date,
                        'emploi_du_temps_id' => $creneau->id,
                        'classe_matiere_id' => $creneau->classe_matiere_id,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                        'file' => $e->getFile().':'.$e->getLine(),
                    ]);

                    return null;
                }
            })
            ->filter()
            ->sortBy('heure_debut')
            ->values();
    }

    /** Trimestre couvrant la date, sinon celui qui est actif. */
    private function trimestreDe(Classe $classe, string $date): ?Trimestre
    {
        $query = Trimestre::whereHas(
            'anneeScolaire',
            fn ($q) => $q->where('school_id', $classe->school_id)
        );

        return (clone $query)->whereDate('date_debut', '<=', $date)->whereDate('date_fin', '>=', $date)->first()
            ?? (clone $query)->where('is_active', true)->first();
    }

    /**
     * Feuille du jour : leçons du programme à cocher et appel de la classe.
     */
    public function feuilleDuJour(ClasseMatiere $classeMatiere, Seance $seance, User $user): array
    {
        $validation = $user->resolutionValidationSeance($classeMatiere->classe);

        // Leçon cochée sur cette séance => auteur de la validation (null pour
        // les validations antérieures à la colonne `valide_par`).
        $faites = $seance->lecons()->get(['progression_items.id'])
            ->mapWithKeys(fn (ProgressionItem $l) => [$l->id => $l->pivot->valide_par]);
        $validateurs = User::with('personnel')->whereIn('id', $faites->filter()->unique())->get()->keyBy('id');
        $validees = $faites->map(fn (?int $userId) => $userId !== null && $validateurs->has($userId) ? self::nomDe($validateurs->get($userId)) : null);

        $lecons = ResolveurFicheProgression::itemsScope($classeMatiere)
            ->lecons()
            ->with('parent.parent', 'sequence', 'seances:id,date_seance')
            ->withCount('seances')
            ->orderBy('ordre')->orderBy('id')
            ->get()
            ->map(fn (ProgressionItem $lecon) => [
                'id' => $lecon->id,
                'titre' => $lecon->titre,
                // Le chemin situe la leçon dans le programme : sans lui, une
                // liste plate de titres est illisible dès qu'ils se ressemblent.
                'chemin' => collect([$lecon->parent?->parent?->titre, $lecon->parent?->titre])
                    ->filter()->implode(' › '),
                'sequence' => $lecon->sequence?->libelle,
                'semaine' => $lecon->semaine,
                'faite_aujourdhui' => $faites->has($lecon->id),
                // Enseignant ou direction : la leçon peut être validée par l'un
                // comme par l'autre, l'écran doit dire lequel.
                'validee_par' => $validees->get($lecon->id),
                'deja_traitee' => $lecon->seances_count > 0,
                // Quand elle a été validée — vide tant qu'elle ne l'est pas
                // (cf. ProgressionService::dateValidation()).
                'date_validation' => ProgressionService::dateValidation($lecon),
            ]);

        return [
            'seance' => [
                'id' => $seance->id,
                'date' => $seance->date_seance->format('Y-m-d'),
                'heure_debut' => $seance->heure_debut,
                'heure_fin' => $seance->heure_fin,
                'statut' => $seance->statut,
                'contenu' => $seance->contenu,
                'observations' => $seance->observations,
                'observations_libres' => collect(explode("\n", $seance->observations ?? ''))
                    ->reject(fn ($ligne) => collect($seance->journal_lecons ?? [])->pluck('message')->contains($ligne))
                    ->implode("\n"),
                'donnees_personnalisees' => $seance->donnees_personnalisees ?? [],
                // L'appel ET les leçons cochées se soumettent ensemble ici : le
                // même verrou couvre les deux, un délai après la première
                // déclaration de cette séance (cf. `enregistrer()`), réglable
                // par école/sous-système — cf. `RegleValidationSeance`.
                'verrouille' => $seance->appelVerrouillePour($user),
                'aujourdhui' => $seance->estAujourdhui(),
                // Preuve exigée pour CETTE séance : résolue avec sa classe,
                // donc avec le sous-système dont elle relève. Le client ne
                // peut pas se contenter de la méthode portée par `/me`, qui
                // ignore la classe et ne voit donc que la règle « toute
                // l'école » — il verrouillerait sur une autre règle que celle
                // que le serveur va exiger. `source` dit d'où elle vient
                // (direction|agent|regle|defaut), pour que l'écran puisse
                // expliquer une dispense plutôt que de la subir.
                'methode_validation_seance' => $validation['methode'],
                'validation_source' => $validation['source'],
                'modifiable_jusqua' => $seance->appel_verrouille_le
                    ?->addMinutes($seance->minutesVerrouillageAppel())
                    ?->toIso8601String(),
            ],
            'lecons' => $lecons,
            'cycle' => ProgressionItem::cyclePour($classeMatiere->classe->school->type),
            'journal_lecons' => collect($seance->journal_lecons ?? [])->pluck('message')->filter()->values(),
            'colonnes' => ResolveurFicheProgression::colonnesScope($classeMatiere)
                ->orderBy('ordre')->get(['id', 'libelle']),
            'appel' => $this->emploiDuTemps->feuilleAppel($seance)->map(fn ($ligne) => [
                'eleve_id' => $ligne['eleve']->id,
                'nom_complet' => $ligne['eleve']->nom_complet,
                'matricule' => $ligne['eleve']->matricule,
                'statut' => $ligne['statut'],
                'motif' => $ligne['motif'],
                'pointe' => $ligne['pointe'],
            ])->values(),
            // Tableaux d'informations spécifiques à la matière : définis une fois
            // par l'enseignant, remplis à chaque séance.
            'champs_personnalises' => ChampPersonnalise::where('classe_matiere_id', $classeMatiere->id)
                ->orderBy('ordre')->orderBy('id')
                ->get(['id', 'libelle', 'type']),
        ];
    }

    /**
     * Enregistre la journée avec au moins une leçon traitée (existante ou
     * créée sur place), l'appel, les observations et les champs personnalisés.
     *
     * @param  array<int, int>  $leconIds
     * @param  array<int, array<string, mixed>>  $appel
     * @param  array<string, mixed>  $donneesPersonnalisees
     * @return array{lecons: int, eleves: int}
     */
    public function enregistrer(
        ClasseMatiere $classeMatiere,
        Seance $seance,
        array $leconIds,
        array $appel,
        User $user,
        ?string $observations = null,
        array $donneesPersonnalisees = [],
        ?string $qrToken = null,
        ?string $codeSalle = null,
        ?string $contenu = null,
        array $actionsLecons = [],
    ): array {
        // Preuve de présence exigée ici, dans le service, et non chez
        // l'appelant : c'est le seul endroit qui marque une séance
        // « effectuée », donc le seul où la règle ne peut pas être oubliée
        // par un nouveau point d'entrée (rejeu hors ligne, import, écran à
        // venir). La règle est résolue avec la classe, donc avec le
        // sous-système dont elle relève — cf. `PreuvePresence::exiger()`.
        $qrVerifie = PreuvePresence::exiger($user, $classeMatiere->classe, $qrToken, $codeSalle);

        // L'appel et les leçons cochées se soumettent depuis le même écran :
        // un seul verrou couvre les deux, sans quoi un enseignant pourrait
        // continuer à ajouter des leçons « traitées » bien après la fenêtre de
        // correction de l'appel — ou l'inverse. Le super admin peut outrepasser
        // ce verrou (cf. Seance::appelVerrouillePour()).
        abort_if(
            $seance->appelVerrouillePour($user),
            403,
            'La déclaration de cette séance est verrouillée depuis plus de '.$seance->minutesVerrouillageAppel().' minutes. Contactez le Surveillant Général pour une correction.'
        );

        [$resultat, $nouvelles] = $this->transaction(function () use ($classeMatiere, $seance, $leconIds, $appel, $user, $observations, $donneesPersonnalisees, $qrVerifie, $contenu, $actionsLecons) {
            $seance = Seance::whereKey($seance->id)->lockForUpdate()->firstOrFail();
            abort_if($seance->appelVerrouillePour($user), 403, 'La déclaration de cette séance est verrouillée.');
            [$leconIds, $journal] = $this->appliquerActionsLecons($classeMatiere, $seance, $user, $actionsLecons, $leconIds);
            // Les traces restent présentes même si une correction ne renvoie que la note libre.
            $traces = collect($journal)->pluck('message')->filter();
            $note = collect(explode("\n", $observations ?? ''))
                ->reject(fn ($ligne) => $traces->contains($ligne))->implode("\n");
            $observations = collect([trim($note), ...$traces])->filter()->implode("\n");
            // Une leçon d'un autre programme n'a rien à faire dans cette séance.
            $valides = ResolveurFicheProgression::itemsScope($classeMatiere)
                ->lecons()
                ->whereIn('id', $leconIds)
                ->pluck('id');

            if ($valides->isEmpty()) {
                throw ValidationException::withMessages([
                    'lecons' => 'Marquez au moins une leçon comme faite pour valider ce cours. Si aucune leçon ne correspond, créez-en une.',
                ]);
            }

            // Pas de sync() : il réécrirait `valide_par` sur les leçons déjà
            // cochées. Une correction ultérieure (par la direction, par
            // exemple) ne doit pas s'approprier ce que l'enseignant a validé —
            // seules les leçons nouvellement cochées portent l'auteur actuel.
            $existantes = $seance->lecons()->pluck('progression_items.id');
            $nouvelles = $valides->diff($existantes)->values();

            $seance->lecons()->detach($existantes->diff($valides)->all());
            $seance->lecons()->attach($nouvelles->all(), ['valide_par' => $user->id]);

            // « Date Taught » suit désormais la séance qui a réellement couvert
            // la leçon plutôt que de rester à la charge du professeur : c'est
            // exactement l'information que cette déclaration vient d'apporter.
            if ($valides->isNotEmpty()) {
                ProgressionItem::whereIn('id', $valides)->update(['date_realisee' => $seance->date_seance]);
            }

            $eleves = $appel === [] ? 0 : $this->emploiDuTemps->enregistrerAppel($seance, $appel);

            $seance->update([
                'statut' => 'effectuee',
                'contenu' => $contenu,
                'observations' => $observations,
                'journal_lecons' => $journal ?: null,
                'donnees_personnalisees' => $donneesPersonnalisees ?: null,
                // Figé une seule fois, que l'appel ait été rempli ou non : une
                // déclaration de leçons seule doit tout autant se verrouiller.
                'appel_verrouille_le' => $seance->appel_verrouille_le ?? now(),
                // Preuve de présence : figée au premier scan validé, jamais
                // effacée par une correction ultérieure sans scan (direction).
                'qr_verifie_le' => $qrVerifie ? ($seance->qr_verifie_le ?? now()) : $seance->qr_verifie_le,
            ]);

            // Le même cours donné en parallèle à plusieurs classes ne se
            // déclare qu'une fois, et la journée du primaire se clôt d'elle
            // même : les deux retombées se jouent dans la transaction, pour
            // qu'une déclaration partiellement propagée n'existe jamais.
            $this->propagerAuxJumelles($classeMatiere, $seance, $valides, $contenu, $user);
            $this->cloturerJourneeSiRequise($classeMatiere, $seance, $user);

            return [['lecons' => $valides->count(), 'eleves' => $eleves], $nouvelles];
        });

        // Hors transaction : un échec d'envoi (push) ne doit pas annuler la
        // déclaration elle-même.
        if ($nouvelles->isNotEmpty()) {
            $this->notifierValidation($classeMatiere, $seance, $nouvelles, $user);
        }

        return $resultat;
    }

    /**
     * Même enseignant, même jour, même heure, même matière, plusieurs
     * classes : c'est un seul cours, déclaré une fois.
     *
     * Le tronc commun couvre déjà le cas où la grille a été saisie comme
     * telle — un créneau, plusieurs classes, une séance. Ici on traite
     * l'autre cas, le plus courant : la grille a été saisie classe par
     * classe, il y a donc autant de créneaux et de séances que de classes,
     * et l'enseignant devait les déclarer une à une alors qu'il n'a fait
     * cours qu'une fois.
     *
     * Seul le cours se propage : leçons traitées, contenu, statut. Jamais
     * l'appel — chaque classe a ses propres élèves. `appel_verrouille_le`
     * reste donc vide sur les séances jumelles, sans quoi la propagation
     * démarrerait la fenêtre de correction d'un appel que l'enseignant n'a
     * pas encore eu l'occasion de faire, et la lui fermerait au nez.
     *
     * @param  Collection<int, int>  $leconIds  leçons validées, telles que résolues dans la fiche de `$cm`
     */
    private function propagerAuxJumelles(ClasseMatiere $cm, Seance $seance, Collection $leconIds, ?string $contenu, User $user): void
    {
        // Sans enseignant nommé sur l'affectation, « le même enseignant »
        // n'a pas de sens : rien à propager.
        if ($cm->personnel_id === null) {
            return;
        }

        // Les classes du tronc commun partagent déjà CETTE séance : les
        // retrouver ici reviendrait à leur en ouvrir une seconde.
        $dejaCouvertes = $seance->classesConcernees()->pluck('id');

        $jumelles = EmploiDuTemps::forSchool($seance->school_id)
            ->where('jour', $seance->date_seance->dayOfWeekIso)
            ->where('heure_debut', $seance->heure_debut)
            ->whereNotNull('classe_matiere_id')
            ->where('classe_matiere_id', '!=', $cm->id)
            ->with('classeMatiere.classe', 'classeMatiere.matiere')
            ->get()
            ->map(fn (EmploiDuTemps $creneau) => $creneau->classeMatiere)
            ->filter(fn (?ClasseMatiere $autre) => $autre
                && $autre->statut === 'actif'
                && $autre->matiere_id === $cm->matiere_id
                && $autre->personnel_id === $cm->personnel_id
                && $autre->classe !== null
                && ! $dejaCouvertes->contains($autre->classe_id))
            ->unique('id');

        $date = $seance->date_seance->format('Y-m-d');

        foreach ($jumelles as $autre) {
            $jumelle = $this->seanceDuJour($autre, $date);

            // La fiche de progression est partagée entre les classes de même
            // matière, niveau et enseignant (cf. ResolveurFicheProgression) :
            // les mêmes leçons s'y retrouvent donc à l'identique. Une classe
            // restée sur une fiche historique n'a pas ces lignes — elle
            // reçoit alors le contenu et le statut, mais aucune leçon cochée
            // à tort dans un programme qui n'est pas le sien.
            $aCocher = $leconIds->isEmpty()
                ? collect()
                : ResolveurFicheProgression::itemsScope($autre)->lecons()->whereIn('id', $leconIds)->pluck('id');

            $nouvelles = $aCocher->diff($jumelle->lecons()->pluck('progression_items.id'));
            $jumelle->lecons()->attach($nouvelles->all(), ['valide_par' => $user->id]);

            $jumelle->update([
                'statut' => 'effectuee',
                'contenu' => $contenu,
            ]);
        }
    }

    /**
     * Journée réputée faite au primaire et à la maternelle.
     *
     * Là-bas, le même enseignant tient sa classe du matin au soir : la
     * direction lui demande un nombre fixe de déclarations par jour (deux,
     * en général) plutôt qu'une par créneau de la grille. Ce compte atteint,
     * les cours du jour qu'il n'a pas déclarés un par un sont réputés faits,
     * et les leçons planifiées ce jour-là sont cochées.
     *
     * Rien ne se déclenche tant que la direction n'a pas défini de cadence
     * (`validations_par_jour` à 0, le défaut) : au secondaire, un enseignant
     * donne un cours par classe et les déclare tous.
     *
     * Les séances déjà déclarées ne sont jamais retouchées : ce que
     * l'enseignant a dit explicitement prime sur ce que la règle présume.
     */
    private function cloturerJourneeSiRequise(ClasseMatiere $cm, Seance $seance, User $user): void
    {
        $attendues = RegleValidationSeance::validationsAttendues(
            $seance->school_id,
            $cm->classe?->sous_systeme_id,
        );

        if ($attendues < 1 || $cm->personnel_id === null) {
            return;
        }

        $date = $seance->date_seance->format('Y-m-d');

        // Toutes les affectations que cet enseignant porte, y compris celles
        // dont il est titulaire sans être nommé matière par matière — le cas
        // normal au primaire.
        $siennes = ClasseMatiere::forSchool($seance->school_id)
            ->where('statut', 'actif')
            ->where(fn ($q) => $q
                ->where('personnel_id', $cm->personnel_id)
                ->orWhereHas('classe', fn ($c) => $c->where('titulaire_id', $cm->personnel_id)))
            ->get();

        $faites = Seance::forSchool($seance->school_id)
            ->whereDate('date_seance', $date)
            ->whereIn('classe_matiere_id', $siennes->pluck('id'))
            ->where('statut', 'effectuee')
            ->count();

        if ($faites < $attendues) {
            return;
        }

        // Les cours du jour se lisent dans la grille, pas dans la table des
        // séances : une séance n'existe qu'une fois déclarée (ou
        // pré-générée). Clôturer la journée, c'est justement ouvrir et
        // marquer faites celles que l'enseignant n'a pas déclarées.
        $creneaux = EmploiDuTemps::forSchool($seance->school_id)
            ->where('jour', $seance->date_seance->dayOfWeekIso)
            ->whereIn('classe_matiere_id', $siennes->pluck('id'))
            ->get()
            ->groupBy('classe_matiere_id');

        foreach ($siennes as $affectation) {
            if (! $creneaux->has($affectation->id)) {
                continue;
            }

            $restante = $this->seanceDuJour($affectation, $date);

            // Ce que l'enseignant a déclaré explicitement prime sur ce que
            // la règle présume : on ne retouche que les séances encore vides.
            if ($restante->statut !== 'prevue') {
                continue;
            }

            // Leçons dont la date planifiée tombe ce jour-là : ce sont
            // celles que la journée était censée couvrir.
            $planifiees = ResolveurFicheProgression::itemsScope($affectation)
                ->lecons()
                ->whereDate('date_prevue', $date)
                ->pluck('id');

            $nouvelles = $planifiees->diff($restante->lecons()->pluck('progression_items.id'));
            $restante->lecons()->attach($nouvelles->all(), ['valide_par' => $user->id]);

            if ($nouvelles->isNotEmpty()) {
                ProgressionItem::whereIn('id', $nouvelles)->update(['date_realisee' => $restante->date_seance]);
            }

            // Pas d'`appel_verrouille_le` : la journée est réputée faite côté
            // leçons, l'appel de ces classes reste à prendre.
            $restante->update(['statut' => 'effectuee']);
        }
    }

    private function appliquerActionsLecons(ClasseMatiere $cm, Seance $seance, User $user, array $actions, array $ids): array
    {
        $journal = $seance->journal_lecons ?? [];
        $correspondances = [];
        $auteur = $user->estPersonnelDirection() ? 'La direction' : "L'enseignant";
        foreach ($actions as $index => $action) {
            $deja = collect($journal)->first(fn ($entree) => $entree['operation_id'] === $action['operation_id']);
            if ($deja) {
                abort_if($deja['user_id'] !== $user->id, 403);
                $correspondances[$action['lecon_id']] = $deja['lecon_id'];

                continue;
            }
            $id = $correspondances[$action['lecon_id']] ?? $action['lecon_id'];
            $fiche = Arr::only($action['fiche'] ?? [], [
                'titre', 'description', 'duree_prevue', 'semaine', 'date_prevue', 'duree', 'colonnes_libres',
                ...ProgressionItem::CHAMPS_FICHE,
            ]);
            if ($action['action'] === 'creer') {
                if ($id >= 0) {
                    throw ValidationException::withMessages(["actions_lecons.$index.lecon_id" => 'Une nouvelle leçon doit porter un identifiant temporaire négatif.']);
                }
                $lecon = ProgressionItem::create([
                    ...$fiche, ...ResolveurFicheProgression::attributsCreation($cm, ProgressionItem::class), 'type' => 'lecon',
                    'ordre' => (ResolveurFicheProgression::itemsScope($cm)->max('ordre') ?? -1) + 1,
                ]);
                $correspondances[$id] = $lecon->id;
                $message = "$auteur a créé la leçon « {$lecon->titre} ».";
            } else {
                $lecon = ResolveurFicheProgression::itemsScope($cm)->lecons()->lockForUpdate()->find($id);
                if (! $lecon) {
                    throw ValidationException::withMessages(["actions_lecons.$index.lecon_id" => "Cette leçon n'existe pas dans cette affectation."]);
                }
                if ($action['action'] === 'supprimer') {
                    if ($lecon->estTraitee()) {
                        throw ValidationException::withMessages(["actions_lecons.$index.lecon_id" => 'Une leçon déjà traitée ne peut pas être supprimée.']);
                    }
                    $message = "$auteur a supprimé la leçon « {$lecon->titre} ».";
                    $lecon->delete();
                    $ids = array_values(array_diff($ids, [$action['lecon_id']]));
                } else {
                    if (array_key_exists('date_prevue', $fiche)
                        && ($fiche['date_prevue'] ? Carbon::parse($fiche['date_prevue'])->format('Y-m-d') : null) !== $lecon->date_prevue?->format('Y-m-d')) {
                        throw ValidationException::withMessages(["actions_lecons.$index.fiche.date_prevue" => 'La date planifiée ne peut pas être modifiée lors de la validation.']);
                    }
                    unset($fiche['date_prevue']);
                    $titreAvant = $lecon->titre;
                    $lecon->fill($fiche);
                    $champs = array_keys($lecon->getDirty());
                    $lecon->save();
                    $message = $champs === [] ? null : "$auteur a modifié la leçon « $titreAvant »"
                        .($titreAvant !== $lecon->titre ? " : nouveau titre « {$lecon->titre} »" : '').'.';
                }
            }
            $journal[] = [
                'operation_id' => $action['operation_id'], 'user_id' => $user->id,
                'lecon_id' => $lecon->id, 'action' => $action['action'],
                'message' => $message, 'date' => now()->toIso8601String(),
            ];
        }

        return [array_map(fn ($id) => $correspondances[$id] ?? $id, $ids), $journal];
    }

    /**
     * Prévient la direction de l'école qu'une ou plusieurs leçons viennent
     * d'être validées, en précisant qui l'a fait — l'enseignant lui-même ou un
     * administrateur à sa place. L'auteur n'est pas notifié de sa propre action.
     *
     * @param  Collection<int, int>  $leconIds
     */
    private function notifierValidation(ClasseMatiere $classeMatiere, Seance $seance, Collection $leconIds, User $auteur): void
    {
        $destinataires = User::where('school_id', $seance->school_id)
            ->where('id', '!=', $auteur->id)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', self::ROLES_DIRECTION))
            ->pluck('id');

        if ($destinataires->isEmpty()) {
            return;
        }

        $titres = ProgressionItem::whereIn('id', $leconIds)->orderBy('ordre')->orderBy('id')->pluck('titre');
        $classeMatiere->loadMissing('classe', 'matiere');
        $cours = "{$classeMatiere->classe?->nom} — {$classeMatiere->matiere?->nom}";
        $date = $seance->date_seance->format('Y-m-d');

        $this->notifications->notifier(
            $seance->school_id,
            $destinataires,
            'lecon_validee',
            $titres->count() === 1 ? 'Leçon validée' : "{$titres->count()} leçons validées",
            self::nomDe($auteur)." a validé en {$cours} (séance du ".$seance->date_seance->format('d/m/Y').') : '
                .$titres->implode(', ').'.',
            "/journee-ecole?date={$date}&classe_matiere_id={$classeMatiere->id}",
        );
    }

    /** Nom affiché d'un utilisateur : celui de sa fiche personnel, à défaut celui du compte. */
    private static function nomDe(User $user): string
    {
        return $user->personnel?->nom_complet ?? $user->name;
    }

    /**
     * Heures de couverture de l'enseignant depuis le début de l'année : ce qui
     * était prévu à son emploi du temps jusqu'à aujourd'hui, comparé à ce
     * qu'il a réellement déclaré. Une séance « prévue » restée sans appel
     * après sa date signale un cours non couvert.
     *
     * @return array{heures_prevues: float, heures_realisees: float, taux: float, seances_en_retard: int}
     */
    public function heuresCouverture(User $user, int $schoolId): array
    {
        $personnelId = $user->personnel?->id;
        $vide = ['heures_prevues' => 0.0, 'heures_realisees' => 0.0, 'taux' => 0.0, 'seances_en_retard' => 0];

        if ($personnelId === null) {
            return $vide;
        }

        $classeMatiereIds = ClasseMatiere::forSchool($schoolId)
            ->where('statut', 'actif')
            ->where(fn ($q) => $q
                ->where('personnel_id', $personnelId)
                ->orWhereHas('classe', fn ($c) => $c->where('titulaire_id', $personnelId)))
            ->pluck('id');

        // Bornes : l'année scolaire en cours, arrêtée à aujourd'hui — compter
        // les créneaux encore à venir ferait passer tout enseignant pour un
        // retardataire dès le premier jour.
        $annee = $this->anneeCourante($schoolId);

        if ($annee === null) {
            return $vide;
        }

        $debut = Carbon::parse((string) $annee->date_debut)->startOfDay();
        $fin = Carbon::parse((string) $annee->date_fin)->endOfDay()->min(now()->endOfDay());

        if ($fin->lt($debut)) {
            return $vide;
        }

        $prevues = (float) $this->emploiDuTemps->totalPrevu($classeMatiereIds, $debut, $fin)['heures'];

        $realisees = (float) Seance::whereIn('classe_matiere_id', $classeMatiereIds)
            ->where('statut', 'effectuee')
            ->whereDate('date_seance', '>=', $debut->toDateString())
            ->whereDate('date_seance', '<=', $fin->toDateString())
            ->get(['heure_debut', 'heure_fin'])
            ->sum(fn (Seance $s) => $s->dureeHeures());

        return [
            'heures_prevues' => round($prevues, 1),
            'heures_realisees' => round($realisees, 1),
            'taux' => $prevues > 0 ? round($realisees / $prevues * 100, 1) : 0.0,
            'seances_en_retard' => $this->creneauxNonCouverts($classeMatiereIds, $debut, now()->subDay()->endOfDay()->min($fin)),
        ];
    }

    /**
     * Créneaux de la grille restés sans déclaration sur l'intervalle.
     *
     * Se mesure en creux — prévus moins réalisés — plutôt qu'en comptant les
     * séances au statut « prevue » : un cours que personne n'a jamais ouvert
     * n'a aucune ligne dans `seances`, et c'est précisément celui-là qu'il
     * faut remonter.
     *
     * @param  Collection<int, int>  $classeMatiereIds
     */
    private function creneauxNonCouverts($classeMatiereIds, Carbon $debut, Carbon $fin): int
    {
        if ($fin->lt($debut)) {
            return 0;
        }

        $prevus = $this->emploiDuTemps->totalPrevu($classeMatiereIds, $debut, $fin)['creneaux'];

        $faits = Seance::whereIn('classe_matiere_id', $classeMatiereIds)
            ->where('statut', 'effectuee')
            ->whereDate('date_seance', '>=', $debut->toDateString())
            ->whereDate('date_seance', '<=', $fin->toDateString())
            ->count();

        return max(0, $prevus - $faits);
    }

    /** Année scolaire couvrant aujourd'hui, à défaut l'année active. */
    private function anneeCourante(int $schoolId): ?AnneeScolaire
    {
        $annees = AnneeScolaire::where('school_id', $schoolId);

        return (clone $annees)->whereDate('date_debut', '<=', now()->toDateString())
            ->whereDate('date_fin', '>=', now()->toDateString())
            ->orderByDesc('is_active')->first()
            ?? (clone $annees)->where('is_active', true)->first();
    }

    /**
     * Créneau en cours dans une salle, résolu depuis son emploi du temps —
     * c'est ce que le QR code affiché au mur ouvre en le faisant scanner.
     * Une marge de 10 minutes de part et d'autre couvre le temps d'installation.
     */
    public function creneauActuel(Classe $classe): ?ClasseMatiere
    {
        $maintenant = now();

        $creneau = EmploiDuTemps::where('classe_id', $classe->id)
            ->where('jour', $maintenant->dayOfWeekIso)
            ->get()
            ->first(function (EmploiDuTemps $c) use ($maintenant) {
                $debut = Carbon::parse($c->heure_debut)->subMinutes(10);
                $fin = Carbon::parse($c->heure_fin)->addMinutes(10);
                $heure = Carbon::parse($maintenant->format('H:i:s'));

                return $heure->between($debut, $fin);
            });

        return $creneau?->classeMatiere;
    }

    /** L'enseignant ne peut déclarer que sur ses propres affectations. */
    public function peutIntervenir(User $user, ClasseMatiere $classeMatiere): bool
    {
        if ($user->hasAnyRole(['super_admin', 'admin_ecole', 'admin_college', 'censeur_sg'])) {
            return true;
        }

        $personnelId = $user->personnel?->id;

        return $personnelId !== null && (
            $classeMatiere->personnel_id === $personnelId
            || $classeMatiere->classe->titulaire_id === $personnelId
        );
    }
}
