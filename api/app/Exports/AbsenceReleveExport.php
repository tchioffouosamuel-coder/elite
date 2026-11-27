<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Relevé d'assiduité d'une classe sur un trimestre — l'état réel, par
 * opposition au modèle vide de {@see AbsenceModeleExport}, qui ne sert qu'à
 * préparer un import.
 *
 * Vaut pour tous les niveaux : le secondaire compte des heures, le primaire
 * et la maternelle des journées déduites des appels (cf.
 * {@see \App\Services\DisciplineService::grille()}). L'unité est donc portée
 * par les en-têtes plutôt que présumée, et la colonne « Origine » dit si la
 * ligne vient du calcul ou d'une correction saisie par le Surveillant
 * Général — sans quoi un écart avec la feuille d'appel resterait inexplicable
 * à la lecture.
 */
class AbsenceReleveExport implements FromCollection, WithHeadings, WithTitle
{
    /**
     * @param  Collection<int, array{nom_complet:string, unite:string, justifiees:float, non_justifiees:float, calculee:bool}>  $lignes
     */
    public function __construct(
        private readonly Collection $lignes,
        private readonly string $nomClasse,
        private readonly string $unite,
    ) {}

    public function title(): string
    {
        // Excel refuse les feuilles de plus de 31 caractères et plusieurs
        // signes de ponctuation dans un nom d'onglet.
        return mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $this->nomClasse) ?? 'Classe', 0, 31);
    }

    public function headings(): array
    {
        $unite = $this->unite === 'jours' ? 'Jours' : 'Heures';

        return ['Matricule', 'Nom complet', $unite.' justifiés', $unite.' non justifiés', 'Total', 'Origine'];
    }

    public function collection(): Collection
    {
        return $this->lignes->map(fn (array $l) => [
            $l['matricule'] ?? null,
            $l['nom_complet'],
            $l['justifiees'],
            $l['non_justifiees'],
            $l['justifiees'] + $l['non_justifiees'],
            $l['calculee'] ? 'Calculé depuis les appels' : 'Correction manuelle',
        ]);
    }
}
