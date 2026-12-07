<?php

namespace App\Support\Pdf;

use App\Models\Appreciation;
use App\Models\Setting;
use App\Services\SettingsCatalog;
use App\Services\VisaComposeService;
use App\Support\LangueDocument;
use App\Support\LibelleTrimestre;
use App\Support\Pdf\Concerns\RenduDocument;
use App\Support\TitreSignataire;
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

    /** Code couleur des appréciations par compétence. */
    private const COULEURS_APPRECIATION = [
        'A+' => '#15803d',
        'A' => '#166534',
        'ECA' => '#b45309',
        'NA' => '#dc2626',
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
            $mpdf->WriteHTML($this->html($donnees));

            return $mpdf->Output('', Destination::STRING_RETURN);
        } finally {
            $this->nettoyerPhotosTemporaires();
        }
    }

    /** Chemin du cadre décoratif de la maternelle, nul hors maternelle ou si le thème est « aucun ». */
    private ?string $decor = null;

    private function html(array $donnees): string
    {
        $pages = [];

        $parAppreciation = ($donnees['mode'] ?? 'note') === 'appreciation';

        foreach ($donnees['eleves'] as $bulletin) {
            $pages[] = $this->enTeteEcole($donnees['school'])
                .$this->titre($donnees)
                .$this->infosEleve($bulletin, $donnees)
                .($parAppreciation
                    ? $this->tableauAppreciations($bulletin, $donnees)
                    : $this->tableauNotes($bulletin, $donnees))
                .($parAppreciation
                    // Ni moyenne, ni rang, ni récapitulatif : la maternelle ne
                    // classe pas ses élèves. Restent la légende et les signatures.
                    ? $this->piedMaternelle($bulletin, $donnees)
                    : $this->pied($bulletin, $donnees));
        }

        if ($pages === []) {
            $pages[] = $this->enTeteEcole($donnees['school'])
                .'<p style="text-align:center;margin-top:20mm;">Aucun élève actif dans cette classe.</p>';
        }

        return '<!DOCTYPE html><html><head><meta charset="UTF-8">'.$this->styles().'</head><body>'
            .implode('<pagebreak />', $pages)
            .'</body></html>';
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
            .'.photo-frame{border:0.35mm dashed '.self::VIOLET.';text-align:center;vertical-align:middle;font-weight:bold;color:'.self::VIOLET.';}'
            .'.photo-ronde{text-align:center;vertical-align:middle;}'
            .'table.pied-bloc{width:100%;border-collapse:collapse;margin:0 0 1mm 0;}'
            .'table.pied-bloc td,table.pied-bloc th{border:0.4px solid #999;padding:0.6mm;font-size:2.1mm;line-height:1.1;}'
            .'table.pied-bloc th{background-color:'.self::VERT.';color:#000;}'
            .'.codes-cell{text-align:left;padding:1mm;}'
            .'.codes-titre{font-weight:bold;text-decoration:underline;margin-bottom:0.4mm;}'
            .'.codes-l{line-height:1.25;}'
            .'.sign-lbl{text-align:center;font-weight:bold;}'
            .'.pied-lbl{text-align:left;font-weight:bold;padding-left:1.5mm;}'
            .'.decision{margin-top:0.6mm;text-align:center;font-weight:bold;border:0.4px solid #999;padding:1mm;background:#f6f8f6;}'
            .'.th-pied{text-align:center;font-weight:bold;}'
            .'.zone-obs{height:9mm;vertical-align:top;}'
            .'.stat-lbl{text-align:left;font-weight:bold;padding-left:1.5mm;}'
            .'.stat-val{text-align:right;padding-right:1.5mm;}'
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

        // Colonne « Activités » élargie (les intitulés du référentiel sont
        // parfois longs) et colonnes de niveau resserrées : leur contenu tient
        // en un visage. Passé six colonnes — deux séquences à trois niveaux —
        // les deux colonnes de gauche rendent de la place : un intitulé
        // d'activité sait passer à la ligne, un en-tête de niveau n'a plus où.
        $wComp = $nbColonnes > 6 ? 26 : 35;
        $wEval = $nbColonnes > 6 ? 12 : 20;
        $wNiveau = max((int) round((100 - $wComp - $wEval) / max($nbColonnes, 1)), 4);
        $tailleNiveau = $nbColonnes > 6 ? '1.7mm' : '2.1mm';

        $entete = '<tr>'
            .'<th class="left" rowspan="2" style="width:'.$wComp.'%;">'.$this->biEmpile('Activités', 'Activities', self::VIOLET).'</th>'
            .'<th rowspan="2" style="width:'.$wEval.'%;">'.$this->biEmpile('Évaluation', 'Assessment', self::VIOLET).'</th>';

        foreach ($sequences as $sequence) {
            $entete .= '<th colspan="'.$appreciations->count().'">'.$this->e($this->abregerSequence($sequence->libelle)).'</th>';
        }

        // Un trimestre sans séquence retenue garde malgré tout son jeu de
        // colonnes : la grille part vide, telle que l'enseignante la remplira.
        if ($sequences->isEmpty()) {
            $entete .= '<th colspan="'.$appreciations->count().'">&nbsp;</th>';
        }

        $entete .= '</tr><tr>';

        for ($colonne = 0; $colonne < $nbSequences; $colonne++) {
            foreach ($appreciations as $appreciation) {
                $entete .= '<th style="width:'.$wNiveau.'%;">'
                    .($appreciation->emoji ? '<span style="font-family:symbola;font-size:4mm;">'.$this->e(Appreciation::nettoyerEmoji($appreciation->emoji)).'</span><br>' : '')
                    // Libellé en graisse normale : « En cours d'acquisition »
                    // en gras ne tenait plus dans sa colonne et se coupait au
                    // milieu du mot. L'émoji, lui, reste la marque de l'en-tête.
                    .'<span style="font-size:'.$tailleNiveau.';font-weight:normal;">'
                    .$this->e($this->valeur($appreciation->label_fr, $appreciation->label_en ?: $appreciation->label_fr))
                    .'</span></th>';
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

                $corps .= '<td class="volet left">'.$this->bi($volet['libelle'], $volet['libelle_en'], self::ARDOISE).'</td>';

                for ($colonne = 0; $colonne < $nbSequences; $colonne++) {
                    $atteinte = $volet['appreciations'][$colonne]['id'] ?? null;

                    foreach ($appreciations as $appreciation) {
                        $corps .= $appreciation->id === $atteinte
                            ? '<td style="color:'.$this->e($appreciation->couleur).';font-family:symbola;font-size:4.5mm;">'
                            .$this->e($this->visage($appreciation)).'</td>'
                            : '<td>&nbsp;</td>';
                    }
                }

                $corps .= '</tr>';
            }
        }

        return '<table class="grille"><thead>'.$entete.'</thead><tbody>'.$corps.'</tbody></table>';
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

    /** Pied de la maternelle : la légende des niveaux, puis les signatures. */
    private function piedMaternelle(array $bulletin, array $donnees): string
    {
        $legende = '<div class="codes-titre">'.$this->bi("Codes d'appréciation", 'Assessment codes').'</div>';

        foreach (collect($donnees['appreciations'] ?? []) as $appreciation) {
            $legende .= '<div class="codes-l">'
                .'<span style="color:'.$this->e($appreciation->couleur).';">■</span> '
                .($appreciation->emoji ? '<span style="font-family:symbola;">'.$this->e(Appreciation::nettoyerEmoji($appreciation->emoji)).'</span> ' : '')
                .($appreciation->label_en
                    ? '<b>'.$this->e($this->langues($appreciation->label_fr, $appreciation->label_en)[0]).'</b>'
                        .' <span style="color:'.self::ACCENT.';">/ '
                        .$this->e($this->langues($appreciation->label_fr, $appreciation->label_en)[1]).'</span>'
                    : '<b>'.$this->e($appreciation->label_fr).'</b>')
                .'</div>';
        }

        $absences = '<table class="pied-bloc"><tr><th colspan="2">'.$this->bi('Assiduité', 'Attendance', self::VIOLET).'</th></tr>'
            .'<tr><td class="left">'.$this->bi('Jours justifiés', 'Justified').'</td><td>'.(int) ($bulletin['jours_justifies'] ?? 0).'</td></tr>'
            .'<tr><td class="left">'.$this->bi('Jours non justifiés', 'Unjustified').'</td><td>'.(int) ($bulletin['jours_non_justifies'] ?? 0).'</td></tr>'
            .'</table>';

        $signatures = '<table class="pied-bloc">'
            .'<tr><td class="sign-lbl">'.$this->biEmpile("L'Enseignant", 'Class teacher', self::ACCENT).'</td>'
            .'<td class="sign-lbl">Parent</td></tr>'
            .'<tr><td class="zone">&nbsp;</td><td class="zone">&nbsp;</td></tr></table>';

        return '<table class="no-border"><tr>'
            .'<td style="width:40%;vertical-align:top;border:none;">'
            .'<table class="pied-bloc"><tr><td class="codes-cell">'.$legende.'</td></tr></table></td>'
            .'<td style="width:26%;vertical-align:top;border:none;padding:0 2mm;">'.$absences.'</td>'
            .'<td style="width:34%;vertical-align:top;border:none;">'.$signatures.'</td>'
            .'</tr></table>';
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
        // courts (A+/A/ECA/NA) — n'a besoin que d'une fraction de cette largeur,
        // d'où des libellés d'en-tête eux-mêmes abrégés (Seq., Appr.) pour ne
        // pas forcer une colonne plus large que son contenu.
        $wEval = 14;
        $wSeqNote = 6;
        $wSeqTotal = 6;
        $wTrim = 8;
        $wAppr = 7;
        // « Observations » tient sur une largeur fixe et modeste : c'est une
        // colonne souvent vide, et chaque point qu'elle prenait allongeait les
        // intitulés de matière sur trois ou quatre lignes — de quoi pousser le
        // bulletin sur une deuxième page. Le reste de la largeur va donc à
        // « Matières », qui absorbe désormais le jeu laissé par les séquences.
        $wObs = 16;
        $wComp = max(100 - $wEval - ($wSeqNote + $wSeqTotal) * $nb - $wTrim - $wAppr - $wObs, 18);

        $entete = '<tr>'
            .'<th class="left" rowspan="2" style="width:'.$wComp.'%;">'.$this->biEmpile('Matières', 'Subjects', self::VIOLET).'</th>'
            .'<th rowspan="2" style="width:'.$wEval.'%;">'.$this->biEmpile('Évaluation', 'Assessment', self::VIOLET).'</th>';
        foreach ($sequences as $sequence) {
            $entete .= '<th colspan="2">'.$this->e($this->abregerSequence($sequence->libelle)).'</th>';
        }
        $entete .= '<th rowspan="2" style="width:'.$wTrim.'%;">'.$this->biEmpile('Trim.', 'Term', self::VIOLET).'</th>'
            .'<th rowspan="2" style="width:'.$wAppr.'%;">'.$this->biEmpile('Appr.', 'Rem.', self::VIOLET).'</th>'
            .'<th rowspan="2" style="width:'.$wObs.'%;">'.$this->biEmpile('Observations', 'Remarks', self::VIOLET).'</th>'
            .'</tr><tr>';
        foreach ($sequences as $sequence) {
            $entete .= '<th style="width:'.$wSeqNote.'%;">'.$this->biEmpile('Note', 'Mark', self::VIOLET).'</th>'
                .'<th style="width:'.$wSeqTotal.'%;">Total</th>';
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
                    $corps .= '<td>'.$this->nombre($volet['notes'][$sIndex] ?? null).'</td>';

                    if ($index === 0) {
                        $corps .= '<td class="fusion" rowspan="'.$nbVolets.'">'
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

        return '<table class="grille"><thead>'.$entete.'</thead><tbody>'.$corps.$pied.'</tbody></table>';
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

    /** Barème d'un volet, sans décimales inutiles (10 plutôt que 10,00 ; 7,5 pour un demi-point). */
    private function baremeVolet(float $bareme): string
    {
        return rtrim(rtrim(number_format($bareme, 2, ',', ' '), '0'), ',');
    }

    /** Pied de bulletin en trois blocs : codes/signatures, récap/décision, observations/statistiques. */
    private function pied(array $bulletin, array $donnees): string
    {
        return '<table class="no-border"><tr>'
            .'<td style="width:34%;vertical-align:top;border:none;">'.$this->piedGauche().'</td>'
            .'<td style="width:32%;vertical-align:top;border:none;padding:0 2mm;">'.$this->piedRecap($bulletin, $donnees).'</td>'
            .'<td style="width:34%;vertical-align:top;border:none;">'.$this->piedDroite($bulletin, $donnees).'</td>'
            .'</tr></table>';
    }

    /** Légende des codes d'appréciation (mêmes seuils que MoyennePrimaireService::appreciationCompetence) et cartouches de signature. */
    private function piedGauche(): string
    {
        $codes = '<div class="codes-titre">'.$this->bi("Codes d'appréciation", 'Assessment codes').'</div>'
            .'<div class="codes-l"><b>A+</b> '.$this->e($this->valeur('Expert (≥ 80 % du barème)', 'Expert (≥ 80% of the scale)')).'</div>'
            .'<div class="codes-l"><b>A</b> '.$this->e($this->valeur('Compétence Acquise (≥ 60 %)', 'Competency Acquired (≥ 60%)')).'</div>'
            .'<div class="codes-l"><b>ECA</b> '.$this->e($this->valeur("En Cours d'Acquisition (≥ 50 %)", 'Being Acquired (≥ 50%)')).'</div>'
            .'<div class="codes-l"><b>NA</b> '.$this->e($this->valeur('Non Acquis (< 50 %)', 'Not Acquired (< 50%)')).'</div>';

        return '<table class="pied-bloc"><tr><td colspan="2" class="codes-cell">'.$codes.'</td></tr>'
            .'<tr><td class="sign-lbl">'.$this->biEmpile("L'Enseignant", 'Class teacher', self::ACCENT).'</td>'
            .'<td class="sign-lbl">Parent</td></tr>'
            .'<tr><td class="zone">&nbsp;</td><td class="zone">&nbsp;</td></tr></table>';
    }

    /** Récapitulatif Total/Moyenne/Rang par séquence puis pour le trimestre, et appréciation générale. */
    private function piedRecap(array $bulletin, array $donnees): string
    {
        $sequences = $donnees['sequences']->values();

        $entete = '<tr><th class="left">&nbsp;</th>';
        foreach ($sequences as $sequence) {
            $entete .= '<th>'.$this->e($this->abregerSequence($sequence->libelle)).'</th>';
        }
        $entete .= '<th>'.$this->bi('Trim.', 'Term', self::ACCENT).'</th></tr>';

        $totalParSequence = array_fill(0, max($sequences->count(), 1), 0.0);
        foreach ($bulletin['lignes'] as $ligne) {
            foreach ($ligne['totaux_sequences'] as $i => $total) {
                $totalParSequence[$i] = ($totalParSequence[$i] ?? 0.0) + ($total ?? 0.0);
            }
        }

        $ligneTotal = '<tr><td class="pied-lbl">Total</td>';
        foreach ($totalParSequence as $total) {
            $ligneTotal .= '<td>'.$this->nombre($total).'</td>';
        }
        $ligneTotal .= '<td>'.$this->nombre($bulletin['total_obtenu']).'</td></tr>';

        $ligneMoy = '<tr><td class="pied-lbl">'.$this->bi('Moy.', 'Avg').'</td>';
        foreach ($bulletin['moyennes_sequences'] as $moyenne) {
            $ligneMoy .= '<td>'.$this->nombre($moyenne).'</td>';
        }
        $ligneMoy .= '<td class="value">'.$this->nombre($bulletin['moyenne_generale'] ?? null).'</td></tr>';

        // Le rang de chaque séquence à côté de sa moyenne : une famille qui
        // lit « 15,28 » veut savoir ce que cela vaut dans la classe, et la
        // ligne restait vide alors que le classement existe
        // ({@see \App\Services\MoyennePrimaireService::classementsSequences()}).
        // L'effectif n'est rappelé qu'au trimestre : il est le même partout,
        // et ces colonnes-là n'ont pas la largeur de le répéter.
        $ligneRang = '<tr><td class="pied-lbl">'.$this->bi('Rang', 'Rank').'</td>';
        foreach ($sequences as $index => $sequence) {
            $rang = $bulletin['rangs_sequences'][$index] ?? null;
            $ligneRang .= '<td>'.($rang !== null ? $this->e((string) $rang) : '—').'</td>';
        }
        $ligneRang .= '<td class="value">'.($bulletin['rang'] ?? '—').' / '.$donnees['effectif']['total'].'</td></tr>';

        return '<table class="pied-bloc">'.$entete.$ligneTotal.$ligneMoy.$ligneRang.'</table>'
            .'<div class="decision">'.$this->e($this->valeur(
                $bulletin['appreciation_generale'],
                $bulletin['appreciation_generale_en'] ?? $bulletin['appreciation_generale'],
            )).'</div>';
    }

    /** Observations générales (zone libre), statistiques de classe et signature du directeur. */
    private function piedDroite(array $bulletin, array $donnees): string
    {
        $stats = $donnees['stats'];
        $visa = (new VisaComposeService)->chemin($donnees['school']);
        $celluleVisa = $visa !== null ? '<img src="'.$this->e($visa).'" style="height:20mm;">' : '';
        // Sans cachet ni signature scannés, la ligne de soulignement reste le
        // seul repère pour une signature manuscrite ; avec eux, elle ferait doublon.
        $ligneSignature = $visa === null ? '<br>_______________' : '';
        $pctReussite = $stats['evalues'] > 0 ? $this->nombre($stats['admis'] / $stats['evalues'] * 100, 1).' %' : '—';
        $directeur = $this->langues(
            TitreSignataire::fr($donnees['school']),
            TitreSignataire::en($donnees['school'], false),
        );

        return '<table class="pied-bloc"><tr><td class="th-pied">'.$this->biEmpile('Observations générales', 'General remarks', self::ACCENT).'</td></tr>'
            .'<tr><td class="zone-obs">&nbsp;</td></tr></table>'
            .'<table class="pied-bloc" style="margin-top:2mm;">'
            .'<tr><td class="stat-lbl">'.$this->bi('Moy. classe', 'Class av.').'</td>'
            .'<td class="stat-val">'.$this->nombre($stats['moyenne_classe']).'</td></tr>'
            .'<tr><td class="stat-lbl">Max / Min</td><td class="stat-val">'
            .$this->nombre($stats['premier']).' / '.$this->nombre($stats['dernier']).'</td></tr>'
            .'<tr><td class="stat-lbl">'.$this->bi('% Réussite', 'Pass rate').'</td>'
            .'<td class="stat-val">'.$pctReussite.'</td></tr></table>'
            .'<table class="no-border" style="margin-top:2mm;"><tr><td style="border:none;text-align:center;">'
            .'<b>'.$this->e($directeur[0]).'</b><br>'
            .'<span style="color:'.self::ACCENT.';">'.$this->e($directeur[1]).'</span><br>'
            .$celluleVisa.$ligneSignature.'</td></tr></table>';
    }
}
