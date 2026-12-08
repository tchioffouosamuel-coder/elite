<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\Competence;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Personnel;
use App\Models\Preinscription;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Models\User;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pendant primaire/maternelle de NoteAutorisationTest : une fois les notes
 * d'une séquence complètes, le titulaire ne peut plus les ressaisir seul — la
 * direction lui accorde une dérogation ponctuelle au lieu de modifier les
 * notes à sa place.
 */
class NoteAutorisationPrimaireTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Sequence $sequence;

    private User $direction;

    private User $titulaire;

    private ClasseCompetence $attribution;

    private Eleve $eleve;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Test', 'code' => 'ET', 'type' => 'primaire', 'is_active' => true]);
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
        $this->titulaire = User::create([
            'name' => 'Titulaire CE1', 'email' => 'titulaire.ce1@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $personnel = Personnel::create([
            'school_id' => $this->school->id, 'user_id' => $this->titulaire->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Titulaire CE1', 'sexe' => 'M', 'statut' => 'actif',
        ]);
        $this->titulaire = $this->titulaire->fresh();
        $this->titulaire->givePermissionTo(['notes.view', 'notes.create']);

        $this->direction = User::create([
            'name' => 'Direction', 'email' => 'direction@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->direction->givePermissionTo(['notes.view', 'notes.create', 'notes.autoriser']);

        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => 'CE1-A', 'titulaire_id' => $personnel->id]);
        $competence = Competence::create(['school_id' => $this->school->id, 'label_fr' => 'Langue et communication']);
        $this->attribution = ClasseCompetence::create([
            'classe_id' => $classe->id, 'competence_id' => $competence->id,
            'notation' => 20, 'evalue_pratique' => false,
            'repartition_volets' => ['oral' => 10, 'ecrit' => 5, 'savoir_etre' => 5],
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
        return "/api/v1/classe-competences/{$this->attribution->id}/notes-primaire";
    }

    /**
     * Les trois volets retenus par l'attribution : il en faut autant pour que
     * la séquence soit « complète ». `$valeur` reste sous le plafond du plus
     * petit volet (5, pour écrit et savoir-être).
     */
    private function notes(float $valeur): array
    {
        return collect(['oral', 'ecrit', 'savoir_etre'])->map(fn (string $composante) => [
            'eleve_id' => $this->eleve->id, 'sequence_id' => $this->sequence->id,
            'composante' => $composante, 'valeur' => $valeur,
        ])->all();
    }

    public function test_la_premiere_saisie_n_est_jamais_bloquee(): void
    {
        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4)])
            ->assertOk();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'composante' => 'oral', 'valeur' => 4]);
    }

    public function test_une_sequence_complete_ne_peut_plus_etre_ressaisie_sans_derogation(): void
    {
        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4)])
            ->assertOk();

        $this->postJson($this->url(), ['notes' => $this->notes(4.5)])
            ->assertForbidden();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'composante' => 'oral', 'valeur' => 4]);
    }

    /**
     * Le réglage est porté par l'école, pas par le sous-système : le primaire
     * suit la même règle que le secondaire ({@see NoteAutorisationTest}), et
     * une école du groupe peut garder le verrou pendant qu'une autre s'en passe.
     */
    public function test_l_ecole_peut_renoncer_au_verrou_de_sequence_complete(): void
    {
        Setting::set($this->school->id, 'verrou_sequence_complete', 'non');

        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4)])
            ->assertOk();

        $this->postJson($this->url(), ['notes' => $this->notes(4.5)])
            ->assertOk();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'composante' => 'oral', 'valeur' => 4.5]);
    }

    public function test_la_direction_ne_modifie_jamais_les_notes_elle_meme(): void
    {
        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4)])
            ->assertOk();

        $this->actingAs($this->direction, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4.5)])
            ->assertForbidden();

        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'composante' => 'oral', 'valeur' => 4]);
    }

    public function test_la_derogation_accordee_rouvre_la_saisie_une_seule_fois(): void
    {
        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4)])
            ->assertOk();

        $this->actingAs($this->direction, 'sanctum')
            ->postJson("/api/v1/classe-competences/{$this->attribution->id}/notes-primaire/autoriser", [
                'sequence_id' => $this->sequence->id,
            ])->assertOk();

        $this->assertDatabaseHas('note_autorisations', [
            'classe_competence_id' => $this->attribution->id,
            'sequence_id' => $this->sequence->id,
            'personnel_id' => $this->titulaire->personnel->id,
            'consommee_le' => null,
        ]);

        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $this->notes(4.5)])
            ->assertOk();
        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'composante' => 'oral', 'valeur' => 4.5]);

        $this->postJson($this->url(), ['notes' => $this->notes(1)])
            ->assertForbidden();
        $this->assertDatabaseHas('notes', ['eleve_id' => $this->eleve->id, 'composante' => 'oral', 'valeur' => 4.5]);
    }
}
