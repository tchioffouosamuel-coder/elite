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
use App\Models\Trimestre;
use App\Services\MoyennePrimaireService;
use App\Services\MoyenneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Un élève qui n'a de notes que sur une seule séquence du trimestre (ex.
 * arrivé en cours d'année, ou l'autre séquence pas encore saisie) ne doit
 * pas voir sa moyenne divisée par le nombre total de séquences : ça
 * imposait un 0 sur une séquence où il n'a simplement pas encore été
 * évalué, écrasant sa moyenne de moitié — signalé par le client sur les
 * bulletins secondaire et primaire/maternelle.
 */
class MoyenneSequencePartielleTest extends TestCase
{
    use RefreshDatabase;

    public function test_secondaire_ne_divise_pas_par_deux_avec_une_seule_sequence_notee(): void
    {
        $school = School::create(['name' => 'Elites Secondaire', 'code' => 'ES', 'type' => 'secondaire', 'is_active' => true]);
        Setting::set($school->id, 'empty_cancel', 'zero');
        Setting::set($school->id, 'num_sequences', 2);

        $annee = AnneeScolaire::create([
            'school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true,
        ]);

        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true,
        ]);

        $sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);

        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'ACCOUNTING 1']);
        $matiere = Matiere::create(['school_id' => $school->id, 'nom' => 'Comptabilité']);
        $affectation = ClasseMatiere::create(['classe_id' => $classe->id, 'matiere_id' => $matiere->id, 'coefficient' => 1]);

        $eleve = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'ARRIVEE EN COURS D ANNEE', 'sexe' => 'F', 'statut' => 'actif',
        ]));

        Note::create([
            'eleve_id' => $eleve->id,
            'classe_matiere_id' => $affectation->id,
            'sequence_id' => $sequence1->id,
            'composante' => 'unique',
            'valeur' => 14,
        ]);

        $moyenne = app(MoyenneService::class)->moyenneMatiereEleve($eleve, $affectation, $trimestre);

        $this->assertSame(14.0, $moyenne, 'une seule séquence notée => la moyenne est cette note, pas la note/2');
    }

    public function test_secondaire_applique_toujours_zero_si_l_eleve_a_ete_evalue_sur_les_deux_sequences(): void
    {
        $school = School::create(['name' => 'Elites Secondaire 2', 'code' => 'ES2', 'type' => 'secondaire', 'is_active' => true]);
        Setting::set($school->id, 'empty_cancel', 'zero');
        Setting::set($school->id, 'num_sequences', 2);

        $annee = AnneeScolaire::create([
            'school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true,
        ]);

        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true,
        ]);

        $sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        $sequence2 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);

        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'ACCOUNTING 1']);
        $matiereNotee = Matiere::create(['school_id' => $school->id, 'nom' => 'Comptabilité']);
        $matiereBlanche = Matiere::create(['school_id' => $school->id, 'nom' => 'Anglais']);
        $affectationNotee = ClasseMatiere::create(['classe_id' => $classe->id, 'matiere_id' => $matiereNotee->id, 'coefficient' => 1]);
        $affectationBlanche = ClasseMatiere::create(['classe_id' => $classe->id, 'matiere_id' => $matiereBlanche->id, 'coefficient' => 1]);

        $eleve = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'PRESENT TOUTE L ANNEE', 'sexe' => 'M', 'statut' => 'actif',
        ]));

        // Présent aux deux séquences (une note dans une autre matière à chaque fois),
        // mais n'a composé qu'une fois en anglais : la séquence manquante doit
        // bien compter pour 0 ici, contrairement au cas "arrivée en cours d'année".
        Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $affectationNotee->id, 'sequence_id' => $sequence1->id, 'composante' => 'unique', 'valeur' => 10]);
        Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $affectationNotee->id, 'sequence_id' => $sequence2->id, 'composante' => 'unique', 'valeur' => 10]);
        Note::create(['eleve_id' => $eleve->id, 'classe_matiere_id' => $affectationBlanche->id, 'sequence_id' => $sequence1->id, 'composante' => 'unique', 'valeur' => 16]);

        $moyenne = app(MoyenneService::class)->moyenneMatiereEleve($eleve, $affectationBlanche, $trimestre);

        $this->assertSame(8.0, $moyenne, 'évalué les deux séquences => séquence 2 blanche comptée 0, (16+0)/2');
    }

    public function test_primaire_ne_divise_pas_par_le_nombre_fixe_de_sequences(): void
    {
        $school = School::create(['name' => 'Elites Primaire', 'code' => 'EP', 'type' => 'primaire', 'is_active' => true]);
        Setting::set($school->id, 'num_sequences', 2);

        $annee = AnneeScolaire::create([
            'school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true,
        ]);

        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true,
        ]);

        $sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);

        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'CP']);
        $competence = Competence::create(['school_id' => $school->id, 'label_fr' => 'Langue et communication', 'label_en' => 'Language and communication']);
        $classeCompetence = ClasseCompetence::create([
            'classe_id' => $classe->id,
            'competence_id' => $competence->id,
            'notation' => 50,
        ]);

        $eleve = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'ELEVE SEQUENCE UNIQUE', 'sexe' => 'F', 'statut' => 'actif',
        ]));

        foreach (['oral', 'ecrit', 'savoir_etre'] as $composante) {
            Note::create([
                'eleve_id' => $eleve->id,
                'classe_competence_id' => $classeCompetence->id,
                'sequence_id' => $sequence1->id,
                'composante' => $composante,
                'valeur' => $composante === 'oral' ? 13 : ($composante === 'ecrit' ? 13 : 5),
            ]);
        }

        $resultat = app(MoyennePrimaireService::class)->noteCompetenceEleve($eleve, $classeCompetence, $trimestre);

        // Total séquence 1 = 13 + 13 + 5 = 31 ; une seule séquence notée => note = 31, pas 15.5.
        $this->assertSame(31.0, $resultat['note']);
    }

    /**
     * Le réglage « Note de séquence non saisie » (`empty_cancel`) pilotait le
     * seul secondaire : au primaire, la note de compétence ignorait toujours
     * les séquences vides, quel que soit le réglage de l'établissement.
     */
    public function test_primaire_compte_la_sequence_vide_pour_zero_quand_le_reglage_le_demande(): void
    {
        $school = School::create(['name' => 'Elites Primaire Zero', 'code' => 'EPZ', 'type' => 'primaire', 'is_active' => true]);
        Setting::set($school->id, 'num_sequences', 2);
        Setting::set($school->id, 'empty_cancel', 'zero');

        $annee = AnneeScolaire::create([
            'school_id' => $school->id, 'libelle' => '2025-2026',
            'date_debut' => '2025-09-01', 'date_fin' => '2026-07-31', 'is_active' => true,
        ]);
        $trimestre = Trimestre::create([
            'annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2025-09-01', 'date_fin' => '2025-12-15', 'is_active' => true,
        ]);
        $sequence1 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);
        $sequence2 = Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]);

        $classe = Classe::create(['school_id' => $school->id, 'nom' => 'CM2']);
        [$langue, $calcul] = collect(['Langue et communication', 'Calcul'])
            ->map(fn (string $nom) => ClasseCompetence::create([
                'classe_id' => $classe->id,
                'competence_id' => Competence::create(['school_id' => $school->id, 'label_fr' => $nom])->id,
                'notation' => 50,
            ]))->all();

        $eleve = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => 'ELEVE PRESENT AUX DEUX SEQUENCES', 'sexe' => 'M', 'statut' => 'actif',
        ]));

        // Langue n'est notée qu'en séquence 1 (total 31)...
        foreach (['oral' => 13, 'ecrit' => 13, 'savoir_etre' => 5] as $composante => $valeur) {
            Note::create(['eleve_id' => $eleve->id, 'classe_competence_id' => $langue->id,
                'sequence_id' => $sequence1->id, 'composante' => $composante, 'valeur' => $valeur]);
        }

        // ... mais l'élève était bien là en séquence 2, où Calcul l'a noté :
        // sa séquence 1 de Langue n'est donc pas « pas encore évaluée », elle
        // est vide, et le réglage « zéro » la fait compter pour 0.
        Note::create(['eleve_id' => $eleve->id, 'classe_competence_id' => $calcul->id,
            'sequence_id' => $sequence2->id, 'composante' => 'oral', 'valeur' => 10]);

        $service = app(MoyennePrimaireService::class);

        $this->assertSame(15.5, $service->noteCompetenceEleve($eleve, $langue, $trimestre)['note']);

        // Et le réglage inverse rend bien à la compétence sa note pleine.
        Setting::set($school->id, 'empty_cancel', 'cancel');
        $this->assertSame(31.0, $service->noteCompetenceEleve($eleve, $langue, $trimestre)['note']);
    }
}
