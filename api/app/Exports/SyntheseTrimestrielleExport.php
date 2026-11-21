<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Classeur de la synthèse trimestrielle : le même tableau que le PDF, mais
 * les volets du primaire dépliés et les notes de séquence réinscriptibles.
 *
 * Deux lignes d'en-tête — la matière (avec son identifiant entre crochets,
 * qui est ce que relit l'import) puis la sous-colonne. Les colonnes calculées
 * (totaux de séquence, trimestre, moyennes) sont grisées et verrouillées :
 * l'import les ignore de toute façon, autant que le fichier le dise de
 * lui-même plutôt que de laisser corriger une case sans effet.
 */
class SyntheseTrimestrielleExport extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithStyles, WithTitle
{
    private const FOND_ENTETE = 'E8E4DA';

    private const FOND_CALCULE = 'F1F1EE';

    private const FOND_MOYENNE = 'DCE8F8';

    /** Colonnes d'identification, répétées en tête de chaque ligne. */
    private const COLONNES_FIXES = 3;

    public function __construct(private readonly array $donnees) {}

    public function title(): string
    {
        $nom = $this->donnees['classe']->nom.' - '.$this->donnees['trimestre']->libelle;

        return mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/u', '-', $nom), 0, 31);
    }

    public function array(): array
    {
        [$groupes, $colonnes] = $this->entetes();

        $lignes = [];
        foreach ($this->donnees['eleves'] as $eleve) {
            $ligne = [$eleve['numero'], $eleve['matricule'], $eleve['nom_complet']];

            foreach ($this->donnees['unites'] as $unite) {
                foreach ($unite['colonnes'] as $colonne) {
                    $ligne[] = $eleve['valeurs'][$unite['id']][$colonne['cle']] ?? null;
                }
            }

            foreach ($this->donnees['colonnes_moyenne'] as $colonne) {
                $ligne[] = $eleve['moyennes'][$colonne['cle']] ?? null;
            }

            $lignes[] = $ligne;
        }

        return [$groupes, $colonnes, ...$lignes];
    }

    /**
     * Ligne 1 : l'unité, posée sur sa première sous-colonne (les suivantes
     * restent vides, elles seront fusionnées). Ligne 2 : les sous-colonnes.
     *
     * @return array{0: list<?string>, 1: list<?string>}
     */
    private function entetes(): array
    {
        $groupes = ['N°', 'Matricule', 'Nom complet'];
        $colonnes = [null, null, null];

        foreach ($this->donnees['unites'] as $unite) {
            foreach ($unite['colonnes'] as $i => $colonne) {
                // L'identifiant entre crochets est la seule chose qui lie la
                // colonne à son affectation : un intitulé renommé à la main
                // n'y change rien, mais l'effacer rend le bloc illisible.
                $groupes[] = $i === 0 ? "{$unite['libelle']} [{$unite['id']}]" : null;
                $colonnes[] = $colonne['libelle'];
            }
        }

        foreach ($this->donnees['colonnes_moyenne'] as $i => $colonne) {
            $groupes[] = $i === 0 ? 'Moyenne' : null;
            $colonnes[] = $colonne['libelle'];
        }

        return [$groupes, $colonnes];
    }

    /**
     * Plan des colonnes de données : pour chaque index (1-indexé), si elle se
     * corrige et où commence son groupe.
     *
     * @return list<array{index:int, saisissable:bool, debut_groupe:bool, moyenne:bool}>
     */
    private function plan(): array
    {
        $plan = [];
        $index = self::COLONNES_FIXES;

        foreach ($this->donnees['unites'] as $unite) {
            foreach ($unite['colonnes'] as $i => $colonne) {
                $plan[] = ['index' => ++$index, 'saisissable' => $colonne['saisissable'],
                    'debut_groupe' => $i === 0, 'moyenne' => false];
            }
        }

        foreach ($this->donnees['colonnes_moyenne'] as $i => $colonne) {
            $plan[] = ['index' => ++$index, 'saisissable' => false, 'debut_groupe' => $i === 0, 'moyenne' => true];
        }

        return $plan;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        // Matricules à zéro initial et noms commençant par « = » restent du
        // texte, jamais un nombre tronqué ni une formule.
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnWidths(): array
    {
        return ['A' => 5, 'B' => 16, 'C' => 32];
    }

    public function styles(Worksheet $sheet): array
    {
        $plan = $this->plan();
        $derniereColonne = Coordinate::stringFromColumnIndex(self::COLONNES_FIXES + count($plan));
        $derniereLigne = max($sheet->getHighestRow(), 3);

        $sheet->freezePane('D3');
        $sheet->getStyle("A1:{$derniereColonne}2")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$derniereColonne}2")->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::FOND_ENTETE);
        $sheet->getStyle("A1:{$derniereColonne}2")->getAlignment()->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(34);

        foreach (['A', 'B', 'C'] as $colonne) {
            $sheet->mergeCells("{$colonne}1:{$colonne}2");
        }

        $this->fusionnerGroupes($sheet, $plan, $derniereColonne);

        foreach ($plan as $colonne) {
            $lettre = Coordinate::stringFromColumnIndex($colonne['index']);
            $sheet->getColumnDimension($lettre)->setWidth(8);
            $sheet->getStyle("{$lettre}3:{$lettre}{$derniereLigne}")
                ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            if ($colonne['saisissable']) {
                // Seules les cases corrigeables restent déverrouillées : la
                // feuille est protégée juste en dessous.
                $sheet->getStyle("{$lettre}3:{$lettre}{$derniereLigne}")->getProtection()
                    ->setLocked(Protection::PROTECTION_UNPROTECTED);

                continue;
            }

            $sheet->getStyle("{$lettre}3:{$lettre}{$derniereLigne}")->getFill()
                ->setFillType(Fill::FILL_SOLID)->getStartColor()
                ->setRGB($colonne['moyenne'] ? self::FOND_MOYENNE : self::FOND_CALCULE);
        }

        // Protection sans mot de passe : elle signale ce qui se corrige sans
        // jamais enfermer qui que ce soit (Révision ▸ Ôter la protection).
        $sheet->getProtection()->setSheet(true);
        $sheet->getStyle("A3:C{$derniereLigne}")->getProtection()
            ->setLocked(Protection::PROTECTION_PROTECTED);

        return [];
    }

    /**
     * Fusionne l'intitulé de chaque unité sur toutes ses sous-colonnes, pour
     * que la ligne 1 se lise comme un bandeau de matières.
     *
     * @param  list<array{index:int, saisissable:bool, debut_groupe:bool, moyenne:bool}>  $plan
     */
    private function fusionnerGroupes(Worksheet $sheet, array $plan, string $derniereColonne): void
    {
        $debut = null;

        foreach ([...$plan, null] as $colonne) {
            if ($colonne !== null && ! $colonne['debut_groupe']) {
                continue;
            }

            $fin = ($colonne['index'] ?? Coordinate::columnIndexFromString($derniereColonne) + 1) - 1;
            if ($debut !== null && $fin > $debut) {
                $sheet->mergeCells(Coordinate::stringFromColumnIndex($debut).'1:'.Coordinate::stringFromColumnIndex($fin).'1');
            }

            $debut = $colonne['index'] ?? null;
        }
    }
}
