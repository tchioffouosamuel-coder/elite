<?php

namespace App\Exports;

use App\Models\Classe;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Modèle de saisie groupée des sanctions : une feuille de calcul par classe
 * (élèves déjà listés) suivie d'une feuille d'aide, à remplir hors ligne puis
 * réimporter en un seul envoi — cf. `SanctionController::import()`.
 */
class SanctionModeleExport implements WithMultipleSheets
{
    /**
     * @param  Collection<int, Classe>  $classes
     * @param  callable(Classe): Collection<int, array{matricule: ?string, nom_complet:string}>  $lignesPourClasse
     */
    public function __construct(
        private readonly Collection $classes,
        private readonly mixed $lignesPourClasse,
    ) {}

    public function sheets(): array
    {
        return [
            ...$this->classes
                ->map(fn (Classe $classe) => new SanctionModeleClasseSheet(
                    ($this->lignesPourClasse)($classe),
                    $classe->id,
                    $classe->nom,
                ))
                ->all(),
            new SanctionModeleAideSheet,
        ];
    }
}
