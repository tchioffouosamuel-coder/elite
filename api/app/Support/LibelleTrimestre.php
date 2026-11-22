<?php

namespace App\Support;

use App\Models\Trimestre;

/**
 * Libellé d'un trimestre tel qu'il doit s'imprimer sur un document.
 *
 * En base, un trimestre s'appelle « Trimestre 1 » : commode pour une liste
 * déroulante, mais ce n'est l'usage ni en français (« 1er Trimestre ») ni en
 * anglais (« First Term », et surtout pas « Trimestre 1 marks summary »
 * comme l'affichaient les documents bilingues). Le rang vient de la colonne
 * `ordre` ; à défaut, du chiffre contenu dans le libellé.
 *
 * Un établissement qui a renommé ses trimestres sans y laisser de chiffre
 * garde son intitulé tel quel : il a choisi ce mot, le document le respecte.
 */
class LibelleTrimestre
{
    private const FR = [1 => '1er Trimestre', 2 => '2e Trimestre', 3 => '3e Trimestre', 4 => '4e Trimestre'];

    private const EN = [1 => 'First Term', 2 => 'Second Term', 3 => 'Third Term', 4 => 'Fourth Term'];

    /** @param Trimestre|array{libelle?:string, ordre?:int}|string|null $trimestre */
    public static function fr(Trimestre|array|string|null $trimestre): string
    {
        $rang = self::rang($trimestre);

        return $rang !== null ? (self::FR[$rang] ?? $rang.'e Trimestre') : self::brut($trimestre);
    }

    /** @param Trimestre|array{libelle?:string, ordre?:int}|string|null $trimestre */
    public static function en(Trimestre|array|string|null $trimestre): string
    {
        $rang = self::rang($trimestre);

        return $rang !== null ? (self::EN[$rang] ?? 'Term '.$rang) : self::brut($trimestre);
    }

    /** Rang du trimestre : la colonne `ordre` si elle est renseignée, sinon le chiffre du libellé. */
    private static function rang(Trimestre|array|string|null $trimestre): ?int
    {
        $ordre = $trimestre instanceof Trimestre
            ? $trimestre->ordre
            : (is_array($trimestre) ? ($trimestre['ordre'] ?? null) : null);

        if ($ordre !== null && (int) $ordre > 0) {
            return (int) $ordre;
        }

        return preg_match('/(\d+)/', self::brut($trimestre), $m) ? (int) $m[1] : null;
    }

    private static function brut(Trimestre|array|string|null $trimestre): string
    {
        if ($trimestre instanceof Trimestre) {
            return (string) $trimestre->libelle;
        }

        if (is_array($trimestre)) {
            return (string) ($trimestre['libelle'] ?? '');
        }

        return (string) $trimestre;
    }
}
