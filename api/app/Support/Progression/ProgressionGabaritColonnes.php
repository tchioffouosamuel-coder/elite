<?php

namespace App\Support\Progression;

/**
 * Colonnes de la fiche de progression, dans l'ordre du gabarit de
 * l'établissement — source unique pour le modèle Excel téléchargeable
 * (`ProgressionModeleMatiereSheet`), afin que les en-têtes générés soient
 * relus sans erreur par `ProgressionImport` (dont la table `COLONNES` fixe le
 * texte attendu, une fois normalisé).
 *
 * Les en-têtes sont bilingues (« Thème / Topic ») : l'établissement tient les
 * deux sous-systèmes, et le même classeur passe d'un enseignant francophone à
 * un anglophone sans être retraduit. Les fiches déjà remplies au format
 * anglais seul restent importables — `ProgressionImport::COLONNES` connaît
 * les trois écritures (anglaise, française, bilingue).
 *
 * Les libellés diffèrent parfois de ceux, plus courts, du PDF
 * (`ProgressionFicheGenerator::colonnesPour()`) : celui-ci n'a qu'à tenir
 * dans une cellule imprimée, quand celui-ci doit surtout survivre à
 * l'aller-retour import.
 */
class ProgressionGabaritColonnes
{
    /** @return array<string, string> champ du modèle => en-tête affiché */
    public static function pour(string $cycle): array
    {
        $communes1 = [
            'semaine' => 'Semaine / Week',
            'date_prevue' => 'Date prévue / Date Planned',
            'date_realisee' => 'Date réalisée / Date Taught',
            'duree' => $cycle === 'secondaire' ? 'Périodes / Periods' : 'Durée / Duration',
            'topic' => 'Thème / Topic',
            'sous_topic' => 'Sous-thème / Sub-topic',
        ];

        $specifique = $cycle === 'secondaire' ? [] : ['competence' => 'Compétence / Competency'];

        $communes2 = [
            'expected_learning_outcomes' => "Objectifs d'apprentissage / Learning Outcomes",
            'entry_behaviour' => 'Prérequis / Entry Behaviour',
            'teaching_aids' => $cycle === 'secondaire'
                ? 'Ressources / Resources & Teaching Aids'
                : 'Supports didactiques / Teaching Aids',
        ];

        if ($cycle === 'secondaire') {
            $communes2['teaching_learning_strategies'] = 'Stratégies / Teaching Strategy';
        }

        $fin = [
            'facilitators_activities' => "Activités de l'enseignant / Teacher's Activities",
            'learners_activities' => "Activités des apprenants / Learners' Activities",
            'assessment' => 'Évaluation / Assessment',
            'assignment' => 'Devoir / Assignment',
            'remarks' => 'Observations / Remarks',
        ];

        return [...$communes1, ...$specifique, ...$communes2, ...$fin];
    }

    /** Ligne d'en-tête du gabarit : 7 (maternelle/primaire) ou 8 (secondaire), comme `ProgressionImport::headingRow()`. */
    public static function ligneEntete(string $cycle): int
    {
        return $cycle === 'secondaire' ? 8 : 7;
    }
}
