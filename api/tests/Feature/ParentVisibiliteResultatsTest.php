<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\Eleve;
use App\Models\School;
use App\Models\Trimestre;
use App\Models\Tuteur;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Un admin peut couper l'accès d'un parent précis aux résultats d'un de ses
 * enfants (séparation parentale, décision administrative) sans bloquer le
 * reste du compte — demande client : « we can also deactivate for some
 * parents through a button ».
 */
class ParentVisibiliteResultatsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Eleve $eleve;

    private Trimestre $trimestre;

    private Tuteur $tuteur;

    private User $userParent;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        foreach (['eleves.view', 'notes.view', 'tuteurs.view', 'tuteurs.update'] as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }

        $this->school = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);
        $this->trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);
        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => '6e Résultats']);
        $this->eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'ELEVE RESULTATS', 'sexe' => 'M', 'statut' => 'actif',
        ]);

        $this->tuteur = Tuteur::create(['school_id' => $this->school->id, 'nom_complet' => 'Parent Resultats']);
        $this->eleve->tuteurs()->attach($this->tuteur->id, ['is_principal' => true]);

        $this->userParent = User::create([
            'name' => 'Parent Resultats', 'email' => 'parent.resultats@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->userParent->assignRole('parent');
        $this->userParent->givePermissionTo(['eleves.view', 'notes.view']);
        $this->tuteur->update(['user_id' => $this->userParent->id]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin.resultats@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->admin->assignRole('super_admin');
    }

    public function test_un_parent_voit_les_resultats_par_defaut(): void
    {
        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();
    }

    public function test_l_admin_peut_desactiver_puis_reactiver_laccces_aux_resultats(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/tuteurs/{$this->tuteur->id}/enfants/{$this->eleve->id}/basculer-resultats")
            ->assertOk()
            ->assertJsonPath('data.voir_resultats', false);

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertForbidden();

        // Le reste du portail (fiche enfant) reste accessible : seul l'accès
        // aux résultats est coupé, pas le compte entier.
        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}")
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/tuteurs/{$this->tuteur->id}/enfants/{$this->eleve->id}/basculer-resultats")
            ->assertOk()
            ->assertJsonPath('data.voir_resultats', true);

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();
    }

    public function test_desactiver_laccces_resultats_bloque_aussi_le_bulletin(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/tuteurs/{$this->tuteur->id}/enfants/{$this->eleve->id}/basculer-resultats")
            ->assertOk();

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/bulletin")
            ->assertForbidden();
    }
}
