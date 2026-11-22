<?php

namespace App\Exports;

use App\Imports\AbsenceImport;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Feuille « une classe » du modèle d'assiduité groupé
 * ({@see AbsenceModeleClassesExport}) : mêmes colonnes que le modèle d'une
 * classe seule, pour que les deux se réimportent par le même
 * {@see AbsenceImport}.
 *
 * Le titre porte l'id de la classe en préfixe (`"{id} Nom"`) : c'est lui qui
 * permet à l'import groupé de retrouver la classe même si la feuille a été
 * renommée, réordonnée ou supprimée entre le téléchargement et le renvoi.
 */
class AbsenceModeleClasseSheet extends AbsenceModeleExport implements WithColumnWidths, WithStyles, WithTitle
{
    /** @param  Collection<int, array{matricule: ?string, nom_complet:string}>  $lignes */
    public function __construct(
        Collection $lignes,
        private readonly int $classeId,
        private readonly string $nomClasse,
    ) {
        parent::__construct($lignes);
    }

    public function title(): string
    {
        return Str::limit($this->classeId.' '.Str::limit($this->nomClasse, 24, ''), 31, '');
    }

    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 32, 'C' => 20, 'D' => 22];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('A1:D1')->getFont()->setBold(true);
        $sheet->getStyle('A1:D1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8E4DA');

        return [];
    }
}
