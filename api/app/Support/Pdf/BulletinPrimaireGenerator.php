<?php

namespace App\Support\Pdf;

use App\Models\Appreciation;
use App\Models\Setting;
use App\Services\MoyennePrimaireService;
use App\Services\SettingsCatalog;
use App\Services\VisaComposeService;
use App\Support\LangueDocument;
use App\Support\LibelleTrimestre;
use App\Support\Pdf\Concerns\RenduDocument;
use App\Support\TitreSignataire;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Bulletins du primaire et de la maternelle, portage de term_reports.php
 * (archange) sur le modèle du bulletin trimestriel de l'École Primaire
 * Bilingue Laïque Les Élites : bandeau vert, une colonne « Total » fusionnée
 * par séquence en plus des notes brutes par volet, et un pied de bulletin en
 * trois blocs (codes d'appréciation + signatures, récapitulatif + décision,
 * observations + statistiques de classe).
 *
 * La grille diffère de celle du secondaire : chaque matière occupe autant de
 * lignes qu'elle a de volets évalués (oral, écrit, savoir-être, et pratique le
 * cas échéant), avec deux colonnes par séquence — la note du volet et le
 * total de la matière pour cette séquence, fusionné sur la hauteur du bloc.
 * La note trimestrielle et l'appréciation par compétence sont elles aussi
 * fusionnées sur la hauteur de la matière.
 */
class BulletinPrimaireGenerator
{
    use RenduDocument;

    private const VERT = '#92d050';

    /**
     * Accent violet propre à ce bulletin : la constante ACCENT de RenduDocument
     * reste partagée avec les autres documents (bulletin du secondaire, fiche
     * du personnel, statistiques) — un simple const violet local permet de la
     * remplacer ici sans les affecter.
     */
    private const VIOLET = '#672D92';

    /** Diamètre de la photo ronde de l'élève, en mm. */
    private const PHOTO_MM = 18;

    /**
     * Palette du livret de maternelle, reprise de la maquette que l'école a
     * fournie : cadres et libellés turquoise, prénom de l'enfant en rose, et
     * une bande très pâle une activité sur deux pour guider l'œil le long
     * d'une grille large de six colonnes.
     */
    private const MAT_CADRE = '#1b9aaa';

    private const MAT_NOM = '#e0486b';

    private const MAT_BANDE = '#f2fafb';

    /** Photo du cartouche de maternelle : plus grande que celle du primaire. */
    private const PHOTO_MAT_MM = 22;

    /** Cadre bleu d'un bloc du pied du primaire, en style en ligne (cf. CADRE_MAT). */
    private const CADRE_PRIM = MaquetteBulletin::CADRE_BLOC;

    /** Cadre turquoise d'un bloc du pied, et cellule de mise en page sans bordure. */
    private const CADRE_MAT = 'border:0.35mm solid #1b9aaa;padding:1mm 1.5mm;vertical-align:top;';

    private const SANS_BORDURE = 'border:none;';

    /**
     * Code couleur des appréciations par compétence, par sigle officiel
     * ({@see MoyennePrimaireService::appreciationCompetence()}).
     */
    private const COULEURS_APPRECIATION = [
        'EXPERT' => '#15803d',
        'CA' => '#166534',
        'CBA' => '#b45309',
        'CNA' => '#dc2626',
    ];

    /**
     * Grille déjà dense (jusqu'à 4 lignes par matière) : la boîte par défaut du
     * logo (`RenduDocument::logoBoiteMax()`) suffisait à pousser un bulletin
     * sur une deuxième page à elle seule quand le logo chargé est un emblème
     * tout en hauteur (bannières empilées) — même réduction que le bulletin du
     * secondaire.
     */
    protected function logoBoiteMax(): array
    {
        return ['largeur' => 23.0, 'hauteur' => 13.0];
    }

    public function build(array $donnees): string
    {
        $this->anglaisDAbord = LangueDocument::anglaisDAbord($donnees['classe']);

        /*
         * Décor réservé à la maternelle (mode « appréciation ») : c'est elle
         * qui remettait des bulletins illustrés. Le cadre est posé en fond de
         * page plutôt qu'inséré dans le flux — la grille est déjà faite de
         * tableaux imbriqués, l'emballer dans un cadre de plus l'aurait
         * fragilisée pour rien.
         */
        $this->decor = ($donnees['mode'] ?? 'note') === 'appreciation'
            ? DecorMaternelle::chemin(Setting::get(
                $donnees['school']->id,
                'decor_bulletin_maternelle',
                SettingsCatalog::default('decor_bulletin_maternelle'),
            ))
            : null;

        // Les bandes latérales vivent dans la marge : sans ce retrait, le
        // tableau de notes leur passerait par-dessus.
        $margeLaterale = $this->decor !== null ? DecorMaternelle::margeLateraleMm() : 10;

        $mpdf = MpdfFactory::make([
            'orientation' => 'P',
            'margin_top' => $this->decor !== null ? 10 : 6,
            'margin_bottom' => 6,
            'margin_left' => $margeLaterale,
            'margin_right' => $margeLaterale,
        ], $donnees['school']);
        $mpdf->SetTitle('Bulletins '.$donnees['classe']->nom.' — '.LibelleTrimestre::fr($donnees['trimestre']));

        try {
            $this->ecrire($mpdf, $donnees);

            return $mpdf->Output('', Destination::STRING_RETURN);
        } finally {
            $this->nettoyerPhotosTemporaires();
        }
    }

    /** Chemin du cadre décoratif de la maternelle, nul hors maternelle ou si le thème est « aucun ». */
    private ?string $decor = null;

    /**
     * Les pages sont écrites une par une plutôt qu'en une seule chaîne.
     *
     * mPDF analyse le HTML à coups d'expressions régulières : passé une
     * certaine taille, PCRE abandonne (`pcre.backtrack_limit`) et la
     * génération échoue — « The HTML code size is larger than
     * pcre.backtrack_limit », pour une liasse d'une quarantaine d'élèves dont
     * chaque page est devenue plus riche. Le style est posé une fois en
     * en-tête, puis chaque bulletin passe seul : mPDF ne voit jamais plus
     * d'une page à la fois, quelle que soit la taille de la classe.
     */
    private function ecrire(Mpdf $mpdf, array $donnees): void
    {
        $mpdf->WriteHTML($this->styles(), HTMLParserMode::HEADER_CSS);

        foreach ($this->pages($donnees) as $rang => $page) {
            $mpdf->WriteHTML($this->sautAvant($mpdf, $rang).$page, HTMLParserMode::HTML_BODY);

            // La photo ronde de cette page vient d'être lue par mPDF : son PNG
            // temporaire n'a plus de raison d'attendre la fin de la liasse.
            // Sur une grande section, c'était une cinquantaine de fichiers
            // gardés jusqu'au bout.
            $this->nettoyerPhotosTemporaires();
        }
    }

    /**
     * Le saut de page à poser avant un bulletin — s'il en faut un.
     *
     * Le saut était systématique à partir du deuxième élève, et c'est ce qui
     * glissait une page blanche entre deux bulletins. Quand le précédent
     * remplit sa page jusqu'en bas, mPDF a déjà basculé tout seul sur une
     * feuille neuve : le `<pagebreak />` explicite en ouvrait alors une
     * seconde, vide. Une classe de dix-huit matières y passait à quatorze
     * pages pour sept élèves, dont sept blanches — ce qui se lisait, à
     * raison, comme un débordement.
     *
     * On ne saute donc que si la plume n'est pas déjà en haut d'une page
     * vierge. La marge haute est le repère : mPDF y ramène `y` après chaque
     * changement de page.
     */
    private function sautAvant(Mpdf $mpdf, int $rang): string
    {
        if ($rang === 0) {
            return '';
        }

        return $mpdf->y > $mpdf->tMargin + 0.1 ? '<pagebreak />' : '';
    }

    /**
     * Document complet en une chaîne — le même que celui qui part à
     * l'impression, mais lisible d'un bloc : c'est par là que les tests
     * inspectent le rendu.
     */
    private function html(array $donnees): string
    {
        return '<!DOCTYPE html><html><head><meta charset="UTF-8">'.$this->styles().'</head><body>'
            .implode('<pagebreak />', iterator_to_array($this->pages($donnees), false))
            .'</body></html>';
    }

