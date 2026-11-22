<?php

namespace App\Exports;

use App\Models\Appreciation;
use App\Support\LibelleTrimestre;
use App\Support\Pdf\EnTeteHtml;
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

    private const FOND_RANG = 'F7E3CC';

    /** Colonnes d'identification, répétées en tête de chaque ligne. */
    private const COLONNES_FIXES = 3;

    public function __construct(private readonly array $donnees) {}

    /**
     * Nombre de lignes du cartouche, cartouche compris la ligne vide qui le
     * détache de la grille — variable, puisque la maternelle y ajoute la
     * légende de ses niveaux. Tous les calculs de style partent de là.
     *
     * L'import, lui, ne compte pas ces lignes : il repère l'en-tête du
     * tableau à son contenu (cf. SyntheseTrimestrielleService::isolerEntetes()),
     * et un cartouche plus haut ou plus court ne le gêne pas.
     */
    private function lignesCartouche(): int
    {
        return count($this->cartouche());
    }

    public function title(): string
    {
        $nom = $this->donnees['classe']->nom.' - '.LibelleTrimestre::fr($this->donnees['trimestre']);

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

            foreach ($this->donnees['colonnes_rang'] as $colonne) {
                $ligne[] = $eleve['rangs'][$colonne['cle']] ?? null;
            }

            $lignes[] = $ligne;
        }

        return [...$this->cartouche(), $groupes, $colonnes, ...$lignes];
    }

    /**
     * Cartouche d'en-tête, sur autant de lignes d'une seule cellule
     * (fusionnée à l'affichage). L'en-tête riche des paramètres est aplati en
     * texte : une cellule Excel ne rend pas de HTML.
     *
     * En maternelle, une ligne de plus porte la légende des niveaux : les
     * cases du tableau ne contiennent qu'un chiffre, et c'est cette ligne qui
     * dit ce que 3, 2 et 1 veulent dire.
     *
     * @return list<list<?string>>
     */
    private function cartouche(): array
    {
        $school = $this->donnees['school'];
        $classe = $this->donnees['classe'];

        $contexte = implode('  ·  ', array_filter([
            'Classe : '.$classe->nom,
            'Année scolaire : '.($this->donnees['annee']?->libelle ?? '—'),
            'Effectif : '.count($this->donnees['eleves']),
        ]));

        return array_values(array_filter([
            [EnTeteHtml::texte($school->header_fr) ?: (string) $school->name],
            [EnTeteHtml::texte($school->header_en) ?: (string) $school->name],
            ['Synthèse des notes — '.LibelleTrimestre::fr($this->donnees['trimestre']).'  ·  '.$contexte],
            $this->legendeNiveaux(),
            [null],
        ]));
    }

    /**
     * Légende de la maternelle : « 3 = 🙂 Acquis · 2 = 😐 … ». Le chiffre
     * d'abord, puisque c'est lui qui est dans les cases ; l'émoji ensuite,
     * parce que c'est lui que l'enseignante coche à l'écran et reconnaît sur
     * le bulletin.
     *
     * @return list<?string>|null
     */
    private function legendeNiveaux(): ?array
    {
        if (empty($this->donnees['maternelle'])) {
            return null;
        }

        $legende = collect($this->donnees['appreciations'])
            ->map(function (array $niveau) {
                $emoji = $niveau['emoji'] ? Appreciation::nettoyerEmoji($niveau['emoji']).' ' : '';

                return "{$niveau['numero']} = {$emoji}{$niveau['label_fr']}";
            })
            ->implode('  ·  ');

        return ["Niveaux d'appréciation : ".$legende.'  —  une case vide signifie « non évalué ».'];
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

        foreach ($this->donnees['colonnes_rang'] as $i => $colonne) {
            $groupes[] = $i === 0 ? 'Rang' : null;
            $colonnes[] = $colonne['libelle'];
        }

        return [$groupes, $colonnes];
    }

    /**
     * Plan des colonnes de données : pour chaque index (1-indexé), si elle se
     * corrige et où commence son groupe.
     *
     * @return list<array{index:int, saisissable:bool, debut_groupe:bool, fond: ?string}>
     */
    private function plan(): array
    {
        $plan = [];
        $index = self::COLONNES_FIXES;

        foreach ($this->donnees['unites'] as $unite) {
            foreach ($unite['colonnes'] as $i => $colonne) {
                $plan[] = ['index' => ++$index, 'saisissable' => $colonne['saisissable'],
                    'debut_groupe' => $i === 0, 'fond' => $colonne['rang'] ? self::FOND_RANG : self::FOND_CALCULE];
            }
        }

        foreach ($this->donnees['colonnes_moyenne'] as $i => $colonne) {
            $plan[] = ['index' => ++$index, 'saisissable' => false, 'debut_groupe' => $i === 0, 'fond' => self::FOND_MOYENNE];
        }

        foreach ($this->donnees['colonnes_rang'] as $i => $colonne) {
            $plan[] = ['index' => ++$index, 'saisissable' => false, 'debut_groupe' => $i === 0, 'fond' => self::FOND_RANG];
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

        // Le tableau commence sous le cartouche : ses deux lignes d'en-tête,
        // puis les données.
        $groupes = $this->lignesCartouche() + 1;
        $sousColonnes = $groupes + 1;
        $premiereDonnee = $sousColonnes + 1;
        $derniereLigne = max($sheet->getHighestRow(), $premiereDonnee);

        $this->stylerCartouche($sheet, $derniereColonne);

        $sheet->freezePane('D'.$premiereDonnee);
        $sheet->getStyle("A{$groupes}:{$derniereColonne}{$sousColonnes}")->getFont()->setBold(true);
        $sheet->getStyle("A{$groupes}:{$derniereColonne}{$sousColonnes}")->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::FOND_ENTETE);
        $sheet->getStyle("A{$groupes}:{$derniereColonne}{$sousColonnes}")->getAlignment()->setWrapText(true)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension($groupes)->setRowHeight(34);

        foreach (['A', 'B', 'C'] as $colonne) {
            $sheet->mergeCells("{$colonne}{$groupes}:{$colonne}{$sousColonnes}");
        }

        $this->fusionnerGroupes($sheet, $plan, $derniereColonne, $groupes);

        foreach ($plan as $colonne) {
            $lettre = Coordinate::stringFromColumnIndex($colonne['index']);
            $sheet->getColumnDimension($lettre)->setWidth(8);
            $sheet->getStyle("{$lettre}{$premiereDonnee}:{$lettre}{$derniereLigne}")
                ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            if ($colonne['saisissable']) {
                // Seules les cases corrigeables restent déverrouillées : la
                // feuille est protégée juste en dessous.
                $sheet->getStyle("{$lettre}{$premiereDonnee}:{$lettre}{$derniereLigne}")->getProtection()
                    ->setLocked(Protection::PROTECTION_UNPROTECTED);

                continue;
            }

            $sheet->getStyle("{$lettre}{$premiereDonnee}:{$lettre}{$derniereLigne}")->getFill()
                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($colonne['fond']);
        }

        // Protection sans mot de passe : elle signale ce qui se corrige sans
        // jamais enfermer qui que ce soit (Révision ▸ Ôter la protection).
        $sheet->getProtection()->setSheet(true);
        $sheet->getStyle("A{$premiereDonnee}:C{$derniereLigne}")->getProtection()
            ->setLocked(Protection::PROTECTION_PROTECTED);

        return [];
    }

    /** Cartouche : une bande pleine largeur par ligne, le titre détaché du reste. */
    private function stylerCartouche(Worksheet $sheet, string $derniereColonne): void
    {
        for ($ligne = 1; $ligne <= $this->lignesCartouche(); $ligne++) {
            $sheet->mergeCells("A{$ligne}:{$derniereColonne}{$ligne}");
            $sheet->getStyle("A{$ligne}")->getAlignment()->setWrapText(true)
                ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        }

        // Les deux premières lignes portent l'en-tête de l'établissement, la
        // troisième le titre du document : seule celle-ci est mise en avant.
        $sheet->getStyle('A1:A2')->getFont()->setSize(10);
        $sheet->getStyle('A3')->getFont()->setBold(true)->setSize(12);
        $sheet->getRowDimension(1)->setRowHeight(-1);
        $sheet->getRowDimension(2)->setRowHeight(-1);
    }

    /**
     * Fusionne l'intitulé de chaque unité sur toutes ses sous-colonnes, pour
     * que la ligne 1 se lise comme un bandeau de matières.
     *
     * @param  list<array{index:int, saisissable:bool, debut_groupe:bool, moyenne:bool}>  $plan
     * @param  int  $ligne  ligne du bandeau des unités, décalée par le cartouche
     */
    private function fusionnerGroupes(Worksheet $sheet, array $plan, string $derniereColonne, int $ligne): void
    {
        $debut = null;

        foreach ([...$plan, null] as $colonne) {
            if ($colonne !== null && ! $colonne['debut_groupe']) {
                continue;
            }

            $fin = ($colonne['index'] ?? Coordinate::columnIndexFromString($derniereColonne) + 1) - 1;
            if ($debut !== null && $fin > $debut) {
                $sheet->mergeCells(Coordinate::stringFromColumnIndex($debut).$ligne.':'.Coordinate::stringFromColumnIndex($fin).$ligne);
            }

            $debut = $colonne['index'] ?? null;
        }
    }
}
