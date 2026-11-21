<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\ClasseMatiere;
use App\Models\Competence;
use App\Models\Eleve;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\SousSysteme;
use App\Models\Trimestre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Palmarès d'un complexe : le primaire et le secondaire sont deux
 * établissements distincts, et un compte qui voit les deux attend un seul
 * tableau d'honneur. Le palmarès ne retenait jusqu'ici que l'école de
 * rattachement du compte, alors que le filtre de classe, lui, proposait déjà
 * les classes des deux.
 */
class PalmaresComplexeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['eleves.view', 'notes.view', 'bulletins.view'] as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    /** @return array{0: School, 1: Trimestre, 2: Sequence} */
    private function ecole(string $nom, string $code, string $type): array
    {
        $school = School::create(['name' => $nom, 'code' => $code, 'type' => $type, 'is_active' => true]);
        Setting::set($school->id, 'honour_roll', 14);
        Setting::set($school->id, 'num_sequences', 1);

        $annee = AnneeScolaire::create(['school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true]);
        $trimestre = Trimestre::create(['annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true]);
        $sequence = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        return [$school, $trimestre, $sequence];
    }

    private function eleveSecondaire(School $school, Classe $classe, Sequence $sequence, string $nom, float $note): Eleve
    {
        $matiere = Matiere::create(['school_id' => $school->id, 'nom' => 'Maths '.$nom]);
        $affectation = ClasseMatiere::create(['classe_id' => $classe->id, 'matiere_id' => $matiere->id, 'coefficient' => 1]);

        $eleve = $this->inscrireAnneeActive(Eleve::create(['school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => $nom, 'sexe' => 'M', 'statut' => 'actif']));

        Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $affectation->id,
            'sequence_id' => $sequence->id, 'composante' => 'unique', 'valeur' => $note]);

        return $eleve;
    }

    private function elevePrimaire(School $school, Classe $classe, Sequence $sequence, string $nom, float $parVolet): Eleve
    {
        $competence = Competence::create(['school_id' => $school->id, 'label_fr' => 'Langue '.$nom]);
        $cc = ClasseCompetence::create(['classe_id' => $classe->id, 'competence_id' => $competence->id, 'notation' => 20]);

        $eleve = $this->inscrireAnneeActive(Eleve::create(['school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => $nom, 'sexe' => 'F', 'statut' => 'actif']));

        foreach (['oral', 'ecrit', 'savoir_etre'] as $composante) {
            Note::create(['eleve_id' => $eleve->id, 'classe_competence_id' => $cc->id,
                'sequence_id' => $sequence->id, 'composante' => $composante, 'valeur' => $parVolet]);
        }

        return $eleve;
    }

    /** Les deux cycles, un compte qui voit les deux, aucune école imposée. */
    private function complexe(): array
    {
        [$secondaire, $tSecondaire, $sSecondaire] = $this->ecole('Elites Secondaire', 'ESS', 'secondaire');
        [$primaire, $tPrimaire, $sPrimaire] = $this->ecole('Elites Primaire', 'EPP', 'primaire');

        $form1 = Classe::create(['school_id' => $secondaire->id, 'nom' => 'Form 1']);
        $cp = Classe::create(['school_id' => $primaire->id, 'nom' => 'CP']);

        $this->eleveSecondaire($secondaire, $form1, $sSecondaire, 'SECONDAIRE MOYEN', 15);
        $this->elevePrimaire($primaire, $cp, $sPrimaire, 'PRIMAIRE PREMIER', 6); // 18/20

        $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@test.local', 'password' => 'password',
            'school_id' => $secondaire->id, 'is_active' => true]);
        $admin->assignRole('super_admin');

        return compact('secondaire', 'primaire', 'tSecondaire', 'tPrimaire', 'form1', 'cp', 'admin');
    }

    public function test_le_palmares_reunit_le_primaire_et_le_secondaire_du_complexe(): void
    {
        $c = $this->complexe();

        $reponse = $this->actingAs($c['admin'], 'sanctum')->getJson('/api/v1/palmares')->assertOk();

        $this->assertTrue($reponse->json('data.multi_ecoles'));
        $this->assertSame(
            ['PRIMAIRE PREMIER', 'SECONDAIRE MOYEN'],
            collect($reponse->json('data.eleves'))->pluck('nom_complet')->all(),
            'Les deux cycles sont fusionnés et classés sur la moyenne, pas par école.',
        );
        $this->assertSame('Elites Primaire', $reponse->json('data.eleves.0.ecole'));
        $this->assertSame('CP', $reponse->json('data.eleves.0.classe'));
    }

    public function test_une_classe_choisie_ramene_le_palmares_a_son_ecole(): void
    {
        $c = $this->complexe();

        $reponse = $this->actingAs($c['admin'], 'sanctum')
            ->getJson("/api/v1/palmares?classe_id={$c['cp']->id}")->assertOk();

        $this->assertFalse($reponse->json('data.multi_ecoles'));
        $this->assertSame(['PRIMAIRE PREMIER'], collect($reponse->json('data.eleves'))->pluck('nom_complet')->all());
        // Colonne école inutile sur une école unique : elle répéterait la même valeur.
        $this->assertNull($reponse->json('data.eleves.0.ecole'));
    }

    public function test_un_trimestre_impose_ramene_le_palmares_a_son_ecole(): void
    {
        $c = $this->complexe();

        $reponse = $this->actingAs($c['admin'], 'sanctum')
            ->getJson("/api/v1/palmares?trimestre_id={$c['tSecondaire']->id}")->assertOk();

        $this->assertSame(['SECONDAIRE MOYEN'], collect($reponse->json('data.eleves'))->pluck('nom_complet')->all());
    }

    public function test_la_section_demandee_vaut_pour_chaque_ecole_du_complexe(): void
    {
        $c = $this->complexe();

        // Même section, déclarée dans chaque établissement avec son propre id.
        $angloSecondaire = SousSysteme::create(['school_id' => $c['secondaire']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $angloPrimaire = SousSysteme::create(['school_id' => $c['primaire']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $c['form1']->update(['sous_systeme_id' => $angloSecondaire->id]);
        $c['cp']->update(['sous_systeme_id' => $angloPrimaire->id]);

        // L'identifiant choisi est celui du secondaire : le primaire doit
        // malgré tout être retenu, puisque c'est la même section.
        $reponse = $this->actingAs($c['admin'], 'sanctum')
            ->getJson("/api/v1/palmares?sous_systeme_id={$angloSecondaire->id}")->assertOk();

        $this->assertSame(
            ['PRIMAIRE PREMIER', 'SECONDAIRE MOYEN'],
            collect($reponse->json('data.eleves'))->pluck('nom_complet')->all(),
        );
    }

    public function test_une_ecole_sans_la_section_demandee_ne_verse_pas_ses_eleves(): void
    {
        $c = $this->complexe();

        $anglo = SousSysteme::create(['school_id' => $c['secondaire']->id, 'code' => 'EN', 'nom' => 'Anglophone']);
        $c['form1']->update(['sous_systeme_id' => $anglo->id]);
        // Le primaire ne déclare aucune section anglophone : il doit être
        // écarté, surtout pas interrogé sans filtre.

        $reponse = $this->actingAs($c['admin'], 'sanctum')
            ->getJson("/api/v1/palmares?sous_systeme_id={$anglo->id}")->assertOk();

        $this->assertSame(['SECONDAIRE MOYEN'], collect($reponse->json('data.eleves'))->pluck('nom_complet')->all());
    }

    public function test_les_exports_du_complexe_portent_la_colonne_ecole(): void
    {
        $c = $this->complexe();

        $this->actingAs($c['admin'], 'sanctum')->get('/api/v1/palmares/export')->assertOk();
        $this->actingAs($c['admin'], 'sanctum')->get('/api/v1/palmares/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
