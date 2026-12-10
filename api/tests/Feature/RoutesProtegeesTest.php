<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Garde-fou : toute action de l'API doit contrôler les droits de son appelant.
 *
 * Une route ajoutée sans `permission:` ni `super_admin` serait ouverte à tout
 * compte connecté, quel que soit son métier — et le trou passerait inaperçu,
 * l'interface se contentant de masquer le bouton correspondant. Ce test le
 * fait échouer à l'ajout plutôt qu'à l'incident.
 */
class RoutesProtegeesTest extends TestCase
{
    /**
     * Exceptions admises : des routes qui n'agissent que sur l'appelant
     * lui-même, ou qui portent leur propre contrôle. Aucune ne peut dépendre
     * d'un privilège — exiger « profil.modifier » pour changer son propre nom
     * reviendrait à pouvoir en priver quelqu'un de son propre compte.
     *
     * @var list<string>
     */
    private const EXEMPTES = [
        // L'authentification elle-même. `mot-de-passe` est même la seule route
        // ouverte à un compte dont le mot de passe est encore provisoire.
        'api.v1.auth.login',
        'api.v1.auth.me',
        'api.v1.auth.refresh',
        'api.v1.auth.logout',
        'api.v1.auth.mot-de-passe',
        'api.v1.auth.profil',
        // Mot de passe oublié : par définition accessible à qui n'a plus
        // accès à son compte, donc sans privilège ni session à vérifier —
        // l'OTP envoyé au téléphone/email déjà connu en tient lieu.
        'api.v1.auth.mot-de-passe-oublie',
        'api.v1.auth.reinitialiser-mot-de-passe',

        // Ses propres notifications : les lire ou les marquer lues ne touche
        // que les lignes déjà destinées à l'appelant.
        'api.v1.notifications.index',
        'api.v1.notifications.non-lues',
        'api.v1.notifications.lire',
        'api.v1.notifications.tout-lire',

        // Synchronisation mobile : l'endpoint filtre lui-même chaque entité
        // sur le privilège correspondant (cf. `RegistreSync`). Un privilège
        // unique en amont serait soit trop large, soit redondant.
        'api.v1.sync.pull',
        // Le push rejoue les routes métier une par une : chaque opération
        // repasse par le privilège de sa propre route.
        'api.v1.sync.push',
        // Même principe que `pull` : le comptage ne fait que refléter, par
        // entité, ce que `pull` aurait renvoyé — pas de privilège propre à
        // ajouter au-delà de celui déjà vérifié entité par entité.
        'api.v1.sync.comptage',

        // Historique des actions annulables : `index` ne lit que les actions
        // du compte connecté (cf. HistoriqueActionsService::requete(), filtrée
        // sur `user_id`) ; `annuler`/`retablir` revalident en plus, avant
        // d'agir, que l'appelant détient toujours le privilège qu'exigeait
        // l'action d'origine (cf. HistoriqueActionsService::autoriser()). Un
        // privilège unique en amont serait soit trop large (l'historique
        // mélange des actions de nature différente), soit redondant avec
        // cette revérification.
        'api.v1.historique.index',
        'api.v1.historique.annuler',
        'api.v1.historique.retablir',

        // Enregistrement de son propre appareil pour les notifications push.
        'api.v1.appareils.store',
        'api.v1.appareils.destroy',

        // Provisioning d'une instance locale (client desktop offline) :
        // `provisionner` n'a par définition aucun utilisateur local avant de
        // créer le sien, et `connexion`/`statut-sync`/`synchroniser` n'agissent
        // que sur les comptes liés à ce poste — un privilège n'y protégerait
        // rien de plus (cf. DesktopProvisioningController).
        'api.v1.desktop.provisionner',
        'api.v1.desktop.connexion',
        'api.v1.desktop.statut-sync',
        'api.v1.desktop.synchroniser',

        // Vérification publique d'authenticité d'un bulletin : destinée à un
        // tiers extérieur à l'établissement, elle est protégée par la
        // signature HMAC portée dans l'URL, pas par un compte.
        'api.v1.verification-bulletin.show',
        // Même principe pour le reçu de versement, scanné depuis le papier.
        'api.v1.verification-versement.show',
        // Idem pour le reçu de versement bus.
        'api.v1.verification-versement-bus.show',
        // Idem pour l'emploi du temps, et pour le point d'entrée unique de
        // l'app mobile (scan QR) qui délègue à ces vérifications, ainsi que le
        // PDF authentique servi derrière le même chemin signé.
        'api.v1.verification-emploi-du-temps.show',
        'api.v1.verify.show',
        'api.v1.verify.document',
        // Aperçu PDF d'un document de bibliothèque : URL signée et
        // temporaire, distribuée seulement avec la liste que le compte voit.
        'api.v1.bibliotheque.apercu',

        // Retrait d'une liasse fabriquée en arrière-plan : URL signée et
        // temporaire, remise par l'écran de suivi au compte qui a demandé la
        // génération — et qui avait donc déjà le privilège de la voir. C'est
        // ce qui permet au navigateur d'ouvrir le PDF lui-même, sans jeton à
        // porter dans un en-tête.
        'api.v1.documents-generes.fichier',

        // Rapport de livraison SMS : rappelé par la passerelle SMS elle-même,
        // jamais par un compte de l'application — son authenticité vient de
        // son propre mécanisme (jeton/signature du fournisseur), pas d'un
        // privilège applicatif.
        'api.v1.sms.dlr-callback',

        // Responsabilités du compte connecté (professeur principal,
        // surveillant général, censeur…) : il n'y lit que les siennes, et les
        // exiger derrière un privilège fermerait l'écran à l'agent qui vient
        // justement d'en recevoir une.
        'api.v1.classes.mes-attributions',

        // Espace personnel : ses propres avances sur salaire, et la demande
        // d'une nouvelle. Le contrôleur borne tout à la fiche du compte
        // connecté (cf. PersonnelEspaceController::moi) ; derrière
        // `finance.paie`, l'écran serait fermé à l'employé qu'il concerne.
        'api.v1.mon-espace.avances.index',
        'api.v1.mon-espace.avances.demandes.store',
        // Même principe pour le budget alloué : le contrôleur borne tout au
        // budget du personnel connecté (cf. PersonnelEspaceController::monBudget).
        'api.v1.mon-espace.budgets.index',
        'api.v1.mon-espace.budgets.note-gestion',
        'api.v1.mon-espace.budgets.bilan-pdf',
        // Bibliothèque numérique en lecture seule, bornée à l'école du
        // personnel connecté (cf. PersonnelEspaceController::bibliotheque) —
        // même principe que les avances/budgets ci-dessus.
        'api.v1.mon-espace.bibliotheque.index',
        // Ses propres demandes d'ajout à l'inventaire : bornées à la fiche du
        // compte connecté (cf. PersonnelEspaceController::moi).
        'api.v1.mon-espace.inventaire.demandes.index',
        'api.v1.mon-espace.inventaire.demandes.store',
        // Ses propres bulletins de paie arrêtés : bornés à la fiche du
        // compte connecté (cf. PersonnelEspaceController::moi) — derrière
        // `finance.paie`, l'écran serait fermé à l'employé qu'il concerne.
        'api.v1.mon-espace.paie.index',
        'api.v1.mon-espace.paie.pdf',

        // Portail parent : gardé par le rôle `role:parent` (pas un privilège
        // `X.view`) et borné aux seuls enfants du compte par ParentAccess.
        'api.v1.parent.enfants.index',
        'api.v1.parent.enfants.show',
        'api.v1.parent.enfants.finance',
        'api.v1.parent.enfants.notes',
        'api.v1.parent.enfants.bulletin',
        'api.v1.parent.enfants.progression',
        'api.v1.parent.enfants.progression.show',
        'api.v1.parent.enfants.lecons-semaine',
        'api.v1.parent.enfants.absences',
        'api.v1.parent.enfants.assiduite',
        'api.v1.parent.enfants.emploi-du-temps',
        'api.v1.parent.enfants.emploi-du-temps.pdf',
        'api.v1.parent.enfants.visites-infirmerie',
        'api.v1.parent.enfants.sanctions',
        'api.v1.parent.enfants.justifications.index',
        'api.v1.parent.enfants.justifications.store',
        'api.v1.parent.enfants.observations.index',
        'api.v1.parent.enfants.observations.store',
        'api.v1.parent.enfants.modification.show',
        'api.v1.parent.enfants.modification.store',
        'api.v1.parent.enfants.modifications.index',
        'api.v1.parent.preinscriptions.index',
        'api.v1.parent.preinscriptions.store',
        'api.v1.parent.preinscriptions.show',
        'api.v1.parent.preinscriptions.update',
        'api.v1.parent.ecoles-disponibles',
        'api.v1.parent.ecoles.classes',
        // Informations manquantes : lecture et complétion bornées, comme le
        // reste du portail, aux enfants du compte connecté et à sa propre
        // fiche tuteur (cf. ParentEspaceController::champsManquants()).
        'api.v1.parent.champs-manquants',
        'api.v1.parent.tuteur.completer',
        'api.v1.parent.enfants.completer',
        'api.v1.parent.enfants.completer.photo',
        // Bibliothèque numérique en lecture seule, bornée aux écoles des
        // enfants du compte (cf. ParentEspaceController::bibliotheque).
        'api.v1.parent.bibliotheque.index',

        // Portail élève : même principe que le portail parent ci-dessus —
        // gardé par `role:eleve` et borné à la seule fiche du compte connecté
        // par EleveAccess::assertMoi(), pas par un privilège.
        'api.v1.eleve.moi',
        'api.v1.eleve.notes',
        'api.v1.eleve.bulletin',
        'api.v1.eleve.emploi-du-temps',
        'api.v1.eleve.visites-infirmerie',
        'api.v1.eleve.sanctions',
        'api.v1.eleve.absences',
        'api.v1.eleve.assiduite',

        // Espace enseignant : même principe que « mon-espace » ci-dessus (cf.
        // EnseignantController), sans middleware `permission`/`role` — le
        // périmètre (fiche personnel, département/niveau/classe dirigés) est
        // vérifié dans le contrôleur, avec un 403 explicite hors attribution.
        'api.v1.enseignant.mes-informations.show',
        'api.v1.enseignant.mes-informations.update',
        'api.v1.enseignant.remuneration.show',
        'api.v1.enseignant.mon-departement.show',
        'api.v1.enseignant.ma-classe-prof-principal.show',
        'api.v1.enseignant.mon-niveau.show',
        'api.v1.enseignant.evaluations.store',
        // Emploi du temps personnel de l'enseignant : même principe que les
        // autres routes `enseignant.*` ci-dessus — bornée à son propre
        // service, sans middleware dédié (cf. EnseignantController::monEmploiDuTemps()).
        'api.v1.enseignant.mon-emploi-du-temps.show',

        // Photo de profil du personnel (point 21 de la punch-list
        // Elites-tech) : même principe que `parent.enfants.completer.photo`
        // ci-dessus — le contrôleur vérifie lui-même que la fiche visée est
        // celle de l'appelant, sinon exige `personnel.update`
        // (cf. PersonnelController::autoriserPhoto()).
        'api.v1.personnels.photo',
        'api.v1.personnels.photo.destroy',
    ];