    /**
     * Une page par élève, produite à la demande : le générateur ne garde en
     * mémoire que le bulletin en cours d'écriture, là où un tableau les
     * assemblait tous avant d'en écrire un seul.
     *
     * @return \Generator<int, string> page suivante, sans le style ni l'enveloppe
     */
    private function pages(array $donnees): \Generator
    {
        $vide = true;

        $parAppreciation = ($donnees['mode'] ?? 'note') === 'appreciation';

        foreach ($donnees['eleves'] as $bulletin) {
            $vide = false;

            yield $this->enTeteEcole($donnees['school'])
                .($parAppreciation ? $this->titre($donnees) : $this->titrePrimaire($donnees))
                .($parAppreciation
                    ? $this->infosEleveMaternelle($bulletin, $donnees)
                    : $this->infosElevePrimaire($bulletin, $donnees))
                .($parAppreciation
                    ? $this->tableauAppreciations($bulletin, $donnees)
                    : $this->tableauNotes($bulletin, $donnees))
                .($parAppreciation
                    // Ni moyenne, ni rang, ni récapitulatif : la maternelle ne
                    // classe pas ses élèves. Restent la légende et les signatures.
                    ? $this->piedMaternelle($bulletin, $donnees)
                    : $this->pied($bulletin, $donnees));
        }

        if ($vide) {
            yield $this->enTeteEcole($donnees['school'])
                .'<p style="text-align:center;margin-top:20mm;">Aucun élève actif dans cette classe.</p>';
        }
    }

    private function styles(): string
    {
        return '<style>'.DecorMaternelle::css($this->decor).$this->stylesBase()
            // Accent violet propre à ce bulletin, à la place de l'accent
            // partagé par les autres documents (cf. const VIOLET).
            // Le titre anglais garde la taille/graisse du titre français
            // (héritées de stylesBase) ; seule la couleur change ici.
            .'.titre{color:'.self::VIOLET.';}'
            .'.titre-en{color:'.self::ARDOISE.';}'
            .'.header-table{margin-bottom:1mm;}'

            // La grille du primaire porte jusqu'à une trentaine de lignes
            // (un volet par ligne, neuf matières) : sur une grille de cette
            // densité, gagner ne serait-ce que 0,3 mm par ligne en resserrant
            // police/interligne/marges se traduit par plusieurs centimètres au
            // total — c'est ce qui ramène le bulletin sur une seule page.
            .'table.grille{margin-top:0.5mm;margin-bottom:1mm;}'
            .'table.grille td,table.grille th{font-size:2.6mm;border-color:#000;line-height:1.05;padding:0.5px 1px;}'
            .'table.grille td{color:#000;}'
            .'table.grille th{background-color:'.self::VERT.';color:#000;}'
            .'.matiere-cell{padding:0.8mm;}'
            .'.matiere{font-weight:bold;font-size:2.6mm;}'
            .'.bareme{font-size:1.8mm;font-style:italic;color:#666;}'
            .'.volet{background:#f6f8f6;}'
            .'.fusion{background:#eef3ee;font-weight:bold;}'
            .'.note-trim{font-weight:bold;font-size:2.5mm;background:#f1f5f7;}'
            .'.appr{font-weight:bold;}'
            .'.zone{background:#fff;height:6mm;vertical-align:top;}'
            .'.total-row td{background:'.self::ARDOISE.';color:#fff;font-weight:bold;}'
            .'.bandeau{background:'.self::ARDOISE.';color:#fff;padding:1mm;}'
            .'.photo-frame{border:0.35mm solid '.self::VIOLET.';text-align:center;vertical-align:middle;font-weight:bold;color:'.self::VIOLET.';}'
            // Chaque emplacement de photo suit la couleur de son cartouche :
            // turquoise en maternelle, bleu marine au primaire. Le cadre
            // etait invisible jusqu'ici, faute de se rendre en pointille.
            .'.photo-frame-mat{border-color:'.self::MAT_CADRE.';color:'.self::MAT_CADRE.';}'
            .'.photo-ronde{text-align:center;vertical-align:middle;}'
            .'table.pied-bloc{width:100%;border-collapse:collapse;margin:0 0 1mm 0;}'
            .'table.pied-bloc td,table.pied-bloc th{border:0.4px solid #999;padding:0.6mm;font-size:2.1mm;line-height:1.1;}'
            .'table.pied-bloc th{background-color:'.self::VERT.';color:#000;}'
            .'.codes-cell{text-align:left;padding:1mm;}'
            .'.codes-l{line-height:1.25;}'

            // Livret de maternelle : la maquette de l'école ne pose pas de
            // bandeau plein, elle encadre. En-têtes sur fond blanc, lettres
            // colorées, et des cadres arrondis pour le cartouche et le pied.
            .'.cartouche{border:0.4mm solid '.self::MAT_CADRE.';border-radius:3mm;padding:1.5mm 2mm;margin-bottom:1.5mm;}'
            .'.nom-enfant{color:'.self::MAT_NOM.';font-size:4.2mm;font-weight:bold;line-height:1.2;}'
            .'table.grille-mat th{background:#fff;color:#000;border-color:'.self::MAT_CADRE.';}'
            .'table.grille-mat td{border-color:#bcd9dd;}'
            .'table.grille-mat td,table.grille-mat th{font-size:2.4mm;line-height:1;padding:0.2px 1px;}'
            .'.seq-bloc{color:'.self::MAT_CADRE.';font-size:2.5mm;}'
            // Le trait rose sépare deux séquences : sans lui, six colonnes de
            // visages se lisent comme une seule rangée continue.
            .'.seq-sep{border-left:0.5mm solid '.self::MAT_NOM.';}'
            .'.bande{background:'.self::MAT_BANDE.';}'
            .'.bloc-rond{border:0.4mm solid '.self::MAT_CADRE.';border-radius:2.5mm;padding:1mm 1.5mm;text-align:left;}'
            .'.grille-mat .codes-l{font-size:2.3mm;line-height:1.2;}'
            .'.bloc-titre{color:'.self::MAT_CADRE.';font-weight:bold;font-size:2.7mm;margin-bottom:0.8mm;}'
            .'.ligne-remplir{border-bottom:0.25mm solid #b9c4c6;height:4mm;margin-bottom:1mm;}'
            .'.ligne-signature{border:none;border-bottom:0.3mm solid #8d9a9c;height:6mm;}'
            .'.sign-tel{font-size:2.1mm;color:'.self::MAT_CADRE.';}'

            // Bulletin du primaire : l'habillage de la maquette, partagé
            // depuis l'alignement du bulletin du secondaire.
            .MaquetteBulletin::css()
            // Densité propre au primaire : jusqu'à une trentaine de lignes,
            // et une page à ne pas dépasser. Gagner 0,3 mm par ligne en
            // resserrant police et interligne fait plusieurs centimètres au
            // total — c'est ce qui ramène le bulletin sur une seule page.
            .'table.grille-maq td,table.grille-maq th{font-size:2.4mm;line-height:1;padding:0.2px 1px;}'
            .'</style>';
    }

    /** Titre bilingue du bulletin et année académique, centré. */
    private function titre(array $donnees): string
    {
        $ordinal = $this->ordinalTrimestre((int) ($donnees['trimestre']->ordre ?? 1));

        return '<table class="no-border" style="margin:0 0 1mm 0;"><tr><td style="border:none;line-height:1.2;text-align:center;">'
            .$this->biTitre(
                'Bulletin de notes du '.$ordinal['fr'].' Trimestre',
                $ordinal['en'].' Term Report Card',
            ).'<br>'
            .'<span style="font-size:2.6mm;">'.$this->bi('Année scolaire', 'Academic year').' : <b>'
            .$this->e($donnees['annee']?->libelle ?? '—').'</b></span>'
            .'</td></tr></table>';
    }

    /**
     * Libellés ordinaux du trimestre (Premier/Deuxième/Troisième), plus
     * fidèles au bulletin officiel que le libellé brut « Trimestre 1 ».
     *
     * @return array{fr: string, en: string}
     */
    private function ordinalTrimestre(int $ordre): array
    {
        return [
            'fr' => match ($ordre) {
                1 => 'Premier',
                2 => 'Deuxième',
                3 => 'Troisième',
                default => $ordre.'e',
            },
            'en' => match ($ordre) {
                1 => 'First',
                2 => 'Second',
                3 => 'Third',
                default => $ordre.'th',
            },
        ];
    }

