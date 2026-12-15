<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\SousSysteme;
use App\Models\Trimestre;
use App\Services\BulletinService;
use App\Support\Pdf\BulletinGenerator;
use App\Support\Pdf\MpdfFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Un bulletin du secondaire tient sur une page, y compris pour la classe la
 * plus chargée de l'école.
 *
 * Ce test existe parce que la vérification s'est faite trois fois de suite sur
 * un jeu d'essai trop favorable — matières courtes, pas d'en-tête
 * ministériel, noms d'une seule syllabe — qui tenait sur une page quand la
 * production en prenait deux. Les valeurs ci-dessous sont donc relevées sur
 * la production : dix-huit matières aux intitulés réels, l'en-tête à six
 * lignes par colonne, et des noms de responsables assez longs pour faire
 * passer leurs champs à la ligne.
 *
 * Il échoue si quelqu'un rajoute un bloc au bulletin sans reprendre ailleurs
 * la place qu'il consomme.
 */
class BulletinTientSurUnePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_classe_de_dix_huit_matieres_tient_sur_une_page_par_eleve(): void
    {
        $pdf = $this->liasse();

        // mPDF déclare un objet `/Type /Page` par page, et un unique
        // `/Type /Pages` pour l'arbre : d'où la soustraction.
        $pages = substr_count($pdf, '/Type /Page') - substr_count($pdf, '/Type /Pages');

        $this->assertSame(3, $pages, 'Le bulletin déborde sur une seconde page.');
    }

    /**
     * Aucune page blanche entre deux bulletins.
     *
     * Le saut de page était posé d'office à partir du deuxième élève. Quand
     * le précédent remplissait sa feuille jusqu'en bas, mPDF avait déjà
     * basculé seul sur une page neuve, et le saut explicite en ouvrait une
     * seconde — vide. Sept élèves donnaient quatorze pages, dont sept
     * blanches, ce qui se lisait comme un débordement.
     */
    public function test_aucune_page_blanche_ne_separe_deux_bulletins(): void
    {
        $generateur = new BulletinGenerator;
        $mpdf = MpdfFactory::make(['orientation' => 'P', 'margin_top' => 8, 'margin_bottom' => 8]);
        $saut = new ReflectionMethod($generateur, 'sautAvant');

        // Le premier bulletin n'ouvre jamais de page.
        $this->assertSame('', $saut->invoke($generateur, $mpdf, 0));

        // La plume est en haut d'une page vierge : mPDF y a déjà basculé,
        // en ouvrir une seconde la laisserait blanche.
        $mpdf->y = $mpdf->tMargin;
        $this->assertSame('', $saut->invoke($generateur, $mpdf, 1));

        // Du contenu occupe la page : il faut bien en ouvrir une.
        $mpdf->y = $mpdf->tMargin + 50;
        $this->assertSame('<pagebreak />', $saut->invoke($generateur, $mpdf, 1));
    }

    private function liasse(): string
    {
        $school = School::create([
            'name' => 'COLLEGE TECHNIQUE ET COMMERCIAL BILINGUE ELITES',
            'code' => 'SEC', 'type' => 'secondaire', 'is_active' => true, 'phone' => '681410430',
            // L'en-tête réel de l'école : six lignes par colonne, et c'est lui
            // qui mangeait les dix-huit millimètres qui manquaient.
            'header_fr' => "REPUBLIQUE DU CAMEROUN\nPaix - Travail - Patrie\nMINISTERE DES ENSEIGNEMENTS SECONDAIRES\nREGION DE L'EST\nDEPARTEMENT DU LOM ET DJEREM\nCOLLEGE TECHNIQUE ET COMMERCIAL BILINGUE ELITES",
            'header_en' => "REPUBLIC OF CAMEROON\nPeace - Work - Fatherland\nMINISTRY OF SECONDARY EDUCATION\nEAST REGION\nLOM AND DJEREM DIVISION\nELITES BILINGUAL TECHNICAL AND COMMERCIAL COLLEGE",
        ]);
        // L'arrêté d'ouverture, que le papier à en-tête de l'école porte sous
        // les trois colonnes. Il ne pèse que trois millimètres, et ce sont
        // exactement ceux qui faisaient basculer le bulletin.
        Setting::set($school->id, 'entete_bandeau',
            "Autorisation d'ouverture N° : 102/J1/7/A/MINEDUB/SG/DSEPB/SDAAP DU 29 JUIN 2015");

        $annee = AnneeScolaire::create(['school_id' => $school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true]);
        $trimestre = Trimestre::create(['annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1',
            'ordre' => 1, 'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true]);
        $s1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        $s2 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);
        $anglophone = SousSysteme::create(['school_id' => $school->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $fonction = FonctionReferentiel::create(['school_id' => $school->id, 'label_fr' => 'Enseignant']);
        $principal = Personnel::create(['school_id' => $school->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'PETOH MOUFO REFRAIN', 'statut' => 'actif', 'telephone' => '650013160']);
        $surveillant = Personnel::create(['school_id' => $school->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'BASSAMA MPONO GILLES ROSTAND', 'statut' => 'actif']);
        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'ELECTRICITY 5',
            'sous_systeme_id' => $anglophone->id, 'titulaire_id' => $principal->id,
            'professeur_principal_id' => $principal->id, 'surveillant_general_id' => $surveillant->id]);

        $matieres = ['Accounting', 'Citizenship (Civics and moral education)', 'English-2', 'French',
            'Geography', 'Home economics', 'ICT (Computer science)', 'Legislation', 'Marketing',
            'Mathematics', 'Office and administrative management', 'Sports', 'Physics', 'Chemistry',
            'Biology', 'Economics', 'History', 'Philosophy'];
        $affectations = [];
        foreach ($matieres as $rang => $nom) {
            $matiere = Matiere::create(['school_id' => $school->id, 'nom' => $nom, 'statut' => 'actif']);
            $affectations[] = ClasseMatiere::create(['classe_id' => $classe->id, 'matiere_id' => $matiere->id,
                'personnel_id' => $principal->id, 'statut' => 'actif', 'coefficient' => ($rang % 4) + 1]);
        }

        // Trois élèves suffisent : c'est la hauteur d'UN bulletin qui est en
        // cause, pas leur nombre. Trois plutôt qu'un pour que le test voie
        // aussi un saut de page mal placé entre deux élèves.
        foreach (range(0, 2) as $rang) {
            $eleve = Eleve::create(['school_id' => $school->id, 'classe_id' => $classe->id,
                'nom_complet' => 'NGWA AKONGNWI GEORGE', 'matricule' => '25ELITES-030'.$rang,
                'matricule_national' => '24074601'.$rang, 'sexe' => 'M', 'lieu_naissance' => 'BERTOUA',
                'date_naissance' => '2011-02-02', 'statut' => 'actif']);
            $this->inscrireAnneeActive($eleve);

            foreach ($affectations as $colonne => $affectation) {
                foreach ([$s1, $s2] as $rangSequence => $sequence) {
                    Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $affectation->id,
                        'sequence_id' => $sequence->id, 'composante' => 'unique',
                        'valeur' => (float) (6 + (($rang + $colonne + $rangSequence) % 14))]);
                }
            }
        }

        return (new BulletinGenerator)->build(
            app(BulletinService::class)->donneesClasse($classe->fresh(['school', 'sousSysteme']), $trimestre)
        );
    }
}
