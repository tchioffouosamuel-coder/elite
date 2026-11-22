<?php

namespace App\Support\Pdf;

use App\Models\Appreciation;
use App\Services\SyntheseTrimestrielleService;
use App\Support\LangueDocument;
use App\Support\LibelleTrimestre;
use App\Support\Pdf\Concerns\RenduDocument;
use Mpdf\Output\Destination;

/**
 * Synthèse trimestrielle d'une classe : toute la classe en lignes, toutes les
 * matières en colonnes, en A4 paysage.
 *
 * C'est le document du conseil de classe — celui qu'on pose sur la table pour
 * comparer les élèves entre eux, là où le bulletin n'en montre qu'un à la
 * fois. Il ne déplie jamais les volets du primaire : une grille de compétences
 * volet par volet ne tiendrait pas sur une page, et la correction détaillée
 * est l'affaire du classeur Excel, pas du papier.
 *
 * La seule variable de mise en page est le nombre de matières : la police et
 * la largeur de la colonne des noms se resserrent à mesure que les colonnes
 * s'ajoutent, plutôt que de laisser le tableau déborder de la page.
 *
 * En maternelle, les cases portent l'émoji du niveau atteint sur sa couleur,
 * suivi de son numéro (3, 2, 1), et le tableau n'a ni moyenne ni rang. La
 * légende sous la grille donne la correspondance : c'est elle qui permet de
 * relire le classeur Excel, où seul le numéro tient dans la case.
 */
class SyntheseTrimestrielleGenerator
{
    use RenduDocument;

    /** Décimales des notes, ramenées à une seule quand le tableau se densifie. */
    private int $decimales = 2;

    /** Les cases portent un niveau d'appréciation et non une note. */
    private bool $maternelle = false;

