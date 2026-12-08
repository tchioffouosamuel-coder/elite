<?php

namespace App\Exports;

use App\Services\NotePrimaireService;
use App\Services\NoteService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Classeur de notes d'un trimestre : matricule, nom complet, puis une colonne
 * par cellule à saisir — « {Volet} S{ordre} » au primaire
 * ({@see NotePrimaireService::lignesExport()}), « Note
 * S{ordre} » au secondaire ({@see NoteService::lignesExportTrimestre()}).
 * Les deux sous-systèmes partagent le même gabarit : seules les colonnes
 * changent, et l'import correspondant les relit telles quelles.
 */
class NoteClasseurExport implements FromCollection, WithHeadings, WithStyles
{
    /**
     * @param  Collection<int, array{matricule: ?string, nom_complet: string, cellules: array<string, mixed>}>  $lignes
     * @param  list<string>  $entetesCellules  ordre des colonnes « {Volet} S{ordre} », cf. lignesExport()
     * @param  list<string>  $appreciations  référentiel de la maternelle, proposé en liste déroulante
     */
    public function __construct(
        private readonly Collection $lignes,
        private readonly array $entetesCellules,
        private readonly array $appreciations = [],
    ) {}

    public function styles(Worksheet $sheet): array
    {
        ListeDeroulante::appliquer($sheet, $this->appreciations, 2);

        return [];
    }

    public function headings(): array
    {
        return ['Matricule', 'Nom complet', ...$this->entetesCellules];
    }

    public function collection(): Collection
    {
        return $this->lignes->map(fn (array $l) => [
            $l['matricule'],
            $l['nom_complet'],
            ...array_map(fn (string $cle) => $l['cellules'][$cle] ?? null, $this->entetesCellules),
        ]);
    }
}
