<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\ClasseMatiere;
use App\Models\Competence;
use App\Models\Eleve;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\SousSysteme;
use App\Models\Trimestre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Le palmarès n'existait que pour le secondaire : une école primaire ou
 * maternelle le voyait toujours vide, quelles que soient les moyennes
 * (demande client). Ce test couvre aussi le découpage par section
 * anglophone/francophone (`sous_systeme_id`), demandé pour le même palmarès.
 */
class PalmaresPrimaireEtSectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['eleves.view', 'notes.view'] as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    private function actingAdmin(int $schoolId): User
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin.palmares+'.uniqid().'@test.local', 'password' => 'password',
            'school_id' => $schoolId, 'is_active' => true,
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    public function test_une_ecole_primaire_a_desormais_un_palmares(): void
    {
        $school = School::create(['name' => 'Elites Primaire', 'code' => 'EPP', 'type' => 'primaire', 'is_active' => true]);
        Setting::set($school->id, 'honour_roll', 14);
        Setting::set($school->id, 'num_sequences', 2);

        $annee = AnneeScolaire::create([
            'school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true,
        ]);
        $sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'CP']);
        $competence = Competence::create(['school_id' => $school->id, 'label_fr' => 'Langue', 'label_en' => 'Language']);
        $classeCompetence = ClasseCompetence::create(['classe_id' => $classe->id, 'competence_id' => $competence->id, 'notation' => 20]);

        $eleve = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'BON ELEVE', 'sexe' => 'F', 'statut' => 'actif',
        ]));

        foreach (['oral', 'ecrit', 'savoir_etre'] as $composante) {
            Note::create([
                'eleve_id' => $eleve->id,
                'classe_competence_id' => $classeCompetence->id,
                'sequence_id' => $sequence1->id,
                'composante' => $composante,
                'valeur' => 6,
            ]);
        }

        $admin = $this->actingAdmin($school->id);

        $reponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/palmares?trimestre_id={$trimestre->id}")
            ->assertOk();

        $this->assertCount(1, $reponse->json('data.eleves'));
        $this->assertSame('BON ELEVE', $reponse->json('data.eleves.0.nom_complet'));
    }

    public function test_le_palmares_se_filtre_par_section(): void
    {
        $school = School::create(['name' => 'Elites Secondaire', 'code' => 'ESS', 'type' => 'secondaire', 'is_active' => true]);
        Setting::set($school->id, 'honour_roll', 10);
        Setting::set($school->id, 'num_sequences', 1);

        $annee = AnneeScolaire::create([
            'school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true,
        ]);
        $sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        $anglo = SousSysteme::create(['school_id' => $school->id, 'code' => 'ANG', 'nom' => 'Anglophone']);
        $franco = SousSysteme::create(['school_id' => $school->id, 'code' => 'FR', 'nom' => 'Francophone']);

        $classeAnglo = Classe::create(['school_id' => $school->id, 'nom' => 'Form 1', 'sous_systeme_id' => $anglo->id]);
        $classeFranco = Classe::create(['school_id' => $school->id, 'nom' => '6e', 'sous_systeme_id' => $franco->id]);

        $matiereAnglo = Matiere::create(['school_id' => $school->id, 'nom' => 'Maths']);
        $affectationAnglo = ClasseMatiere::create(['classe_id' => $classeAnglo->id, 'matiere_id' => $matiereAnglo->id, 'coefficient' => 1]);
        $matiereFranco = Matiere::create(['school_id' => $school->id, 'nom' => 'Maths FR']);
        $affectationFranco = ClasseMatiere::create(['classe_id' => $classeFranco->id, 'matiere_id' => $matiereFranco->id, 'coefficient' => 1]);

        $eleveAnglo = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classeAnglo->id,
            'nom_complet' => 'ANGLO TOP', 'sexe' => 'M', 'statut' => 'actif',
        ]));
        Note::create(['eleve_id' => $eleveAnglo->id, 'classe_matiere_id' => $affectationAnglo->id, 'sequence_id' => $sequence1->id, 'composante' => 'unique', 'valeur' => 18]);

        $eleveFranco = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classeFranco->id,
            'nom_complet' => 'FRANCO TOP', 'sexe' => 'F', 'statut' => 'actif',
        ]));
        Note::create(['eleve_id' => $eleveFranco->id, 'classe_matiere_id' => $affectationFranco->id, 'sequence_id' => $sequence1->id, 'composante' => 'unique', 'valeur' => 18]);

        $admin = $this->actingAdmin($school->id);

        $reponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/palmares?trimestre_id={$trimestre->id}&sous_systeme_id={$anglo->id}")
            ->assertOk();

        $noms = collect($reponse->json('data.eleves'))->pluck('nom_complet')->all();
        $this->assertSame(['ANGLO TOP'], $noms);
    }
}
