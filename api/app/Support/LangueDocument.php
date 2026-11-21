<?php

namespace App\Support;

use App\Models\Classe;

/**
 * Ordre des deux langues sur les documents bilingues de l'établissement.
 *
 * Les bulletins portent chaque libellé en français ET en anglais. L'ordre
 * n'est pas cosmétique : la langue d'instruction de la classe doit venir en
 * premier, pour que parents et enseignants lisent d'abord ce qui les concerne.
 * Le sous-système porté par la classe tranche ; à défaut, celui de son niveau ;
 * à défaut encore, le français — la majorité du parc, et l'ordre historique
 * des documents.
 */
class LangueDocument
{
    public static function anglaisDAbord(?Classe $classe): bool
    {
        if ($classe === null) {
            return false;
        }

        $code = $classe->sousSysteme?->code ?? $classe->niveau?->sousSysteme?->code;

        // Seul le sous-système anglophone inverse l'ordre : le bilingue (BI)
        // n'a pas de langue dominante et garde donc l'ordre par défaut.
        return mb_strtoupper(trim((string) $code)) === 'EN';
    }
}
