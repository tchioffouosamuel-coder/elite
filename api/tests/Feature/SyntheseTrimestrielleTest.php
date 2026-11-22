<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Appreciation;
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
use App\Services\SyntheseTrimestrielleService;
use App\Support\CataloguePermissions;
use App\Support\LangueDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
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

    /**
     * Le tableau s'ouvre sous le cartouche d'en-tête du classeur
     * (cf. SyntheseTrimestrielleExport::LIGNES_CARTOUCHE) : la ligne des
     * groupes, celle des sous-colonnes, puis un élève par ligne.
     */
    private const GROUPES = 5;

    private const SOUS_COLONNES = 6;

    /** Première ligne de données : ALPHA UN, puis BETA DEUX — les élèves sont triés par nom. */
    private const ALPHA = 7;

    private const BETA = 8;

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

        $this->assertSame('N°', $feuille->getCell('A'.self::GROUPES)->getValue());
        $this->assertSame('Nom complet', $feuille->getCell('C'.self::GROUPES)->getValue());
        $this->assertSame("Mathématiques [{$maths->id}]", $feuille->getCell('D'.self::GROUPES)->getValue());
        $this->assertSame(['S1', 'S2', 'Trim.', 'Rg cl.', 'Rg éc.'], [
            $feuille->getCell('D'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('E'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('F'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('G'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('H'.self::SOUS_COLONNES)->getValue(),
        ]);
        $this->assertSame("Anglais [{$anglais->id}]", $feuille->getCell('I'.self::GROUPES)->getValue());
        $this->assertSame('Moyenne', $feuille->getCell('N'.self::GROUPES)->getValue());

        // Première ligne de données : les notes de séquence, leur moyenne de
        // matière, le rang qu'elle vaut à l'élève, puis la moyenne générale.
        $this->assertEquals(12, $feuille->getCell('D'.self::ALPHA)->getValue());
        $this->assertEquals(16, $feuille->getCell('E'.self::ALPHA)->getValue());
        $this->assertEquals(14, $feuille->getCell('F'.self::ALPHA)->getValue());
        $this->assertEquals(1, $feuille->getCell('G'.self::ALPHA)->getValue());
        $this->assertEquals(1, $feuille->getCell('H'.self::ALPHA)->getValue());
        $this->assertEquals(14, $feuille->getCell('P'.self::ALPHA)->getValue());
    }

    public function test_les_colonnes_calculees_sont_verrouillees_et_les_notes_corrigeables(): void
    {
        $c = $this->contexte();
        $this->matiere($c, 'Mathématiques');
        $feuille = $this->classeur($c)->getSheet(0);

        $this->assertTrue($feuille->getProtection()->getSheet());
        $this->assertSame('unprotected', $feuille->getStyle('D'.self::ALPHA)->getProtection()->getLocked());
        $this->assertNotSame('unprotected', $feuille->getStyle('F'.self::ALPHA)->getProtection()->getLocked());
    }

    public function test_une_correction_du_secondaire_reecrit_les_notes_de_sequence(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha, $beta] = $c['eleves']->values()->all();

        $book = $this->classeur($c);
        $book->getSheet(0)->setCellValue('D'.self::ALPHA, 11)->setCellValue('E'.self::BETA, 0);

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
        // F = Trim. de la matière, K = Trim. de la moyenne générale : deux
        // colonnes calculées, que l'import doit ignorer.
        $book->getSheet(0)->setCellValue('F'.self::ALPHA, 19)->setCellValue('K'.self::ALPHA, 19);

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
        $book->getSheet(0)->setCellValue('D'.self::ALPHA, 25)->setCellValue('D'.self::BETA, 14);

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
        $book->getSheet(0)->setCellValue('D'.self::ALPHA, 15);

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

        $this->assertSame("Communiquer [{$communiquer->id}]", $feuille->getCell('D'.self::GROUPES)->getValue());
        $this->assertSame('Oral S1', $feuille->getCell('D'.self::SOUS_COLONNES)->getValue());
        $this->assertSame('Écrit S1', $feuille->getCell('F'.self::SOUS_COLONNES)->getValue());
        // Après les six volets viennent les deux totaux de séquence et le trimestre.
        $this->assertSame('S1', $feuille->getCell('J'.self::SOUS_COLONNES)->getValue());
        $this->assertSame('Trim.', $feuille->getCell('L'.self::SOUS_COLONNES)->getValue());

        $feuille->setCellValue('D'.self::ALPHA, 18)->setCellValue('F'.self::ALPHA, 12);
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
        $book->getSheet(0)->setCellValue('H'.self::ALPHA, 12);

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

    /**
     * Référentiel d'appréciations de l'école, dans l'ordre d'usage (le plus
     * favorable d'abord) — ce que l'AppreciationService poserait de lui-même,
     * posé ici explicitement pour pouvoir viser un niveau précis.
     *
     * @return Collection<int, Appreciation>
     */
    private function referentiel(array $c): Collection
    {
        return collect(Appreciation::DEFAUTS)->map(fn (array $defaut) => Appreciation::create([
            ...$defaut, 'school_id' => $c['school']->id, 'statut' => 'actif',
        ]));
    }

    private function niveau(ClasseCompetence $affectation, Eleve $eleve, Sequence $sequence, Appreciation $appreciation, string $volet): void
    {
        Note::create([
            'eleve_id' => $eleve->id,
            'classe_competence_id' => $affectation->id,
            'sequence_id' => $sequence->id,
            'composante' => $volet,
            'valeur' => null,
            'appreciation_id' => $appreciation->id,
        ]);
    }

    public function test_le_classeur_de_maternelle_porte_les_numeros_des_niveaux_et_leur_legende(): void
    {
        $c = $this->contexte('maternelle');
        $communiquer = $this->competence($c, 'Communiquer');
        [$acquis, , $nonAcquis] = $this->referentiel($c)->values()->all();
        [$alpha] = $c['eleves']->values()->all();

        $this->niveau($communiquer, $alpha, $c['s1'], $nonAcquis, 'oral');
        $this->niveau($communiquer, $alpha, $c['s2'], $acquis, 'oral');

        $feuille = $this->classeur($c)->getSheet(0);

        // Une ligne de cartouche de plus qu'ailleurs : la légende des niveaux.
        $legende = (string) $feuille->getCell('A4')->getValue();
        $this->assertStringContainsString("Niveaux d'appréciation", $legende);
        $this->assertStringContainsString('3 = 🙂 Acquis', $legende);
        $this->assertStringContainsString('1 = 🙁 Non acquis', $legende);

        $groupes = self::GROUPES + 1;
        $sousColonnes = self::SOUS_COLONNES + 1;
        $alphaLigne = self::ALPHA + 1;

        $this->assertSame("Communiquer [{$communiquer->id}]", $feuille->getCell('D'.$groupes)->getValue());
        // Volet par volet, séquence par séquence — et ni moyenne ni rang au
        // bout de la ligne : la maternelle n'en calcule pas.
        $this->assertSame(['Oral S1', 'Oral S2', 'Écrit S1'], [
            $feuille->getCell('D'.$sousColonnes)->getValue(),
            $feuille->getCell('E'.$sousColonnes)->getValue(),
            $feuille->getCell('F'.$sousColonnes)->getValue(),
        ]);
        $this->assertNull($feuille->getCell('J'.$groupes)->getValue());

        // Le plus favorable des trois niveaux vaut 3, le moins favorable 1.
        $this->assertEquals(1, $feuille->getCell('D'.$alphaLigne)->getValue());
        $this->assertEquals(3, $feuille->getCell('E'.$alphaLigne)->getValue());
        $this->assertNull($feuille->getCell('F'.$alphaLigne)->getValue());
    }

    public function test_le_pdf_de_maternelle_sort_avec_ses_niveaux(): void
    {
        $c = $this->contexte('maternelle');
        $communiquer = $this->competence($c, 'Communiquer');
        [$acquis] = $this->referentiel($c)->values()->all();
        [$alpha] = $c['eleves']->values()->all();
        $this->niveau($communiquer, $alpha, $c['s1'], $acquis, 'oral');

        $reponse = $this->actingAs($c['admin'], 'sanctum')
            ->get("/api/v1/classes/{$c['classe']->id}/synthese-trimestrielle/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $reponse->getContent());

        // Le PDF ne déplie pas les séquences : une colonne par volet, portant
        // le niveau de la dernière séquence renseignée — plus l'émoji, que la
        // grille tire du référentiel passé au générateur.
        $donnees = app(SyntheseTrimestrielleService::class)->donnees($c['classe']->fresh(), $c['trimestre']);
        $this->assertTrue($donnees['maternelle']);
        $this->assertSame([], $donnees['colonnes_moyenne']);
        $this->assertSame([], $donnees['colonnes_rang']);
        $this->assertSame('🙂', $donnees['appreciations'][0]['emoji']);
        $this->assertSame(3, $donnees['appreciations'][0]['numero']);
        $this->assertSame(['Oral', 'Écrit', 'Savoir-être'], array_column($donnees['unites'][0]['colonnes'], 'libelle'));
        $this->assertEquals(3.0, $donnees['eleves'][0]['valeurs'][$communiquer->id]['niveau_oral']);
    }

    public function test_une_correction_de_maternelle_ecrit_le_niveau_coche(): void
    {
        $c = $this->contexte('maternelle');
        $communiquer = $this->competence($c, 'Communiquer');
        [$acquis, $enCours] = $this->referentiel($c)->values()->all();
        [$alpha, $beta] = $c['eleves']->values()->all();

        $book = $this->classeur($c);
        $book->getSheet(0)
            // Le numéro, ce que le document imprime…
            ->setCellValue('D'.(self::ALPHA + 1), 3)
            // … ou le libellé, ce que les autres classeurs de maternelle écrivent.
            ->setCellValue('E'.(self::BETA + 1), "En cours d'acquisition");

        $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 2);

        $this->assertDatabaseHas('notes', ['classe_competence_id' => $communiquer->id, 'eleve_id' => $alpha->id,
            'sequence_id' => $c['s1']->id, 'composante' => 'oral', 'appreciation_id' => $acquis->id, 'valeur' => null]);
        $this->assertDatabaseHas('notes', ['classe_competence_id' => $communiquer->id, 'eleve_id' => $beta->id,
            'sequence_id' => $c['s2']->id, 'composante' => 'oral', 'appreciation_id' => $enCours->id]);
    }

    public function test_un_niveau_inconnu_est_rapporte_sans_bloquer_les_autres_lignes(): void
    {
        $c = $this->contexte('maternelle');
        $communiquer = $this->competence($c, 'Communiquer');
        [$acquis] = $this->referentiel($c)->values()->all();
        [$alpha, $beta] = $c['eleves']->values()->all();

        $book = $this->classeur($c);
        $book->getSheet(0)
            ->setCellValue('D'.(self::ALPHA + 1), 7)
            ->setCellValue('D'.(self::BETA + 1), 3);

        $reponse = $this->importer($c, $book)->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.failed', 1);

        $this->assertStringContainsString('niveau inconnu', $reponse->json('data.errors.0'));
        $this->assertDatabaseMissing('notes', ['eleve_id' => $alpha->id, 'classe_competence_id' => $communiquer->id]);
        $this->assertDatabaseHas('notes', ['eleve_id' => $beta->id, 'appreciation_id' => $acquis->id]);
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

    /**
     * Le conseil de classe lit les deux classements sur la même ligne : le
     * rang de l'élève dans sa classe, et son rang dans l'école entière, tous
     * niveaux confondus.
     */
    public function test_le_classeur_porte_le_rang_de_classe_et_le_rang_decole(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha, $beta] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 18);
        $this->note($c, $maths, $alpha, $c['s2'], 18);
        $this->note($c, $maths, $beta, $c['s1'], 10);
        $this->note($c, $maths, $beta, $c['s2'], 10);

        // Une autre classe de la même école, où un élève fait mieux qu'ALPHA :
        // il ne change rien au rang de classe, tout au rang d'école.
        $autreClasse = Classe::create(['school_id' => $c['school']->id, 'nom' => 'Classe B',
            'titulaire_id' => $c['prof']->id]);
        $autreMatiere = ClasseMatiere::create(['classe_id' => $autreClasse->id,
            'matiere_id' => Matiere::create(['school_id' => $c['school']->id, 'nom' => 'Physique', 'statut' => 'actif'])->id,
            'personnel_id' => $c['prof']->id, 'statut' => 'actif', 'coefficient' => 2]);
        $gamma = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $c['school']->id, 'classe_id' => $autreClasse->id, 'nom_complet' => 'GAMMA TROIS',
            'matricule' => '0003', 'sexe' => 'M', 'statut' => 'actif',
        ]));
        $this->note($c, $autreMatiere, $gamma, $c['s1'], 19);
        $this->note($c, $autreMatiere, $gamma, $c['s2'], 19);

        $feuille = $this->classeur($c)->getSheet(0);

        $this->assertSame('Rang', $feuille->getCell('L'.self::GROUPES)->getValue());
        $this->assertSame(['Classe', 'École'], [
            $feuille->getCell('L'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('M'.self::SOUS_COLONNES)->getValue(),
        ]);

        // ALPHA est 1re de sa classe, mais 2e de l'école derrière GAMMA.
        $this->assertEquals(1, $feuille->getCell('L'.self::ALPHA)->getValue());
        $this->assertEquals(2, $feuille->getCell('M'.self::ALPHA)->getValue());
        $this->assertEquals(2, $feuille->getCell('L'.self::BETA)->getValue());
        $this->assertEquals(3, $feuille->getCell('M'.self::BETA)->getValue());

        // Les deux colonnes sont calculées : l'import n'y touche pas.
        $this->assertNotSame('unprotected', $feuille->getStyle('L'.self::ALPHA)->getProtection()->getLocked());
        $this->assertNotSame('unprotected', $feuille->getStyle('M'.self::ALPHA)->getProtection()->getLocked());
    }

    /** Un rang corrigé à la main dans le classeur n'est jamais relu : rien ne s'écrit en base. */
    public function test_un_rang_modifie_a_la_main_ne_remonte_jamais_en_base(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 10);

        $book = $this->classeur($c);
        $book->getSheet(0)->setCellValue('L'.self::ALPHA, 1)->setCellValue('M'.self::ALPHA, 1);

        $this->importer($c, $book)->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertSame(1, Note::where('classe_matiere_id', $maths->id)->count());
    }

    /**
     * Chaque matière porte, après sa note de trimestre, le rang de l'élève
     * dans sa classe et son rang dans l'école — ce dernier parmi tous les
     * élèves qui suivent la MÊME matière du référentiel, quelle que soit
     * leur classe.
     */
    public function test_chaque_matiere_porte_le_rang_de_classe_et_le_rang_decole_de_leleve(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha, $beta] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 18);
        $this->note($c, $maths, $alpha, $c['s2'], 18);
        $this->note($c, $maths, $beta, $c['s1'], 10);
        $this->note($c, $maths, $beta, $c['s2'], 10);

        // Une autre classe suit la même matière du référentiel : son élève
        // s'intercale entre les deux au classement d'école.
        $autreClasse = Classe::create(['school_id' => $c['school']->id, 'nom' => 'Classe B']);
        $memeMatiere = ClasseMatiere::create(['classe_id' => $autreClasse->id, 'matiere_id' => $maths->matiere_id,
            'personnel_id' => $c['prof']->id, 'statut' => 'actif', 'coefficient' => 2]);
        $gamma = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $c['school']->id, 'classe_id' => $autreClasse->id, 'nom_complet' => 'GAMMA TROIS',
            'matricule' => '0003', 'sexe' => 'M', 'statut' => 'actif',
        ]));
        $this->note($c, $memeMatiere, $gamma, $c['s1'], 14);
        $this->note($c, $memeMatiere, $gamma, $c['s2'], 14);

        $feuille = $this->classeur($c)->getSheet(0);

        $this->assertSame(['Rg cl.', 'Rg éc.'], [
            $feuille->getCell('G'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('H'.self::SOUS_COLONNES)->getValue(),
        ]);

        // ALPHA (18) reste 1re des deux côtés ; BETA (10) est 2e de sa classe
        // mais 3e de l'école, derrière GAMMA (14).
        $this->assertEquals(1, $feuille->getCell('G'.self::ALPHA)->getValue());
        $this->assertEquals(1, $feuille->getCell('H'.self::ALPHA)->getValue());
        $this->assertEquals(2, $feuille->getCell('G'.self::BETA)->getValue());
        $this->assertEquals(3, $feuille->getCell('H'.self::BETA)->getValue());
    }

    /** Une matière où l'élève n'a aucune note l'en exempte : pas de moyenne, donc pas de rang inventé. */
    public function test_une_matiere_sans_note_ne_porte_aucun_rang(): void
    {
        $c = $this->contexte();
        $maths = $this->matiere($c, 'Mathématiques');
        [$alpha, $beta] = $c['eleves']->values()->all();
        $this->note($c, $maths, $alpha, $c['s1'], 15);

        $feuille = $this->classeur($c)->getSheet(0);

        $this->assertEquals(1, $feuille->getCell('G'.self::ALPHA)->getValue());
        $this->assertNull($feuille->getCell('G'.self::BETA)->getValue());
        $this->assertNull($feuille->getCell('H'.self::BETA)->getValue());
    }

    /** Au primaire, les deux rangs ferment le bloc de la compétence, après ses volets et ses totaux. */
    public function test_le_classeur_du_primaire_porte_les_rangs_apres_les_totaux(): void
    {
        $c = $this->contexte('primaire');
        $communiquer = $this->competence($c, 'Communiquer');
        [$alpha, $beta] = $c['eleves']->values()->all();

        foreach (['oral' => 18, 'ecrit' => 12, 'savoir_etre' => 4] as $volet => $valeur) {
            $this->note($c, $communiquer, $alpha, $c['s1'], $valeur, $volet);
            $this->note($c, $communiquer, $beta, $c['s1'], $valeur / 2, $volet);
        }

        $feuille = $this->classeur($c)->getSheet(0);

        // Six volets (D à I), les deux totaux de séquence et le trimestre
        // (J à L), puis les rangs.
        $this->assertSame(['Rg cl.', 'Rg éc.'], [
            $feuille->getCell('M'.self::SOUS_COLONNES)->getValue(),
            $feuille->getCell('N'.self::SOUS_COLONNES)->getValue(),
        ]);
        $this->assertEquals(1, $feuille->getCell('M'.self::ALPHA)->getValue());
        $this->assertEquals(2, $feuille->getCell('M'.self::BETA)->getValue());
    }
}
