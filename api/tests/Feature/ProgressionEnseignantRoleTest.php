<?php

namespace Tests\Feature;

use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Personnel;
use App\Models\School;
use App\Models\User;
use App\Support\CataloguePermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Un enseignant tenant le rôle `enseignant` tel que seedé par défaut
 * (RolePermissionSeeder) doit pouvoir remplir sa propre fiche de progression
 * — c'était jusqu'ici impossible : la permission n'était accordée qu'à la
 * direction (cf. progression.saisir).
 */
class ProgressionEnseignantRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_enseignant_avec_le_role_par_defaut_peut_remplir_sa_fiche(): void
    {
        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'enseignant', 'guard_name' => 'web'])
            ->syncPermissions(RolePermissionSeeder::permissionsDuRole('enseignant'));

        $school = School::create(['name' => 'Elites Test', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $fonction = FonctionReferentiel::firstOrCreate(['school_id' => $school->id, 'label_fr' => 'Enseignant']);
        $prof = User::create([
            'name' => 'Prof Progression', 'email' => 'prof.progression@test.local', 'password' => 'password',
            'school_id' => $school->id, 'is_active' => true,
        ]);
        Personnel::create([
            'school_id' => $school->id, 'user_id' => $prof->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Prof Progression', 'sexe' => 'M', 'statut' => 'actif',
        ]);
        $prof = $prof->fresh();
        $prof->assignRole('enseignant');

        $classe = Classe::create(['school_id' => $school->id, 'nom' => '5e A']);
        $matiere = Matiere::create(['school_id' => $school->id, 'nom' => 'SVT', 'statut' => 'actif']);
        $autreProf = Personnel::create([
            'school_id' => $school->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Autre Prof', 'sexe' => 'M', 'statut' => 'actif',
        ]);
        $attribution = ClasseMatiere::create([
            'classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $prof->personnel->id, 'statut' => 'actif',
        ]);
        $attributionCollegue = ClasseMatiere::create([
            'classe_id' => $classe->id, 'matiere_id' => Matiere::create(['school_id' => $school->id, 'nom' => 'Histoire', 'statut' => 'actif'])->id,
            'personnel_id' => $autreProf->id, 'statut' => 'actif',
        ]);

        // Ce qui était cassé : remplir sa propre fiche.
        $this->actingAs($prof, 'sanctum')
            ->putJson("/api/v1/classe-matieres/{$attribution->id}/progression", [
                'items' => [['type' => 'module', 'titre' => 'Module 1', 'ordre' => 1]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('progression_items', [
            'classe_matiere_id' => $attribution->id, 'titre' => 'Module 1',
        ]);

        // Ce qui doit rester fermé : la fiche d'un collègue, et la copie
        // entre classes (copier() ne borne pas les cibles).
        $this->putJson("/api/v1/classe-matieres/{$attributionCollegue->id}/progression", [
            'items' => [['type' => 'module', 'titre' => 'Module 1', 'ordre' => 1]],
        ])->assertForbidden();

        $this->postJson("/api/v1/classe-matieres/{$attribution->id}/progression/copier", [
            'classe_matiere_ids' => [$attributionCollegue->id],
        ])->assertForbidden();
    }
}
