<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\ClasseMatiere;
use App\Models\Competence;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\School;
use App\Models\Sequence;
use App\Models\SousSysteme;
use App\Models\Trimestre;
use App\Models\User;
use App\Support\CataloguePermissions;
use App\Support\LangueDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Synthèse trimestrielle d'une classe : le PDF du conseil de classe, le
 * classeur Excel qui le double, et l'aller-retour de correction qui n'accepte
 * que les notes de séquence.
 */
class SyntheseTrimestrielleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    private function contexte(string $type = 'secondaire'): array
    {
        $school = School::create(['name' => 'Elites '.$type, 'code' => uniqid(), 'type' => $type, 'is_active' => true]);
        $annee = AnneeScolaire::create(['school_id' => $school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true]);
        $trimestre = Trimestre::create(['annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true]);
        $s1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        $s2 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);
        $fonction = FonctionReferentiel::create(['school_id' => $school->id, 'label_fr' => 'Enseignant']);
        $prof = Personnel::create(['school_id' => $school->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Prof Test', 'statut' => 'actif']);
        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'Classe A', 'titulaire_id' => $prof->id]);

        $eleves = collect(['ALPHA UN' => '0001', 'BETA DEUX' => '0002'])
            ->map(fn (string $matricule, string $nom) => $this->inscrireAnneeActive(Eleve::create([
                'school_id' => $school->id, 'classe_id' => $classe->id, 'nom_complet' => $nom,
                'matricule' => $matricule, 'sexe' => 'F', 'statut' => 'actif',
            ])));

        $admin = User::create(['school_id' => $school->id, 'name' => 'Root', 'email' => uniqid().'@test.local',
            'password' => 'password', 'is_active' => true]);
        $admin->assignRole('super_admin');

        return compact('school', 'annee', 'trimestre', 's1', 's2', 'prof', 'classe', 'eleves', 'admin');
    }

    private function matiere(array $c, string $nom): ClasseMatiere
    {
        $matiere = Matiere::create(['school_id' => $c['school']->id, 'nom' => $nom, 'statut' => 'actif']);

        return ClasseMatiere::create(['classe_id' => $c['classe']->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $c['prof']->id, 'statut' => 'actif', 'coefficient' => 2]);
    }

    private function competence(array $c, string $nom): ClasseCompetence
    {
        $competence = Competence::create(['school_id' => $c['school']->id, 'label_fr' => $nom, 'statut' => 'actif']);

        return ClasseCompetence::create(['classe_id' => $c['classe']->id, 'competence_id' => $competence->id,
            'notation' => 40, 'statut' => 'actif', 'evalue_pratique' => false,
            'repartition_volets' => ['oral' => 20, 'ecrit' => 15, 'savoir_etre' => 5]]);
    }

    private function note(array $c, ClasseMatiere|ClasseCompetence $affectation, Eleve $eleve, Sequence $sequence, float $valeur, string $composante = 'unique'): void
    {
        Note::create([
            'eleve_id' => $eleve->id,
            'sequence_id' => $sequence->id,
            'composante' => $composante,
            'valeur' => $valeur,
            ...($affectation instanceof ClasseMatiere
                ? ['classe_matiere_id' => $affectation->id]
                : ['classe_competence_id' => $affectation->id]),
        ]);
    }

    private function classeur(array $c): Spreadsheet
    {
        $response = $this->actingAs($c['admin'], 'sanctum')
            ->get("/api/v1/classes/{$c['classe']->id}/synthese-trimestrielle/export")
            ->assertOk();

        return IOFactory::load($response->baseResponse->getFile()->getPathname());
    }

    private function importer(array $c, Spreadsheet $book, bool $confirmer = false)
    {
        $chemin = tempnam(sys_get_temp_dir(), 'synthese-');
        try {
            (new Xlsx($book))->save($chemin);
            $fichier = UploadedFile::fake()->createWithContent('synthese.xlsx', file_get_contents($chemin));
        } finally {
            unlink($chemin);
        }

        return $this->actingAs($c['admin'], 'sanctum')
            ->postJson("/api/v1/classes/{$c['classe']->id}/synthese-trimestrielle/import", [
                'file' => $fichier, 'confirmer_remplacement' => $confirmer,
            ]);
    }

    public function test_le_classeur_du_secondaire_aligne_les_matieres_en_blocs_sequences_puis_trimestre(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        $anglais = $this->matiere($c, 'Anglais');
        [$alpha] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 12);
        $this->note($c, $maths, $alpha, $c['s2'], 16);

        $feuille = $this->classeur($c)->getSheet(0);

        $this->assertSame('N°', $feuille->getCell('A1')->getValue());
        $this->assertSame('Nom complet', $feuille->getCell('C1')->getValue());
        $this->assertSame("Mathématiques [{$maths->id}]", $feuille->getCell('D1')->getValue());
        $this->assertSame(['S1', 'S2', 'Trim.'], [
            $feuille->getCell('D2')->getValue(),
            $feuille->getCell('E2')->getValue(),
            $feuille->getCell('F2')->getValue(),
        ]);
        $this->assertSame("Anglais [{$anglais->id}]", $feuille->getCell('G1')->getValue());
        $this->assertSame('Moyenne', $feuille->getCell('J1')->getValue());

        // Première ligne de données : les notes de séquence puis leur moyenne.
        $this->assertEquals(12, $feuille->getCell('D3')->getValue());
        $this->assertEquals(16, $feuille->getCell('E3')->getValue());
        $this->assertEquals(14, $feuille->getCell('F3')->getValue());
        $this->assertEquals(14, $feuille->getCell('L3')->getValue());
    }

    public function test_les_colonnes_calculees_sont_verrouillees_et_les_notes_corrigeables(): void
    {
        $c = $this->contexte();
        $this->matiere($c, 'Mathématiques');
        $feuille = $this->classeur($c)->getSheet(0);

        $this->assertTrue($feuille->getProtection()->getSheet());
        $this->assertSame('unprotected', $feuille->getStyle('D3')->getProtection()->getLocked());
        $this->assertNotSame('unprotected', $feuille->getStyle('F3')->getProtection()->getLocked());
    }

    public function test_une_correction_du_secondaire_reecrit_les_notes_de_sequence(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha, $beta] = $c['eleves']->values()->all();

        $book = $this->classeur($c);
        $book->getSheet(0)->setCellValue('D3', 11)->setCellValue('E4', 0);

        $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 2);
        $this->assertDatabaseHas('notes', ['classe_matiere_id' => $maths->id, 'eleve_id' => $alpha->id,
            'sequence_id' => $c['s1']->id, 'valeur' => 11]);
        $this->assertDatabaseHas('notes', ['classe_matiere_id' => $maths->id, 'eleve_id' => $beta->id,
            'sequence_id' => $c['s2']->id, 'valeur' => 0]);
    }

    public function test_une_moyenne_modifiee_a_la_main_ne_remonte_jamais_en_base(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 10);

        $book = $this->classeur($c);
        // F = Trim. de la matière, L = Trim. de la moyenne générale : deux
        // colonnes calculées, que l'import doit ignorer.
        $book->getSheet(0)->setCellValue('F3', 19)->setCellValue('L3', 19);

        $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertDatabaseMissing('notes', ['classe_matiere_id' => $maths->id, 'valeur' => 19]);
        $this->assertSame(1, Note::where('classe_matiere_id', $maths->id)->count());
    }

    public function test_une_note_hors_bareme_est_rejetee_sans_bloquer_les_autres(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha, $beta] = $c['eleves']->values()->all();

        $book = $this->classeur($c);
        $book->getSheet(0)->setCellValue('D3', 25)->setCellValue('D4', 14);

        $reponse = $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertStringContainsString('hors barème', $reponse->json('data.errors.0'));
        $this->assertDatabaseHas('notes', ['eleve_id' => $beta->id, 'valeur' => 14]);
        $this->assertDatabaseMissing('notes', ['eleve_id' => $alpha->id, 'classe_matiere_id' => $maths->id]);
    }

    public function test_un_remplacement_de_note_exige_une_confirmation(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 8);

        $book = $this->classeur($c);
        $book->getSheet(0)->setCellValue('D3', 15);

        $this->importer($c, $book)->assertStatus(409);
        $this->assertDatabaseHas('notes', ['classe_matiere_id' => $maths->id, 'valeur' => 8]);

        $this->importer($c, $book, confirmer: true)->assertOk();
        $this->assertDatabaseHas('notes', ['classe_matiere_id' => $maths->id, 'valeur' => 15]);
    }

    public function test_le_classeur_du_primaire_deplie_les_volets_et_les_reimporte(): void
    {
        $c = $this->contexte('primaire');
        $communiquer = $this->competence($c, 'Communiquer');
        [$alpha] = $c['eleves']->values()->all();

        $book = $this->classeur($c);
        $feuille = $book->getSheet(0);

        $this->assertSame("Communiquer [{$communiquer->id}]", $feuille->getCell('D1')->getValue());
        $this->assertSame('Oral S1', $feuille->getCell('D2')->getValue());
        $this->assertSame('Écrit S1', $feuille->getCell('F2')->getValue());
        // Après les six volets viennent les deux totaux de séquence et le trimestre.
        $this->assertSame('S1', $feuille->getCell('J2')->getValue());
        $this->assertSame('Trim.', $feuille->getCell('L2')->getValue());

        $feuille->setCellValue('D3', 18)->setCellValue('F3', 12);
        $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 2);

        $this->assertDatabaseHas('notes', ['classe_competence_id' => $communiquer->id, 'eleve_id' => $alpha->id,
            'sequence_id' => $c['s1']->id, 'composante' => 'oral', 'valeur' => 18]);
        $this->assertDatabaseHas('notes', ['classe_competence_id' => $communiquer->id, 'eleve_id' => $alpha->id,
            'sequence_id' => $c['s1']->id, 'composante' => 'ecrit', 'valeur' => 12]);
    }

    public function test_un_volet_du_primaire_est_borne_par_ses_propres_points(): void
    {
        $c = $this->contexte('primaire');
        $this->competence($c, 'Communiquer');

        $book = $this->classeur($c);
        // Le volet « Savoir-être » ne pèse que 5 points : 12 y est hors barème.
        $book->getSheet(0)->setCellValue('H3', 12);

        $reponse = $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 0);
        $this->assertStringContainsString('0 à 5', $reponse->json('data.errors.0'));
    }

    public function test_le_pdf_est_servi_en_paysage(): void
    {
        $c = $this->contexte();
        $this->matiere($c, 'Mathématiques');

        $reponse = $this->actingAs($c['admin'], 'sanctum')
            ->get("/api/v1/classes/{$c['classe']->id}/synthese-trimestrielle/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $reponse->getContent());
    }

    public function test_la_maternelle_na_pas_de_synthese_chiffree(): void
    {
        $c = $this->contexte('maternelle');
        $this->competence($c, 'Communiquer');

        $this->actingAs($c['admin'], 'sanctum')
            ->get("/api/v1/classes/{$c['classe']->id}/synthese-trimestrielle/pdf")
            ->assertStatus(422);
    }

    public function test_une_classe_anglophone_ecrit_langlais_avant_le_francais_sur_son_bulletin(): void
    {
        $c = $this->contexte();
        $this->matiere($c, 'Mathématiques');

        $anglophone = SousSysteme::create(['school_id' => $c['school']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $c['classe']->update(['sous_systeme_id' => $anglophone->id]);

        $this->assertTrue(LangueDocument::anglaisDAbord($c['classe']->fresh()));

        $francophone = SousSysteme::create(['school_id' => $c['school']->id, 'code' => 'FR', 'nom' => 'Francophone']);
        $c['classe']->update(['sous_systeme_id' => $francophone->id]);

        $this->assertFalse(LangueDocument::anglaisDAbord($c['classe']->fresh()));
    }
}
