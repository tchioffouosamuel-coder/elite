<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Personnel;
use App\Models\Preinscription;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\SettingsCatalog;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Une fois les notes d'une séquence complètes, l'enseignant assigné ne peut
 * plus les ressaisir seul — la direction lui accorde une dérogation ponctuelle
 * (à usage unique) au lieu de modifier les notes à sa place.
 */
class NoteAutorisationTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Sequence $sequence;

    private User $direction;

    private User $prof;

    private ClasseMatiere $attribution;

    private Eleve $eleve;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Test', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);
        $this->sequence = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        $fonction = FonctionReferentiel::firstOrCreate(['school_id' => $this->school->id, 'label_fr' => 'Enseignant']);
        $this->prof = User::create([
            'name' => 'Prof Notes', 'email' => 'prof.notes@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        Personnel::create([
            'school_id' => $this->school->id, 'user_id' => $this->prof->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Prof Notes', 'sexe' => 'M', 'statut' => 'actif',
        ]);
        $this->prof = $this->prof->fresh();
        $this->prof->givePermissionTo(['notes.view', 'notes.create']);

        $this->direction = User::create([
            'name' => 'Direction', 'email' => 'direction@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->direction->givePermissionTo(['notes.view', 'notes.create', 'notes.autoriser']);

        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => '6e A']);
        $matiere = Matiere::create(['school_id' => $this->school->id, 'nom' => 'Mathématiques', 'statut' => 'actif']);
        $this->attribution = ClasseMatiere::create([
            'classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $this->prof->personnel->id, 'statut' => 'actif',
        ]);
        $this->eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'ELEVE UN', 'sexe' => 'M', 'statut' => 'actif',
        ]);
        Preinscription::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $annee->id, 'eleve_id' => $this->eleve->id,
            'type' => 'existant', 'statut' => 'validee', 'donnees_eleve' => [], 'donnees_tuteurs' => [],
        ]);
    }

    private function url(): string
    {
        return "/api/v1/classe-matieres/{$this->attribution->id}/notes";
    }

    public function test_la_premiere_saisie_n_est_jamais_bloquee(): void
    {
        $this->actingAs($this->prof, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 12]],
        ])->assertOk();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'valeur' => 12]);
    }

    public function test_une_sequence_complete_ne_peut_plus_etre_ressaisie_sans_derogation(): void
    {
        $this->actingAs($this->prof, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 12]],
        ])->assertOk();

        // Toutes les notes attendues sont saisies : la séquence est complète,
        // l'enseignant ne peut plus la modifier seul.
        $this->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 15]],
        ])->assertForbidden();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'valeur' => 12]);
    }

    /**
     * Demande d'Elites-tech : les ajustements arrivent tout au long du
     * trimestre, et quémander une dérogation à chaque retouche n'avait pas de
     * sens pour eux. L'école choisit donc lequel des deux verrous la protège —
     * celui-ci, ou la seule validation du trimestre. Réglé par établissement :
     * une école du groupe peut le garder pendant qu'une autre s'en passe.
     */
    public function test_l_ecole_peut_renoncer_au_verrou_de_sequence_complete(): void
    {
        Setting::set($this->school->id, 'verrou_sequence_complete', 'non');

        $this->actingAs($this->prof, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 12]],
        ])->assertOk();

        // La séquence est complète, mais le verrou est levé : l'enseignant
        // ajuste sans dérogation, jusqu'à la validation du trimestre.
        $this->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 15]],
        ])->assertOk();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'valeur' => 15]);
    }

    /** Le verrou reste posé par défaut : aucune école ne le perd sans l'avoir décidé. */
    public function test_le_verrou_reste_pose_par_defaut(): void
    {
        $this->assertSame('oui', SettingsCatalog::default('verrou_sequence_complete'));
    }

    public function test_la_direction_ne_modifie_jamais_les_notes_elle_meme(): void
    {
        $this->actingAs($this->prof, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 12]],
        ])->assertOk();

        // La direction n'est pas l'enseignant assigné : elle ne peut pas
        // écrire directement, même avec `notes.create`.
        $this->actingAs($this->direction, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 18]],
        ])->assertForbidden();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'valeur' => 12]);
    }

    public function test_la_derogation_accordee_rouvre_la_saisie_une_seule_fois(): void
    {
        $this->actingAs($this->prof, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 12]],
        ])->assertOk();

        $this->actingAs($this->direction, 'sanctum')
            ->postJson("/api/v1/classe-matieres/{$this->attribution->id}/notes/autoriser", [
                'sequence_id' => $this->sequence->id,
            ])->assertOk();

        $this->assertDatabaseHas('note_autorisations', [
            'classe_matiere_id' => $this->attribution->id,
            'sequence_id' => $this->sequence->id,
            'personnel_id' => $this->prof->personnel->id,
            'consommee_le' => null,
        ]);

        // Première ressaisie : la dérogation l'autorise.
        $this->actingAs($this->prof, 'sanctum')->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 15]],
        ])->assertOk();
        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'valeur' => 15]);

        // Elle est à usage unique : une seconde tentative échoue.
        $this->postJson($this->url(), [
            'sequence_id' => $this->sequence->id,
            'notes' => [['eleve_id' => $this->eleve->id, 'valeur' => 9]],
        ])->assertForbidden();
        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'valeur' => 15]);
    }

    public function test_un_enseignant_ne_peut_pas_s_accorder_sa_propre_derogation(): void
    {
        $this->actingAs($this->prof, 'sanctum')
            ->postJson("/api/v1/classe-matieres/{$this->attribution->id}/notes/autoriser", [
                'sequence_id' => $this->sequence->id,
            ])->assertForbidden();
    }
}
