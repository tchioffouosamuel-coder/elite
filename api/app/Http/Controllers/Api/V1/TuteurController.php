<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TuteurResource;
use App\Models\School;
use App\Models\Setting;
use App\Models\Eleve;
use App\Models\EleveTuteur;
use App\Models\Tuteur;
use App\Models\User;
use App\Services\AuthService;
use App\Services\CompteParentService;
use App\Services\SettingsCatalog;
use App\Services\TuteurFusionService;
use App\Support\Pdf\IdentifiantsGenerator;
use App\Support\Telephone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class TuteurController extends Controller
{
    public function __construct(
        private readonly CompteParentService $service,
        private readonly AuthService $auth,
        private readonly TuteurFusionService $fusion,
    ) {}

    /** Tuteurs de l'école, avec leurs enfants et l'état de leur accès parent — la vue qui remplace de chercher fiche élève par fiche élève. */
    public function index(Request $request): JsonResponse
    {
        $tuteurs = Tuteur::forSchool(Tenant::schoolIds())
            ->with(['eleves:id,nom_complet', 'user:id,is_active'])
            ->when($request->boolean('sans_compte'), fn($q) => $q->whereNull('user_id'))
            ->when($request->string('search')->toString(), fn($q, $s) => $q->where(fn($qq) => $qq
                ->where('nom_complet', 'like', "%{$s}%")
                ->orWhere('telephone', 'like', "%{$s}%")))
            ->orderBy('nom_complet')
            ->paginate((int) $request->integer('per_page', 50));

        $tuteurs->getCollection()->transform(fn(Tuteur $t) => [
            'id' => $t->id,
            'nom_complet' => $t->nom_complet,
            'telephone' => $t->telephone,
            'email' => $t->email,
            'profession' => $t->profession,
            'adresse' => $t->adresse,
            'a_compte' => $t->user_id !== null,
            'acces_bloque' => $t->user?->is_active === false,
            'enfants' => $t->eleves->map(fn($e) => [
                'id' => $e->id,
                'nom_complet' => $e->nom_complet,
                'voir_resultats' => (bool) $e->pivot->voir_resultats,
            ])->values(),
        ]);

        return ApiResponse::paginated($tuteurs);
    }

    /**
     * Fiches Tuteur partageant le même numéro de téléphone normalisé, DANS
     * LA MÊME ÉCOLE. La recherche de doublon à la création
     * ({@see \App\Services\EleveService::resolveTuteur()},
     * {@see \App\Services\PreinscriptionService}) compare le numéro BRUT, pas
     * sa forme normalisée ({@see Telephone::normaliser()}) : deux saisies du
     * même numéro sous des formes différentes créent donc deux fiches au
     * lieu de réutiliser la première.
     *
     * Scopé par école plutôt que par le seul téléphone : un même numéro peut
     * légitimement porter sur DEUX écoles différentes du même complexe (un
     * parent avec des enfants dans plusieurs établissements) —
     * {@see CompteParentService::assurer()} partage alors le même compte
     * utilisateur entre les deux fiches Tuteur, ce n'est pas un doublon à
     * fusionner.
     */
    public function doublons(): JsonResponse
    {
        $tuteurs = Tuteur::forSchool(Tenant::schoolIds())
            ->whereNotNull('telephone')
            ->where('telephone', '!=', '')
            ->with(['eleves:id,nom_complet', 'school:id,name'])
            ->get(['id', 'school_id', 'nom_complet', 'telephone', 'email', 'user_id', 'created_at']);

        $groupes = $tuteurs
            ->groupBy(fn(Tuteur $t) => $t->school_id.':'.Telephone::normaliser($t->telephone))
            ->filter(fn($groupe) => $groupe->count() > 1)
            ->map(fn($groupe) => [
                'telephone' => Telephone::normaliser($groupe->first()->telephone),
                'ecole' => $groupe->first()->school?->name,
                'membres' => $groupe->map(fn(Tuteur $t) => [
                    'id' => $t->id,
                    'nom_complet' => $t->nom_complet,
                    'telephone' => $t->telephone,
                    'email' => $t->email,
                    'a_compte' => $t->user_id !== null,
                    'enfants' => $t->eleves->map(fn($e) => ['id' => $e->id, 'nom_complet' => $e->nom_complet])->values(),
                    'created_at' => $t->created_at?->format('Y-m-d H:i'),
                ])->values(),
            ])
            ->sortByDesc(fn(array $g) => $g['membres']->count())
            ->values();

        return ApiResponse::success($groupes, "{$groupes->count()} groupe(s) de doublons.");
    }

    /**
     * Fusion d'une paire choisie à la main. Les deux écoles doivent
     * correspondre : un même numéro sur deux écoles différentes est un cas
     * légitime (cf. {@see doublons()}), pas un doublon — fusionner
     * mélangerait les enfants d'un établissement dans la fiche d'un autre.
     */
    public function fusionnerDoublon(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conservee_id' => ['required', 'integer', 'different:autre_id'],
            'autre_id' => ['required', 'integer'],
        ]);

        $conservee = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($data['conservee_id']);
        $autre = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($data['autre_id']);

        if ($conservee->school_id !== $autre->school_id) {
            return ApiResponse::error(
                "Ces deux fiches appartiennent à des écoles différentes : un même numéro peut légitimement correspondre à un parent ayant des enfants dans plusieurs établissements — ce n'est pas un doublon à fusionner.",
                422,
            );
        }

        $this->fusion->fusionner($conservee, $autre);

        return ApiResponse::success(null, "{$autre->nom_complet} fusionné(e) dans la fiche conservée.");
    }

    /**
     * Typeahead utilisé à l'inscription d'un élève : dès que le secrétariat
     * saisit un nom de tuteur, propose les fiches déjà connues de l'école
     * pour éviter les doublons (même parent ressaisi pour un frère/une sœur).
     * Non paginée et bornée à quelques résultats — une recherche d'appoint
     * pendant la frappe, pas un annuaire complet.
     */
    public function recherche(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $mots = preg_split('/\s+/', trim($data['q']), -1, PREG_SPLIT_NO_EMPTY);

        $tuteurs = Tuteur::forSchool(Tenant::schoolIds())
            ->with('telephones')
            ->where(function ($query) use ($mots) {
                foreach ($mots as $mot) {
                    $query->where('nom_complet', 'like', "%{$mot}%");
                }
            })
            ->orderBy('nom_complet')
            ->limit(8)
            ->get();

        return ApiResponse::success(TuteurResource::collection($tuteurs));
    }

    /**
     * Ouvre l'accès au portail parent pour ce tuteur, ou renvoie son compte
     * s'il en a déjà un — idempotent, comme l'ouverture des comptes agent.
     */
    /**
     * Modifie la fiche d'un tuteur depuis l'écran des comptes parents.
     *
     * Le téléphone est aussi l'identifiant de connexion au portail parent
     * (cf. {@see CompteParentService::assurer()}) : le changer ici sans le
     * reporter sur le compte empêcherait le parent de se connecter avec le
     * numéro affiché à l'écran. On ne le reporte que sur un compte qui ne
     * sert qu'à ça — un compte partagé (un agent qui est aussi parent) garde
     * son identifiant, sinon on le couperait de son propre espace.
     *
     * L'e-mail reste sur la fiche tuteur et ne touche pas le compte : les
     * accès parents sont ouverts sans e-mail, `users.email` est unique, et
     * deux parents partagent souvent la même adresse familiale.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($id);

        $data = $request->validate([
            'nom_complet' => ['required', 'string', 'max:255'],
            'profession' => ['nullable', 'string', 'max:255'],
            'adresse' => ['nullable', 'string', 'max:255'],
            'telephone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $ancienTelephone = trim((string) $tuteur->telephone);
        $tuteur->update($data);

        $avertissement = null;
        $user = $tuteur->user;

        if ($user !== null) {
            $modifications = ['name' => $tuteur->nom_complet];
            $nouveauTelephone = trim((string) $tuteur->telephone);

            if ($nouveauTelephone !== '' && $nouveauTelephone !== $ancienTelephone) {
                $normalise = Telephone::normaliser($nouveauTelephone);
                $compteDedie = $user->roles->count() === 1 && $user->hasRole('parent');
                $prisAilleurs = User::where('phone', $normalise)->where('id', '!=', $user->id)->exists();

                if ($compteDedie && ! $prisAilleurs) {
                    $modifications['phone'] = $normalise;
                } else {
                    $avertissement = $prisAilleurs
                        ? "Fiche modifiée. Ce numéro est déjà l'identifiant d'un autre compte : l'identifiant de connexion du parent n'a pas été changé."
                        : "Fiche modifiée. Ce compte sert aussi à un autre accès : son identifiant de connexion n'a pas été changé.";
                }
            }

            $user->forceFill($modifications)->save();
        }

        return ApiResponse::success(
            [
                'id' => $tuteur->id,
                'nom_complet' => $tuteur->nom_complet,
                'telephone' => $tuteur->telephone,
                'email' => $tuteur->email,
                'profession' => $tuteur->profession,
                'adresse' => $tuteur->adresse,
            ],
            $avertissement ?? 'Tuteur modifié.',
        );
    }

    public function creerCompteParent(int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($id);

        try {
            $user = $this->service->assurer($tuteur);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success([
            'user_id' => $user->id,
            'identifiant' => $user->phone,
            'mot_de_passe_provisoire' => $user->doit_changer_mot_de_passe
                ? Setting::get($tuteur->school_id, 'mot_de_passe_defaut', SettingsCatalog::default('mot_de_passe_defaut'))
                : null,
        ], 'Accès parent ouvert.');
    }

    /**
     * Ouvre l'accès de tous les tuteurs de l'école qui n'en ont pas encore —
     * le rattrapage pour les familles inscrites avant le portail. Traite tout
     * en une requête : correct pour un petit effectif, mais `Hash::make()`
     * (bcrypt, délibérément coûteux) sur plusieurs centaines de tuteurs
     * dépasse facilement le délai d'exécution du serveur — cf.
     * `comptesParentLotPreparer()`/`comptesParentLotTraiter()` pour le
     * découpage en lots qu'utilise désormais l'écran.
     */
    public function creerComptesParentLot(Request $request): JsonResponse
    {
        $schoolIds = $this->perimetreLot($request);

        $resultat = $this->service->assurerLot($schoolIds);

        $message = $resultat['crees'] > 0
            ? "{$resultat['crees']} accès parent ouvert(s)."
            : 'Aucun nouvel accès à ouvrir — tous les tuteurs avec un numéro valide en ont déjà un.';

        return ApiResponse::success($resultat, $message);
    }

    /** Liste stable des tuteurs sans accès, à découper en lots côté client avant d'appeler `comptesParentLotTraiter()`. */
    public function comptesParentLotPreparer(Request $request): JsonResponse
    {
        $ids = $this->service->tuteursSansCompte($this->perimetreLot($request));

        return ApiResponse::success(['ids' => $ids]);
    }

    /**
     * Ouvre l'accès de ce seul lot d'identifiants — revalidés dans le
     * périmètre courant plutôt que de faire confiance à ce que renvoie le
     * client, au cas où l'école active aurait changé entre-temps.
     */
    public function comptesParentLotTraiter(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $idsAutorises = Tuteur::forSchool(Tenant::schoolIds())->whereIn('id', $data['ids'])->pluck('id')->all();

        return ApiResponse::success($this->service->assurerChunk($idsAutorises));
    }

    /**
     * Le périmètre du rattrapage est celui de la liste affichée : `index()`
     * agrège déjà tout le complexe pour un super admin en mode « Toutes les
     * écoles », le bouton « ouvrir tous les accès manquants » ne peut donc
     * pas exiger une école unique — il refuserait précisément le lot le
     * plus utile. Un `school_id` explicite reste accepté pour le restreindre.
     *
     * @return int|list<int>
     */
    private function perimetreLot(Request $request): int|array
    {
        $demandee = $request->integer('school_id') ?: null;

        return $demandee !== null
            ? [Tenant::resolveWriteSchoolId($demandee)]
            : Tenant::schoolIds();
    }

    public function basculerAcces(int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->with('user')->findOrFail($id);

        if (! $tuteur->user) {
            return ApiResponse::error("Ce tuteur n'a pas encore de compte parent.", 422);
        }

        $tuteur->user->update(['is_active' => ! $tuteur->user->is_active]);

        // Bloquer l'accès doit fermer les sessions déjà ouvertes, pas
        // seulement empêcher un futur login : sans quoi un parent bloqué
        // resterait connecté jusqu'à l'expiration naturelle de son jeton.
        if (! $tuteur->user->is_active) {
            $this->auth->revoquerTousLesJetons($tuteur->user);
        }

        return ApiResponse::success(null, $tuteur->user->is_active ? 'Accès parent débloqué.' : 'Accès parent bloqué.');
    }

    public function reinitialiserMotDePasse(int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->with('user')->findOrFail($id);

        if (! $tuteur->user) {
            return ApiResponse::error("Ce tuteur n'a pas encore de compte parent.", 422);
        }

        $motDePasse = Setting::get(
            $tuteur->school_id,
            'mot_de_passe_defaut',
            SettingsCatalog::default('mot_de_passe_defaut'),
        );
        $this->auth->reinitialiserMotDePasse($tuteur->user, $motDePasse);

        return ApiResponse::success(null, 'Mot de passe parent réinitialisé.');
    }

    public function rattacherEnfants(Request $request, int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($id);
        $data = $request->validate([
            'eleve_ids' => ['required', 'array', 'min:1'],
            'eleve_ids.*' => ['integer'],
        ]);

        $eleves = Eleve::forSchool(Tenant::schoolIds())->dansPerimetre($request->user())->whereIn('id', $data['eleve_ids'])->get();
        $tuteur->eleves()->syncWithoutDetaching($eleves->mapWithKeys(fn(Eleve $eleve) => [
            $eleve->id => ['is_principal' => false],
        ])->all());

        return ApiResponse::success(['total' => $eleves->count()], 'Enfant(s) rattaché(s) au parent.');
    }

    /**
     * Retire le lien entre un parent et un enfant (rattachement erroné,
     * changement de garde). Le parent ne voit plus cet enfant dans son
     * portail ; les fiches du tuteur et de l'élève sont conservées.
     *
     * Refusé quand ce parent est le seul tuteur de l'élève : un élève sans
     * aucun responsable n'a plus de contact pour l'école. Si le tuteur retiré
     * était le principal, le plus ancien des autres le devient.
     *
     * La ligne du pivot est supprimée par son modèle, pas par `detach()` :
     * c'est l'événement de suppression qui pose la pierre tombale que la
     * synchronisation transmet aux appareils hors ligne.
     */
    public function detacherEnfant(Request $request, int $id, int $eleveId): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($id);
        $eleve = Eleve::forSchool(Tenant::schoolIds())->dansPerimetre($request->user())->findOrFail($eleveId);

        $lien = EleveTuteur::where('tuteur_id', $tuteur->id)->where('eleve_id', $eleve->id)->first();
        if (! $lien) {
            return ApiResponse::error("Cet enfant n'est pas rattaché à ce parent.", 422);
        }

        $autres = EleveTuteur::where('eleve_id', $eleve->id)->where('tuteur_id', '!=', $tuteur->id)->orderBy('id')->get();
        if ($autres->isEmpty()) {
            return ApiResponse::error(
                "Ce parent est le seul tuteur de {$eleve->nom_complet} : rattachez d'abord un autre tuteur à l'élève.",
                422,
            );
        }

        DB::transaction(function () use ($lien, $autres) {
            $etaitPrincipal = (bool) $lien->is_principal;
            $lien->delete();

            if ($etaitPrincipal && ! $autres->contains(fn (EleveTuteur $a) => $a->is_principal)) {
                $autres->first()->update(['is_principal' => true]);
            }
        });

        return ApiResponse::success(null, 'Enfant détaché de ce parent.');
    }

    /**
     * Active/désactive l'accès de ce parent aux résultats (notes et
     * bulletins) d'un enfant précis — contrairement à {@see basculerAcces()}
     * qui bloque tout le compte, ce bascule ne porte que sur ce lien
     * eleve_tuteur : le reste du portail (finance, vie scolaire...) reste
     * accessible. Cf. {@see \App\Support\ParentAccess::peutVoirResultats()}
     * pour l'application côté lecture.
     */
    public function basculerVisibiliteResultats(Request $request, int $id, int $eleveId): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->findOrFail($id);
        $eleve = Eleve::forSchool(Tenant::schoolIds())->dansPerimetre($request->user())->findOrFail($eleveId);

        $lien = EleveTuteur::where('tuteur_id', $tuteur->id)->where('eleve_id', $eleve->id)->first();
        if (! $lien) {
            return ApiResponse::error("Cet enfant n'est pas rattaché à ce parent.", 422);
        }

        $lien->update(['voir_resultats' => ! $lien->voir_resultats]);

        return ApiResponse::success(
            ['voir_resultats' => $lien->voir_resultats],
            $lien->voir_resultats ? 'Accès aux résultats rétabli.' : 'Accès aux résultats désactivé pour ce parent.',
        );
    }

    public function supprimerCompteParent(int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->with('user')->findOrFail($id);

        if ($tuteur->user) {
            $tuteur->user->delete();
            $tuteur->forceFill(['user_id' => null])->save();
        }

        return ApiResponse::success(null, 'Compte parent supprimé.');
    }

    /**
     * Supprime définitivement la fiche du tuteur — pas seulement son accès au
     * portail (cf. {@see supprimerCompteParent()}) : son compte parent s'il en
     * a un, son lien avec ses enfants, et son historique propre (justifications
     * d'absence, préinscriptions, demandes de modification qu'il a portées)
     * partent avec, par cascade en base. Les fiches des enfants eux-mêmes ne
     * sont jamais touchées.
     */
    public function destroy(int $id): JsonResponse
    {
        $tuteur = Tuteur::forSchool(Tenant::schoolIds())->with('user')->findOrFail($id);

        if ($tuteur->user) {
            $tuteur->user->delete();
        }
        $tuteur->delete();

        return ApiResponse::success(null, 'Tuteur supprimé.');
    }

    /** Document confidentiel des identifiants parent, à distribuer en main propre — même principe que celui du personnel. */
    public function identifiantsParentPdf(): Response
    {
        $schoolIds = Tenant::schoolIds();
        $schools = School::whereIn('id', $schoolIds)->orderBy('name')->get();

        if (Tenant::isAggregate()) {
            $documents = $schools->map(fn(School $school) => [
                'donnees' => $this->service->identifiants($school->id),
                'school' => $school,
            ])->all();
            $pdf = (new IdentifiantsGenerator)->buildMany($documents);
            $nom = 'identifiants-parents-toutes-les-ecoles';
        } else {
            $school = $schools->firstOrFail();
            $pdf = (new IdentifiantsGenerator)->build($this->service->identifiants($school->id), $school);
            $nom = 'identifiants-parents-' . Str::slug($school->name);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $nom . '.pdf"',
        ]);
    }
}
