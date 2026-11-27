<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\Matiere;
use App\Models\Niveau;
use App\Models\Personnel;
use App\Models\Preinscription;
use App\Models\Presence;
use App\Models\School;
use App\Models\Seance;
use App\Models\Trimestre;
use App\Models\VisiteInfirmerie;
use App\Services\EmploiDuTempsService;
use App\Services\InfirmerieService;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Demande de la direction : l'assiduité doit « prendre l'information de
 * l'infirmerie ». Un élève reçu à l'infirmerie et porté absent en classe
 * n'est pas un absent inconnu — l'école a elle-même la trace de sa maladie,
 * et c'est ce décompte qui part sur le bulletin.
 *
 * Deux sens, parce que la visite peut se saisir avant comme après l'appel :
 *
 * - **prospectif** — l'appel consulte l'infirmerie
 *   ({@see EmploiDuTempsService::enregistrerAppel()}) ;
 * - **rétroactif** — la saisie de la visite requalifie les absences déjà
 *   pointées du jour ({@see InfirmerieService::justifierAbsencesDuJour()}).
 *
 * Dans les deux cas, un motif déjà saisi par un adulte n'est jamais écrasé.
 */
class InfirmerieAssiduiteTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private ClasseMatiere $classeMatiere;

    private Eleve $eleve;

    private Personnel $enseignant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Tech', 'code' => 'EBT', 'type' => 'secondaire', 'is_active' => true]);
        $niveau = Niveau::create(['code' => 'college', 'name_fr' => 'Collège', 'name_en' => 'College', 'ordre' => 1]);
        $annee = AnneeScolaire::create([
            'school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-31', 'is_active' => true,
        ]);
        $classe = Classe::create([
            'school_id' => $this->school->id, 'niveau_id' => $niveau->id,
            'annee_scolaire_id' => $annee->id, 'nom' => '6ème A',
        ]);
        $matiere = Matiere::create(['school_id' => $this->school->id, 'nom' => 'Mathématiques']);
        $this->enseignant = Personnel::create([
            'school_id' => $this->school->id, 'nom_complet' => 'SONG ERIC', 'sexe' => 'M', 'statut' => 'actif',
        ]);
        $this->classeMatiere = ClasseMatiere::create([
            'classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $this->enseignant->id, 'statut' => 'actif',
        ]);
        $this->eleve = Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $classe->id,
            'matricule' => '26SEC1', 'nom_complet' => 'NANA PAUL', 'sexe' => 'M', 'statut' => 'actif',
        ]);

        // Seuls les inscrits de l'année active figurent sur la feuille d'appel
        // (cf. `Seance::elevesAttendus()`).
        Preinscription::create([
            'school_id' => $this->school->id, 'annee_scolaire_id' => $annee->id,
            'eleve_id' => $this->eleve->id, 'type' => 'existant', 'statut' => 'validee',
            'donnees_eleve' => [], 'donnees_tuteurs' => [],
        ]);
    }

    private function seance(string $date): Seance
    {
        return Seance::create([
            'school_id' => $this->school->id,
            'classe_id' => $this->classeMatiere->classe_id,
            'classe_matiere_id' => $this->classeMatiere->id,
            'date_seance' => $date,
            'heure_debut' => '08:00',
            'heure_fin' => '09:00',
            'statut' => 'prevue',
        ]);
    }

    private function visite(string $date, string $raison = 'Paludisme'): VisiteInfirmerie
    {
        return app(InfirmerieService::class)->creer([
            'eleve_id' => $this->eleve->id,
            'classe_id' => $this->classeMatiere->classe_id,
            'date_visite' => $date,
            'raison' => $raison,
            'soins_prodiges' => 'Repos et paracétamol',
            'enregistre_par' => $this->enseignant->id,
        ], [], []);
    }

    /** @param array<string, mixed> $ligne */
    private function appel(Seance $seance, array $ligne): Presence
    {
        app(EmploiDuTempsService::class)->enregistrerAppel(
            $seance,
            [['eleve_id' => $this->eleve->id, ...$ligne]],
        );

        return Presence::where('seance_id', $seance->id)->where('eleve_id', $this->eleve->id)->firstOrFail();
    }

    // ── Sens prospectif : la visite précède l'appel

    public function test_l_appel_requalifie_en_maladie_un_absent_recu_a_l_infirmerie(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $this->visite($jour);

        $presence = $this->appel($this->seance($jour), ['statut' => 'absent']);

        $this->assertSame('maladie', $presence->motif);
        $this->assertTrue($presence->justifie);
        $this->assertStringContainsString("Passage à l'infirmerie", $presence->remarque);
        $this->assertStringContainsString('Paludisme', $presence->remarque);
    }

    public function test_sans_visite_l_absence_reste_inexpliquee(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();

        $presence = $this->appel($this->seance($jour), ['statut' => 'absent']);

        $this->assertNull($presence->motif);
        $this->assertFalse($presence->justifie);
    }

    /** Une visite d'un autre jour ne justifie pas l'absence du jour pointé. */
    public function test_une_visite_d_un_autre_jour_ne_justifie_rien(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $this->visite(Carbon::now()->subDays(5)->toDateString());

        $presence = $this->appel($this->seance($jour), ['statut' => 'absent']);

        $this->assertNull($presence->motif);
        $this->assertFalse($presence->justifie);
    }

    /** Le motif saisi par l'enseignant tranche : l'infirmerie ne l'écrase pas. */
    public function test_le_motif_de_l_enseignant_prime_sur_l_infirmerie(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $this->visite($jour);

        $presence = $this->appel($this->seance($jour), ['statut' => 'absent', 'motif' => 'permission']);

        $this->assertSame('permission', $presence->motif);
    }

    /** Un élève présent ne porte jamais de motif, visite ou pas. */
    public function test_un_eleve_present_ne_recoit_aucun_motif(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $this->visite($jour);

        $presence = $this->appel($this->seance($jour), ['statut' => 'present']);

        $this->assertNull($presence->motif);
    }

    // ── Sens rétroactif : la visite suit l'appel

    public function test_saisir_la_visite_requalifie_les_absences_deja_pointees(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $presence = $this->appel($this->seance($jour), ['statut' => 'absent']);
        $this->assertFalse($presence->justifie);

        $this->visite($jour, 'Maux de tête');

        $presence->refresh();
        $this->assertSame('maladie', $presence->motif);
        $this->assertTrue($presence->justifie);
        $this->assertStringContainsString('Maux de tête', $presence->remarque);
    }

    public function test_la_requalification_retroactive_epargne_un_motif_deja_saisi(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $presence = $this->appel($this->seance($jour), ['statut' => 'absent', 'motif' => 'scolarite']);

        $this->visite($jour);

        $this->assertSame('scolarite', $presence->fresh()->motif);
    }

    /** « inconnu » n'est pas une décision : c'est l'absence d'explication, donc requalifiable. */
    public function test_un_absent_inconnu_est_requalifiable(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $presence = $this->appel($this->seance($jour), ['statut' => 'absent', 'motif' => 'inconnu']);
        $this->assertFalse($presence->justifie);

        $this->visite($jour);

        $presence->refresh();
        $this->assertSame('maladie', $presence->motif);
        $this->assertTrue($presence->justifie);
    }

    /** Déplacer la visite d'un jour à l'autre requalifie la nouvelle journée. */
    public function test_modifier_la_date_de_la_visite_requalifie_la_nouvelle_journee(): void
    {
        $hier = Carbon::now()->subDay()->toDateString();
        $avantHier = Carbon::now()->subDays(2)->toDateString();

        $presenceHier = $this->appel($this->seance($hier), ['statut' => 'absent']);
        $visite = $this->visite($avantHier);
        $this->assertFalse($presenceHier->fresh()->justifie);

        app(InfirmerieService::class)->modifier($visite, ['date_visite' => $hier], [], []);

        $this->assertTrue($presenceHier->fresh()->justifie);
    }

    /** Le décompte d'assiduité du bulletin suit : l'absence bascule du non justifié au justifié. */
    public function test_l_absence_bascule_du_non_justifie_au_justifie(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $this->appel($this->seance($jour), ['statut' => 'absent']);

        $this->assertSame(1, Presence::where('eleve_id', $this->eleve->id)->where('justifie', false)->count());

        $this->visite($jour);

        $this->assertSame(0, Presence::where('eleve_id', $this->eleve->id)->where('justifie', false)->count());
        $this->assertSame(1, Presence::where('eleve_id', $this->eleve->id)->where('justifie', true)->count());
    }

    // ── Relevé exporté : ce que la direction emporte hors ligne

    public function test_le_releve_exporte_porte_l_unite_et_l_origine(): void
    {
        $jour = Carbon::now()->subDay()->toDateString();
        $this->appel($this->seance($jour), ['statut' => 'absent']);

        $trimestre = Trimestre::create([
            'annee_scolaire_id' => AnneeScolaire::where('school_id', $this->school->id)->value('id'),
            'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => Carbon::now()->subMonth()->toDateString(),
            'date_fin' => Carbon::now()->addMonth()->toDateString(),
            'is_active' => true,
        ]);

        $lignes = app(\App\Services\DisciplineService::class)->grille(
            $this->classeMatiere->classe,
            $trimestre,
        );
        $export = new \App\Exports\AbsenceReleveExport($lignes, '6ème A', 'heures');

        $this->assertSame(
            ['Matricule', 'Nom complet', 'Heures justifiés', 'Heures non justifiés', 'Total', 'Origine'],
            $export->headings(),
        );

        $ligne = $export->collection()->first();
        $this->assertSame('26SEC1', $ligne[0]);
        $this->assertSame('NANA PAUL', $ligne[1]);
        $this->assertSame('Calculé depuis les appels', $ligne[5]);
    }

    /** Le primaire compte des journées : l'en-tête doit le dire, pas présumer des heures. */
    public function test_le_releve_du_primaire_compte_en_journees(): void
    {
        $export = new \App\Exports\AbsenceReleveExport(collect(), 'CE1-A', 'jours');

        $this->assertContains('Jours justifiés', $export->headings());
        $this->assertContains('Jours non justifiés', $export->headings());
    }

    /** Excel refuse certains caractères et plus de 31 caractères dans un nom d'onglet. */
    public function test_le_nom_d_onglet_est_assaini(): void
    {
        $export = new \App\Exports\AbsenceReleveExport(collect(), '6e A / B [bis]', 'heures');

        $this->assertSame('6e A - B -bis-', $export->title());
        $this->assertLessThanOrEqual(
            31,
            mb_strlen((new \App\Exports\AbsenceReleveExport(collect(), str_repeat('X', 60), 'heures'))->title()),
        );
    }
}