    /**
     * Routes volontairement accessibles sans authentification. Leur contrôle
     * d'accès ne repose pas sur un compte mais sur le secret contenu dans
     * l'URL elle-même.
     *
     * @var list<string>
     */
    private const PUBLIQUES = [
        'api.v1.auth.login',
        'api.v1.auth.mot-de-passe-oublie',
        'api.v1.auth.reinitialiser-mot-de-passe',
        'api.v1.verification-bulletin.show',
        'api.v1.verification-versement.show',
        'api.v1.verification-versement-bus.show',
        'api.v1.verification-emploi-du-temps.show',
        'api.v1.verify.show',
        'api.v1.verify.document',
        'api.v1.bibliotheque.apercu',
        'api.v1.documents-generes.fichier',
        'api.v1.sms.dlr-callback',

        // Bootstrap d'une instance locale desktop : aucun jeton n'existe
        // encore avant `provisionner`, et `connexion` EST le mécanisme qui en
        // délivre un — vérifié par le mot de passe local, pas par un compte
        // déjà authentifié (cf. plus haut).
        'api.v1.desktop.provisionner',
        'api.v1.desktop.connexion',
    ];

    public function test_toute_route_api_controle_les_privileges(): void
    {
        $nues = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || in_array($route->getName(), self::EXEMPTES, true)) {
                continue;
            }

            $middlewares = $route->gatherMiddleware();

            $controlee = collect($middlewares)->contains(
                fn ($m) => is_string($m) && (str_starts_with($m, 'permission:') || $m === 'super_admin'),
            );

            if (! $controlee) {
                $nues[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $nues, "Routes sans contrôle de privilège :\n".implode("\n", $nues));
    }

    public function test_toute_route_api_exige_une_authentification(): void
    {
        $ouvertes = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || in_array($route->getName(), self::PUBLIQUES, true)) {
                continue;
            }

            if (! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
                $ouvertes[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $ouvertes, "Routes accessibles sans authentification :\n".implode("\n", $ouvertes));
    }
}