    public function build(array $donnees): string
    {
        $this->anglaisDAbord = LangueDocument::anglaisDAbord($donnees['classe']);

        $mpdf = MpdfFactory::make([
            'format' => 'A4',
            'orientation' => 'L',
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 8,
            'margin_bottom' => 10,
        ], $donnees['school']);
        $mpdf->SetTitle('Synthèse '.$donnees['classe']->nom.' — '.LibelleTrimestre::fr($donnees['trimestre']));
        MpdfFactory::appliquerFiligrane($mpdf, $donnees['school'], largeurMm: 150);

        $mpdf->WriteHTML($this->html($donnees));

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    protected function logoBoiteMax(): array
    {
        return ['largeur' => 26.0, 'hauteur' => 15.0];
    }

    private function html(array $donnees): string
    {
        $this->maternelle = ! empty($donnees['maternelle']);

        $nbColonnes = $this->nbColonnesDonnees($donnees);
        // Au-delà d'une trentaine de colonnes, la largeur utile d'une A4
        // paysage ne laisse plus la place d'écrire « 12,50 » : la décimale de
        // trop est celle qui ferait déborder la cellule, pas celle qui porte
        // l'information.
        $this->decimales = $nbColonnes <= 33 ? 2 : 1;

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
            .$this->stylesBase().$this->stylesPropres($nbColonnes)
            .'</style></head><body>'
            .$this->enTeteEcole($donnees['school'])
            .$this->titre($donnees)
            .$this->tableau($donnees)
            .$this->legende($donnees)
            .$this->signatureChef($donnees['school'])
            .'</body></html>';
    }

    /** Total des colonnes de notes, blocs Moyenne et Rang compris — ce qui dicte la densité du tableau. */
    private function nbColonnesDonnees(array $donnees): int
    {
        $parUnite = array_sum(array_map(fn (array $unite) => count($unite['colonnes']), $donnees['unites']));

        return $parUnite + count($donnees['colonnes_moyenne']) + count($donnees['colonnes_rang']);
    }

    /**
     * Police et largeurs resserrées par paliers plutôt qu'en continu : une
     * taille calculée au centième donnerait un rendu différent à chaque
     * classe, là où quatre paliers restent comparables d'un document à l'autre.
     */
    private function stylesPropres(int $nbColonnes): string
    {
        // Paliers calés sur la largeur réellement disponible (281 mm hors
        // marges) : à chaque palier, la cellule la plus étroite reste plus
        // large que « 12,50 » écrit dans la police du palier.
        [$police, $policeEntete, $largeurNom] = match (true) {
            $nbColonnes <= 15 => ['2.6mm', '2.4mm', 28],
            $nbColonnes <= 24 => ['2.3mm', '2.1mm', 24],
            $nbColonnes <= 33 => ['2.0mm', '1.9mm', 20],
            $nbColonnes <= 45 => ['1.7mm', '1.6mm', 16],
            default => ['1.5mm', '1.4mm', 13],
        };

        return '.grille{width:100%;border-collapse:collapse;table-layout:fixed;}'
            .'.grille td,.grille th{border:0.4px solid #b9bfc4;padding:0.3mm;text-align:center;font-size:'.$police.';}'
            .'.grille th{background:'.self::ACCENT.';color:#fff;font-size:'.$policeEntete.';}'
            .'.grille th.unite{background:'.self::ARDOISE.';}'
            .'.grille th.moyenne{background:#1f5f8b;}'
            .'.grille td.moyenne{background:#eaf2fa;font-weight:bold;}'
            .'.grille th.rang{background:#8a5a2b;}'
            .'.grille td.rang{background:#fbf0e3;font-weight:bold;}'
            .'.grille td.nom{text-align:left;width:'.$largeurNom.'%;font-weight:bold;}'
            .'.grille td.num,.grille th.num{width:4%;}'
            .'.grille td.trim{background:#f3f3f0;font-weight:bold;}'
            .'.grille td.niveau{font-family:symbola;color:#fff;font-weight:bold;}'
            .'.grille td.niveau .num{font-family:sans-serif;font-size:'.$policeEntete.';}'
            .'.legende{font-size:2.6mm;margin-top:2mm;}'
            .'.legende .emo{font-family:symbola;}'
            .'.legende .case{display:inline-block;padding:0 1.5mm;color:#fff;font-weight:bold;}'
            .'.bandeau{font-size:2.8mm;margin:1mm 0 2mm 0;}';
    }

    private function titre(array $donnees): string
    {
        $classe = $donnees['classe'];
        $effectif = count($donnees['eleves']);

        return '<table class="no-border"><tr><td style="border:none;text-align:center;line-height:1.3;">'
            .($this->maternelle
                ? $this->biTitre(
                    'Synthèse des appréciations — '.LibelleTrimestre::fr($donnees['trimestre']),
                    LibelleTrimestre::en($donnees['trimestre']).' assessment summary',
                )
                : $this->biTitre(
                    'Synthèse des notes — '.LibelleTrimestre::fr($donnees['trimestre']),
                    LibelleTrimestre::en($donnees['trimestre']).' marks summary',
                ))
            .'<div class="bandeau">'
            .$this->bi('Classe', 'Class').' : <b>'.$this->e($classe->nom).'</b>'
            .' &nbsp;|&nbsp; '.$this->bi('Année scolaire', 'Academic year').' : <b>'.$this->e($donnees['annee']?->libelle ?? '—').'</b>'
            .' &nbsp;|&nbsp; '.$this->bi('Effectif', 'Enrolment').' : <b>'.$effectif.'</b>'
            .'</div></td></tr></table>';
    }

    private function tableau(array $donnees): string
    {
        if ($donnees['eleves'] === []) {
            return '<p style="text-align:center;margin-top:20mm;">'
                .$this->bi('Aucun élève actif dans cette classe.', 'No active student in this class.')
                .'</p>';
        }

        // L'en-tête dans un <thead> : mPDF le répète de lui-même en haut de
        // chaque page, et une classe nombreuse en occupe plusieurs.
        return '<table class="grille"><thead>'.$this->entete($donnees).'</thead>'
            .'<tbody>'.$this->corps($donnees).'</tbody></table>';
    }

    private function entete(array $donnees): string
    {
        $premiere = '<tr><th class="num" rowspan="2">N°</th>'
            .'<th rowspan="2">'.$this->biEmpile('Nom complet', 'Full name', '#dff5e2').'</th>';
        $seconde = '<tr>';

        foreach ($donnees['unites'] as $unite) {
            $premiere .= '<th class="unite" colspan="'.count($unite['colonnes']).'">'.$this->e($unite['libelle']).'</th>';
            foreach ($unite['colonnes'] as $colonne) {
                $seconde .= '<th'.($colonne['rang'] ? ' class="rang"' : '').'>'.$this->e($colonne['libelle']).'</th>';
            }
        }

        // La maternelle ne calcule ni moyenne ni rang : les deux blocs
        // disparaissent du tableau plutôt que de s'y afficher vides.
        if ($donnees['colonnes_moyenne'] !== []) {
            $premiere .= '<th class="moyenne" colspan="'.count($donnees['colonnes_moyenne']).'">'
                .$this->bi('Moyenne', 'Average', '#cfe4f5').'</th>';
        }

        if ($donnees['colonnes_rang'] !== []) {
            $premiere .= '<th class="rang" colspan="'.count($donnees['colonnes_rang']).'">'
                .$this->bi('Rang', 'Rank', '#f6ddc3').'</th>';
        }

        $premiere .= '</tr>';

        foreach ($donnees['colonnes_moyenne'] as $colonne) {
            $seconde .= '<th class="moyenne">'.$this->e($colonne['libelle']).'</th>';
        }

        foreach ($donnees['colonnes_rang'] as $colonne) {
            // « Cl. » se lit pareil dans les deux langues : le doubler
            // n'apprendrait rien et volerait la moitié d'une cellule déjà
            // minuscule.
            $libelle = $colonne['abrege'] === $colonne['abrege_en']
                ? $this->e($colonne['abrege'])
                : $this->biCompact($colonne['abrege'], $colonne['abrege_en'], '#f6ddc3');
            $seconde .= '<th class="rang">'.$libelle.'</th>';
        }

        return $premiere.$seconde.'</tr>';
    }

    private function corps(array $donnees): string
    {
        $corps = '';

        foreach ($donnees['eleves'] as $eleve) {
            $corps .= '<tr><td class="num">'.$eleve['numero'].'</td>'
                .'<td class="nom">'.$this->e($eleve['nom_complet']).'</td>';

            foreach ($donnees['unites'] as $unite) {
                foreach ($unite['colonnes'] as $colonne) {
                    $valeur = $eleve['valeurs'][$unite['id']][$colonne['cle']] ?? null;

                    if ($colonne['rang']) {
                        $corps .= '<td class="rang">'.($valeur === null ? '' : (int) $valeur).'</td>';

                        continue;
                    }

                    if ($this->maternelle) {
                        $corps .= $this->caseNiveau($valeur, $donnees['appreciations']);

                        continue;
                    }

                    $classe = $colonne['cle'] === SyntheseTrimestrielleService::COLONNE_TRIMESTRE ? ' class="trim"' : '';
                    $corps .= '<td'.$classe.'>'.$this->note($valeur).'</td>';
                }
            }

            foreach ($donnees['colonnes_moyenne'] as $colonne) {
                $corps .= '<td class="moyenne">'.$this->note($eleve['moyennes'][$colonne['cle']] ?? null).'</td>';
            }

            foreach ($donnees['colonnes_rang'] as $colonne) {
                $rang = $eleve['rangs'][$colonne['cle']] ?? null;
                $corps .= '<td class="rang">'.($rang === null ? '' : $rang).'</td>';
            }

            $corps .= '</tr>';
        }

        return $corps;
    }

    /**
     * Case d'un niveau d'appréciation : son émoji sur la couleur du niveau,
     * puis son numéro.
     *
     * Le numéro n'est pas une redite de l'émoji : c'est lui qu'on écrit dans
     * le classeur Excel pour corriger, et c'est par lui que la légende les
     * relie. La couleur, elle, disparaît sur une photocopie noir et blanc —
     * l'émoji et le chiffre, non.
     *
     * @param  list<array{numero:int, emoji: ?string, couleur: ?string}>  $niveaux
     */
    private function caseNiveau(?float $valeur, array $niveaux): string
    {
        $numero = $valeur === null ? null : (int) $valeur;
        $niveau = $numero === null ? null : collect($niveaux)->firstWhere('numero', $numero);

        if ($niveau === null) {
            return '<td></td>';
        }

        $emoji = $niveau['emoji'] ? $this->e(Appreciation::nettoyerEmoji($niveau['emoji'])).' ' : '';

        return '<td class="niveau" style="background-color:'.$this->e($niveau['couleur'] ?: '#555').';">'
            .$emoji.'<span class="num">'.$numero.'</span></td>';
    }

    /**
     * Légende des niveaux, sous le tableau : sans elle, une grille d'émojis
     * et de chiffres ne se relit pas — et c'est elle qui rend le classeur
     * Excel intelligible, lui qui ne porte que les chiffres.
     */
    private function legende(array $donnees): string
    {
        if (! $this->maternelle || empty($donnees['appreciations'])) {
            return '';
        }

        $cases = '';
        foreach ($donnees['appreciations'] as $niveau) {
            $emoji = $niveau['emoji'] ? '<span class="emo">'.$this->e(Appreciation::nettoyerEmoji($niveau['emoji'])).'</span> ' : '';
            $cases .= '<span class="case" style="background-color:'.$this->e($niveau['couleur'] ?: '#555').';">'
                .$emoji.$niveau['numero'].'</span> '
                .'<b>'.$this->e($this->langues($niveau['label_fr'], $niveau['label_en'] ?: $niveau['label_fr'])[0]).'</b>'
                .($niveau['label_en']
                    ? ' <span style="color:'.self::ACCENT.';">/ '
                        .$this->e($this->langues($niveau['label_fr'], $niveau['label_en'])[1]).'</span>'
                    : '')
                .' &nbsp;&nbsp; ';
        }

        return '<div class="legende"><b>'.$this->bi("Niveaux d'appréciation", 'Assessment levels').'</b> : '
            .$cases.'<br>'
            .$this->bi(
                'Une case vide signifie que le volet n\'a pas encore été évalué.',
                'An empty cell means the area has not been assessed yet.',
            ).'</div>';
    }

    /** Une case vide plutôt qu'un tiret : sur une grille aussi dense, le tiret fait du bruit. */
    private function note(?float $valeur): string
    {
        return $valeur === null ? '' : number_format($valeur, $this->decimales, ',', '');
    }
}
