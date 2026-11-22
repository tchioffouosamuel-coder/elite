<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\Eleve;
use App\Models\Preinscription;
use App\Models\Sanction;
use App\Models\School;
use App\Models\Trimestre;
use App\Models\User;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Modèles groupés de la discipline : un classeur, une feuille de calcul par
 * classe, rempli hors ligne puis réimporté d'un bloc — assiduité et
 * sanctions. Les tests font l'aller-retour complet sur un vrai fichier xlsx
 * produit par l'API elle-même : c'est le seul moyen de vérifier que le
 * modèle téléchargé se réimporte sans retouche.
 */
class ImportGroupeDisciplineTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Trimestre $trimestre;

    private User $admin;

    private Classe $classeA;

    private Classe $classeB;

    private Eleve $eleveA;

    private Eleve $eleveB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create([
            'name' => 'Elites Groupe', 'code' => 'EG', 'type' => 'secondaire', 'is_active' => true,
        ]);

        $annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);

        $this->trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Root', 'email' => 'root.groupe@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->admin->assignRole('super_admin');

        $this->classeA = Classe::create(['school_id' => $this->school->id, 'nom' => '6e A']);
        $this->classeB = Classe::create(['school_id' => $this->school->id, 'nom' => '5e B']);
        $this->eleveA = $this->eleveInscrit($this->classeA, 'ELEVE A', 'EG-0001');
        $this->eleveB = $this->eleveInscrit($this->classeB, 'ELEVE B', 'EG-0002');
    }

    private function eleveInscrit(Classe $classe, string $nom, string $matricule): Eleve
    {
        $eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $classe->id,
            'nom_complet' => $nom, 'matricule' => $matricule, 'sexe' => 'M', 'statut' => 'actif',
        ]);
        Preinscription::create([
            'school_id' => $this->school->id,
            'annee_scolaire_id' => $this->trimestre->annee_scolaire_id,
            'eleve_id' => $eleve->id,
            'type' => 'existant',
            'statut' => 'validee',
            'donnees_eleve' => [],
            'donnees_tuteurs' => [],
        ]);

        return $eleve->fresh();
    }

    /** Télécharge un modèle et le rouvre tel quel, comme le ferait le tableur de l'utilisateur. */
    private function telechargerModele(string $url): Spreadsheet
    {
        $reponse = $this->actingAs($this->admin, 'sanctum')->get($url);
        $reponse->assertOk();

        $chemin = tempnam(sys_get_temp_dir(), 'modele').'.xlsx';
        file_put_contents($chemin, $reponse->streamedContent());

        return IOFactory::load($chemin);
    }

    private function fichierRempli(Spreadsheet $classeur): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'rempli').'.xlsx';
        IOFactory::createWriter($classeur, 'Xlsx')->save($chemin);

        return new UploadedFile($chemin, 'rempli.xlsx', null, null, true);
    }

    public function test_le_modele_dabsences_porte_une_feuille_par_classe(): void
    {
        $classeur = $this->telechargerModele('/api/v1/absences/modele');

        $titres = $classeur->getSheetNames();
        $this->assertCount(2, $titres);
        // Le titre porte l'id de la classe en préfixe : c'est lui qui permet
        // de la retrouver à l'import, même feuille renommée ou réordonnée.
        $this->assertContains($this->classeA->id.' 6e A', $titres);
        $this->assertContains($this->classeB->id.' 5e B', $titres);

        $feuille = $classeur->getSheetByName($this->classeA->id.' 6e A');
        $this->assertSame('Matricule', $feuille->getCell('A1')->getValue());
        $this->assertSame('EG-0001', $feuille->getCell('A2')->getValue());
        $this->assertSame('ELEVE A', $feuille->getCell('B2')->getValue());
    }

    public function test_le_modele_dabsences_rempli_simporte_pour_toutes_les_classes(): void
    {
        $classeur = $this->telechargerModele('/api/v1/absences/modele');

        $classeur->getSheetByName($this->classeA->id.' 6e A')->setCellValue('C2', 2)->setCellValue('D2', 3);
        $classeur->getSheetByName($this->classeB->id.' 5e B')->setCellValue('D2', 6);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/absences/import', [
                'trimestre_id' => $this->trimestre->id,
                'file' => $this->fichierRempli($classeur),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.classes', 2);

        $this->assertDatabaseHas('absence_trimestres', [
            'eleve_id' => $this->eleveA->id, 'trimestre_id' => $this->trimestre->id,
            'heures_justifiees' => 2, 'heures_non_justifiees' => 3,
        ]);
        $this->assertDatabaseHas('absence_trimestres', [
            'eleve_id' => $this->eleveB->id, 'heures_justifiees' => 0, 'heures_non_justifiees' => 6,
        ]);
    }

    public function test_le_modele_de_sanctions_rempli_cree_des_sanctions_en_attente(): void
    {
        $classeur = $this->telechargerModele('/api/v1/sanctions/modele');

        // Une feuille par classe, plus la feuille d'aide listant les types.
        $this->assertContains('Aide', $classeur->getSheetNames());

        $classeur->getSheetByName($this->classeA->id.' 6e A')
            ->setCellValue('C2', 'exclusion_temporaire')
            ->setCellValue('D2', 3)
            ->setCellValue('E2', '12/11/2026')
            ->setCellValue('F2', 'Bagarre dans la cour de récréation');

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/sanctions/import', [
                'trimestre_id' => $this->trimestre->id,
                'file' => $this->fichierRempli($classeur),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.failed', 0);

        $sanction = Sanction::where('eleve_id', $this->eleveA->id)->firstOrFail();
        $this->assertSame('exclusion_temporaire', $sanction->type);
        $this->assertSame(3, $sanction->duree_jours);
        $this->assertSame('2026-11-12', $sanction->date_sanction->toDateString());
        // L'exclusion se borne toute seule à partir de sa durée.
        $this->assertSame('2026-11-14', $sanction->date_fin->toDateString());
        // Un fichier ne confirme rien : le conseil de discipline garde la main.
        $this->assertSame('en_attente', $sanction->statut);
        $this->assertSame($this->classeA->id, $sanction->classe_id);
    }

    public function test_reimporter_le_meme_fichier_de_sanctions_ne_double_pas_le_casier(): void
    {
        $classeur = $this->telechargerModele('/api/v1/sanctions/modele');
        $classeur->getSheetByName($this->classeB->id.' 5e B')
            // Libellé français accentué plutôt que le code : l'import doit
            // accepter ce que le modèle propose dans sa feuille d'aide.
            ->setCellValue('C2', 'Corvée')
            ->setCellValue('E2', '2026-10-05')
            ->setCellValue('F2', 'Retards répétés en début de matinée');

        $corps = fn () => [
            'trimestre_id' => $this->trimestre->id,
            'file' => $this->fichierRempli($classeur),
        ];

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/sanctions/import', $corps(), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 1);

        $this->post('/api/v1/sanctions/import', $corps(), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.ignored', 1);

        $this->assertSame(1, Sanction::where('eleve_id', $this->eleveB->id)->count());
    }

    public function test_une_ligne_de_sanction_fautive_est_rapportee_sans_bloquer_les_autres(): void
    {
        $classeur = $this->telechargerModele('/api/v1/sanctions/modele');
        $classeur->getSheetByName($this->classeA->id.' 6e A')
            ->setCellValue('C2', 'renvoi express')
            ->setCellValue('F2', 'Motif suffisamment long pour passer');
        $classeur->getSheetByName($this->classeB->id.' 5e B')
            ->setCellValue('C2', 'corvee')
            ->setCellValue('F2', 'Dégradation du matériel de la salle');

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/sanctions/import', [
                'trimestre_id' => $this->trimestre->id,
                'file' => $this->fichierRempli($classeur),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.erreurs.0.ligne', 2);

        $this->assertSame(0, Sanction::where('eleve_id', $this->eleveA->id)->count());
        $this->assertSame(1, Sanction::where('eleve_id', $this->eleveB->id)->count());
    }

    public function test_un_motif_trop_court_est_refuse_comme_a_la_saisie(): void
    {
        $classeur = $this->telechargerModele('/api/v1/sanctions/modele');
        $classeur->getSheetByName($this->classeA->id.' 6e A')
            ->setCellValue('C2', 'blame')
            ->setCellValue('F2', 'Bruit');

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/sanctions/import', [
                'trimestre_id' => $this->trimestre->id,
                'file' => $this->fichierRempli($classeur),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.failed', 1);

        $this->assertSame(0, Sanction::count());
    }
}
