<?php

namespace Tests\Feature;

use App\Models\AnneeScolaire;
use App\Models\Appreciation;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Services\BulletinService;
use App\Support\Pdf\BulletinGenerator;
use App\Support\Pdf\BulletinPrimaireGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Demande de la direction : le champ « Statut » du bulletin annonçait
 * « Passant(e) / Promoted » dès le premier trimestre, alors que rien n'est
 * encore décidé à ce stade. Il constate désormais le trimestre — « Réussi(e) »
 * ou « Échoué(e) » au seuil de passage de l'établissement — et ne porte la
 * décision de passage qu'au troisième.
 */
class StatutBulletinTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private AnneeScolaire $annee;

    private Classe $classe;

    private ClasseMatiere $classeMatiere;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = School::create(['name' => 'Les Élites', 'code' => 'SEC', 'type' => 'secondaire', 'is_active' => true]);
        $this->annee = AnneeScolaire::create(['school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true]);
        $fonction = FonctionReferentiel::create(['school_id' => $this->school->id, 'label_fr' => 'Enseignant']);
        $prof = Personnel::create(['school_id' => $this->school->id, 'fonction_id' => $fonction->id,
            'nom_complet' => 'MBALLA JEAN', 'statut' => 'actif']);
        $this->classe = Classe::create(['school_id' => $this->school->id, 'nom' => 'FORM 4', 'titulaire_id' => $prof->id]);
        $matiere = Matiere::create(['school_id' => $this->school->id, 'nom' => 'Mathematics', 'statut' => 'actif']);
        $this->classeMatiere = ClasseMatiere::create(['classe_id' => $this->classe->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $prof->id, 'statut' => 'actif', 'coefficient' => 2]);
    }

    public function test_le_premier_trimestre_constate_la_reussite_et_non_le_passage(): void
    {
        $html = $this->bulletin(ordre: 1, note: 14, redoublant: false);

        $this->assertStringContainsString('Réussi(e)', $html);
        $this->assertStringNotContainsString('Passant(e)', $html);
    }

    public function test_une_moyenne_sous_le_seuil_donne_echoue_au_deuxieme_trimestre(): void
    {
        $html = $this->bulletin(ordre: 2, note: 7, redoublant: false);

        $this->assertStringContainsString('Échoué(e)', $html);
    }

    /** Le statut du trimestre se lit sur les notes, pas sur le fait de redoubler l'année. */
    public function test_un_redoublant_qui_reussit_son_trimestre_est_reussi(): void
    {
        $html = $this->bulletin(ordre: 1, note: 15, redoublant: true);

        $this->assertStringContainsString('Réussi(e)', $html);
        $this->assertStringNotContainsString('Redoublant(e)', $html);
    }

    public function test_le_seuil_suit_le_reglage_de_l_etablissement(): void
    {
        Setting::set($this->school->id, 'passage_moyenne_min', 15);

        $this->assertStringContainsString('Échoué(e)', $this->bulletin(ordre: 1, note: 14, redoublant: false));
    }

    public function test_le_troisieme_trimestre_porte_la_decision_de_passage(): void
    {
        $this->assertStringContainsString('Passant(e)', $this->bulletin(ordre: 3, note: 14, redoublant: false));
    }

    public function test_le_troisieme_trimestre_d_un_redoublant_le_dit(): void
    {
        $html = $this->bulletin(ordre: 3, note: 7, redoublant: true);

        $this->assertStringContainsString('Redoublant(e)', $html);
        $this->assertStringNotContainsString('Échoué(e)', $html);
    }

    /**
     * La maternelle apprécie sans noter : avant le troisième trimestre, il n'y
     * a aucune moyenne à constater et le champ disparaît du bloc d'identité.
     */
    public function test_la_maternelle_n_affiche_pas_de_statut_avant_le_troisieme_trimestre(): void
    {
        $html = $this->bulletinMaternelle(ordre: 1);

        $this->assertStringNotContainsString('Statut', $html);
        $this->assertStringNotContainsString('Status', $html);
    }

    public function test_la_maternelle_retrouve_son_statut_au_troisieme_trimestre(): void
    {
        $html = $this->bulletinMaternelle(ordre: 3);

        $this->assertStringContainsString('Statut', $html);
        $this->assertStringContainsString('Passant(e)', $html);
    }

    /** HTML d'un bulletin de maternelle (mode « appréciation », sans note). */
    private function bulletinMaternelle(int $ordre): string
    {
        $trimestre = Trimestre::create(['annee_scolaire_id' => $this->annee->id, 'libelle' => "Trimestre {$ordre}",
            'ordre' => $ordre, 'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true]);
        $eleve = Eleve::create(['school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'ABEGA PAUL', 'matricule' => uniqid(), 'sexe' => 'M', 'statut' => 'actif']);

        $donnees = [
            'mode' => 'appreciation',
            'appreciations' => Appreciation::where('school_id', $this->school->id)->get(),
            'school' => $this->school,
            'classe' => $this->classe->fresh(['school']),
            'trimestre' => $trimestre,
            'annee' => $this->annee,
            'sequences' => collect(),
            'effectif' => ['total' => 1, 'garcons' => 1, 'filles' => 0],
            'eleves' => [['eleve' => $eleve, 'lignes' => [], 'jours_justifies' => 0, 'jours_non_justifies' => 0]],
        ];

        $generateur = new BulletinPrimaireGenerator;
        $generateur->build($donnees);

        return (new ReflectionMethod($generateur, 'html'))->invoke($generateur, $donnees);
    }

    /** HTML du bulletin d'un élève unique, celui que mPDF reçoit ensuite. */
    private function bulletin(int $ordre, float $note, bool $redoublant): string
    {
        $trimestre = Trimestre::create(['annee_scolaire_id' => $this->annee->id, 'libelle' => "Trimestre {$ordre}",
            'ordre' => $ordre, 'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true]);
        $sequence = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        $eleve = Eleve::create(['school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'NGONO MARIE', 'matricule' => uniqid(), 'sexe' => 'F', 'statut' => 'actif',
            'redoublant' => $redoublant]);
        $this->inscrireAnneeActive($eleve);
        Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $this->classeMatiere->id,
            'sequence_id' => $sequence->id, 'composante' => 'unique', 'valeur' => $note]);

        $donnees = app(BulletinService::class)->donneesClasse(
            $this->classe->fresh(['school']), $trimestre, [$eleve->id]
        );

        $generateur = new BulletinGenerator;
        $generateur->build($donnees);

        return (new ReflectionMethod($generateur, 'html'))->invoke($generateur, $donnees);
    }
}
