<?php

use App\Console\Commands\AlerteAbsenceNonEnregistreeCommand;
use App\Console\Commands\AlerteMoratoireExpireCommand;
use App\Console\Commands\EnvoyerRapportHebdomadaireParents;
use App\Console\Commands\PurgerCacheRendus;
use App\Console\Commands\PurgerDocumentsGeneres;
use App\Console\Commands\PurgerJournalAudit;
use App\Console\Commands\RappelEcheancesCommand;
use App\Helpers\ApiResponse;
use App\Http\Middleware\EnregistrerActionAnnulable;
use App\Http\Middleware\EnregistrerDansOutboxLocale;
use App\Http\Middleware\ExigerMotDePasseRenouvele;
use App\Http\Middleware\Idempotence;
use App\Http\Middleware\JournaliserAudit;
use App\Http\Middleware\ScopeEtablissement;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifierPermission;
use App\Http\Middleware\VerifierSuperAdmin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // Samedi soir : la semaine de cours (lundi-vendredi) est terminée,
        // le résumé porte sur une semaine complète plutôt que sur un
        // découpage arbitraire à cheval sur deux semaines scolaires.
        $schedule->command(EnvoyerRapportHebdomadaireParents::class)->weeklyOn(6, '18:00');

        // Chaque matin, avant l'ouverture du guichet : le personnel finance a
        // la journée pour relancer les familles dont l'échéance approche.
        $schedule->command(RappelEcheancesCommand::class)->dailyAt('07:00');

        // En fin de journée, une fois l'appel de tous les cours du jour
        // enregistré : un élève sans le moindre pointage depuis plusieurs
        // jours doit être signalé avant le lendemain, pas après.
        $schedule->command(AlerteAbsenceNonEnregistreeCommand::class)->dailyAt('17:30');

        // Chaque matin : un moratoire qui expire aujourd'hui doit être
        // signalé aux parents avant qu'ils ne découvrent le retard autrement.
        $schedule->command(AlerteMoratoireExpireCommand::class)->dailyAt('07:15');

        // En pleine nuit : le journal d'audit grossit à chaque requête, ses
        // lignes au-delà de la durée de conservation sont purgées.
        $schedule->command(PurgerJournalAudit::class)->dailyAt('03:00');

        // Dans la foulée : les reçus mis en cache que plus personne ne
        // réimprime (cf. App\Support\Pdf\CacheRendus).
        $schedule->command(PurgerCacheRendus::class)->dailyAt('03:10');

        // Les liasses de bulletins arrivées à expiration : leur contenu vit
        // en base, faute de disque partagé entre les pods.
        $schedule->command(PurgerDocumentsGeneres::class)->dailyAt('03:20');

        /*
         * Filet de sécurité pour la file d'attente.
         *
         * La génération des liasses est le premier travail de fond de
         * l'application : si aucun worker dédié ne tourne, un bulletin
         * demandé resterait indéfiniment « en attente ». Le planificateur
         * vide donc la file lui-même, chaque minute, en s'arrêtant dès
         * qu'elle est vide et avant la minute suivante.
         *
         * Ce n'est qu'un filet : un worker dédié prend le travail dans la
         * seconde, là où ceci le fait attendre jusqu'à une minute.
         * `withoutOverlapping` empêche deux vidages concurrents.
         */
        $schedule->command('queue:work --stop-when-empty --max-time=50 --tries=2')
            ->everyMinute()
            ->withoutOverlapping()
            ->runInBackground();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Render (comme tout hébergeur derrière un load balancer) termine le
        // TLS puis nous parle en HTTP interne : sans ceci, Laravel croit
        // chaque requête non chiffrée et génère des URLs en http:// (liens
        // de fichiers, cookies Sanctum sans l'attribut Secure).
        $middleware->trustProxies(at: '*');

        // API pure, sans route web "login" : ne jamais tenter de rediriger un
        // invité, toujours laisser l'exception JSON standard (401) répondre.
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->api(prepend: [
            SetLocale::class,
        ]);

        // Journal d'audit : TOUTE requête API, authentifiée ou non (les
        // connexions échouées comptent), y compris les opérations rejouées
        // par la synchronisation — cf. JournaliserAudit.
        $middleware->api(append: [
            JournaliserAudit::class,
        ]);

        $middleware->alias([
            // Notre middleware plutôt que celui de spatie : lui seul connaît les
            // privilèges hérités de la fonction et rend un 403 nommant le
            // privilège manquant (cf. VerifierPermission).
            'permission' => VerifierPermission::class,
            'role' => RoleMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'super_admin' => VerifierSuperAdmin::class,
            'mot_de_passe' => ExigerMotDePasseRenouvele::class,
            'tenant' => ScopeEtablissement::class,
            // Sans en-tête `Idempotency-Key` il se retire de lui-même : il ne
            // coûte donc rien aux requêtes du web, qui n'en envoient pas.
            'idempotence' => Idempotence::class,
            // Sans effet tant que `SYNC_LOCAL_REPLICA` n'est pas activé (client
            // desktop offline) : ne coûte rien au serveur distant.
            'outbox-local' => EnregistrerDansOutboxLocale::class,
            'historique-actions' => EnregistrerActionAnnulable::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                // Le `message` générique de Laravel ("The given data was
                // invalid.") ne dit rien d'exploitable : la plupart des
                // écrans n'affichent que ce champ (pas `errors`, qui reste
                // dispo pour ceux qui l'exploitent champ par champ) — sans
                // ça, l'utilisateur ne voit jamais la vraie raison du rejet.
                $premiereErreur = collect($e->errors())->flatten()->first();

                return ApiResponse::validationError($e->errors(), $premiereErreur ?? $e->getMessage());
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::unauthorized();
            }
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::notFound();
            }
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error($e->getMessage() ?: 'Erreur.', $e->getStatusCode());
            }
        });

        /*
         * Filet de sécurité : toute exception non prévue ci-dessus (une
         * contrainte SQL non validée en amont, par exemple).
         *
         * Le message réel (+ classe de l'exception et fichier:ligne) est
         * volontairement renvoyé à tout appelant, authentifié ou non, dans
         * tous les environnements (avant, uniquement en production, le temps
         * d'investiguer un bug — cf. l'incident où un libellé d'année
         * scolaire en doublon avait fait fuiter l'hôte et le port MySQL
         * jusqu'au message affiché au guichet : ce filet protège toujours
         * contre la requête brute et les valeurs liées, seuls exposés avant
         * lui). Personne n'a accès aux logs serveur pour ce projet — c'est le
         * seul canal de diagnostic disponible, il reste donc actif en
         * permanence plutôt que de retomber sur le rendu par défaut de
         * Laravel en local.
         */
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiResponse::error($e->getMessage() ?: $e::class, 500, [
                'exception' => $e::class,
                'file' => $e->getFile().':'.$e->getLine(),
            ]);
        });
    })->create();