    private function infosEleve(array $bulletin, array $donnees): string
    {
        $eleve = $bulletin['eleve'];
        $classe = $donnees['classe'];
        $effectif = $donnees['effectif'];

        // Une table à cellule unique, pas un <div> : mPDF applique width/height
        // de façon fiable sur les cellules de tableau, pas sur les blocs.
        $statut = $this->statutEleve(
            $eleve,
            $donnees['trimestre'],
            $bulletin['moyenne_generale'] ?? null,
            $donnees['school'],
        );

        $photo = $this->photoCirculaire($this->cheminImage($eleve->photo_path));
        $cellulePhoto = $photo !== null
            // La rondeur vient du PNG lui-même (coins rendus transparents) :
            // mPDF ne découpe pas une image sur un border-radius. D'où aussi
            // l'absence de cadre ici — un liseré rectangulaire autour d'un
            // disque trahirait le carré d'origine.
            ? '<table class="no-border" style="width:'.self::PHOTO_MM.'mm;"><tr>'
                .'<td class="photo-ronde" style="width:'.self::PHOTO_MM.'mm;height:'.self::PHOTO_MM.'mm;">'
                .'<img style="width:'.self::PHOTO_MM.'mm;height:'.self::PHOTO_MM.'mm;" src="'.$this->e($photo).'">'
                .'</td></tr></table>'
            : '<table class="no-border" style="width:16mm;"><tr>'
                .'<td class="photo-frame" style="width:16mm;height:19mm;">PHOTO</td>'
                .'</tr></table>';

        return '<table class="no-border" style="font-size:2.6mm;margin-bottom:1mm;">'
            .'<tr><td class="left bandeau" colspan="2">'
            .'<span style="color:#fff;">'.$this->bi("Nom de l'élève", "Student's name").' :</span> '
            .'<b style="color:#fff;text-transform:uppercase;">'.$this->e($eleve->nom_complet).'</b></td></tr>'
            .'<tr><td class="left" style="width:12%;vertical-align:top;">'.$cellulePhoto.'</td>'
            .'<td class="left">'
            .'<table class="no-border" style="font-size:2.4mm;"><tr>'
            .$this->champ('Né(e) le', 'Born on', $eleve->date_naissance?->format('d/m/Y'))
            .$this->champ('À', 'At', $eleve->lieu_naissance)
            .$this->champ('Sexe', 'Gender', $eleve->sexe)
            .'</tr><tr>'
            .$this->champ('Classe', 'Class', $classe->nom)
            .$this->champ('Matricule', 'ID', $eleve->matricule)
            // Champ retiré plutôt que laissé vide quand il n'y a rien à
            // constater (maternelle hors troisième trimestre) : un « Statut : — »
            // annoncerait une valeur manquante là où il n'y en a jamais.
            .($statut !== null
                ? $this->champ('Statut', 'Status', $statut)
                : '<td style="border:none;width:33%;"></td>')
            .'</tr><tr>'
            // La maternelle ne range pas ses classes par degré : afficher un
            // « Niveau : — » y annoncerait un champ qui n'existe pas pour elle.
            .($classe->niveauScolaire
                ? $this->champ('Niveau', 'Level', $classe->niveauScolaire->libelle)
                : '<td style="border:none;width:33%;"></td>')
            .$this->champ(
                'Effectif',
                'Enrolment',
                'M: '.$effectif['garcons'].'  F: '.$effectif['filles'].'  T: '.$effectif['total']
            )
            .$this->champ('Enseignant', 'Teacher', $classe->titulaire?->nom_complet)
            .'</tr></table>'
            .'</td></tr></table>';
    }

    /**
     * Cartouche de l'enfant, sur le modèle fourni par l'école : un cadre
     * arrondi, la photo ronde à gauche, le nom en grand, puis les champs sur
     * deux colonnes.
     *
     * Distinct de {@see infosEleve()}, qui garde le bandeau sombre du
     * primaire : les deux documents ne s'adressent pas au même lecteur, et le
     * livret de maternelle est celui qu'une famille affiche.
     */
    private function infosEleveMaternelle(array $bulletin, array $donnees): string
    {
        $eleve = $bulletin['eleve'];
        $classe = $donnees['classe'];
        $effectif = $donnees['effectif'];

        // Au troisième trimestre, le livret constate le passage : ce champ est
        // celui du bulletin du primaire, il ne doit pas se perdre en chemin
        // ({@see StatutBulletinTest}). Nul le reste de l'année — rien à
        // annoncer, donc pas de ligne.
        $statut = $this->statutEleve(
            $eleve,
            $donnees['trimestre'],
            $bulletin['moyenne_generale'] ?? null,
            $donnees['school'],
        );

        $photo = $this->photoCirculaire($this->cheminImage($eleve->photo_path));
        $cellulePhoto = $photo !== null
            ? '<img style="width:'.self::PHOTO_MAT_MM.'mm;height:'.self::PHOTO_MAT_MM.'mm;" src="'.$this->e($photo).'">'
            : '<table style="width:'.self::PHOTO_MAT_MM.'mm;"><tr>'
                .'<td class="photo-frame photo-frame-mat" style="width:'.self::PHOTO_MAT_MM.'mm;height:'
                .self::PHOTO_MAT_MM.'mm;">PHOTO</td></tr></table>';

        // Pas de `no-border` sur ce tableau : la règle annule par
        // `!important` toute bordure de cellule descendante, et
        // l'emplacement de la photo ne pouvait plus porter la sienne.
        // Les deux cellules la posent elles-mêmes en ligne.
        return '<div class="cartouche"><table style="font-size:2.5mm;"><tr>'
            .'<td style="border:none;width:'.(self::PHOTO_MAT_MM + 4).'mm;vertical-align:top;">'.$cellulePhoto.'</td>'
            .'<td class="left" style="border:none;">'
            .'<div style="font-size:2.6mm;">'.$this->bi("Nom de l'enfant", "Child's name", self::MAT_CADRE).' :</div>'
            .'<div class="nom-enfant">'.$this->e(mb_strtoupper($eleve->nom_complet)).'</div>'
            .'<table class="no-border" style="font-size:2.5mm;margin-top:0.5mm;">'
            .'<tr>'.$this->champMaternelle('Né(e) le', 'Born on', $eleve->date_naissance?->format('d/m/Y'))
            .$this->champMaternelle('À', 'At', $eleve->lieu_naissance).'</tr>'
            .'<tr>'.$this->champMaternelle('Classe', 'Class', $classe->nom)
            .$this->champMaternelle('Sexe', 'Gender', $eleve->sexe).'</tr>'
            .'<tr>'.$this->champMaternelle('Matricule', 'ID', $eleve->matricule)
            .$this->champMaternelle(
                'Effectif',
                'Enrolment',
                'M: '.$effectif['garcons'].'  F: '.$effectif['filles'].'  T: '.$effectif['total'],
            ).'</tr>'
            .'<tr><td class="left" colspan="2" style="border:none;padding:0.3mm 1mm;">'
            .$this->bi('Enseignante', 'Teacher', self::MAT_CADRE).' : '
            .'<b>'.$this->e($classe->titulaire?->nom_complet ?: '—').'</b></td></tr>'
            .($statut !== null
                ? '<tr><td class="left" colspan="2" style="border:none;padding:0.3mm 1mm;">'
                    .$this->bi('Statut', 'Status', self::MAT_CADRE).' : '
                    .'<b>'.$this->e($statut).'</b></td></tr>'
                : '')
            .'</table></td></tr></table></div>';
    }

    /** Champ du cartouche de maternelle : libellé turquoise, valeur en gras. */
    private function champMaternelle(string $fr, string $en, ?string $valeur): string
    {
        return '<td class="left" style="border:none;padding:0.3mm 1mm;width:50%;">'
            .$this->bi($fr, $en, self::MAT_CADRE).' : '
            .'<b>'.$this->e($valeur ?: '—').'</b></td>';
    }

