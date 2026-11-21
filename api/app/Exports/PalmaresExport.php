<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

class PalmaresExport implements FromCollection, ShouldAutoSize, WithHeadings
{
    /**
     * @param  bool  $avecEcole  ajoute la colonne « École » quand le palmarès
     *                           couvre plusieurs établissements du complexe —
     *                           sans elle, deux classes homonymes de cycles
     *                           différents seraient indiscernables.
     */
    public function __construct(private readonly Collection $rows, private readonly bool $avecEcole = false) {}

    public function collection(): Collection
    {
        return $this->rows->values()->map(fn ($row, $i) => [
            $i + 1,
            $row['eleve']->nom_complet,
            ...($this->avecEcole ? [$row['eleve']->classe?->school?->name] : []),
            $row['eleve']->classe?->nom,
            number_format($row['moyenne'], 2),
        ]);
    }

    public function headings(): array
    {
        return $this->avecEcole
            ? ['#', 'Élève', 'École', 'Classe', 'Moyenne']
            : ['#', 'Élève', 'Classe', 'Moyenne'];
    }
}
