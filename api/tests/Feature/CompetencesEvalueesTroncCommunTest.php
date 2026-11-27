<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Personnel;
use App\Models\School;
use App\Models\TroncCommunGroupe;
use App\Models\User;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Compétences évaluées d'une matière — la colonne que le bulletin imprime
 * sous le nom de la matière — et leur report sur les classes réunies en
 * tronc commun.
 *
 * Un tronc commun, c'est un seul cours pour plusieurs classes d'un même
 * niveau devant le même professeur : elles travaillent les mêmes compétences,
 * et les retaper classe par classe est exactement ce que le report évite. Le
 * groupe ne vaut cependant que tant que le professeur est bien le même : une
 * classe qui en a changé depuis ne suit plus ce cours-là.
 */
class CompetencesEvalueesTroncCommunTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private School $school;

    private Matiere $matiere;

    private Personnel $enseignant;

    /** @var array<string, Classe> */
    private array $classes = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->admin = User::create([
            'name' => 'Root', 'email' => 'root@test.local', 'password' => 'password', 'is_active' => true,
        ]);
        $this->admin->assignRole('super_admin');

        $this->school = School::create([
            'name' => 'Elites Tech', 'code' => 'ETC', 'type' => 'secondaire', 'is_active' => true,
        ]);

        AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-31', 'is_active' => true,
        ]);

        $fonction = FonctionReferentiel::firstOrCreate(
            ['school_id' => $this->school->id, 'label_fr' => 'Enseignant'],
        );
        $this->enseignant = Personnel::create([
            'school_id' => $this->school->id, 'nom_complet' => 'MUNYAH GUILIENNE',
            'fonction_id' => $fonction->id, 'statut' => 'actif',
        ]);

        $this->matiere = Matiere::create(['school_id' => $this->school->id, 'nom' => 'Accounting']);

        foreach (['ACT F3', 'ACC F3', 'Marketing F3'] as $nom) {
            $this->classes[$nom] = Classe::create(['school_id' => $this->school->id, 'nom' => $nom]);
        }
    }

    private function affecter(string $classe, ?Personnel $enseignant = null): ClasseMatiere
    {
        return ClasseMatiere::create([
            'classe_id' => $this->classes[$classe]->id,
            'matiere_id' => $this->matiere->id,
            'personnel_id' => ($enseignant ?? $this->enseignant)->id,
            'coefficient' => 2,
        ]);
    }

    /** @param list<string> $classes */
    private function groupe(array $classes, ?Personnel $enseignant = null): TroncCommunGroupe
    {
        $groupe = TroncCommunGroupe::create([
            'school_id' => $this->school->id,
            'matiere_id' => $this->matiere->id,
            'personnel_id' => ($enseignant ?? $this->enseignant)->id,
            'nom' => 'Accounting F3',
        ]);
        $groupe->classes()->sync(collect($classes)->map(fn (string $n) => $this->classes[$n]->id)->all());

        return $groupe;
    }

    private function modifier(ClasseMatiere $affectation, array $donnees): TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/classe-matieres/'.$affectation->id, $donnees);
    }

    public function test_les_competences_sont_enregistrees_sur_l_affectation(): void
    {
        $affectation = $this->affecter('ACT F3');

        $this->modifier($affectation, ['competences' => 'Journal entries | Ledger & trial balance'])
            ->assertOk()
            ->assertJsonPath('data.competences', 'Journal entries | Ledger & trial balance');

        $this->assertSame('Journal entries | Ledger & trial balance', $affectation->fresh()->competences);
    }

    public function test_le_report_etend_les_competences_aux_autres_classes_du_groupe(): void
    {
        $this->groupe(['ACT F3', 'ACC F3', 'Marketing F3']);
        $porteuse = $this->affecter('ACT F3');
        $this->affecter('ACC F3');
        $this->affecter('Marketing F3');

        $this->modifier($porteuse, [
            'competences' => 'Journal entries | Ledger & trial balance',
            'propager_tronc_commun' => true,
        ])->assertOk();

        foreach (['ACT F3', 'ACC F3', 'Marketing F3'] as $nom) {
            $this->assertSame(
                'Journal entries | Ledger & trial balance',
                ClasseMatiere::where('classe_id', $this->classes[$nom]->id)->value('competences'),
                "compétences de {$nom}",
            );
        }
    }

    public function test_sans_le_drapeau_seule_la_classe_visee_change(): void
    {
        $this->groupe(['ACT F3', 'ACC F3']);
        $porteuse = $this->affecter('ACT F3');
        $voisine = $this->affecter('ACC F3');

        $this->modifier($porteuse, ['competences' => 'Journal entries'])->assertOk();

        $this->assertSame('Journal entries', $porteuse->fresh()->competences);
        $this->assertNull($voisine->fresh()->competences);
    }

    /**
     * Le groupe nomme un professeur. Une classe qui a changé de titulaire
     * depuis ne suit plus ce cours-là : lui pousser les compétences d'un
     * cours qu'elle ne partage plus imprimerait un bulletin faux.
     */
    public function test_une_classe_passee_a_un_autre_professeur_n_est_pas_touchee(): void
    {
        $this->groupe(['ACT F3', 'ACC F3']);
        $porteuse = $this->affecter('ACT F3');

        $fonction = FonctionReferentiel::firstOrCreate(['school_id' => $this->school->id, 'label_fr' => 'Enseignant']);
        $autre = Personnel::create([
            'school_id' => $this->school->id, 'nom_complet' => 'NFORMI SILAS',
            'fonction_id' => $fonction->id, 'statut' => 'actif',
        ]);
        $voisine = $this->affecter('ACC F3', $autre);

        $this->modifier($porteuse, [
            'competences' => 'Journal entries',
            'propager_tronc_commun' => true,
        ])->assertOk();

        $this->assertNull($voisine->fresh()->competences);
    }

    /** Hors tronc commun, le drapeau ne fait rien — et surtout rien ailleurs. */
    public function test_le_drapeau_sans_groupe_ne_touche_aucune_autre_classe(): void
    {
        $porteuse = $this->affecter('ACT F3');
        $voisine = $this->affecter('ACC F3');

        $this->modifier($porteuse, [
            'competences' => 'Journal entries',
            'propager_tronc_commun' => true,
        ])->assertOk();

        $this->assertNull($voisine->fresh()->competences);
    }

    /** L'écran d'édition a besoin de savoir qu'il peut proposer le report. */
    public function test_la_liste_des_affectations_annonce_le_tronc_commun(): void
    {
        $this->groupe(['ACT F3', 'ACC F3']);
        $this->affecter('ACT F3');

        $reponse = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/classes/'.$this->classes['ACT F3']->id.'/matieres')
            ->assertOk();

        $reponse->assertJsonPath('data.0.tronc_commun.nom', 'Accounting F3');
        // Classe courante comprise : l'écran annonce le périmètre du cours.
        $this->assertCount(2, $reponse->json('data.0.tronc_commun.classes'));
    }

    public function test_une_affectation_hors_groupe_n_annonce_pas_de_tronc_commun(): void
    {
        $this->affecter('ACT F3');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/classes/'.$this->classes['ACT F3']->id.'/matieres')
            ->assertOk()
            ->assertJsonMissingPath('data.0.tronc_commun');
    }
}