    /**
     * Titre du bulletin du primaire : une seule ligne, l'année inscrite
     * derrière le titre de la langue du document, comme sur la maquette.
     * La maternelle garde son titre centré sur deux lignes ({@see titre()}).
     */
    private function titrePrimaire(array $donnees): string
    {
        $ordre = (int) ($donnees['trimestre']->ordre ?? 1);
        $ordinal = $this->ordinalRang($ordre);
        $annee = $donnees['annee']?->libelle ?? '—';

        [$premier, $second] = $this->langues(
            'BULLETIN DE NOTES DU '.$ordinal['fr'].' TRIMESTRE',
            $ordinal['en'].' TERM REPORT CARD',
        );

        return '<div class="titre-maq">'
            .'<span style="color:'.MaquetteBulletin::CADRE.';">'.$this->e($premier).' '.$this->e($annee).'</span>'
            .' <span style="color:'.MaquetteBulletin::SECOND.';">'.$this->e($second).'</span></div>';
    }

    /**
     * Cartouche de l'élève du primaire, sur le modèle fourni par l'école :
     * cadre arrondi bleu, photo ronde, nom en rouge, puis les champs sur
     * trois colonnes. Même parti que le livret de maternelle, autre palette.
     */
    private function infosElevePrimaire(array $bulletin, array $donnees): string
    {
        $eleve = $bulletin['eleve'];
        $classe = $donnees['classe'];
        $effectif = $donnees['effectif'];

        $statut = $this->statutEleve(
            $eleve,
            $donnees['trimestre'],
            $bulletin['moyenne_generale'] ?? null,
            $donnees['school'],
        );

        $photo = $this->photoCirculaire($this->cheminImage($eleve->photo_path));
        $cellulePhoto = $photo !== null
            ? '<img style="width:'.self::PHOTO_MAT_MM.'mm;height:'.self::PHOTO_MAT_MM.'mm;" src="'.$this->e($photo).'">'
            : '<table style="width:'.self::PHOTO_MAT_MM.'mm;"><tr>'
                .'<td class="photo-maq" style="width:'.self::PHOTO_MAT_MM.'mm;height:'
                .self::PHOTO_MAT_MM.'mm;">PHOTO</td></tr></table>';

        $effectifTexte = $this->valeur('Garçons', 'Boys').' : '.$effectif['garcons']
            .'   '.$this->valeur('Filles', 'Girls').' : '.$effectif['filles']
            .'   Total : '.$effectif['total'];

        $lignes = '<tr>'
            .$this->champPrimaire('Né(e) le', 'Born on', $eleve->date_naissance?->format('d/m/Y'))
            .$this->champPrimaire('À', 'At', $eleve->lieu_naissance)
            .$this->champPrimaire('Sexe', 'Gender', $eleve->sexe)
            .'</tr><tr>'
            .$this->champPrimaire('Classe', 'Class', $classe->nom)
            .$this->champPrimaire('Matricule', 'ID', $eleve->matricule)
            // Hors troisième trimestre il n'y a rien à constater : la colonne
            // reste vide plutôt que d'annoncer un « Statut : — ».
            .($statut !== null
                ? $this->champPrimaire('Statut', 'Status', $statut)
                : '<td style="'.self::SANS_BORDURE.'"></td>')
            .'</tr><tr>'
            .'<td class="left" colspan="2" style="'.self::SANS_BORDURE.'padding:0.3mm 1mm;">'
            .$this->bi('Effectif', 'Enrolment', MaquetteBulletin::SECOND).' : <b>'.$this->e($effectifTexte).'</b></td>'
            .($classe->niveauScolaire
                ? $this->champPrimaire('Niveau', 'Level', $classe->niveauScolaire->libelle)
                : '<td style="'.self::SANS_BORDURE.'"></td>')
            .'</tr><tr>'
            .'<td class="left" colspan="3" style="'.self::SANS_BORDURE.'padding:0.3mm 1mm;">'
            .$this->bi('Enseignant(e)', 'Teacher', MaquetteBulletin::SECOND).' : '
            .'<b>'.$this->e($classe->titulaire?->nom_complet ?: '—').'</b></td></tr>';

        // Pas de `no-border` sur ce tableau : la règle annule par
        // `!important` toute bordure de cellule descendante, et
        // l'emplacement de la photo ne pouvait plus porter la sienne.
        // Les deux cellules la posent elles-mêmes en ligne.
        return '<div class="cartouche-maq"><table style="font-size:2.5mm;"><tr>'
            .'<td style="border:none;width:'.(self::PHOTO_MAT_MM + 4).'mm;vertical-align:top;">'.$cellulePhoto.'</td>'
            .'<td class="left" style="border:none;">'
            .'<div style="font-size:2.6mm;">'.$this->bi("Nom de l'élève", "Pupil's name", MaquetteBulletin::SECOND).' :</div>'
            .'<div class="nom-maq">'.$this->e(mb_strtoupper($eleve->nom_complet)).'</div>'
            .'<table class="no-border" style="font-size:2.5mm;margin-top:0.5mm;">'.$lignes.'</table>'
            .'</td></tr></table></div>';
    }

    /** Champ du cartouche du primaire : libellé bilingue, valeur en gras. */
    private function champPrimaire(string $fr, string $en, ?string $valeur): string
    {
        return '<td class="left champ-maq" style="'.self::SANS_BORDURE.'width:33%;">'
            .$this->bi($fr, $en, MaquetteBulletin::SECOND).' : <b>'.$this->e($valeur ?: '—').'</b></td>';
    }

    private function champ(string $fr, string $en, ?string $valeur): string
    {
        return '<td class="left" style="border:none;padding:0.5mm;width:33%;">'
            .'<span>'.$this->bi($fr, $en).' : </span>'
            .'<span class="value">'.$this->e($valeur ?: '—').'</span></td>';
    }

