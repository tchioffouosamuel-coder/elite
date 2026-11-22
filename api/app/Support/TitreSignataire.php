<?php

namespace App\Support;

use App\Models\School;
use App\Models\Setting;

/**
 * Titre du signataire des documents officiels d'un établissement.
 *
 * Au secondaire les documents sont signés du chef d'établissement ; en
 * maternelle et au primaire c'est la directrice qui tient l'école et qui
 * signe, l'intitulé « Chef d'Établissement » n'y existant pas.
 *
 * Le réglage `chef_etablissement_titre` prime sur ces deux valeurs : un
 * établissement dont le signataire est un homme, ou qui emploie un autre
 * intitulé, l'écrit une fois dans ses paramètres. Le titre hérité de
 * l'ancien défaut du catalogue est ignoré : il a été enregistré avant que
 * ce réglage ne serve à quoi que ce soit, et le laisser primer rendrait la
 * distinction maternelle/primaire inopérante là où il traîne en base.
 */
class TitreSignataire
{
    /** Ancien défaut du catalogue, enregistré tel quel chez des écoles qui n'ont jamais choisi de titre. */
    private const DEFAUT_HERITE = "Le Chef d'Établissement";

    public static function fr(?School $school): string
    {
        $regle = $school !== null
            ? trim((string) Setting::get($school->id, 'chef_etablissement_titre'))
            : '';

        if ($regle !== '' && $regle !== self::DEFAUT_HERITE) {
            return $regle;
        }

        return self::estPreScolaireOuPrimaire($school) ? 'La Directrice' : self::DEFAUT_HERITE;
    }

    /**
     * Pendant anglais du titre. `$article` vaut false là où le document
     * compose déjà l'article ou n'en met pas (cellules de tableau étroites).
     */
    public static function en(?School $school, bool $article = true): string
    {
        $titre = self::estPreScolaireOuPrimaire($school) ? 'Head Teacher' : 'Principal';

        return $article ? 'The '.$titre : $titre;
    }

    /** « La Directrice / The Head Teacher » — pour les documents d'une seule ligne (reçu de caisse). */
    public static function bilingue(?School $school): string
    {
        return self::fr($school).' / '.self::en($school);
    }

    private static function estPreScolaireOuPrimaire(?School $school): bool
    {
        return in_array($school?->type, ['maternelle', 'primaire'], true);
    }
}
