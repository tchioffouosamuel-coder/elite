<?php

namespace App\Support\Pdf;

/**
 * Habillage commun aux bulletins, repris des maquettes fournies par l'école.
 *
 * L'école a dessiné son bulletin du primaire, puis demandé que le secondaire
 * s'y aligne. Le parti est le même des deux côtés : on encadre au lieu de
 * remplir. Les en-têtes de colonnes portent leur couleur sur fond blanc
 * plutôt qu'un aplat vert, le cartouche de l'élève tient dans un cadre
 * arrondi, et le nom ressort en rouge brique.
 *
 * Ce qui vit ici est ce que les deux bulletins partagent : la palette, les
 * classes CSS, le titre. Ce qui reste chez chacun, ce sont les champs du
 * cartouche et les colonnes de la grille — un bulletin du secondaire ne porte
 * ni niveau ni enseignant titulaire, un bulletin du primaire ne porte ni
 * professeur principal ni surveillant général. Même habillage, contenus
 * différents : c'est la frontière, et elle explique pourquoi le cartouche
 * n'est pas partagé lui aussi.
 *
 * Même idiome que {@see DecorMaternelle} : une classe de styles, appelée
 * depuis le `styles()` de chaque générateur.
 */
class MaquetteBulletin
{
    /** Bleu marine des cadres et de la langue d'instruction. */
    public const CADRE = '#1b3b6b';

    /** Vert d'eau de la seconde langue. */
    public const SECOND = '#157a6e';

    /** Rouge brique du nom de l'élève. */
    public const NOM = '#c8402a';

    /**
     * Pêche de la seconde séquence. La maquette sépare les deux blocs de
     * colonnes par un fond, non par un filet : sur une grille large, un filet
     * de plus se confondrait avec les bordures de cellules.
     */
    public const SEQ_PAIRE = '#fdeedd';

    /** Cadre bleu d'un bloc de pied, en style en ligne. */
    public const CADRE_BLOC = 'border:0.35mm solid '.self::CADRE.';padding:1mm 1.5mm;vertical-align:top;';

    public const SANS_BORDURE = 'border:none;';

    public static function css(): string
    {
        return '.titre-maq{text-align:center;font-weight:bold;font-size:4.2mm;margin:0 0 1mm 0;}'
            .'.cartouche-maq{border:0.4mm solid '.self::CADRE.';border-radius:2.5mm;padding:0.8mm 1.5mm;margin-bottom:1mm;}'
            .'.nom-maq{color:'.self::NOM.';font-size:3.6mm;font-weight:bold;line-height:1.05;}'
            // L'habillage vaut pour les deux grilles. La DENSITÉ — police,
            // interligne, rembourrage — n'est volontairement pas posée ici :
            // le primaire porte une trentaine de lignes et tient sur une page
            // au millimètre près, le secondaire une par matière. Chacun la
            // déclare chez lui, sur son propre sélecteur.
            //
            // Deux classes sur un même tableau seraient un piège : la règle la
            // plus spécifique l'emporte, pas la dernière écrite, et une
            // surcharge posée sur `.grille-sec td` perdrait en silence contre
            // `table.grille-maq td`. Chaque bulletin a donc sa classe à lui.
            .'table.grille-maq th,table.grille-sec th{background:#fff;color:'.self::CADRE.';border-color:'.self::CADRE.';}'
            .'table.grille-maq td,table.grille-sec td{border-color:#9fb4ce;}'
            // Une note sous la moitié de son barème se lit en rouge : sur
            // quarante lignes de chiffres, c'est ce qui saute aux yeux de la
            // famille avant tout commentaire.
            .'table.grille-maq td.note-basse,table.grille-sec td.note-basse{color:#c0392b;}'
            .'.seq-paire{background:'.self::SEQ_PAIRE.';}'
            .'.maq-lbl{color:'.self::CADRE.';font-weight:bold;}'
            // Couleur reposee sur la cellule : mPDF laisse le rouge du nom
            // de l'eleve deborder sur le premier champ qui suit le bloc,
            // qui s'affichait en rouge brique sans rien avoir demande.
            .'.champ-maq{color:#333;padding:0.1mm 1mm;}'
            // Emplacement de la photo manquante. Deux pieges de mPDF ici :
            // il ne rend ni `dashed` ni `dotted`, et la regle
            // `.no-border td{border:none!important}` du cartouche annule
            // toute bordure de cellule descendante, aussi profonde soit-elle.
            // Le cadre se pose donc sur un bloc, avec un trait plein.
            .'.photo-maq{border:0.35mm solid '.self::CADRE.';text-align:center;'
            .'vertical-align:middle;font-weight:bold;color:'.self::CADRE.';}'
            .'table.grille-maq .total-row td,table.grille-sec .total-row td{background:#e8eff8;color:'.self::CADRE.';}'
            // Blocs encadrés du pied : même cadre bleu que le cartouche, en
            // place des filets gris et des en-têtes verts.
            .'table.bloc-maq{width:100%;border-collapse:collapse;margin:0 0 1mm 0;}'
            .'table.bloc-maq td,table.bloc-maq th{border:0.35mm solid '.self::CADRE.';padding:0.8mm;font-size:2.2mm;line-height:1.15;}'
            .'table.bloc-maq th{background:#fff;color:'.self::CADRE.';}';
    }

    /**
     * Titre du bulletin : la langue d'instruction en bleu marine suivie de
     * l'année, puis la seconde langue en vert d'eau. Les deux gardent la même
     * taille et la même graisse — seule la couleur les distingue, pour
     * qu'aucune ne soit lue comme secondaire.
     *
     * Les textes arrivent déjà ordonnés et échappés par l'appelant, seul à
     * connaître la langue d'instruction de la classe.
     */
    public static function titre(string $premier, string $second, string $annee): string
    {
        return '<div class="titre-maq">'
            .'<span style="color:'.self::CADRE.';">'.$premier.' '.$annee.'</span>'
            .' <span style="color:'.self::SECOND.';">'.$second.'</span></div>';
    }

    /**
     * Ordinal d'un rang dans les deux langues : 1er/1st, 2è/2nd, 3è/3rd.
     *
     * Sert au rang de l'élève comme au numéro du trimestre dans le titre. Les
     * exceptions anglaises de 11 à 13 (eleventh, et non « 11st ») valent pour
     * un rang de classe, jamais pour un trimestre — elles sont traitées ici
     * une fois plutôt que dans chaque appelant.
     *
     * « 2è » et non « 2e » : c'est la forme que l'école a demandée, et celle
     * qu'emploient les bulletins camerounais. L'Académie écrit « 2e », mais
     * c'est son papier à en-tête, pas le nôtre.
     *
     * @return array{fr: string, en: string}
     */
    public static function ordinalRang(int $rang): array
    {
        $deuxDerniers = $rang % 100;

        return [
            'fr' => $rang.($rang === 1 ? 'er' : 'è'),
            'en' => $rang.(in_array($deuxDerniers, [11, 12, 13], true)
                ? 'th'
                : match ($rang % 10) {
                    1 => 'st',
                    2 => 'nd',
                    3 => 'rd',
                    default => 'th',
                }),
        ];
    }
}