    /**
     * Grille de la maternelle : un bloc de colonnes par séquence du trimestre,
     * chacune portant les niveaux du référentiel, en-tête à l'émoji.
     *
     * Deux choix viennent d'un retour de l'école. Chaque séquence garde ses
     * colonnes : les classeurs en portent une appréciation chacun, et les
     * replier sur un jeu unique ne montrait plus que la dernière. Et c'est le
     * visage qui prend la couleur du niveau, non la case : des cases pleines
     * noyaient la grille d'aplats rouges, au point qu'on ne lisait plus qu'eux
     * sur le bulletin.
     *
     * Le visage reste lisible en photocopie noir et blanc — un bulletin
     * circule souvent sous cette forme — et la colonne où il se trouve dit le
     * niveau même quand la couleur ne se voit plus.
     */
    private function tableauAppreciations(array $bulletin, array $donnees): string
    {
        $appreciations = collect($donnees['appreciations'] ?? [])->values();
        $sequences = collect($donnees['sequences'] ?? [])->values();

        if ($appreciations->isEmpty()) {
            return '<p style="text-align:center;">Aucun niveau d\'appréciation n\'est configuré pour cet établissement.</p>';
        }

        $nbSequences = max($sequences->count(), 1);
        $nbColonnes = $appreciations->count() * $nbSequences;

        // Dès qu'il y a plus d'un bloc de séquences, les deux colonnes de
        // gauche rendent de la place : un intitulé d'activité sait passer à la
        // ligne, un en-tête de niveau n'a plus où. Le seuil porte sur le
        // nombre de blocs, pas sur un total de colonnes : trois niveaux sur
        // deux séquences font exactement six colonnes, et un seuil posé à
        // « plus de six » laissait ce cas — le plus courant — au large.
        $resserre = $nbSequences > 1;

        $wComp = $resserre ? 28 : 35;
        // « Savoir-être / Attitude » doit tenir sur une ligne : replié en
        // deux, il grandit les trente-trois rangées de la grille d'un coup.
        $wEval = $resserre ? 15 : 20;
        $wNiveau = max((int) round((100 - $wComp - $wEval) / max($nbColonnes, 1)), 4);
        // mPDF n'honore pas les largeurs déclarées au millimètre près : il
        // élargit « Activités » pour ses intitulés et rogne d'autant les
        // colonnes de niveau. Un libellé comme « En cours d'acquisition »
        // s'y coupait donc au milieu du mot. On mesure le mot le plus long
        // du référentiel et on descend d'un cran quand il ne passerait pas.
        $motLePlusLong = $appreciations
            ->flatMap(fn ($niveau) => preg_split('/\s+/u', trim($niveau->label_fr.' '.$niveau->label_en)) ?: [])
            ->map(fn (string $mot) => mb_strlen($mot))
            ->max() ?? 0;

        $tailleNiveau = match (true) {
            ! $resserre => '2.1mm',
            $motLePlusLong > 11 => '1.6mm',
            default => '1.7mm',
        };

        $entete = '<tr>'
            .'<th class="left" rowspan="2" style="width:'.$wComp.'%;">'.$this->biEmpile('Activités', 'Activities', self::MAT_CADRE).'</th>'
            .'<th rowspan="2" style="width:'.$wEval.'%;">'.$this->biEmpile('Évaluation', 'Assessment', self::MAT_CADRE).'</th>';

        foreach ($sequences as $rang => $sequence) {
            $ordinal = $this->ordinalSequence((int) ($sequence->ordre ?? $rang + 1));
            $entete .= '<th colspan="'.$appreciations->count().'" class="seq-bloc'.($rang > 0 ? ' seq-sep' : '').'">'
                .$this->bi($ordinal['fr'], $ordinal['en'], self::ARDOISE).'</th>';
        }

        // Un trimestre sans séquence retenue garde malgré tout son jeu de
        // colonnes : la grille part vide, telle que l'enseignante la remplira.
        if ($sequences->isEmpty()) {
            $entete .= '<th colspan="'.$appreciations->count().'">&nbsp;</th>';
        }

        $entete .= '</tr><tr>';

        // Chaque niveau s'annonce dans sa propre couleur plutôt que par son
        // émoji : la maquette de l'école pose les trois libellés en toutes
        // lettres, et l'émoji n'apparaît que dans la case cochée et la légende.
        for ($colonne = 0; $colonne < $nbSequences; $colonne++) {
            foreach ($appreciations as $rang => $appreciation) {
                [$premier, $second] = $this->langues(
                    $appreciation->label_fr,
                    $appreciation->label_en ?: $appreciation->label_fr,
                );

                $entete .= '<th style="width:'.$wNiveau.'%;" class="'.($colonne > 0 && $rang === 0 ? 'seq-sep' : '').'">'
                    .'<span style="font-size:'.$tailleNiveau.';color:'.$this->e($appreciation->couleur).';">'
                    .$this->e($premier).'</span><br>'
                    .'<span style="font-size:'.$tailleNiveau.';font-weight:normal;color:'.self::ARDOISE.';">'
                    .$this->e($second).'</span></th>';
            }
        }

        $entete .= '</tr>';

        $corps = '';

        foreach ($bulletin['lignes'] as $ligne) {
            $nbVolets = max(count($ligne['volets']), 1);

            foreach ($ligne['volets'] as $index => $volet) {
                $corps .= '<tr>';

                if ($index === 0) {
                    $corps .= '<td class="left matiere-cell" rowspan="'.$nbVolets.'">'
                        .'<span class="matiere">'.$this->e($this->langues($ligne['matiere'], $ligne['matiere_en'] ?: $ligne['matiere'])[0]).'</span>'
                        .($ligne['matiere_en']
                            ? '<br><span style="font-size:2.6mm;color:'.self::ARDOISE.';">'
                                .$this->e($this->langues($ligne['matiere'], $ligne['matiere_en'])[1]).'</span>'
                            : '')
                        .(! empty($ligne['observation'])
                            ? '<br><span style="font-size:2.3mm;color:'.self::ARDOISE.';">'.$this->valeur('Observation', 'Remark').' : '
                                .$this->e($ligne['observation']).'</span>'
                            : '')
                        .$this->appreciationsSequence($ligne)
                        .'</td>';
                }

                $corps .= '<td class="volet left">'
                    .$this->bi($volet['libelle'], $this->voletMaternelle($volet), self::ARDOISE).'</td>';

                for ($colonne = 0; $colonne < $nbSequences; $colonne++) {
                    $atteinte = $volet['appreciations'][$colonne]['id'] ?? null;

                    foreach ($appreciations as $rang => $appreciation) {
                        $separateur = $colonne > 0 && $rang === 0 ? ' seq-sep' : '';

                        $corps .= $appreciation->id === $atteinte
                            ? '<td class="'.trim($separateur).'" style="color:'.$this->e($appreciation->couleur).';font-family:symbola;font-size:3.6mm;">'
                            .$this->e($this->visage($appreciation)).'</td>'
                            : '<td class="'.trim($separateur).'">&nbsp;</td>';
                    }
                }

                $corps .= '</tr>';
            }
        }

        return '<table class="grille grille-mat"><thead>'.$entete.'</thead><tbody>'.$corps.'</tbody></table>';
    }

