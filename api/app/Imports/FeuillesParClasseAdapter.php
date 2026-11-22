<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Distribue chaque feuille d'un classeur « une feuille par classe » vers
 * l'import de la classe qui lui correspond, retrouvée par l'id en préfixe du
 * titre de la feuille (cf. `AbsenceModeleClasseSheet::title()`). Même
 * mécanique que {@see ProgressionImportClasseAdapter}, en partagé entre
 * l'assiduité et les sanctions.
 *
 * Une feuille absente du tableau (feuille d'aide, classe hors périmètre,
 * onglet ajouté à la main) est simplement ignorée par maatwebsite.
 */
class FeuillesParClasseAdapter implements WithMultipleSheets
{
    /** @param  array<int, object>  $imports  indexés par position de feuille (0-based) */
    public function __construct(private readonly array $imports) {}

    public function sheets(): array
    {
        return $this->imports;
    }
}
