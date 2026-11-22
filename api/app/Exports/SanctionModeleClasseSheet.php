<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Feuille « une classe » du modèle de sanctions : les élèves sont déjà
 * listés, seules les colonnes de la sanction restent à remplir — une ligne
 * laissée sans type est ignorée à l'import, et une ligne peut être dupliquée
 * pour un élève sanctionné deux fois.
 *
 * Le titre porte l'id de la classe en préfixe, comme
 * {@see AbsenceModeleClasseSheet}.
 */
class SanctionModeleClasseSheet implements FromCollection, WithColumnWidths, WithHeadings, WithStyles, WithTitle
{
    /** @param  Collection<int, array{matricule: ?string, nom_complet:string}>  $lignes */
    public function __construct(
        private readonly Collection $lignes,
        private readonly int $classeId,
        private readonly string $nomClasse,
    ) {}

    public function title(): string
    {
        return Str::limit($this->classeId.' '.Str::limit($this->nomClasse, 24, ''), 31, '');
    }

    public function headings(): array
    {
        return ['Matricule', 'Nom complet', 'Type', 'Durée (jours)', 'Date', 'Motif', 'Commentaire'];
    }

    public function collection(): Collection
    {
        return $this->lignes->map(fn (array $l) => [$l['matricule'], $l['nom_complet'], null, null, null, null, null]);
    }

    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 30, 'C' => 22, 'D' => 10, 'E' => 14, 'F' => 40, 'G' => 30];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('A1:G1')->getFont()->setBold(true);
        $sheet->getStyle('A1:G1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8E4DA');

        return [];
    }
}
