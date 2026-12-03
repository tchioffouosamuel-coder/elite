<?php

namespace Tests\Feature;

use App\Exports\ListeDeroulante;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/**
 * Le classeur de maternelle ne disait nulle part ce qu'une cellule
 * d'appréciation attendait : l'enseignante y écrivait son propre code et
 * l'import rendait des milliers d'échecs. Le modèle propose désormais les
 * niveaux du référentiel plutôt que de les laisser deviner.
 */
class ListeDeroulanteAppreciationsTest extends TestCase
{
    private function feuille(int $lignesDeDonnees = 2, int $colonnes = 4): Worksheet
    {
        $feuille = (new Spreadsheet)->getActiveSheet();

        for ($ligne = 1; $ligne <= $lignesDeDonnees + 1; $ligne++) {
            for ($colonne = 1; $colonne <= $colonnes; $colonne++) {
                $feuille->setCellValueByColumnAndRow($colonne, $ligne, 'x');
            }
        }

        return $feuille;
    }

    public function test_la_liste_couvre_les_colonnes_de_saisie(): void
    {
        $feuille = $this->feuille();

        ListeDeroulante::appliquer($feuille, ['Acquis', "En cours d'acquisition", 'Non acquis'], 2);

        $validation = $feuille->getDataValidation('C2:D3');

        $this->assertSame(DataValidation::TYPE_LIST, $validation->getType());
        $this->assertSame('"Acquis,En cours d\'acquisition,Non acquis"', $validation->getFormula1());
        $this->assertTrue($validation->getShowDropDown());
        // Avertissement, pas blocage : une saisie manuelle reste reconnue à
        // l'import (libellé, émoji ou rang).
        $this->assertSame(DataValidation::STYLE_WARNING, $validation->getErrorStyle());
    }

    public function test_aucune_liste_hors_maternelle(): void
    {
        $feuille = $this->feuille();

        ListeDeroulante::appliquer($feuille, [], 2);

        $this->assertSame([], $feuille->getDataValidationCollection());
    }

    public function test_aucune_liste_sans_ligne_de_donnees(): void
    {
        $feuille = $this->feuille(lignesDeDonnees: 0);

        ListeDeroulante::appliquer($feuille, ['Acquis'], 2);

        $this->assertSame([], $feuille->getDataValidationCollection());
    }

    /**
     * Excel coupe la liste littérale sur les virgules et la refuse au-delà de
     * 255 caractères : dans ces deux cas, mieux vaut un classeur sans liste
     * qu'un classeur qui s'ouvre en se plaignant.
     */
    public function test_un_referentiel_impossible_a_ecrire_ne_casse_pas_le_classeur(): void
    {
        $avecVirgule = $this->feuille();
        ListeDeroulante::appliquer($avecVirgule, ['Acquis, enfin', 'Non acquis'], 2);
        $this->assertSame([], $avecVirgule->getDataValidationCollection());

        $tropLong = $this->feuille();
        ListeDeroulante::appliquer($tropLong, array_fill(0, 20, str_repeat('a', 20)), 2);
        $this->assertSame([], $tropLong->getDataValidationCollection());
    }
}
