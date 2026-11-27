<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\GrilleFrais;
use App\Models\Personnel;
use App\Models\School;
use App\Models\User;
use App\Support\CataloguePermissions;
use Database\Seeders\PlanComptableSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Demande de la direction : Mme Ngossiba n'est pas assistante de direction,
 * mais les familles lui demandent chaque jour où en est la scolarité et le
 * bus de leur enfant. Il lui faut donc un privilège, pas un changement de
 * métier — elle reste enseignante, donc bornée à ses classes partout
 * ailleurs.
 *
 * `finance.consulter_tous_eleves` lève le bornage pour ces seules
 * consultations ({@see \App\Models\Concerns\FiltreParPerimetre::scopeDansPerimetreSauf()}).
 */
class ConsulterScolariteHorsPerimetreTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private AnneeScolaire $annee;

    private Classe $saClasse;

    private Classe $autreClasse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanComptableSeeder::class);

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Primaire', 'code' => 'EP', 'type' => 'primaire', 'is_active' => true]);
        $this->annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-31', 'is_active' => true,
        ]);
        $this->saClasse = Classe::create(['school_id' => $this->school->id, 'nom' => 'CM2']);
        $this->autreClasse = Classe::create(['school_id' => $this->school->id, 'nom' => 'CE1']);

        GrilleFrais::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $this->annee->id, 'montant' => 150000,
        ]);
    }

    private function eleve(Classe $classe, string $matricule): Eleve
    {
        return Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $classe->id,
            'matricule' => $matricule, 'nom_complet' => 'ELEVE '.$matricule, 'sexe' => 'M', 'statut' => 'actif',
        ]);
    }

    /** Enseignante titulaire de CM2, donc bornée à cette classe. */
    private function ngossiba(bool $avecPrivilege): User
    {
        $fonction = FonctionReferentiel::create(['school_id' => $this->school->id, 'label_fr' => 'Enseignante']);
        $codes = RolePermissionSeeder::permissionsDuRole('enseignant');
        if ($avecPrivilege) {
            $codes[] = 'finance.consulter_tous_eleves';
            $codes[] = 'finance.view';
        }
        $fonction->synchroniserPermissions($codes);

        $user = User::create([
            'name' => 'NGOSSIBA ODESTINE', 'email' => 'odestine@elite.test', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $personnel = Personnel::create([
            'school_id' => $this->school->id, 'user_id' => $user->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'NGOSSIBA ODESTINE', 'sexe' => 'F', 'statut' => 'actif',
        ]);
        $this->saClasse->update(['titulaire_id' => $personnel->id]);

        return $user->fresh();
    }

    private function dossier(User $compte, Eleve $eleve): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($compte, 'sanctum')
            ->withHeader('X-School-Id', $this->school->id)
            ->getJson("/api/v1/eleves/{$eleve->id}/scolarite");
    }

    public function test_sans_le_privilege_elle_reste_bornee_a_ses_classes(): void
    {
        $compte = $this->ngossiba(avecPrivilege: false);

        $this->dossier($compte, $this->eleve($this->saClasse, 'CM2-1'))->assertOk();
        $this->dossier($compte, $this->eleve($this->autreClasse, 'CE1-1'))->assertNotFound();
    }

    public function test_avec_le_privilege_elle_consulte_tout_eleve_de_son_ecole(): void
    {
        $compte = $this->ngossiba(avecPrivilege: true);

        $this->dossier($compte, $this->eleve($this->saClasse, 'CM2-1'))->assertOk();
        $this->dossier($compte, $this->eleve($this->autreClasse, 'CE1-1'))->assertOk();
    }

    /** Le privilège ouvre la scolarité, pas le reste : elle reste bornée ailleurs. */
    public function test_le_privilege_n_ouvre_pas_les_notes_des_autres_classes(): void
    {
        $compte = $this->ngossiba(avecPrivilege: true);
        $horsClasse = $this->eleve($this->autreClasse, 'CE1-1');

        $this->actingAs($compte, 'sanctum')
            ->withHeader('X-School-Id', $this->school->id)
            ->getJson("/api/v1/eleves/{$horsClasse->id}/notes")
            ->assertNotFound();
    }

    /** Elle reste enseignante : le privilège ne doit pas la transformer en compte non borné. */
    public function test_elle_reste_une_enseignante_bornee(): void
    {
        $compte = $this->ngossiba(avecPrivilege: true);

        $this->assertTrue($compte->estEnseignant());
        $this->assertTrue($compte->perimetre()->estBorne());
        $this->assertSame([$this->saClasse->id], $compte->perimetre()->classes());
    }

    /** Un élève d'une école hors de son périmètre reste inaccessible, privilège ou non. */
    public function test_le_privilege_ne_franchit_pas_les_ecoles(): void
    {
        $compte = $this->ngossiba(avecPrivilege: true);

        $autreEcole = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $classeAilleurs = Classe::create(['school_id' => $autreEcole->id, 'nom' => '6e A']);
        $eleveAilleurs = Eleve::create([
            'school_id' => $autreEcole->id, 'classe_id' => $classeAilleurs->id,
            'matricule' => 'SEC-1', 'nom_complet' => 'ELEVE AILLEURS', 'sexe' => 'F', 'statut' => 'actif',
        ]);

        $this->dossier($compte, $eleveAilleurs)->assertNotFound();
    }
}
