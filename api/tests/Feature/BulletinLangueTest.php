<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Niveau;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\School;
use App\Models\Sequence;
use App\Models\SousSysteme;
use App\Models\Trimestre;
use App\Services\BulletinService;
use App\Support\LangueDocument;
use App\Support\Pdf\BulletinGenerator;
use App\Support\Pdf\MaquetteBulletin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Ordre des langues du bulletin et traduction de ses valeurs.
 *
 * Le document est assemblé en HTML avant d'être rendu par mPDF : on l'inspecte
 * à ce stade, le PDF produit compressant ses flux de texte. C'est la même
 * chaîne que celle qui part à l'impression.
 */
class BulletinLangueTest extends TestCase
{
    use RefreshDatabase;

    private function bulletinHtml(Classe $classe, Trimestre $trimestre, int $eleveId): string
    {
        $donnees = app(BulletinService::class)->donneesClasse($classe, $trimestre, [$eleveId]);

        // `build()` fixe l'ordre des langues depuis la classe ; `html()` est
        // l'assemblage que mPDF reçoit ensuite, et le seul lisible en test.
        $generateur = new BulletinGenerator;
        $generateur->build($donnees);

        return (new ReflectionMethod($generateur, 'html'))->invoke($generateur, $donnees);
    }

    private function contexte(float $note = 7): array
    {
        $school = School::create(['name' => 'Les Élites', 'code' => uniqid(), 'type' => 'secondaire', 'is_active' => true]);
        $annee = AnneeScolaire::create(['school_id' => $school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true]);
        $trimestre = Trimestre::create(['annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true]);
        $sequence = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        $fonction = FonctionReferentiel::create(['school_id' => $school->id, 'label_fr' => 'Enseignant']);
        $prof = Personnel::create(['school_id' => $school->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'MBALLA JEAN', 'statut' => 'actif']);
        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'FORM 4', 'titulaire_id' => $prof->id]);

        $matiere = Matiere::create(['school_id' => $school->id, 'nom' => 'Mathematics', 'statut' => 'actif']);
        $cm = ClasseMatiere::create(['classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $prof->id, 'statut' => 'actif', 'coefficient' => 2]);

        // Redoublant et sous la moyenne : le bulletin porte alors un statut
        // (« Échoué(e) » au premier trimestre, {@see StatutBulletinTest}), un
        // conseil et une appréciation — les trois valeurs à traduire.
        $eleve = Eleve::create(['school_id' => $school->id, 'classe_id' => $classe->id, 'nom_complet' => 'NGONO MARIE',
            'matricule' => '0001', 'sexe' => 'F', 'statut' => 'actif', 'redoublant' => true]);
        $this->inscrireAnneeActive($eleve);
        Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $cm->id, 'sequence_id' => $sequence->id,
            'composante' => 'unique', 'valeur' => $note]);

        return compact('school', 'trimestre', 'classe', 'eleve');
    }

    public function test_une_classe_francophone_garde_le_francais_en_premier_et_ses_valeurs_en_francais(): void
    {
        $c = $this->contexte();
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringContainsString('Échoué(e)', $html);
        $this->assertStringNotContainsString('Failed', $html);
        $this->assertStringContainsString('Effort requis en', $html);
        $this->assertStringContainsString('Compétences très bien acquises', $html);
        // Le libellé de gabarit reste bilingue, français d'abord.
        $this->assertStringContainsString('Nom de l&#039;élève <span', $html);
        $this->assertStringContainsString('Insuffisant / CNA', $html);
    }

