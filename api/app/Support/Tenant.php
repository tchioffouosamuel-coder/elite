<?php

namespace App\Support;

/**
 * Point d'accès au périmètre école résolu par ScopeEtablissement pour la
 * requête courante. `schoolId()` reste un unique id (jamais null en dehors
 * du mode agrégé du super admin) pour ne pas casser le code existant ;
 * `schoolIds()` porte la liste — un seul id pour un compte normal ou un
 * super admin en mode "focus", tous les ids du complexe en mode agrégé.
 */
class Tenant
{
    public static function schoolId(): ?int
    {
        return app('tenant.school_id');
    }

    /**
     * Pose le périmètre hors d'une requête HTTP.
     *
     * `ScopeEtablissement` le résout depuis l'en-tête et le compte connecté,
     * mais un travail de file d'attente n'a ni l'un ni l'autre : sans ce
     * point d'entrée, `schoolIds()` n'aurait rien à lire et les requêtes
     * scopées ne verraient aucune donnée. L'appelant doit donc dire de quel
     * établissement relève ce qu'il fabrique — ici, celui du document
     * demandé, et pas un autre.
     *
     * @param  list<int>  $schoolIds
     */
    public static function poser(array $schoolIds): void
    {
        $schoolIds = array_values(array_unique(array_map('intval', $schoolIds)));
        $premier = $schoolIds[0] ?? null;

        // bind() plutôt qu'instance(), pour la même raison que dans
        // ScopeEtablissement : une valeur nulle serait ensuite introuvable.
        app()->bind('tenant.school_id', fn () => $premier);
        app()->bind('tenant.school_ids', fn () => $schoolIds);
        app()->bind('tenant.is_aggregate', fn () => count($schoolIds) > 1);
        app()->bind('tenant.niveau_id', fn () => null);
    }

    /** @return list<int> */
    public static function schoolIds(): array
    {
        return app('tenant.school_ids');
    }

    public static function isAggregate(): bool
    {
        return (bool) app('tenant.is_aggregate');
    }

    /**
     * École à assigner à une donnée créée. En mode agrégé (super admin sans
     * X-School-Id ni école précisée), deviner serait arbitraire : on exige
     * alors un `school_id` explicite plutôt que de choisir à sa place.
     */
    public static function resolveWriteSchoolId(?int $requested): int
    {
        if ($requested !== null) {
            abort_unless(in_array($requested, self::schoolIds(), true), 403, "Cet établissement n'est pas accessible à votre compte.");

            return $requested;
        }

        abort_if(self::isAggregate(), 422, "Veuillez préciser l'établissement.");

        return self::schoolId();
    }
}
