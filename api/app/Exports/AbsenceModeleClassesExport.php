<?php

namespace App\Exports;

use App\Models\Classe;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Modèle d'assiduité de tout l'établissement : une feuille de calcul par
 * classe, matricules et noms déjà remplis, heures à saisir — rempli hors
 * ligne puis réimporté en un seul envoi
 * (cf. `AbsenceController::importClasses()`) plutôt que classe par classe.
 */
class AbsenceModeleClassesExport implements WithMultipleSheets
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
        return $this->classes
            ->map(fn (Classe $classe) => new AbsenceModeleClasseSheet(
                ($this->lignesPourClasse)($classe),
                $classe->id,
                $classe->nom,
            ))
            ->all();
    }
}
