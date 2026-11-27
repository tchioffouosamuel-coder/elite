<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\Competence;
use App\Models\Eleve;
use App\Models\Note;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Models\Tuteur;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Demande de la direction : « des parents croient que la note globale est
 * uniquement de l'écrit ». L'écran des résultats ne montrait en effet que le
 * total par compétence, alors que le bulletin papier détaille déjà chaque
 * volet — oral, écrit, savoir-être, pratique.
 *
 * Ces cas figent le détail renvoyé à la famille, et le fait qu'il reste
 * cohérent avec le total.
 */
class ParentNotesVoletsPrimaireTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Classe $classe;

    private Eleve $eleve;

    private User $userParent;

    private Sequence $sequence;

    private ClasseCompetence $langue;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'eleves.view', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'notes.view', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Primaire', 'code' => 'EP', 'type' => 'primaire', 'is_active' => true]);
        $annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);
        $this->sequence = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        $this->classe = Classe::create(['school_id' => $this->school->id, 'nom' => 'CE1-A']);
        $this->eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'ELEVE PRIMAIRE', 'sexe' => 'F', 'statut' => 'actif',
        ]);

        $competence = Competence::create([
            'school_id' => $this->school->id, 'label_fr' => 'Langue et communication', 'statut' => 'actif',
        ]);
        // Barème 20 réparti 6 / 8 / 6 : le savoir-être pèse autant que l'oral,
        // et l'écrit n'est qu'une part du total — c'est précisément ce que la
        // famille doit pouvoir constater.
        $this->langue = ClasseCompetence::create([
            'classe_id' => $this->classe->id, 'competence_id' => $competence->id,
            'notation' => 20, 'statut' => 'actif',
            'repartition_volets' => ['oral' => 6, 'ecrit' => 8, 'savoir_etre' => 6],
        ]);

        $tuteur = Tuteur::create(['school_id' => $this->school->id, 'nom_complet' => 'Parent Primaire']);
        $this->eleve->tuteurs()->attach($tuteur->id, ['is_principal' => true]);

        $this->userParent = User::create([
            'name' => 'Parent Primaire', 'email' => 'parent.primaire@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->userParent->assignRole('parent');
        $this->userParent->givePermissionTo(['eleves.view', 'notes.view']);
        $tuteur->update(['user_id' => $this->userParent->id]);
    }

    private function noter(string $composante, float $valeur): void
    {
        Note::create([
            'eleve_id' => $this->eleve->id,
            'classe_competence_id' => $this->langue->id,
            'sequence_id' => $this->sequence->id,
            'composante' => $composante,
            'valeur' => $valeur,
        ]);
    }

    private function competenceRenvoyee(): array
    {
        return $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk()
            ->json('data.competences.0');
    }

    public function test_le_parent_voit_le_detail_de_chaque_volet(): void
    {
        $this->noter('oral', 5);
        $this->noter('ecrit', 6);
        $this->noter('savoir_etre', 4);

        $competence = $this->competenceRenvoyee();

        $this->assertSame(['oral', 'ecrit', 'savoir_etre'], array_column($competence['volets'], 'code'));
        $this->assertSame([5.0, 6.0, 4.0], array_map(
            fn (array $volet) => (float) $volet['notes'][0]['valeur'],
            $competence['volets'],
        ));
    }

    /** Le détail doit se recomposer en le total déjà affiché, sinon il sème le doute au lieu de l'apaiser. */
    public function test_la_somme_des_volets_fait_le_total_de_la_sequence(): void
    {
        $this->noter('oral', 5);
        $this->noter('ecrit', 6);
        $this->noter('savoir_etre', 4);

        $competence = $this->competenceRenvoyee();

        $this->assertSame(15.0, (float) $competence['notes'][0]['total']);
        $this->assertSame(15.0, array_sum(array_map(
            fn (array $volet) => (float) $volet['notes'][0]['valeur'],
            $competence['volets'],
        )));
    }

    /** Le barème de chaque volet accompagne la note : « 6/8 » ne se lit pas sans le 8. */
    public function test_chaque_volet_porte_son_bareme(): void
    {
        $this->noter('ecrit', 6);

        $baremes = collect($this->competenceRenvoyee()['volets'])->pluck('bareme', 'code');

        $this->assertSame(6.0, (float) $baremes['oral']);
        $this->assertSame(8.0, (float) $baremes['ecrit']);
        $this->assertSame(6.0, (float) $baremes['savoir_etre']);
    }

    /**
     * Un volet auquel la classe n'alloue aucun point n'est pas annoncé : il
     * ne peut rien porter, et afficher « Pratique — / » laisserait croire à
     * une note manquante ({@see ClasseCompetence::voletsNotes()}).
     */
    public function test_un_volet_sans_points_nest_pas_annonce(): void
    {
        $this->noter('oral', 5);

        $codes = array_column($this->competenceRenvoyee()['volets'], 'code');

        $this->assertNotContains('pratique', $codes);
    }

    public function test_un_volet_non_note_est_renvoye_a_nul_sans_disparaitre(): void
    {
        $this->noter('oral', 5);

        $volets = collect($this->competenceRenvoyee()['volets'])->keyBy('code');

        $this->assertSame(5.0, (float) $volets['oral']['notes'][0]['valeur']);
        $this->assertNull($volets['ecrit']['notes'][0]['valeur']);
    }

    /** Une séquence retirée aux familles n'emporte pas que les totaux : le détail disparaît avec. */
    public function test_le_detail_suit_la_publication_de_la_sequence(): void
    {
        $this->noter('oral', 5);
        $this->sequence->update(['notes_publiees' => false]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertSame([], $reponse->json('data.sequences'));
        $this->assertSame([], $reponse->json('data.competences.0.volets.0.notes'));
    }
}
