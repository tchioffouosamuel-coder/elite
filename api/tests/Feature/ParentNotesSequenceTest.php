<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\DossierScolarite;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\Preinscription;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Models\Tuteur;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Point 23 de la punch-list : notes de séquence de l'enfant, avec tendance
 * ("progression"/"stagnation"/"baisse") par matière et globale, et — sur les
 * seules séquences intermédiaires (la 1re du trimestre) — la moyenne de
 * l'enfant et son rang de classe. Jamais de moyenne ni de rang par matière,
 * ni de moyenne/rang TRIMESTRIELS : ceux-là restent au bulletin officiel.
 */
class ParentNotesSequenceTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private AnneeScolaire $annee;

    private Classe $classe;

    private Eleve $eleve;

    private User $userParent;

    private Sequence $sequence1;

    private Sequence $sequence2;

    private ClasseMatiere $maths;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'eleves.view', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'notes.view', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $this->annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $this->annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true,
        ]);
        $this->sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        $this->sequence2 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);

        $this->classe = Classe::create(['school_id' => $this->school->id, 'nom' => '6e Notes']);
        $this->eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'ELEVE NOTES', 'sexe' => 'M', 'statut' => 'actif',
        ]);

        $matiere = Matiere::create(['school_id' => $this->school->id, 'nom' => 'Maths', 'statut' => 'actif']);
        $this->maths = ClasseMatiere::create([
            'classe_id' => $this->classe->id, 'matiere_id' => $matiere->id, 'coefficient' => 4, 'statut' => 'actif',
        ]);

        $tuteur = Tuteur::create(['school_id' => $this->school->id, 'nom_complet' => 'Parent Notes']);
        $this->eleve->tuteurs()->attach($tuteur->id, ['is_principal' => true]);

        $this->userParent = User::create([
            'name' => 'Parent Notes', 'email' => 'parent.notes@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->userParent->assignRole('parent');
        $this->userParent->givePermissionTo(['eleves.view', 'notes.view']);
        $tuteur->update(['user_id' => $this->userParent->id]);
    }

    public function test_le_parent_voit_une_tendance_en_progression_sans_rang(): void
    {
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 10]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence2->id, 'valeur' => 16]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $matiere = $reponse->json('data.matieres.0');
        $this->assertSame('progression', $matiere['tendance']);
        $this->assertSame('progression', $reponse->json('data.tendance_generale'));
        $this->assertArrayNotHasKey('rang', $matiere);
        $this->assertArrayNotHasKey('rang_general', $reponse->json('data'));
    }

    public function test_une_baisse_de_note_est_signalee(): void
    {
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 15]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence2->id, 'valeur' => 8]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertSame('baisse', $reponse->json('data.matieres.0.tendance'));
    }

    public function test_sans_note_precedente_la_tendance_est_nulle(): void
    {
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 12]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertNull($reponse->json('data.matieres.0.tendance'));
    }

    public function test_un_parent_ne_peut_pas_consulter_les_notes_dun_enfant_qui_nest_pas_le_sien(): void
    {
        $autreEleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'AUTRE ELEVE', 'sexe' => 'F', 'statut' => 'actif',
        ]);

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$autreEleve->id}/notes")
            ->assertNotFound();
    }

    public function test_sans_seuil_configure_les_notes_restent_visibles_meme_impayees(): void
    {
        DossierScolarite::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $this->annee->id,
            'eleve_id' => $this->eleve->id, 'montant_scolarite' => 300000,
        ]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 12]);

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk()
            ->assertJsonMissing(['bloque' => true])
            ->assertJsonPath('data.matieres.0.tendance', null);
    }

    public function test_un_arriere_au_dela_du_seuil_masque_les_notes(): void
    {
        Setting::set($this->school->id, 'seuil_blocage_notes', 100000);
        DossierScolarite::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $this->annee->id,
            'eleve_id' => $this->eleve->id, 'montant_scolarite' => 300000,
        ]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 12]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertTrue($reponse->json('data.bloque'));
        $this->assertEquals(300000, $reponse->json('data.reste_a_payer'));
        $this->assertArrayNotHasKey('matieres', $reponse->json('data'));
    }

    public function test_un_arriere_sous_le_seuil_laisse_les_notes_visibles(): void
    {
        Setting::set($this->school->id, 'seuil_blocage_notes', 100000);
        DossierScolarite::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $this->annee->id,
            'eleve_id' => $this->eleve->id, 'montant_scolarite' => 50000,
        ]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 12]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertNotTrue($reponse->json('data.bloque'));
        $this->assertNotEmpty($reponse->json('data.matieres'));
    }

    public function test_la_premiere_sequence_porte_la_moyenne_et_le_rang_mais_pas_la_seconde(): void
    {
        $this->preinscrire($this->eleve);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 14]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence2->id, 'valeur' => 18]);

        // Un camarade mieux noté sur la séquence 1 : l'enfant y est 2e.
        $camarade = $this->preinscrire(Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'CAMARADE NOTES', 'sexe' => 'F', 'statut' => 'actif',
        ]));
        Note::create(['eleve_id' => $camarade->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 17]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $premiere = $reponse->json('data.sequences.0');
        $this->assertTrue($premiere['intermediaire']);
        $this->assertEquals(14, $premiere['moyenne']);
        $this->assertSame(2, $premiere['rang']);
        $this->assertSame(2, $premiere['effectif_classe']);

        // La 2e séquence clôt le trimestre : son classement reste celui du
        // bulletin officiel, pas de la vue parent.
        $seconde = $reponse->json('data.sequences.1');
        $this->assertFalse($seconde['intermediaire']);
        $this->assertNull($seconde['moyenne']);
        $this->assertNull($seconde['rang']);

        // Et toujours rien par matière, ni sur le trimestre.
        $this->assertArrayNotHasKey('rang', $reponse->json('data.matieres.0'));
        $this->assertArrayNotHasKey('moyenne_generale', $reponse->json('data'));
    }

    public function test_le_rang_ne_compte_que_les_eleves_notes_sur_la_sequence(): void
    {
        $this->preinscrire($this->eleve);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 11]);

        // Deux camarades inscrits mais pas encore notés : la saisie est
        // ouverte, ils ne doivent pas gonfler le « /N » du rang.
        foreach (['PAS NOTE 1', 'PAS NOTE 2'] as $nom) {
            $this->preinscrire(Eleve::create([
                'school_id' => $this->school->id, 'classe_id' => $this->classe->id,
                'nom_complet' => $nom, 'sexe' => 'M', 'statut' => 'actif',
            ]));
        }

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk()
            ->assertJsonPath('data.sequences.0.rang', 1)
            ->assertJsonPath('data.sequences.0.effectif_classe', 1);
    }

    public function test_sans_note_la_sequence_intermediaire_ne_porte_ni_moyenne_ni_rang(): void
    {
        $this->preinscrire($this->eleve);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence2->id, 'valeur' => 13]);

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk()
            ->assertJsonPath('data.sequences.0.intermediaire', false)
            ->assertJsonPath('data.sequences.0.moyenne', null)
            ->assertJsonPath('data.sequences.0.rang', null);
    }

    /**
     * Un élève noté mais pas inscrit sur l'année active sort du classement
     * (`Eleve::inscritAnneeActive()`, comme pour le bulletin) : sa moyenne
     * reste affichée, sans rang inventé.
     */
    public function test_un_eleve_hors_annee_active_garde_sa_moyenne_sans_rang(): void
    {
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 12]);

        $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk()
            ->assertJsonPath('data.sequences.0.intermediaire', true)
            ->assertJsonPath('data.sequences.0.moyenne', 12)
            ->assertJsonPath('data.sequences.0.rang', null)
            ->assertJsonPath('data.sequences.0.effectif_classe', null);
    }

    /*
     * Publication par séquence (demande de la direction) : deux boutons
     * distincts, l'un pour les notes, l'autre pour le classement.
     */

    public function test_par_defaut_une_sequence_est_publiee(): void
    {
        $this->assertTrue($this->sequence1->fresh()->notes_publiees);
        $this->assertTrue($this->sequence1->fresh()->classement_publie);
    }

    public function test_une_sequence_non_publiee_disparait_de_la_grille_du_parent(): void
    {
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 10]);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence2->id, 'valeur' => 16]);
        $this->sequence2->update(['notes_publiees' => false]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertSame([$this->sequence1->id], array_column($reponse->json('data.sequences'), 'id'));
        $this->assertCount(1, $reponse->json('data.matieres.0.notes'));
        // Plus de séquence 2 : plus de comparaison possible, donc plus de tendance.
        $this->assertNull($reponse->json('data.matieres.0.tendance'));
    }

    /** Retenir le classement sans retenir les notes : le cas d'usage courant. */
    public function test_le_classement_se_retire_sans_toucher_aux_notes(): void
    {
        $this->preinscrire($this->eleve);
        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $this->maths->id, 'sequence_id' => $this->sequence1->id, 'valeur' => 12]);
        $this->sequence1->update(['classement_publie' => false]);

        $reponse = $this->actingAs($this->userParent, 'sanctum')
            ->getJson("/api/v1/parent/enfants/{$this->eleve->id}/notes")
            ->assertOk();

        $this->assertSame(12.0, (float) $reponse->json('data.matieres.0.notes.0.valeur'));
        $this->assertFalse($reponse->json('data.sequences.0.intermediaire'));
        $this->assertNull($reponse->json('data.sequences.0.moyenne'));
        $this->assertNull($reponse->json('data.sequences.0.rang'));
    }

    public function test_publier_une_sequence_est_refuse_a_un_enseignant(): void
    {
        $enseignant = $this->enseignant();

        $this->actingAs($enseignant, 'sanctum')
            ->patchJson("/api/v1/sequences/{$this->sequence1->id}/publication", ['notes_publiees' => false])
            ->assertStatus(403);

        $this->assertTrue($this->sequence1->fresh()->notes_publiees);
    }

    public function test_la_direction_bascule_chaque_drapeau_separement(): void
    {
        $direction = $this->direction();

        $this->actingAs($direction, 'sanctum')
            ->patchJson("/api/v1/sequences/{$this->sequence1->id}/publication", ['classement_publie' => false])
            ->assertOk()
            ->assertJsonPath('data.notes_publiees', true)
            ->assertJsonPath('data.classement_publie', false);

        $this->assertTrue($this->sequence1->fresh()->notes_publiees);
        $this->assertFalse($this->sequence1->fresh()->classement_publie);
    }

    public function test_une_requete_de_publication_vide_est_refusee(): void
    {
        $this->actingAs($this->direction(), 'sanctum')
            ->patchJson("/api/v1/sequences/{$this->sequence1->id}/publication", [])
            ->assertStatus(422);
    }

    /** La publication ne touche pas la saisie : fermer l'une n'ouvre ni ne ferme l'autre. */
    public function test_publication_et_saisie_restent_independantes(): void
    {
        $this->sequence1->update(['saisie_ouverte' => false]);

        $this->actingAs($this->direction(), 'sanctum')
            ->patchJson("/api/v1/sequences/{$this->sequence1->id}/publication", ['notes_publiees' => true])
            ->assertOk();

        $this->assertFalse($this->sequence1->fresh()->saisie_ouverte);
        $this->assertTrue($this->sequence1->fresh()->notes_publiees);
    }

    private function direction(): User
    {
        $user = User::create([
            'name' => 'Direction', 'email' => 'direction'.uniqid().'@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        Permission::firstOrCreate(['name' => 'trimestres.update', 'guard_name' => 'web']);
        $user->givePermissionTo('trimestres.update');

        return $user;
    }

    private function enseignant(): User
    {
        $fonction = FonctionReferentiel::create(['school_id' => $this->school->id, 'label_fr' => 'Enseignant']);
        $user = User::create([
            'name' => 'Prof', 'email' => 'prof'.uniqid().'@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        Permission::firstOrCreate(['name' => 'trimestres.update', 'guard_name' => 'web']);
        $user->givePermissionTo('trimestres.update');
        Personnel::create([
            'school_id' => $this->school->id, 'user_id' => $user->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'Prof de test', 'sexe' => 'M', 'statut' => 'actif',
        ]);

        return $user->fresh();
    }

    private function preinscrire(Eleve $eleve): Eleve
    {
        Preinscription::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $this->annee->id,
            'eleve_id' => $eleve->id, 'type' => 'existant', 'statut' => 'validee',
            'donnees_eleve' => [], 'donnees_tuteurs' => [],
        ]);

        return $eleve;
    }
}