    public function test_une_classe_anglophone_passe_langlais_devant_et_traduit_ses_valeurs(): void
    {
        $c = $this->contexte();
        $anglophone = SousSysteme::create(['school_id' => $c['school']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $c['classe']->update(['sous_systeme_id' => $anglophone->id]);

        $html = $this->bulletinHtml($c['classe']->fresh(['school', 'sousSysteme']), $c['trimestre'], $c['eleve']->id);

        // Les valeurs basculent entièrement : pas de doublon français à côté.
        $this->assertStringContainsString('Failed', $html);
        $this->assertStringNotContainsString('Échoué(e)', $html);
        $this->assertStringContainsString('Effort needed in', $html);
        $this->assertStringNotContainsString('Effort requis en', $html);
        $this->assertStringContainsString('Unsatisfactory / CNA', $html);
        $this->assertStringContainsString('Competencies very well acquired', $html);
        $this->assertStringNotContainsString('Compétences très bien acquises', $html);

        // Les libellés de gabarit, eux, restent bilingues — seul l'ordre change.
        $this->assertStringContainsString('Student&#039;s name <span', $html);
        $this->assertStringContainsString('Nom de l&#039;élève', $html);
    }

    public function test_le_sous_systeme_du_niveau_prend_le_relais_quand_la_classe_nen_porte_pas(): void
    {
        $c = $this->contexte();
        $anglophone = SousSysteme::create(['school_id' => $c['school']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $niveau = Niveau::create(['school_id' => $c['school']->id, 'code' => 'F4',
            'name_fr' => 'Quatrième', 'name_en' => 'Form 4', 'sous_system_id' => $anglophone->id]);
        $c['classe']->update(['niveau_id' => $niveau->id]);

        $this->assertTrue(LangueDocument::anglaisDAbord($c['classe']->fresh(['niveau.sousSysteme'])));
    }

    public function test_le_sous_systeme_bilingue_garde_lordre_par_defaut(): void
    {
        $c = $this->contexte();
        $bilingue = SousSysteme::create(['school_id' => $c['school']->id, 'code' => 'BI', 'nom' => 'Bilingue']);
        $c['classe']->update(['sous_systeme_id' => $bilingue->id]);

        $this->assertFalse(LangueDocument::anglaisDAbord($c['classe']->fresh(['sousSysteme'])));
    }

    /**
     * Le bulletin du secondaire porte l'habillage de la maquette de l'école,
     * le même qu'au primaire et à la maternelle : cartouche encadré, en-têtes
     * de colonnes sur fond blanc, nom de l'élève en rouge brique.
     *
     * Demande de l'école après qu'elle eut validé le bulletin du primaire :
     * les deux documents se ressemblaient si peu qu'ils ne paraissaient pas
     * venir du même établissement.
     */
    public function test_le_secondaire_porte_l_habillage_de_la_maquette(): void
    {
        $c = $this->contexte();
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        // Le cartouche encadré, en lieu et place du bandeau plein.
        $this->assertStringContainsString('class="cartouche-maq"', $html);
        $this->assertStringContainsString('class="nom-maq"', $html);

        // Les quatre grilles portent l'habillage partagé — notes, synthèse,
        // répartition des cotes, rappel des moyennes. L'assertion s'ancre sur
        // la balise et non sur l'attribut entier : la grille du secondaire
        // porte une seconde classe, qui l'agrandit sans toucher au primaire.
        $this->assertSame(4, substr_count($html, '<table class="grille-sec"'));

        // Une seule classe par tableau, et jamais deux : la règle la plus
        // spécifique l'emporte sur la dernière écrite, et une surcharge posée
        // sur un second nom de classe perdrait en silence.
        $this->assertStringNotContainsString('grille-maq grille-sec', $html);

        // Le titre reprend la composition à deux couleurs du primaire.
        $this->assertStringContainsString('class="titre-maq"', $html);
        $this->assertStringContainsString(MaquetteBulletin::CADRE, $html);
        $this->assertStringContainsString(MaquetteBulletin::SECOND, $html);
    }

    /** Une note sous la moyenne se signale en rouge, comme au primaire. */
    public function test_une_note_sous_la_moyenne_se_signale(): void
    {
        $c = $this->contexte(note: 6);
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringContainsString('class="note-basse"', $html);

        $c = $this->contexte(note: 15);
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringNotContainsString('class="note-basse"', $html);
    }

    /**
     * L'école a demandé que le bulletin porte le matricule national plutôt
     * que le matricule interne — c'est lui qui suit l'élève aux examens
     * officiels.
     */
    public function test_le_bulletin_porte_le_matricule_national_quand_il_existe(): void
    {
        $c = $this->contexte();
        $c['eleve']->update(['matricule_national' => '260204029']);
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringContainsString('260204029', $html);
        $this->assertStringContainsString('Matricule national', $html);
        // Le matricule interne cède la place : deux identifiants sur la même
        // ligne de cartouche se liraient comme une erreur de saisie.
        $this->assertStringNotContainsString($c['eleve']->matricule, $html);
    }

    /**
     * Soixante-dix élèves d'Elites-tech n'ont pas encore de numéro national.
     * Le bulletin retombe alors sur le matricule interne, et le dit : un
     * bulletin sans aucun identifiant serait pire que l'ancien.
     */
    public function test_sans_matricule_national_le_bulletin_garde_le_matricule_interne(): void
    {
        $c = $this->contexte();
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringContainsString($c['eleve']->matricule, $html);
        $this->assertStringNotContainsString('Matricule national', $html);
    }

    /**
     * Un rang s'écrit à l'ordinal, et dans la seule langue d'instruction.
     *
     * L'école lisait « 4 » là où son bulletin officiel porte « 4è ». Le
     * primaire les affichait déjà ainsi ; le secondaire montrait un nombre nu.
     *
     * L'assertion vise la cellule de rang et non la page entière : le titre
     * porte « 1st TERM REPORT CARD » dans les deux langues, et chercher « 1st »
     * partout reviendrait à l'y trouver toujours.
     */
    public function test_le_rang_sabrege_a_lordinal_dans_la_langue_de_la_classe(): void
    {
        $c = $this->contexte();
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        // Seul élève noté de la classe : il est premier partout — dans la
        // grille des matières comme dans le récapitulatif.
        $this->assertStringContainsString('<td>1er</td>', $html);
        $this->assertStringContainsString('<b>1er</b>', $html);
        $this->assertStringNotContainsString('<td>1st</td>', $html);
    }

    /** Côté anglophone, le même rang s'écrit « 1st » et jamais « 1er ». */
    public function test_le_rang_suit_langlais_dans_une_classe_anglophone(): void
    {
        $c = $this->contexte();
        $anglophone = SousSysteme::create(['school_id' => $c['school']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $c['classe']->update(['sous_systeme_id' => $anglophone->id]);

        $html = $this->bulletinHtml($c['classe']->fresh(['school', 'sousSysteme']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringContainsString('<td>1st</td>', $html);
        $this->assertStringNotContainsString('<td>1er</td>', $html);
    }

    /**
     * Le pied du bulletin du secondaire, repris du livret de maternelle que
     * l'école a montré en exemple : un encadré de commentaires, et une vraie
     * ligne de signatures avec le téléphone de chaque signataire.
     */
    public function test_le_secondaire_porte_commentaires_et_signatures(): void
    {
        $c = $this->contexte();
        $c['school']->update(['phone' => '674718218']);
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $this->assertStringContainsString('Commentaires', $html);
        $this->assertStringContainsString('General observations', $html);
        $this->assertStringContainsString('class="remplir-sec"', $html);

        // Trois signataires, trois lignes à signer.
        $this->assertStringContainsString('Signature parent', $html);
        $this->assertStringContainsString('Prof. principal', $html);
        $this->assertSame(3, substr_count($html, 'class="signature-sec"'));

        // Le téléphone de l'établissement accompagne le chef d'établissement.
        $this->assertStringContainsString('674718218', $html);
    }

    /**
     * Combien de matières dans chaque cote. Demande de l'école : un parent
     * lit « 3 en C » d'un coup d'œil, au lieu de recompter quinze lignes.
     */
    public function test_le_secondaire_compte_les_matieres_par_cote(): void
    {
        $c = $this->contexte();
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        // Les sept cotes du barème figurent toutes, même à zéro.
        foreach (['A+', 'A', 'B+', 'B', 'C+', 'C', 'D'] as $cote) {
            $this->assertStringContainsString('<th>'.$cote.'</th>', $html);
        }

        // L'unique matière est notée 7/20, donc en D : une seule, et six zéros.
        $this->assertSame(1, substr_count($html, '<td><b>1</b></td>'));
        $this->assertSame(6, substr_count($html, '<td style="color:#9aa0a6;"><b>0</b></td>'));
    }

    /**
     * Le code QR a quitté son bloc du bas pour la droite de l'encadré de
     * commentaires, là où personne n'écrit : il coûtait une bande de papier
     * pour une vignette de seize millimètres.
     */
    public function test_le_code_qr_loge_dans_lencadre_de_commentaires(): void
    {
        $c = $this->contexte();
        $html = $this->bulletinHtml($c['classe']->fresh(['school']), $c['trimestre'], $c['eleve']->id);

        $encadre = strpos($html, 'class="bloc-sec"');
        $qr = strpos($html, 'data:image/png;base64');
        $signatures = strpos($html, 'class="signature-sec"');

        $this->assertNotFalse($encadre);
        $this->assertNotFalse($qr);
        $this->assertGreaterThan($encadre, $qr, "Le code QR doit être dans l'encadré.");
        $this->assertLessThan($signatures, $qr, 'Le code QR doit précéder les signatures.');

        // La phrase d'explication qui l'accompagnait en bas de page a disparu.
        $this->assertStringNotContainsString('scannez ce code', $html);
        $this->assertStringNotContainsString('scan this code', $html);
    }
}
