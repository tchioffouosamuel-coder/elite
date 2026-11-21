<?php

namespace App\Support\Pdf;

use App\Services\SyntheseTrimestrielleService;
use App\Support\LangueDocument;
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
 */
class SyntheseTrimestrielleGenerator
{
    use RenduDocument;

    /** Décimales des notes, ramenées à une seule quand le tableau se densifie. */
    private int $decimales = 2;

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
        $mpdf->SetTitle('Synthèse '.$donnees['classe']->nom.' — '.$donnees['trimestre']->libelle);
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
            .$this->signatureChef($donnees['school'])
            .'</body></html>';
    }

    /** Total des colonnes de notes, colonne Moyenne comprise — ce qui dicte la densité du tableau. */
    private function nbColonnesDonnees(array $donnees): int
    {
        $parUnite = array_sum(array_map(fn (array $unite) => count($unite['colonnes']), $donnees['unites']));

        return $parUnite + count($donnees['colonnes_moyenne']);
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
            .'.grille td.nom{text-align:left;width:'.$largeurNom.'%;font-weight:bold;}'
            .'.grille td.num,.grille th.num{width:4%;}'
            .'.grille td.trim{background:#f3f3f0;font-weight:bold;}'
            .'.bandeau{font-size:2.8mm;margin:1mm 0 2mm 0;}';
    }

    private function titre(array $donnees): string
    {
        $classe = $donnees['classe'];
        $effectif = count($donnees['eleves']);

        return '<table class="no-border"><tr><td style="border:none;text-align:center;line-height:1.3;">'
            .$this->biTitre(
                'Synthèse des notes — '.$donnees['trimestre']->libelle,
                $donnees['trimestre']->libelle.' marks summary',
            )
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
                $seconde .= '<th>'.$this->e($colonne['libelle']).'</th>';
            }
        }

        $premiere .= '<th class="moyenne" colspan="'.count($donnees['colonnes_moyenne']).'">'
            .$this->bi('Moyenne', 'Average', '#cfe4f5').'</th></tr>';

        foreach ($donnees['colonnes_moyenne'] as $colonne) {
            $seconde .= '<th class="moyenne">'.$this->e($colonne['libelle']).'</th>';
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
                    $classe = $colonne['cle'] === SyntheseTrimestrielleService::COLONNE_TRIMESTRE ? ' class="trim"' : '';
                    $corps .= '<td'.$classe.'>'.$this->note($eleve['valeurs'][$unite['id']][$colonne['cle']] ?? null).'</td>';
                }
            }

            foreach ($donnees['colonnes_moyenne'] as $colonne) {
                $corps .= '<td class="moyenne">'.$this->note($eleve['moyennes'][$colonne['cle']] ?? null).'</td>';
            }

            $corps .= '</tr>';
        }

        return $corps;
    }

    /** Une case vide plutôt qu'un tiret : sur une grille aussi dense, le tiret fait du bruit. */
    private function note(?float $valeur): string
    {
        return $valeur === null ? '' : number_format($valeur, $this->decimales, ',', '');
    }
}
