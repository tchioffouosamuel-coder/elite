<?php

namespace App\Support\Pdf;

use App\Models\Eleve;
use App\Models\School;
use App\Models\Trimestre;
use App\Services\VisaComposeService;
use App\Support\LangueDocument;
use App\Support\LibelleTrimestre;
use App\Support\Pdf\Concerns\RenduDocument;
use App\Support\SignatureBulletin;
use App\Support\TitreSignataire;
use Endroid\QrCode\Builder\Builder;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Bulletins de notes, portage de report_cards_single.php (_smapp).
 *
 * Comme le legacy, le HTML est assemblé en PHP puis rendu par mPDF, et un seul
 * document couvre toute la classe : un élève par page, séparés par <pagebreak/>.
 * On ne passe pas par Blade — la mise en page dépend de calculs (colonnes de
 * séquences variables, groupes de matières) que le legacy fait au fil de la
 * construction de la chaîne.
 */
class BulletinGenerator
{
    use RenduDocument;

    /**
     * Le barème du secondaire, dans l'ordre décroissant
     * ({@see \App\Services\MoyenneService::lettreCote()}). Il n'y a ni E ni
     * F : l'échelle s'arrête à D, et c'est elle qui fait foi sur le bulletin.
     */
    private const COTES = ['A+', 'A', 'B+', 'B', 'C+', 'C', 'D'];

    public function build(array $donnees): string
    {
        $this->anglaisDAbord = LangueDocument::anglaisDAbord($donnees['classe']);

        $mpdf = MpdfFactory::make([
            'orientation' => 'P',
            'margin_top' => 8,
            'margin_bottom' => 8,
        ], $donnees['school']);
        $mpdf->SetTitle('Bulletins '.$donnees['classe']->nom.' — '.LibelleTrimestre::fr($donnees['trimestre']));

        // Filigrane plus marqué que sur les autres documents : une page aussi
        // dense en tableaux porte mieux un repère visuel large qu'un document
        // court comme le PV de conseil ou le bilan disciplinaire.
        MpdfFactory::appliquerFiligrane($mpdf, $donnees['school'], largeurMm: 150);

        try {
            $this->ecrire($mpdf, $donnees);

            return $mpdf->Output('', Destination::STRING_RETURN);
        } finally {
            $this->nettoyerPhotosTemporaires();
        }
    }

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

        foreach ($donnees['eleves'] as $bulletin) {
            $vide = false;

            yield $this->header($donnees)
                .$this->infosEleve($bulletin, $donnees)
                .$this->tableauNotes($bulletin, $donnees)
                .$this->tableauSynthese($bulletin, $donnees)
                .$this->tableauRappel($bulletin, $donnees['school'])
                .$this->blocCommentaires($bulletin['eleve'], $donnees['trimestre'])
                .$this->signatures($donnees);
        }

