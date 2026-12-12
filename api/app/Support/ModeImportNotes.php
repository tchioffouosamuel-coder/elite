<?php

namespace App\Support;

/**
 * Ce que l'import doit faire d'une note déjà saisie et différente.
 *
 * L'école n'avait que deux issues devant la liste des conflits : tout
 * remplacer, ou renoncer. Un enseignant qui renvoie sa feuille pour remplir
 * la seconde séquence n'a pourtant aucune raison de rouvrir la première, et
 * se trouvait forcé d'accepter un remplacement qu'il ne voulait pas pour
 * déposer des notes neuves.
 */
enum ModeImportNotes: string
{
    /**
     * Par défaut : rien n'est écrit tant qu'un conflit subsiste. Le client
     * reçoit la liste et rappelle avec l'un des deux autres modes.
     */
    case Demander = 'demander';

    /** Le fichier fait foi : les notes existantes sont réécrites. */
    case Remplacer = 'remplacer';

    /**
     * La base fait foi : seules les cellules encore vides sont remplies, les
     * notes déjà saisies restent telles quelles. L'import n'écrase alors
     * jamais rien, et peut être lancé sans relire la liste des conflits.
     */
    case Completer = 'completer';

    /**
     * Mode demandé par le client.
     *
     * `confirmer_remplacement` reste accepté : c'est ce que les écrans
     * envoyaient avant l'ajout du troisième mode, et un client resté en
     * arrière ne doit pas se retrouver à compléter là où il croyait remplacer.
     */
    public static function depuisRequete(?string $mode, bool $confirmerRemplacement): self
    {
        return self::tryFrom((string) $mode)
            ?? ($confirmerRemplacement ? self::Remplacer : self::Demander);
    }
}