    /**
     * « 1re séquence / 1st Sequence », comme sur la maquette : l'en-tête de
     * bloc a la largeur de trois colonnes, il n'a pas besoin de l'abréviation
     * que la grille du primaire impose à ses colonnes étroites
     * ({@see abregerSequence()}).
     *
     * @return array{fr: string, en: string}
     */
    private function ordinalSequence(int $ordre): array
    {
        return [
            'fr' => ($ordre === 1 ? '1re' : $ordre.'e').' séquence',
            'en' => $ordre.match ($ordre) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th',
            }.' Sequence',
        ];
    }

    /**
     * Libellé anglais du volet dans le livret de maternelle. La grille du
     * primaire abrège « Attitude » en « Att. » faute de place entre ses
     * colonnes de notes ; ici la colonne est large, et la maquette de l'école
     * écrit le mot en entier.
     */
    private function voletMaternelle(array $volet): string
    {
        return ($volet['code'] ?? '') === 'savoir_etre' ? 'Attitude' : (string) $volet['libelle_en'];
    }

    /**
     * Visage d'un niveau. Une école qui n'a pas donné d'émoji au sien n'a pas
     * pour autant de case à laisser vide : une pastille pleine marque alors le
     * niveau atteint, dans sa couleur.
     */
    private function visage(Appreciation $appreciation): string
    {
        $emoji = Appreciation::nettoyerEmoji($appreciation->emoji ?? '');

        return $emoji !== '' ? $emoji : '●';
    }

    /**
     * Pied du livret de maternelle, sur le modèle fourni par l'école : les
     * codes d'appréciation et l'assiduité côte à côte, un cadre de
     * commentaires sur toute la largeur, puis les trois signatures.
     *
     * Aucun tableau de ce pied ne porte `.no-border` : la règle est posée en
     * `!important` et s'applique à TOUTE cellule descendante — un cadre
     * imbriqué dedans n'aurait jamais de bordure. Les cellules de mise en
     * page annulent donc la leur une par une, en style en ligne.
     */
    private function piedMaternelle(array $bulletin, array $donnees): string
    {
        $legende = '<div class="bloc-titre">'.$this->bi("Codes d'appréciation", 'Assessment codes', self::ARDOISE).'</div>';

        foreach (collect($donnees['appreciations'] ?? []) as $appreciation) {
            [$premier, $second] = $this->langues(
                $appreciation->label_fr,
                $appreciation->label_en ?: $appreciation->label_fr,
            );

            $legende .= '<div class="codes-l">'
                .'<span style="font-family:symbola;color:'.$this->e($appreciation->couleur).';">'
                .$this->e($this->visage($appreciation)).'</span> '
                .'<b style="color:'.$this->e($appreciation->couleur).';">'.$this->e($premier).'</b>'
                .($second !== $premier ? ' <span style="color:'.self::ARDOISE.';">/ '.$this->e($second).'</span>' : '')
                .'</div>';
        }

        $ligneAbsence = fn (string $fr, string $en, int $jours) => '<tr>'
            .'<td class="left" style="'.self::SANS_BORDURE.'">'.$this->bi($fr, $en).' : </td>'
            .'<td class="left" style="'.self::SANS_BORDURE.'width:12mm;"><b>'.$jours.'</b></td></tr>';

        $absences = '<div class="bloc-titre">'.$this->bi('Assiduité', 'Attendance', self::ARDOISE).'</div>'
            .'<table style="font-size:2.4mm;margin:0;">'
            .$ligneAbsence('Jours justifiés', 'Justified absences', (int) ($bulletin['jours_justifies'] ?? 0))
            .$ligneAbsence('Jours non justifiés', 'Unjustified absences', (int) ($bulletin['jours_non_justifies'] ?? 0))
            .'</table>';

        $blocs = '<table style="margin:1mm 0 0 0;"><tr>'
            .'<td class="left" style="width:49%;'.self::CADRE_MAT.'">'.$legende.'</td>'
            .'<td style="width:2%;'.self::SANS_BORDURE.'">&nbsp;</td>'
            .'<td class="left" style="width:49%;'.self::CADRE_MAT.'">'.$absences.'</td>'
            .'</tr></table>';

        // Zone à remplir à la main après impression : deux lignes à écrire.
        $commentaires = '<div class="bloc-rond" style="margin-top:1.5mm;">'
            .'<div class="bloc-titre">'.$this->bi('Commentaires', 'General observations', self::ARDOISE).'</div>'
            .'<div class="ligne-remplir">&nbsp;</div><div class="ligne-remplir">&nbsp;</div>'
            .'</div>';

        return $blocs.$commentaires.$this->signaturesMaternelle($donnees);
    }

    /**
     * Les trois signataires du livret, avec le téléphone de chacun quand
     * l'établissement l'a saisi — c'est ainsi que la maquette de l'école le
     * présente, et une famille qui a une question appelle ce numéro. Rien
     * n'est inventé : un champ vide ne laisse qu'un titre et sa ligne.
     */
    private function signaturesMaternelle(array $donnees): string
    {
        $colonnes = [
            [$this->biEmpile("L'Enseignante", 'Class teacher', self::MAT_CADRE), $donnees['classe']->titulaire?->telephone],
            [$this->biEmpile('La Directrice', 'The Head teacher', self::MAT_CADRE), $donnees['school']->phone],
            [$this->e('Parent'), null],
        ];

        $titres = '';
        $lignes = '';

        foreach ($colonnes as $rang => [$titre, $telephone]) {
            if ($rang > 0) {
                $titres .= '<td style="'.self::SANS_BORDURE.'width:4%;"></td>';
                $lignes .= '<td style="'.self::SANS_BORDURE.'width:4%;"></td>';
            }

            $titres .= '<td style="'.self::SANS_BORDURE.'width:30%;font-weight:bold;">'.$titre
                .($telephone
                    ? '<br><span class="sign-tel">'.$this->bi('Tél', 'Tel', self::MAT_CADRE).' : '.$this->e($telephone).'</span>'
                    : '')
                .'</td>';
            $lignes .= '<td class="ligne-signature">&nbsp;</td>';
        }

        return '<table style="margin-top:2mm;font-size:2.5mm;">'
            .'<tr>'.$titres.'</tr><tr>'.$lignes.'</tr></table>';
    }

    /**
     * Même rendu compact que `BulletinGenerator::appreciationsSequence()` —
     * « Séq.1: ... / Séq.2: ... » — pour les appréciations de séquence (point
     * 16 de la punch-list), affichées sous l'observation de la matière ou de
     * la compétence quand l'une au moins est renseignée.
     */
    private function appreciationsSequence(array $ligne): string
    {
        $seq1 = $ligne['appreciation_sequence_1'] ?? null;
        $seq2 = $ligne['appreciation_sequence_2'] ?? null;

        if ($seq1 === null && $seq2 === null) {
            return '';
        }

        $parties = [];
        if ($seq1 !== null) {
            $parties[] = $this->valeur('Séq.1', 'Seq.1').': '.$this->e($seq1);
        }
        if ($seq2 !== null) {
            $parties[] = $this->valeur('Séq.2', 'Seq.2').': '.$this->e($seq2);
        }

        return '<br><span style="font-size:2.1mm;color:'.self::ARDOISE.';">'.implode(' / ', $parties).'</span>';
    }

    /**
     * Grille de notes : une ligne par volet d'évaluation. Chaque séquence
     * apporte deux colonnes — la note du volet, puis le total de la matière
     * pour cette séquence (fusionné sur la hauteur du bloc) — avant la note
     * trimestrielle et l'appréciation, elles aussi fusionnées.
     */
    private function tableauNotes(array $bulletin, array $donnees): string
    {
        $sequences = $donnees['sequences']->values();
        $nb = max($sequences->count(), 1);

        // Matières et Évaluation reçoivent le maximum : ce sont les deux
        // colonnes dont le contenu (intitulé de matière, libellé de volet) ne
        // doit jamais retourner à la ligne. Le reste — notes chiffrées, codes
        // courts (EXPERT/CA/CBA/CNA) — n'a besoin que d'une fraction de cette largeur,
        // d'où des libellés d'en-tête eux-mêmes abrégés (Seq., Appr.) pour ne
        // pas forcer une colonne plus large que son contenu.
        $wEval = 14;
        $wSeqNote = 6;
        $wSeqTotal = 6;
        $wTrim = 8;
        // « EXPERT » est le plus long des quatre sigles : à 7 % il se repliait
        // sur deux lignes et grandissait toute la rangée de la compétence.
        $wAppr = 9;
        // « Observations » tient sur une largeur fixe et modeste : c'est une
        // colonne souvent vide, et chaque point qu'elle prenait allongeait les
        // intitulés de matière sur trois ou quatre lignes — de quoi pousser le
        // bulletin sur une deuxième page. Le reste de la largeur va donc à
        // « Matières », qui absorbe désormais le jeu laissé par les séquences.
        $wObs = 16;
        $wComp = max(100 - $wEval - ($wSeqNote + $wSeqTotal) * $nb - $wTrim - $wAppr - $wObs, 18);

        $entete = '<tr>'
            .'<th class="left" rowspan="2" style="width:'.$wComp.'%;">'.$this->biEmpile('Matières', 'Subjects', MaquetteBulletin::SECOND).'</th>'
            .'<th rowspan="2" style="width:'.$wEval.'%;">'.$this->biEmpile('Évaluation', 'Assessment', MaquetteBulletin::SECOND).'</th>';
        foreach ($sequences as $rang => $sequence) {
            $entete .= '<th colspan="2" class="'.$this->tinteSequence($rang).'">'
                .$this->e($this->abregerSequence($sequence->libelle)).'</th>';
        }
        $entete .= '<th rowspan="2" style="width:'.$wTrim.'%;">'.$this->biEmpile('Trim.', 'Term', MaquetteBulletin::SECOND).'</th>'
            .'<th rowspan="2" style="width:'.$wAppr.'%;">'.$this->biEmpile('Appr.', 'Rem.', MaquetteBulletin::SECOND).'</th>'
            .'<th rowspan="2" style="width:'.$wObs.'%;">'.$this->biEmpile('Observations', 'Remarks', MaquetteBulletin::SECOND).'</th>'
            .'</tr><tr>';
        foreach ($sequences as $rang => $sequence) {
            $tinte = $this->tinteSequence($rang);
            $entete .= '<th style="width:'.$wSeqNote.'%;" class="'.$tinte.'">'.$this->biEmpile('Note', 'Mark', MaquetteBulletin::SECOND).'</th>'
                .'<th style="width:'.$wSeqTotal.'%;" class="'.$tinte.'">Total</th>';
        }
        $entete .= '</tr>';

        $corps = '';
        foreach ($bulletin['lignes'] as $ligne) {
            $nbVolets = max(count($ligne['volets']), 1);
            $couleur = self::COULEURS_APPRECIATION[$ligne['appreciation']] ?? '#333';

            foreach ($ligne['volets'] as $index => $volet) {
                $corps .= '<tr>';

                if ($index === 0) {
                    $corps .= '<td class="left matiere-cell" rowspan="'.$nbVolets.'">'
                        .'<span class="matiere">'.$this->nomCompetence($ligne).'</span><br>'
                        .'<span class="bareme">'.$this->bi('Sur', 'Over', self::ARDOISE).' '.$ligne['bareme'].'</span>'
                        .(! empty($ligne['observation'])
                            ? '<br><span class="bareme">'.$this->valeur('Observation', 'Remark').' : '.$this->e($ligne['observation']).'</span>'
                            : '')
                        .$this->appreciationsSequence($ligne)
                        .'</td>';
                }

                $corps .= '<td class="volet left">'.$this->bi($volet['libelle'], $volet['libelle_en'], self::ARDOISE)
                    .($volet['bareme'] !== null
                        ? ' <span class="bareme">(/ '.$this->baremeVolet($volet['bareme']).')</span>'
                        : '')
                    .'</td>';

                foreach ($sequences as $sIndex => $sequence) {
                    $note = $volet['notes'][$sIndex] ?? null;
                    $classes = trim($this->tinteSequence($sIndex).' '.$this->alerteNote($note, $volet['bareme'] ?? null));

                    $corps .= '<td class="'.$classes.'">'.$this->nombre($note).'</td>';

                    if ($index === 0) {
                        $corps .= '<td class="fusion '.$this->tinteSequence($sIndex).'" rowspan="'.$nbVolets.'">'
                            .$this->nombre($ligne['totaux_sequences'][$sIndex] ?? null).'</td>';
                    }
                }

                if ($index === 0) {
                    $corps .= '<td class="note-trim" rowspan="'.$nbVolets.'">'.$this->nombre($ligne['note']).'</td>'
                        .'<td class="appr" rowspan="'.$nbVolets.'" style="color:'.$couleur.';">'
                        .$this->e($ligne['appreciation']).'</td>'
                        .'<td class="zone" rowspan="'.$nbVolets.'">&nbsp;</td>';
                }

                $corps .= '</tr>';
            }
        }

        // Ligne de synthèse : moyenne par séquence ramenée sur 20, puis le
        // total obtenu sur le barème cumulé de toutes les matières.
        $pied = '<tr class="total-row"><td class="left" colspan="2">'
            .$this->bi('Moyenne par séquence', 'Average per sequence').'</td>';
        foreach ($bulletin['moyennes_sequences'] as $moyenne) {
            $pied .= '<td colspan="2">'.$this->nombre($moyenne).'</td>';
        }
        $pied .= '<td colspan="3">Total : '.$this->nombre($bulletin['total_obtenu'])
            .' / '.$bulletin['total_bareme'].'</td></tr>';

        return '<table class="grille grille-maq"><thead>'.$entete.'</thead><tbody>'.$corps.$pied.'</tbody></table>';
    }

    /**
     * Nom d'une compétence : bilingue quand le référentiel porte les deux
     * libellés, et le seul libellé renseigné sinon — une barre oblique suivie
     * du vide n'apprend rien.
     */
    private function nomCompetence(array $ligne): string
    {
        return $ligne['matiere_en']
            ? $this->bi($ligne['matiere'], $ligne['matiere_en'], self::ARDOISE)
            : $this->e($ligne['matiere']);
    }

    /** « Séquence 1 » → « Seq. 1 » : le libellé complet vient de la base (Sequence::libelle) et ferait déborder l'en-tête à chaque séquence supplémentaire. */
    private function abregerSequence(string $libelle): string
    {
        return preg_replace('/S[ée]quences?/iu', 'Seq.', $libelle) ?? $libelle;
    }

    /**
     * Fond pêche sur une séquence sur deux : six colonnes de chiffres se
     * lisent comme une seule rangée continue, et c'est ainsi que la maquette
     * de l'école sépare les blocs.
     */
    private function tinteSequence(int $rang): string
    {
        return $rang % 2 === 1 ? 'seq-paire' : '';
    }

    /**
     * Une note sous la moitié de son barème passe en rouge. Sur quarante
     * lignes de chiffres, c'est ce qu'une famille cherche d'abord, et la
     * maquette de l'école le signale ainsi.
     */
    private function alerteNote(?float $note, ?float $bareme): string
    {
        return $note !== null && $bareme !== null && $bareme > 0 && $note < $bareme / 2
            ? 'note-basse'
            : '';
    }

    /**
     * Rang à l'ordinal dans les deux langues — « 18e / 18th ». La maquette de
     * l'école l'écrit ainsi : un rang nu se confond avec une note, et « 1er »
     * se dit autrement d'une langue à l'autre.
     *
     * @return array{fr: string, en: string}
     */
    private function ordinalRang(int $rang): array
    {
        return MaquetteBulletin::ordinalRang($rang);
    }

    /** Barème d'un volet, sans décimales inutiles (10 plutôt que 10,00 ; 7,5 pour un demi-point). */
    private function baremeVolet(float $bareme): string
    {
        return rtrim(rtrim(number_format($bareme, 2, ',', ' '), '0'), ',');
    }

    /**
     * Pied du bulletin du primaire, sur le modèle fourni par l'école : trois
     * cadres sur une ligne (codes d'appréciation, récapitulatif, statistiques
     * de la classe), puis l'assiduité, les commentaires et les signatures sur
     * toute la largeur.
     *
     * Comme au livret de maternelle, aucun de ces tableaux ne porte
     * `.no-border` : la règle est posée en `!important` et viderait de sa
     * bordure toute cellule descendante.
     */
    private function pied(array $bulletin, array $donnees): string
    {
        return '<table style="margin:1mm 0 0 0;"><tr>'
            .'<td class="left" style="width:30%;'.self::CADRE_PRIM.'">'.$this->blocCodes().'</td>'
            .'<td style="width:2%;'.self::SANS_BORDURE.'">&nbsp;</td>'
            .'<td style="width:36%;'.self::CADRE_PRIM.'">'.$this->blocRecap($bulletin, $donnees).'</td>'
            .'<td style="width:2%;'.self::SANS_BORDURE.'">&nbsp;</td>'
            .'<td class="left" style="width:30%;'.self::CADRE_PRIM.'">'.$this->blocStats($donnees).'</td>'
            .'</tr></table>'
            .$this->blocAssiduite($bulletin)
            .$this->blocCommentaires()
            .$this->signaturesPrimaire($donnees);
    }

    /** Légende des codes d'appréciation (mêmes seuils que MoyennePrimaireService::appreciationCompetence). */
    private function blocCodes(): string
    {
        return '<div class="bloc-titre" style="color:'.MaquetteBulletin::CADRE.';">'
            .$this->bi("Codes d'appréciation", 'Assessment codes', MaquetteBulletin::SECOND).'</div>'
            .$this->codeLegende('EXPERT', 'Expert (≥ 80 % du barème)', 'Expert (≥ 80% of the scale)')
            .$this->codeLegende('CA', 'Compétence Acquise (≥ 60 %)', 'Competency Acquired (≥ 60%)')
            .$this->codeLegende('CBA', "En Cours d'Acquisition (≥ 50 %)", 'Competency Being Acquired (≥ 50%)')
            .$this->codeLegende('CNA', 'Non Acquis (< 50 %)', 'Competency Not Acquired (< 50%)');
    }

    /**
     * Une ligne de la légende : le sigle, puis sa glose dans la langue du
     * document. Le sigle porte la couleur qu'il a dans la colonne « Appr. »,
     * pour qu'on relie l'un à l'autre d'un coup d'œil.
     */
    private function codeLegende(string $code, string $fr, string $en): string
    {
        return '<div class="codes-l" style="font-size:2.2mm;"><b style="color:'.(self::COULEURS_APPRECIATION[$code] ?? '#333').';">'
            .$this->e($code).'</b> '.$this->e($this->valeur($fr, $en)).'</div>';
    }

    /**
     * Récapitulatif Total / Moyenne / Rang, par séquence puis pour le
     * trimestre, l'effectif de référence du classement, et l'appréciation
     * générale en toutes lettres.
     */
    private function blocRecap(array $bulletin, array $donnees): string
    {
        $sequences = $donnees['sequences']->values();

        $entete = '<tr><td style="'.self::SANS_BORDURE.'">&nbsp;</td>';
        foreach ($sequences as $sequence) {
            $entete .= '<td class="maq-lbl" style="'.self::SANS_BORDURE.'">'
                .$this->e($this->abregerSequence($sequence->libelle)).'</td>';
        }
        $entete .= '<td class="maq-lbl" style="'.self::SANS_BORDURE.'">'.$this->bi('Trim.', 'Term', MaquetteBulletin::SECOND).'</td></tr>';

        $totalParSequence = array_fill(0, max($sequences->count(), 1), 0.0);
        foreach ($bulletin['lignes'] as $ligne) {
            foreach ($ligne['totaux_sequences'] as $i => $total) {
                $totalParSequence[$i] = ($totalParSequence[$i] ?? 0.0) + ($total ?? 0.0);
            }
        }

        $ligneTotal = '<tr><td class="left" style="'.self::SANS_BORDURE.'color:'.MaquetteBulletin::SECOND.';">Total</td>';
        foreach ($totalParSequence as $total) {
            $ligneTotal .= '<td style="'.self::SANS_BORDURE.'"><b>'.$this->nombre($total).'</b></td>';
        }
        $ligneTotal .= '<td style="'.self::SANS_BORDURE.'"><b>'.$this->nombre($bulletin['total_obtenu']).'</b></td></tr>';

        $ligneMoy = '<tr><td class="left" style="'.self::SANS_BORDURE.'color:'.MaquetteBulletin::SECOND.';">'
            .$this->bi('Moy.', 'Avg', MaquetteBulletin::SECOND).'</td>';
        foreach ($bulletin['moyennes_sequences'] as $moyenne) {
            $ligneMoy .= '<td style="'.self::SANS_BORDURE.'"><b>'.$this->nombre($moyenne).'</b></td>';
        }
        $ligneMoy .= '<td style="'.self::SANS_BORDURE.'"><b>'.$this->nombre($bulletin['moyenne_generale'] ?? null).'</b></td></tr>';

        $ligneRang = '<tr><td class="left" style="'.self::SANS_BORDURE.'color:'.MaquetteBulletin::SECOND.';">'
            .$this->bi('Rang', 'Rank', MaquetteBulletin::SECOND).'</td>';
        foreach ($sequences as $index => $sequence) {
            $ligneRang .= '<td style="'.self::SANS_BORDURE.'">'.$this->rangOrdinal($bulletin['rangs_sequences'][$index] ?? null).'</td>';
        }
        $ligneRang .= '<td style="'.self::SANS_BORDURE.'">'.$this->rangOrdinal($bulletin['rang'] ?? null).'</td></tr>';

        // L'effectif sous la ligne de rang, une fois pour les trois colonnes :
        // il est le même partout, et le répéter trois fois les élargirait.
        $effectif = '<div style="font-size:2.1mm;color:'.self::ARDOISE.';">/ '.$donnees['effectif']['total'].' '
            .$this->bi('élèves', 'pupils', self::ARDOISE).'</div>';

        return '<table style="font-size:2.3mm;margin:0;">'.$entete.$ligneTotal.$ligneMoy.$ligneRang.'</table>'
            .$effectif
            .'<div style="text-align:center;font-weight:bold;font-size:3mm;color:'.MaquetteBulletin::SECOND.';">'
            .$this->e($this->valeur(
                $bulletin['appreciation_generale'],
                $bulletin['appreciation_generale_en'] ?? $bulletin['appreciation_generale'],
            )).'</div>';
    }

    /** Rang à l'ordinal, bilingue — « 18e / 18th » ; un tiret quand il n'y en a pas. */
    private function rangOrdinal(?int $rang): string
    {
        if ($rang === null) {
            return '—';
        }

        $ordinal = $this->ordinalRang($rang);

        return '<b>'.$this->bi($ordinal['fr'], $ordinal['en'], self::ARDOISE).'</b>';
    }

    /** Statistiques de la classe : moyenne, extrêmes et taux de réussite. */
    private function blocStats(array $donnees): string
    {
        $stats = $donnees['stats'];
        $pctReussite = $stats['evalues'] > 0 ? $this->nombre($stats['admis'] / $stats['evalues'] * 100, 1).' %' : '—';

        $ligne = fn (string $fr, string $en, string $valeur) => '<tr>'
            .'<td class="left" style="'.self::SANS_BORDURE.'">'.$this->bi($fr, $en, MaquetteBulletin::SECOND).'</td>'
            .'<td style="'.self::SANS_BORDURE.'text-align:right;"><b>'.$valeur.'</b></td></tr>';

        return '<div class="bloc-titre" style="color:'.MaquetteBulletin::CADRE.';">'
            .$this->bi('Statistiques de la classe', 'Class statistics', MaquetteBulletin::SECOND).'</div>'
            .'<table style="font-size:2.3mm;margin:0;">'
            .$ligne('Moy. classe', 'Class av.', $this->nombre($stats['moyenne_classe']))
            .$ligne('Moy. max.', 'Highest av.', $this->nombre($stats['premier']))
            .$ligne('Moy. min.', 'Lowest av.', $this->nombre($stats['dernier']))
            .$ligne('% Réussite', 'Pass rate', $pctReussite)
            .'</table>';
    }

    /**
     * Assiduité. Deux des quatre lignes de la maquette sont renseignées par
     * l'application ; les deux autres — jours de présence et renvois pour
     * frais — ne sont tenues nulle part, et restent donc à remplir à la main
     * plutôt que d'afficher un zéro qui passerait pour une mesure.
     */
    private function blocAssiduite(array $bulletin): string
    {
        $valeur = fn (string $fr, string $en, ?int $jours) => '<td class="left" style="'.self::SANS_BORDURE.'padding:0.4mm 1mm;width:50%;">'
            .'<span class="maq-lbl">'.$this->bi($fr, $en, MaquetteBulletin::SECOND).'</span> : '
            .($jours !== null
                ? '<b>'.$jours.'</b>'
                : '<span style="color:#9aa5a7;">....................</span>')
            .'</td>';

        return '<div class="bloc-rond" style="border-color:'.MaquetteBulletin::CADRE.';margin-top:1.5mm;">'
            .'<table style="font-size:2.4mm;margin:0;">'
            .'<tr>'.$valeur('Jours de présence', 'Days present', null)
            .$valeur('Absences justifiées', 'Justified absences', (int) ($bulletin['jours_justifies'] ?? 0)).'</tr>'
            .'<tr>'.$valeur('Absences non justifiées', 'Unjustified absences', (int) ($bulletin['jours_non_justifies'] ?? 0))
            .$valeur('Renvois pour frais de scolarité', 'Sent home for fees', null).'</tr>'
            .'</table></div>';
    }

    /** Zone de commentaires, à écrire à la main après impression. */
    private function blocCommentaires(): string
    {
        return '<div class="bloc-rond" style="border-color:'.MaquetteBulletin::CADRE.';margin-top:1.5mm;">'
            .'<div class="bloc-titre" style="color:'.MaquetteBulletin::CADRE.';">'
            .$this->bi('Commentaires', 'General comments', MaquetteBulletin::SECOND).'</div>'
            .'<div class="ligne-remplir">&nbsp;</div><div class="ligne-remplir">&nbsp;</div></div>';
    }

    /**
     * Les trois signataires, avec le téléphone de chacun quand l'établissement
     * l'a saisi. Le cachet et la signature scannés, s'ils existent, prennent
     * la place de la ligne du chef d'établissement — l'y laisser en plus
     * ferait signer deux fois.
     */
    private function signaturesPrimaire(array $donnees): string
    {
        $directeur = $this->langues(
            TitreSignataire::fr($donnees['school']),
            TitreSignataire::en($donnees['school'], false),
        );
        $visa = (new VisaComposeService)->chemin($donnees['school']);

        $colonnes = [
            [$this->biEmpile("L'Enseignant(e)", 'Class teacher', MaquetteBulletin::SECOND), $donnees['classe']->titulaire?->telephone, null],
            [
                '<span style="color:'.MaquetteBulletin::CADRE.';">'.$this->e($directeur[0]).'</span>'
                    .'<br><span style="color:'.MaquetteBulletin::SECOND.';">'.$this->e($directeur[1]).'</span>',
                $donnees['school']->phone,
                $visa,
            ],
            [$this->e('Parent'), null, null],
        ];

        $titres = '';
        $lignes = '';

        foreach ($colonnes as $rang => [$titre, $telephone, $cachet]) {
            if ($rang > 0) {
                $titres .= '<td style="'.self::SANS_BORDURE.'width:4%;"></td>';
                $lignes .= '<td style="'.self::SANS_BORDURE.'width:4%;"></td>';
            }

            $titres .= '<td style="'.self::SANS_BORDURE.'width:30%;font-weight:bold;">'.$titre
                .($telephone
                    ? '<br><span class="sign-tel" style="color:'.MaquetteBulletin::SECOND.';">'
                        .$this->bi('Tél', 'Tel', MaquetteBulletin::SECOND).' : '.$this->e($telephone).'</span>'
                    : '')
                .'</td>';

            // Le cachet scanné tient lieu de signature : lui ajouter un filet
            // ferait signer deux fois le même chef d'établissement.
            $lignes .= $cachet !== null
                ? '<td style="'.self::SANS_BORDURE.'"><img src="'.$this->e($cachet).'" style="height:16mm;"></td>'
                : '<td class="ligne-signature">&nbsp;</td>';
        }

        return '<table style="margin-top:2mm;font-size:2.5mm;"><tr>'.$titres.'</tr><tr>'.$lignes.'</tr></table>';
    }
}
