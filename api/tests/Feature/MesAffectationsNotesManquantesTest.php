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
use App\Models\Preinscription;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Models\User;
use App\Support\CataloguePermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * « Mes notes » (mobile) annonce à l'enseignant ce qu'il lui reste à saisir
 * sur la séquence active, matière par matière — c'est ce chiffre, et non le
 * seul taux, qui lui dit où se remettre au travail.
 */
class MesAffectationsNotesManquantesTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Sequence $sequenceActive;

    private AnneeScolaire $annee;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }

        $this->school = School::create([
            'name' => 'Elites Test', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true,
        ]);
        $this->annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $this->annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);
        $this->sequenceActive = Sequence::create([
            'trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1,
        ]);
    }

    public function test_les_affectations_annoncent_les_notes_restant_a_saisir(): void
    {
        $prof = $this->enseignant();
        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => '6e A']);
        $eleves = collect(['ELEVE UN', 'ELEVE DEUX', 'ELEVE TROIS'])
            ->map(fn (string $nom) => $this->eleve($classe, $nom));

        $maths = $this->affectation($classe, $prof, 'Mathématiques');
        $anglais = $this->affectation($classe, $prof, 'Anglais');

        // Une seule note saisie en maths, les trois en anglais.
        $this->note($maths, $eleves[0], 12);
        foreach ($eleves as $eleve) {
            $this->note($anglais, $eleve, 14);
        }

        $reponse = $this->actingAs($prof, 'sanctum')
            ->getJson('/api/v1/classe-matieres/mes-affectations')
            ->assertOk();

        $parMatiere = collect($reponse->json('data'))->keyBy('matiere');

        $this->assertSame(3, $parMatiere['Mathématiques']['notes_attendues']);
        $this->assertSame(1, $parMatiere['Mathématiques']['notes_saisies']);
        $this->assertSame(2, $parMatiere['Mathématiques']['notes_manquantes']);
        $this->assertSame(33, $parMatiere['Mathématiques']['taux_remplissage']);

        $this->assertSame(0, $parMatiere['Anglais']['notes_manquantes']);
        $this->assertSame(100, $parMatiere['Anglais']['taux_remplissage']);
    }

    public function test_un_eleve_sorti_ne_compte_plus_ni_au_numerateur_ni_au_denominateur(): void
    {
        $prof = $this->enseignant();
        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => '6e B']);
        $reste = $this->eleve($classe, 'ELEVE RESTE');
        $parti = $this->eleve($classe, 'ELEVE PARTI');
        $maths = $this->affectation($classe, $prof, 'Mathématiques');

        $this->note($maths, $parti, 15);
        $parti->update(['statut' => 'transfere']);

        $donnees = $this->actingAs($prof, 'sanctum')
            ->getJson('/api/v1/classe-matieres/mes-affectations')
            ->assertOk()->json('data.0');

        // Un élève actif sans note : le reste à saisir vaut 1, et surtout pas
        // 0 comme si la note du partant l'avait couvert.
        $this->assertSame(1, $donnees['notes_attendues']);
        $this->assertSame(0, $donnees['notes_saisies']);
        $this->assertSame(1, $donnees['notes_manquantes']);
        $this->assertSame('ELEVE RESTE', $reste->nom_complet);
    }

    public function test_sans_sequence_active_le_compte_est_nul_plutot_que_zero(): void
    {
        $prof = $this->enseignant();
        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => '6e C']);
        $this->eleve($classe, 'ELEVE SEUL');
        $this->affectation($classe, $prof, 'Mathématiques');

        $this->sequenceActive->trimestre->update(['is_active' => false]);

        $donnees = $this->actingAs($prof, 'sanctum')
            ->getJson('/api/v1/classe-matieres/mes-affectations')
            ->assertOk()->json('data.0');

        // `null` et pas `0` : le mobile n'affiche alors aucune pastille, au
        // lieu d'un « à jour » qui ferait croire le travail terminé.
        $this->assertNull($donnees['notes_manquantes']);
        $this->assertNull($donnees['taux_remplissage']);
    }

    private function enseignant(): User
    {
        $fonction = FonctionReferentiel::firstOrCreate([
            'school_id' => $this->school->id, 'label_fr' => 'Enseignant',
        ]);
        $fonction->synchroniserPermissions(RolePermissionSeeder::permissionsDuRole('enseignant'));

        $user = User::create([
            'name' => 'Prof Notes', 'email' => 'prof.notes@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        Personnel::create([
            'school_id' => $this->school->id, 'user_id' => $user->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Prof Notes', 'sexe' => 'M', 'statut' => 'actif',
        ]);

        return $user->fresh();
    }

    private function eleve(Classe $classe, string $nom): Eleve
    {
        $eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $classe->id,
            'nom_complet' => $nom, 'sexe' => 'M', 'statut' => 'actif',
        ]);
        Preinscription::create([
            'school_id' => $this->school->id,
            'annee_scolaire_id' => $this->annee->id,
            'eleve_id' => $eleve->id,
            'type' => 'existant',
            'statut' => 'validee',
            'donnees_eleve' => [],
            'donnees_tuteurs' => [],
        ]);

        return $eleve;
    }

    private function affectation(Classe $classe, User $prof, string $matiere): ClasseMatiere
    {
        return ClasseMatiere::create([
            'classe_id' => $classe->id,
            'matiere_id' => Matiere::create([
                'school_id' => $this->school->id, 'nom' => $matiere, 'statut' => 'actif',
            ])->id,
            'personnel_id' => $prof->personnel->id,
            'statut' => 'actif',
        ]);
    }

    private function note(ClasseMatiere $affectation, Eleve $eleve, float $valeur): Note
    {
        return Note::create([
            'eleve_id' => $eleve->id,
            'classe_matiere_id' => $affectation->id,
            'sequence_id' => $this->sequenceActive->id,
            'composante' => 'unique',
            'valeur' => $valeur,
        ]);
    }
}
