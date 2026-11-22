<?php

namespace App\Exports;

use App\Models\Sanction;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Dernière feuille du modèle de sanctions : les valeurs acceptées par
 * l'import, écrites noir sur blanc dans le classeur lui-même — sans quoi
 * « Type » se remplit au jugé et la moitié des lignes revient en erreur.
 *
 * L'import ne lit que les feuilles dont le titre commence par un id de
 * classe : celle-ci est ignorée d'office.
 */
class SanctionModeleAideSheet implements FromArray, WithColumnWidths, WithStyles, WithTitle
{
    public function title(): string
    {
        return 'Aide';
    }

    public function array(): array
    {
        $lignes = [
            ['Comment remplir ce classeur'],
            [null],
            ['Une feuille par classe. Remplissez uniquement les lignes des élèves sanctionnés.'],
            ["Une ligne sans « Type » est ignorée : laisser les autres élèves tels quels n'efface rien."],
            ['Un élève sanctionné deux fois ? Recopiez sa ligne (matricule + nom) juste en dessous.'],
            [null],
            ['Colonne', 'Valeurs acceptées'],
            ['Matricule', "Le matricule de l'élève, tel qu'il figure déjà dans la colonne (ne pas le modifier)."],
            ['Type', 'Un des codes ci-dessous, ou son libellé français.'],
            ['Durée (jours)', 'Nombre de jours — obligatoire pour une exclusion temporaire, à laisser vide sinon.'],
            ['Date', "Date de la sanction, au format JJ/MM/AAAA ou AAAA-MM-JJ. Vide = aujourd'hui."],
            ['Motif', 'Obligatoire, 10 caractères minimum.'],
            ['Commentaire', 'Facultatif.'],
            [null],
            ['Code', 'Libellé'],
        ];

        foreach (Sanction::LIBELLES_TYPES as $code => $libelle) {
            $lignes[] = [$code, $libelle];
        }

        $lignes[] = [null];
        $lignes[] = ['Les sanctions importées arrivent « en attente » : elles restent à confirmer ou à annuler par le conseil de discipline.'];

        return $lignes;
    }

    public function columnWidths(): array
    {
        return ['A' => 22, 'B' => 90];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->getStyle('A7:B7')->getFont()->setBold(true);
        $sheet->getStyle('A15:B15')->getFont()->setBold(true);

        return [];
    }
}
