<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Liste déroulante Excel sur les colonnes de saisie d'une feuille de notes.
 *
 * Née d'un import de maternelle refusé en bloc : le classeur ne disait nulle
 * part ce qu'une cellule d'appréciation attendait, l'enseignante avait donc
 * écrit « 2 » pour le deuxième niveau du référentiel, et les 2880 cellules
 * sont revenues en échec. Le modèle propose désormais les valeurs plutôt que
 * de les laisser deviner.
 */
class ListeDeroulante
{
    /**
     * Excel garde la liste littérale d'une validation dans une seule chaîne :
     * au-delà de 255 caractères, le fichier s'ouvre en se plaignant. Une
     * virgule ou un guillemet dans un libellé couperait la liste au mauvais
     * endroit. Dans ces deux cas — rares, le référentiel tenant d'ordinaire en
     * trois niveaux courts — on s'abstient plutôt que de livrer un classeur
     * cassé : l'import, lui, reste tolérant.
     *
     * @param  list<string>  $valeurs
     * @param  int  $premiereLigne  première ligne de données (sous les en-têtes)
     */
    public static function appliquer(Worksheet $sheet, array $valeurs, int $premiereLigne): void
    {
        $valeurs = array_values(array_filter($valeurs, fn (?string $v) => $v !== null && trim($v) !== ''));
        $derniereLigne = $sheet->getHighestRow();

        if ($valeurs === [] || $derniereLigne < $premiereLigne) {
            return;
        }

        foreach ($valeurs as $valeur) {
            if (str_contains($valeur, ',') || str_contains($valeur, '"')) {
                return;
            }
        }

        $liste = implode(',', $valeurs);

        if (mb_strlen($liste) > 255) {
            return;
        }

        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST);
        // AVERTISSEMENT et non STOP : une appréciation saisie à la main reste
        // reconnue à l'import (libellé, émoji ou rang), la liste guide sans
        // interdire.
        $validation->setErrorStyle(DataValidation::STYLE_WARNING);
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
        $validation->setShowInputMessage(true);
        $validation->setShowErrorMessage(true);
        $validation->setPromptTitle('Appréciation');
        $validation->setPrompt('Choisissez un niveau : '.implode(' · ', $valeurs).'.');
        $validation->setErrorTitle('Appréciation inattendue');
        $validation->setError('Valeurs attendues : '.implode(', ', $valeurs).'.');
        $validation->setFormula1('"'.$liste.'"');

        $sheet->setDataValidation(
            'C'.$premiereLigne.':'.$sheet->getHighestColumn().$derniereLigne,
            $validation,
        );
    }
}
