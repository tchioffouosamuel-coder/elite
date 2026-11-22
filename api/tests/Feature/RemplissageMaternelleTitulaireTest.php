<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\Competence;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\Preinscription;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\AppreciationService;
use App\Services\NotePrimaireService;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Parcours de remplissage de la grille de maternelle vu de la titulaire, et
 * non de la direction : AppreciationMaternelleTest saisit en super_admin, qui
 * court-circuite le verrou de sequence. C'est ici que l'on verifie que le
 * `remplissage()` de maternelle compte bien les visages coches
 * (`appreciation_id`, et non `valeur`) — sinon la sequence ne serait jamais
 * complete et le verrou ne tomberait pas.
 */
class RemplissageMaternelleTitulaireTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Sequence $sequence;

    private User $titulaire;

    private User $direction;

    private ClasseCompetence $attribution;

    /** @var list<int> */
    private array $eleveIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Nursery', 'code' => 'EN', 'type' => 'maternelle', 'is_active' => true]);
        $annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);
        $this->sequence = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Sequence 1', 'ordre' => 1]);

        $fonction = FonctionReferentiel::firstOrCreate(['school_id' => $this->school->id, 'label_fr' => 'Enseignant']);
        $this->titulaire = User::create([
            'name' => 'Maitresse', 'email' => 'maitresse@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $personnel = Personnel::create([
            'school_id' => $this->school->id, 'user_id' => $this->titulaire->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Maitresse', 'sexe' => 'F', 'statut' => 'actif',
        ]);
        $this->titulaire = $this->titulaire->fresh();
        $this->titulaire->givePermissionTo(['notes.view', 'notes.create']);

        $this->direction = User::create([
            'name' => 'Direction', 'email' => 'direction@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->direction->givePermissionTo(['notes.view', 'notes.create', 'notes.autoriser']);

        $classe = Classe::create(['school_id' => $this->school->id, 'nom' => 'Petite section A', 'titulaire_id' => $personnel->id]);
        $competence = Competence::create(['school_id' => $this->school->id, 'label_fr' => 'Communiquer en anglais']);
        // Comme l'ecran d'attribution de maternelle : aucun bareme.
        $this->attribution = ClasseCompetence::create([
            'classe_id' => $classe->id, 'competence_id' => $competence->id,
            'notation' => null, 'repartition_volets' => null, 'evalue_pratique' => false,
        ]);

        foreach (['ENFANT UN', 'ENFANT DEUX'] as $nom) {
            $eleve = Eleve::create([
                'school_id' => $this->school->id, 'classe_id' => $classe->id,
                'nom_complet' => $nom, 'sexe' => 'M', 'statut' => 'actif',
            ]);
            Preinscription::create([
                'school_id' => $this->school->id, 'annee_scolaire_id' => $annee->id, 'eleve_id' => $eleve->id,
                'type' => 'existant', 'statut' => 'validee', 'donnees_eleve' => [], 'donnees_tuteurs' => [],
            ]);
            $this->eleveIds[] = $eleve->id;
        }
    }

    private function url(): string
    {
        return "/api/v1/classe-competences/{$this->attribution->id}/notes-primaire";
    }

    public function test_parcours_complet_de_remplissage(): void
    {
        $service = app(NotePrimaireService::class);
        $niveaux = app(AppreciationService::class)->referentiel($this->school->id);
        $this->assertGreaterThan(0, $niveaux->count(), 'Le referentiel doit se peupler seul.');

        // 1. La titulaire ouvre la grille.
        $grille = $this->actingAs($this->titulaire, 'sanctum')
            ->getJson($this->url())->assertOk()->json('data');

        $this->assertSame('appreciation', $grille['mode']);
        $this->assertNotEmpty($grille['appreciations'], 'Le referentiel de visages doit accompagner la grille.');
        $volets = $grille['composantes'];
        $this->assertNotEmpty($volets);
        $this->assertCount(2, $grille['lignes']);

        // 2. Elle coche un visage pour chaque eleve et chaque volet.
        $premier = (int) $niveaux->first()->id;
        $notes = [];
        foreach ($this->eleveIds as $eleveId) {
            foreach ($volets as $volet) {
                $notes[] = [
                    'eleve_id' => $eleveId, 'sequence_id' => $this->sequence->id,
                    'composante' => $volet, 'appreciation_id' => $premier,
                ];
            }
        }

        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => $notes])
            ->assertOk()
            ->assertJsonPath('data.saved', count($notes));

        // 3. Les notes sont en base, sans valeur chiffree.
        $this->assertSame(count($notes), Note::where('classe_competence_id', $this->attribution->id)->count());
        $this->assertSame(0, Note::where('classe_competence_id', $this->attribution->id)->whereNotNull('valeur')->count());
        $this->assertSame(100, $service->tauxRemplissage($this->attribution->fresh(), $this->sequence));

        // 4. La grille rechargee rend bien les visages coches.
        $relu = $this->actingAs($this->titulaire, 'sanctum')->getJson($this->url())->assertOk()->json('data');
        $ligne = collect($relu['lignes'])->firstWhere('eleve_id', $this->eleveIds[0]);
        $this->assertSame($premier, (int) $ligne['appreciations'][$volets[0]][$this->sequence->id]);

        // 5. Sequence complete : la titulaire ne peut plus corriger seule.
        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => [$notes[0]]])
            ->assertForbidden();

        // 6. La direction accorde une derogation : la correction passe.
        $this->actingAs($this->direction, 'sanctum')
            ->postJson("{$this->url()}/autoriser", ['sequence_id' => $this->sequence->id])
            ->assertOk();

        $dernier = (int) $niveaux->last()->id;
        $correction = $notes[0];
        $correction['appreciation_id'] = $dernier;

        $this->actingAs($this->titulaire, 'sanctum')
            ->postJson($this->url(), ['notes' => [$correction]])
            ->assertOk();

        $this->assertSame($dernier, (int) Note::where('classe_competence_id', $this->attribution->id)
            ->where('eleve_id', $this->eleveIds[0])->where('composante', $volets[0])->value('appreciation_id'));
    }
}