        if ($vide) {
            yield $this->header($donnees)
                .'<p style="text-align:center;margin-top:20mm;">Aucun élève actif dans cette classe.</p>';
        }
    }

    /**
     * La boîte par défaut du logo (`RenduDocument::logoBoiteMax()`) domine trop
     * la page sur un bulletin, dense en tableaux : on la réduit ici sans
     * toucher au réglage partagé, qui reste adapté aux autres documents (PV,
     * bilans…).
     */
    protected function logoBoiteMax(): array
    {
        return ['largeur' => 28.0, 'hauteur' => 17.0];
    }

    private function styles(): string
    {
        // L'habillage de la maquette de l'école, le même qu'au primaire et à
        // la maternelle : on encadre au lieu de remplir ({@see MaquetteBulletin}).
        return '<style>'.$this->stylesBase().MaquetteBulletin::css()
            /*
             * La grille du secondaire garde la densité du primaire, et pour
             * la même raison : la place manque.
             *
             * L'école a demandé un texte plus grand. Mesuré : à 2,5 mm, une
             * classe de quatorze matières ne tient plus sur une page. Or
             * vingt-neuf des trente-quatre classes d'Elites-tech en comptent
             * quatorze ou plus — l'agrandissement n'aurait profité qu'à cinq
             * classes, en envoyant les autres sur une seconde feuille.
             *
             * La densité est déclarée ici plutôt que dans MaquetteBulletin,
             * qui ne porte plus que l'habillage : deux classes sur un même
             * tableau seraient un piège, car la règle la plus spécifique
             * l'emporte sur la dernière écrite, et une surcharge posée sur
             * `.grille-sec td` perdrait en silence contre `table.grille-maq td`.
             */
            .'table.grille-sec td,table.grille-sec th{font-size:2.4mm;line-height:1;padding:0.2px 1px;}'
            .'table.grille-sec .mini{font-size:2.5mm;line-height:1.25;}'
            // L'en-tête de l'établissement, resserré pour ce document seul.
            // Les mentions ministérielles tiennent sur six lignes et l'arrêté
            // d'ouverture sur une septième : mesuré, l'en-tête prend quarante
            // millimètres avant que le bulletin ait commencé. Les autres
            // documents (reçus, bilans) gardent le réglage partagé, ils ont
            // la place.
            .'.header-table td{font-size:2.3mm;}'
            .'.header-table{margin-bottom:2px;}'
            .'.lh-1{line-height:1.1;}'
            // Commentaires et signatures, repris du livret de maternelle que
            // l'école a montré en exemple : on encadre, et on laisse de quoi
            // écrire à la main.
            // Serré : ces deux blocs sont venus s'ajouter sous une grille qui
            // occupait déjà la page entière dans les classes à dix-huit
            // matières. Chaque millimètre repris ici est un millimètre qui
            // n'envoie pas le bulletin sur une seconde feuille.
            .'.bloc-sec{border:0.35mm solid '.MaquetteBulletin::CADRE.';border-radius:2mm;padding:0.8mm 2mm;margin-top:1mm;}'
            .'.titre-sec{color:'.MaquetteBulletin::CADRE.';font-weight:bold;font-size:2.6mm;margin-bottom:0.5mm;}'
            .'.remplir-sec{border:none;border-bottom:0.25mm solid #9fb4ce;height:4mm;}'
            .'.signature-sec{border:none;border-bottom:0.3mm solid #8d9a9c;height:5mm;}'
            .'.tel-sec{font-size:2.2mm;color:'.MaquetteBulletin::SECOND.';}'
            .'</style>';
    }

    /** En-tête bilingue à trois colonnes : mentions FR, logo, mentions EN. */
    private function header(array $donnees): string
    {
        $school = $donnees['school'];

        $ordinal = MaquetteBulletin::ordinalRang((int) ($donnees['trimestre']->ordre ?? 1));

        [$premier, $second] = $this->langues(
            'BULLETIN DE NOTES DU '.$ordinal['fr'].' TRIMESTRE',
            $ordinal['en'].' TERM REPORT CARD',
        );

        return $this->enTeteEcole($school)
            .MaquetteBulletin::titre(
                $this->e($premier),
                $this->e($second),
                $this->e($donnees['annee']?->libelle ?? '—'),
            );
    }

    private function infosEleve(array $bulletin, array $donnees): string
    {
        $eleve = $bulletin['eleve'];
        $classe = $donnees['classe'];
        $effectif = $donnees['effectif'];

        // Format photo d'identité (22 x 27 mm) : à 16 x 19 mm le visage
        // restait trop petit pour être reconnu sur le papier, alors que c'est
        // à ça que sert une photo sur un bulletin remis en main propre. On
        // s'arrête là plutôt que d'aller au 35 x 45 mm officiel — chaque
        // millimètre pris ici pousse la grille de notes vers une seconde page.
        // La cellule qui la porte passe à 13 % de la largeur utile, soit un
        // peu plus de 23 mm : elle tient sans écraser les trois champs par
        // ligne du bloc d'identité.
        // La photo elle-même est ronde — le disque est découpé dans le PNG,
        // mPDF ne détourant pas une image par CSS — et carrée de 23 mm : un
        // liseré rectangulaire autour trahirait le carré d'origine, il saute.
        $photo = $this->photoCirculaire($this->cheminImage($eleve->photo_path));
        $cellulephoto = $photo !== null
            ? '<img style="width:19mm;height:19mm;" src="'.$this->e($photo).'">'
            // Une cellule, seule à honorer une hauteur fixe : mPDF dimensionne
            // un bloc sur son contenu, et le cadre se réduisait aux initiales.
            : '<table style="width:19mm;"><tr>'
                .'<td class="photo-maq" style="width:19mm;height:19mm;font-size:6mm;">'
                .$this->e($this->initiales($eleve)).'</td></tr></table>';

        // Pas de `no-border` sur ce tableau : la règle annule par `!important`
        // toute bordure de cellule descendante, et l'emplacement de la photo
        // ne pouvait plus porter la sienne. Les deux cellules la posent elles-
        // mêmes en ligne, ce qui revient au même sans frapper leurs enfants.
        return '<div class="cartouche-maq"><table style="font-size:2.5mm;"><tr>'
            .'<td style="border:none;width:22mm;vertical-align:top;">'.$cellulephoto.'</td>'
            .'<td class="left" style="border:none;">'
            .'<div style="font-size:2.4mm;">'.$this->bi("Nom de l'élève", "Student's name", MaquetteBulletin::SECOND).' :</div>'
            .'<div class="nom-maq">'.$this->e(mb_strtoupper($eleve->nom_complet)).'</div>'
            // Trois champs par ligne à largeur explicite : sans ça, chaque
            // cellule ne prend que la largeur de son texte et laisse une bande
            // vide à droite au lieu de se répartir sur tout le bloc.
            .'<table class="no-border" style="font-size:2.5mm;margin-top:0.2mm;" width="100%"><tr>'
            .$this->champ('Né(e) le', 'Born on', $eleve->date_naissance?->format('d/m/Y'), 32)
            .$this->champ('À', 'At', $eleve->lieu_naissance, 30)
            .$this->champ('Classe', 'Class', $classe->nom, 38)
            .'</tr><tr>'
            .$this->matriculeAffiche($eleve)
            .$this->champ('Sexe', 'Gender', $eleve->sexe, 18)
            .$this->champ('Effectif', 'Enrolment',
                'M: '.$effectif['garcons'].'  F: '.$effectif['filles'].'  T: '.$effectif['total'], 52)
            .'</tr><tr>'
            .$this->champ('Statut', 'Status', $this->statutEleve(
                $eleve,
                $donnees['trimestre'],
                $bulletin['moyenne_generale'] ?? null,
                $donnees['school'],
            ), 22)
            .$this->champ('Prof. principal', 'Class master', $classe->professeurPrincipal?->nom_complet, 39)
            .$this->champ('Surveillant gén.', 'Discipline master', $classe->surveillantGeneral?->nom_complet, 39)
            .'</tr></table>'
            .'</td></tr></table></div>';
    }

    /**
     * L'identifiant porté au bulletin : le matricule national, demandé par
     * l'école, et le matricule interne à défaut.
     *
     * Le libellé suit ce qui est réellement affiché plutôt que de rester
     * figé : annoncer « Matricule national » au-dessus d'un numéro interne
     * tromperait le lecteur sur un document officiel. Sur les 378 élèves
     * d'Elites-tech, 70 n'ont pas encore de numéro national — un bulletin
     * sans aucun identifiant serait pire que l'ancien.
     *
     * Le primaire et la maternelle gardent leur matricule interne : aucun de
     * leurs 918 élèves ne porte de numéro national, le repli y vaudrait pour
     * tout le monde.
     */
    private function matriculeAffiche(Eleve $eleve): string
    {
        $national = trim((string) $eleve->matricule_national);

        return $national !== ''
            ? $this->champ('Matricule national', 'National ID', $national, 30)
            : $this->champ('Matricule', 'ID', $eleve->matricule, 30);
    }

    /**
     * Champ du cartouche : libellé bilingue en vert d'eau, valeur en gras.
     *
     * Largeurs inégales plutôt que trois colonnes fixes à 33 % : un champ
     * court comme « Sexe » (M/F) n'a pas besoin du même espace qu'« Effectif »
     * (« M: 19 F: 1 T: 20 ») ou qu'un nom de professeur.
     */
    private function champ(string $fr, string $en, ?string $valeur, int $largeur = 33): string
    {
        return '<td class="left champ-maq" style="'.MaquetteBulletin::SANS_BORDURE.'width:'.$largeur.'%;" width="'.$largeur.'%">'
            .$this->bi($fr, $en, MaquetteBulletin::SECOND).' : <b>'.$this->e($valeur ?: '—').'</b></td>';
    }

    /**
     * Grille de notes : une colonne par séquence du trimestre, les matières
     * regroupées par « groupe » d'affichage comme dans le bulletin legacy.
     */
    private function tableauNotes(array $bulletin, array $donnees): string
    {
        $sequences = $donnees['sequences'];

        // « Eval. N » plutôt que le libellé brut de la séquence (« Séquence N ») :
        // plus court, ça libère de la place dans une colonne déjà étroite.
        $entete = '<tr><th class="left">'.$this->biEmpile('Matières', 'Subjects').'</th>'
            .'<th>'.$this->biEmpile('Compétences évaluées', 'Competencies').'</th>';
        foreach ($sequences as $sequence) {
            $entete .= '<th>Eval. '.$sequence->ordre.'</th>';
        }
        $ordreTrimestre = $donnees['trimestre']->ordre;
        $entete .= '<th>'.$this->biEmpile('Trim '.$ordreTrimestre.'.', 'Term '.$ordreTrimestre).'</th><th>Coef</th><th>TxC</th>'
            .'<th>'.$this->biEmpile('Cote', 'Grade').'</th><th>Min</th><th>Max</th>'
            .'<th>'.$this->biEmpile('Rang', 'Pos.').'</th>'
            .'<th>Obs. &amp; Sign.</th></tr>';

        $corps = '';
        foreach ($bulletin['groupes'] as $lignes) {
            foreach ($lignes as $ligne) {
                $corps .= '<tr>'
                    .'<td class="left mini"><b style="font-size:2.9mm;">'.$this->e($ligne['matiere']).'</b><br>'
                    .'<span>'.$this->e($ligne['enseignant']).'</span></td>'
                    .'<td class="left mini">'.$this->competences($ligne['competences']).'</td>';

                foreach ($ligne['notes'] as $note) {
                    $corps .= '<td'.$this->alerteNote($note).'>'.$this->nombre($note).'</td>';
                }

                $corps .= '<th>'.$this->nombre($ligne['moyenne']).'</th>'
                    .'<td>'.$this->nombre($ligne['coefficient'], 1).'</td>'
                    .'<th>'.$this->nombre($ligne['total']).'</th>'
                    .'<td><b>'.$this->e($ligne['cote']).'</b></td>'
                    .'<td>'.$this->nombre($ligne['min']).'</td>'
                    .'<td>'.$this->nombre($ligne['max']).'</td>'
                    .'<td>'.$this->rangOrdinal($ligne['rang'] ?? null).'</td>'
                    .'<td class="left mini">'.$this->e($ligne['observation'] ?? '').$this->appreciationsSequence($ligne).'</td></tr>';
            }
        }

        return '<table class="grille-sec">'.$entete.$corps.'</table>';
    }

    /**
     * Un rang s'écrit à l'ordinal — « 1er », « 2è », « 1st », « 2nd » — et
     * non en nombre nu : demande de l'école, qui lisait « 4 » là où son
     * bulletin officiel porte « 4è ».
     *
     * Dans la seule langue d'instruction de la classe, à la différence du
     * primaire qui les double. Les colonnes de rang du secondaire font
     * quelques millimètres : « 12e / 12th » y passerait à la ligne, et un
     * rang est une valeur, pas un libellé de gabarit (cf. `valeur()`).
     */
    private function rangOrdinal(?int $rang): string
    {
        if ($rang === null) {
            return '—';
        }

        $ordinal = MaquetteBulletin::ordinalRang($rang);

        return $this->e($this->valeur($ordinal['fr'], $ordinal['en']));
    }

    /**
     * Une note sous la moyenne se lit en rouge, comme au primaire : sur une
     * grille de douze colonnes, c'est ce qui saute aux yeux de la famille
     * avant tout commentaire. Le barème du secondaire est toujours sur 20.
     */
    private function alerteNote(?float $note): string
    {
        return $note !== null && $note < 10.0 ? ' class="note-basse"' : '';
    }

    /**
     * Appréciations des séquences 1 et 2 (point 16 de la punch-list),
     * compactes — « Séq.1: ... / Séq.2: ... » — affichées sous l'observation
     * de trimestre quand l'une au moins est renseignée. Vide ailleurs : seul
     * le bulletin du premier trimestre les porte (cf. `BulletinService`).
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

        return '<br><span style="font-size:2.2mm;color:'.self::ARDOISE.';">'.implode(' / ', $parties).'</span>';
    }

    private function competences(array $competences): string
    {
        return implode('<br>', array_map(fn ($c) => '- '.$this->e($c), $competences));
    }

    private function tableauSynthese(array $bulletin, array $donnees): string
    {
        $stats = $donnees['stats'];

        $sanctions = $bulletin['sanctions']->isNotEmpty()
            ? $bulletin['sanctions']->map(fn ($s) => $s->motif)->implode(', ')
            : $this->valeur('Aucune', 'None');

        $distinction = collect([
            $this->libelleMention($bulletin['mention_travail']),
            $this->libelleMention($bulletin['mention_conduite']),
        ])->filter()->implode(' · ') ?: '—';

        return '<table class="grille-sec"><tr>'
            .'<th style="width:25%;">'.$this->bi('Travail', 'Work', MaquetteBulletin::CADRE).'</th>'
            .'<th style="width:20%;">'.$this->bi('Conduite', 'Conduct', MaquetteBulletin::CADRE).'</th>'
            .'<th style="width:35%;">'.$this->bi('Appréciations', 'Remarks', MaquetteBulletin::CADRE).'</th>'
            .'<th style="width:20%;">'.$this->bi('Profil classe', 'Class perf.', MaquetteBulletin::CADRE).'</th>'
            .'</tr><tr>'
            .'<td class="left mini">'
            .$this->bi('Total points', 'Total marks').' : <b>'.$this->nombre($bulletin['total_points']).'</b><br>'
            // « Total coef » s'écrit pareil dans les deux langues : le doubler
            // n'ajouterait qu'une barre oblique.
            .'Total coef : <b>'.$this->nombre($bulletin['total_coef'], 1).'</b><br>'
            .$this->bi('Moyenne', 'Av').' : <b>'.$this->nombre($bulletin['moyenne_generale']).'</b><br>'
            .$this->bi('Rang', 'Rank').' : <b>'.$this->rangOrdinal($bulletin['rang'] ?? null).'</b><br>'
            .$this->bi('Cote', 'Grade').' : <b>'.$this->e($bulletin['cote']).'</b></td>'
            .'<td class="left mini">'
            .$this->bi('Absences NJ', 'Unjustified').' : <b>'.$this->nombre($bulletin['heures_non_justifiees'], 1).' h</b><br>'
            .$this->bi('Absences J', 'Justified').' : <b>'.$this->nombre($bulletin['heures_justifiees'], 1).' h</b><br>'
            .'Sanction(s) : <span class="rouge">'.$this->e($sanctions).'</span></td>'
            .'<td class="left mini">'
            .$this->bi('Appréciation', 'Remark').' : <b>'.$this->e($this->libelleAppreciation($bulletin['appreciation'])).'</b><br>'
            .'Distinction : <b>'.$this->e($distinction).'</b><br>'
            .$this->bi('Conseil', 'Advice').' :<br><b>'
            .$this->e($this->valeur($bulletin['conseil'], $bulletin['conseil_en'] ?? $bulletin['conseil'])).'</b></td>'
            .'<td class="left mini">'
            .$this->bi('Évalués', 'Rated').' : <b>'.$stats['evalues'].'</b><br>'
            .$this->bi('Moy', 'Av').' ≥ 10 : <b>'.$stats['sup10'].' ('.$stats['pourcentage_reussite'].'%)</b><br>'
            .$this->bi('Premier', 'First').' : <b>'.$this->nombre($stats['premier']).'</b><br>'
            .$this->bi('Dernier', 'Last').' : <b>'.$this->nombre($stats['dernier']).'</b><br>'
            .$this->bi('MGC', 'Class av').' : <b>'.$this->nombre($stats['moyenne_classe']).'</b></td>'
            .'</tr></table>'
            .$this->repartitionCotes($bulletin);
    }

    /**
     * Combien de matières dans chaque cote, pour cet élève.
     *
     * Demande de l'école. Un parent lit « 3 en A, 5 en B+, 1 en D » d'un coup
     * d'œil, là où il lui fallait relire les quinze lignes de la grille pour
     * s'en faire une idée.
     *
     * Les colonnes sont celles du barème en vigueur ({@see MoyenneService::lettreCote()}),
     * et toutes y figurent, même à zéro : une cote absente du tableau se
     * lirait comme une cote qui n'existe pas, alors qu'elle veut dire
     * « aucune matière ici ».
     */
    private function repartitionCotes(array $bulletin): string
    {
        $comptes = array_fill_keys(self::COTES, 0);

        foreach ($bulletin['groupes'] as $lignes) {
            foreach ($lignes as $ligne) {
                $cote = (string) ($ligne['cote'] ?? '');

                if (array_key_exists($cote, $comptes)) {
                    $comptes[$cote]++;
                }
            }
        }

        $entete = '<th class="left" style="width:22%;">'.$this->biCompact('Cotes', 'Grades', MaquetteBulletin::CADRE).'</th>';
        $corps = '<th class="left">'.$this->bi('Matières', 'Subjects', MaquetteBulletin::SECOND).'</th>';

        foreach ($comptes as $cote => $nombre) {
            $entete .= '<th>'.$this->e($cote).'</th>';
            // Une cote qu'aucune matière n'atteint reste lisible sans peser :
            // le zéro est grisé plutôt que supprimé.
            $corps .= '<td'.($nombre === 0 ? ' style="color:#9aa0a6;"' : '').'><b>'.$nombre.'</b></td>';
        }

        return '<table class="grille-sec"><tr>'.$entete.'</tr><tr>'.$corps.'</tr></table>';
    }

    /**
     * Rappel des moyennes de l'année (une colonne par trimestre, une ligne par
     * séquence) et cartouche de visas.
     */
    private function tableauRappel(array $bulletin, School $school): string
    {
        $trimestres = $bulletin['rappel'];
        $nbLignes = max(array_map(fn ($t) => count($t['sequences']), $trimestres) ?: [0]);

        $entete = '<tr><th rowspan="2">'.$this->e($this->valeur('Éval.', 'Eval.')).'</th>';
        foreach ($trimestres as $trimestre) {
            $entete .= '<th colspan="2">'.$this->e($this->valeur(LibelleTrimestre::fr($trimestre), LibelleTrimestre::en($trimestre))).'</th>';
        }
        $entete .= '</tr><tr>';
        foreach ($trimestres as $unused) {
            $entete .= '<th>'.$this->biCompact('Moy', 'Av').'</th><th>'.$this->biCompact('Rang', 'Pos').'</th>';
        }
        $entete .= '</tr>';

        $corps = '';
        for ($i = 0; $i < $nbLignes; $i++) {
            // Même libellé « Eval. N » que la grille de notes — jamais le libellé
            // brut de la séquence, pour ne pas afficher deux vocabulaires différents
            // sur le même bulletin.
            $corps .= '<tr><th>Eval. '.($i + 1).'</th>';
            foreach ($trimestres as $trimestre) {
                $sequence = $trimestre['sequences'][$i] ?? null;
                $corps .= '<td>'.$this->nombre($sequence['moyenne'] ?? null).'</td>'
                    .'<td>'.$this->rangOrdinal($sequence['rang'] ?? null).'</td>';
            }
            $corps .= '</tr>';
        }

        $corps .= '<tr><th>'.$this->bi('Trim.', 'Term', MaquetteBulletin::CADRE).'</th>';
        foreach ($trimestres as $trimestre) {
            $corps .= '<th>'.$this->nombre($trimestre['trimestre']['moyenne']).'</th>'
                .'<th>'.$this->rangOrdinal($trimestre['trimestre']['rang'] ?? null).'</th>';
        }
        $corps .= '</tr>';

        return '<span class="legende">'.$this->legendeSigles().'</span>'
            .'<table class="grille-sec">'.$entete.$corps.'</table>';
    }

    /**
     * Glose des sigles de la colonne « Cote », sur une seule ligne : la
     * redoubler dans les deux langues la ferait passer à deux, en bas d'une
     * page déjà pleine. Elle suit donc la langue du document, comme les
     * valeurs qu'elle explique.
     */
    private function legendeSigles(): string
    {
        $sigles = $this->anglaisDAbord
            ? ['Competencies very well acquired', 'well acquired', 'acquired', 'moderately acquired', 'not acquired']
            : ['Compétences très bien acquises', 'bien acquises', 'acquises', 'moyennement acquises', 'non acquises'];

        return $this->e($sigles[0]).' (<b>CTBA</b>) — '.$this->e($sigles[1]).' (<b>CBA</b>) — '
            .$this->e($sigles[2]).' (<b>CA</b>) — '.$this->e($sigles[3]).' (<b>CMA</b>) — '
            .$this->e($sigles[4]).' (<b>CNA</b>)';
    }

    /**
     * Encadré de commentaires, laissé vierge pour être rempli à la main.
     *
     * Repris du livret de maternelle, que l'école a montré en exemple : son
     * bulletin du secondaire n'offrait nulle part où écrire une remarque
     * générale, alors que le conseil de classe en formule une.
     */
    private function blocCommentaires(Eleve $eleve, Trimestre $trimestre): string
    {
        // Le code QR occupe la droite de l'encadré, là où personne n'écrit :
        // il tenait un bloc à lui en bas de page, qui coûtait une bande de
        // papier pour une vignette de seize millimètres.
        // Les lignes à remplir sont des cellules, non des blocs : mPDF donne
        // à un <div> logé dans une cellule la largeur de son contenu, et le
        // trait se réduisait à deux millimètres. Et pas de `no-border` sur ces
        // tableaux — la règle annule par `!important` toute bordure de cellule
        // descendante, le trait avec.
        $lignes = '<table style="width:100%;"><tr><td class="remplir-sec">&nbsp;</td></tr>'
            .'<tr><td class="remplir-sec">&nbsp;</td></tr></table>';

        return '<div class="bloc-sec"><table><tr>'
            .'<td class="left" style="border:none;">'
            .'<div class="titre-sec">'.$this->bi('Commentaires', 'General observations', MaquetteBulletin::SECOND).'</div>'
            .$lignes.'</td>'
            .'<td style="border:none;width:20mm;padding-left:2mm;vertical-align:top;">'
            .$this->qrAuthenticite($eleve, $trimestre).'</td>'
            .'</tr></table></div>';
    }

    /**
     * Les trois signataires, chacun avec son téléphone quand il est saisi.
     *
     * Ils tenaient dans trois colonnes du tableau de rappel, serrées contre
     * les moyennes. L'école a montré le livret de maternelle en exemple : une
     * ligne à part, de vraies lignes à signer, et le numéro sous le titre
     * pour qu'un parent sache qui appeler.
     *
     * Le cachet scanné, s'il existe, prend la place de la ligne du chef
     * d'établissement — l'y laisser en plus ferait signer deux fois.
     */
    private function signatures(array $donnees): string
    {
        $school = $donnees['school'];
        $classe = $donnees['classe'];
        $visa = (new VisaComposeService)->chemin($school);
        $directeur = $this->langues(
            TitreSignataire::fr($school),
            TitreSignataire::en($school, false),
        );

        // Le parent signe avant que le titulaire ne vise, comme sur le
        // bulletin papier.
        $colonnes = [
            [$this->biEmpile('Signature parent', "Parent's signature", MaquetteBulletin::SECOND), null, null],
            [$this->biEmpile('Prof. principal', 'Class master', MaquetteBulletin::SECOND),
                $classe->professeurPrincipal?->telephone, null],
            [
                '<span style="color:'.MaquetteBulletin::CADRE.';">'.$this->e($directeur[0]).'</span>'
                    .'<br><span style="color:'.MaquetteBulletin::SECOND.';">'.$this->e($directeur[1]).'</span>',
                $school->phone,
                $visa,
            ],
        ];

        $titres = '';
        $lignes = '';

        foreach ($colonnes as $rang => [$titre, $telephone, $cachet]) {
            if ($rang > 0) {
                $titres .= '<td style="border:none;width:4%;"></td>';
                $lignes .= '<td style="border:none;width:4%;"></td>';
            }

            $titres .= '<td style="border:none;width:30%;font-weight:bold;">'.$titre
                .($telephone
                    ? '<br><span class="tel-sec">'.$this->bi('Tél', 'Tel', MaquetteBulletin::SECOND)
                        .' : '.$this->e($telephone).'</span>'
                    : '')
                .'</td>';

            $lignes .= $cachet !== null
                ? '<td style="border:none;"><img src="'.$this->e($cachet).'" style="height:16mm;"></td>'
                : '<td class="signature-sec">&nbsp;</td>';
        }

        return '<table style="margin-top:1mm;font-size:2.4mm;"><tr>'.$titres.'</tr><tr>'.$lignes.'</tr></table>';
    }

    /**
     * Code QR pointant vers la page publique de vérification d'authenticité
     * (cf. `SignatureBulletin`) : dissuade la présentation d'un bulletin
     * falsifié à un tiers, sans rien stocker en base pour chaque bulletin émis.
     *
     * Logé dans l'encadré de commentaires, à droite, où personne n'écrit. Il
     * tenait un bloc à lui en bas de page, qui coûtait une bande de papier
     * pour une vignette de seize millimètres.
     *
     * Sans légende : la phrase d'explication tenait sur deux lignes, et le
     * seul mot « Authenticité » se coupait en plein milieu dans une colonne
     * de vingt millimètres. Un code QR sur un document officiel se scanne
     * sans qu'on ait à dire ce qu'il est.
     */
    private function qrAuthenticite(Eleve $eleve, Trimestre $trimestre): string
    {
        $qr = (new Builder)->build(
            data: SignatureBulletin::lienVerification($eleve->id, $trimestre->id),
            size: 140,
            margin: 2,
        );

        return '<img src="'.$qr->getDataUri().'" style="width:16mm;height:16mm;">';
    }

    /** Cachet et signature composés en une image (la signature traverse le cachet), dans le cartouche de visa. */
    private function visa(School $school): string
    {
        $visa = (new VisaComposeService)->chemin($school);

        return $visa !== null ? '<img src="'.$this->e($visa).'" style="height:40px;">' : '';
    }

    /**
     * Le sigle (CTBA, CBA…) ne se traduit pas : c'est le code qui relie la
     * cellule à la légende du bas de page, et deux jeux de sigles selon la
     * langue rendraient deux bulletins de la même classe incomparables. Seule
     * la mention qui le précède suit la langue du document.
     */
    private function libelleAppreciation(string $code): string
    {
        return match ($code) {
            'tres_bien' => $this->valeur('Très bien', 'Very good').' / CTBA',
            'bien' => $this->valeur('Bien', 'Good').' / CBA',
            'assez_bien' => $this->valeur('Assez bien', 'Fairly good').' / CA',
            'passable' => $this->valeur('Passable', 'Pass').' / CMA',
            'insuffisant' => $this->valeur('Insuffisant', 'Unsatisfactory').' / CNA',
            default => '—',
        };
    }

    /** Mêmes libellés anglais que le classement à l'écran (cf. `ResultatsTab`), pour qu'un parent lise la même chose des deux côtés. */
    private function libelleMention(?string $code): ?string
    {
        return match ($code) {
            'felicitations' => $this->valeur('Félicitations', 'With honors'),
            'encouragements' => $this->valeur('Encouragements', 'Encouraged'),
            'avertissement_travail' => $this->valeur('Avertissement travail', 'Academic warning'),
            'blame_travail' => $this->valeur('Blâme travail', 'Academic reprimand'),
            'avertissement_conduite' => $this->valeur('Avertissement conduite', 'Conduct warning'),
            'blame_conduite' => $this->valeur('Blâme conduite', 'Conduct reprimand'),
            default => null,
        };
    }

    private function initiales($eleve): string
    {
        return self::initialesDe($eleve->nom_complet);
    }

    /**
     * Initiales des deux premiers mots du nom complet (même règle que le
     * frontend, cf. PhotoCell) : le nom n'étant plus découpé en base, on
     * retombe sur la première lettre de chacun des deux premiers mots.
     */
    public static function initialesDe(?string $nomComplet): string
    {
        $mots = preg_split('/\s+/', trim((string) $nomComplet), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return mb_strtoupper(implode('', array_map(
            fn (string $mot) => mb_substr($mot, 0, 1),
            array_slice($mots, 0, 2)
        )));
    }

    /** Chemin absolu d'une image du disque public, ou null si elle n'existe pas. */
}
