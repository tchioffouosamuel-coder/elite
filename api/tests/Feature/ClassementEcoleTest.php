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
 * « Rang dans l'école » de la synthèse trimestrielle : le classement couvre
 * toutes les classes de l'établissement, tous niveaux confondus.
 *
 * Il est calculé en lot — deux requêtes pour l'école entière — là où le
 * classement de classe interroge la base élève par élève. Ces tests
 * verrouillent l'essentiel : le raccourci doit rendre EXACTEMENT la moyenne
 * du bulletin, dans les deux réglages de séquence vide, sans quoi un élève
 * lirait un rang qui contredit sa propre moyenne.
 */
class ClassementEcoleTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{school: School, trimestre: Trimestre, sequences: array<int, Sequence>} */
    private function ecole(string $type): array
    {
        $school = School::create(['name' => 'Elites '.$type, 'code' => uniqid(), 'type' => $type, 'is_active' => true]);
        Setting::set($school->id, 'num_sequences', 2);

        $annee = AnneeScolaire::create(['school_id' => $school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-15', 'is_active' => true]);
        $trimestre = Trimestre::create(['annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1', 'ordre' => 1,
            'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true]);

        $sequences = [
            Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]),
            Sequence::create(['trimestre_id' => $trimestre->id, 'libelle' => 'Séquence 2', 'ordre' => 2]),
        ];

        return compact('school', 'trimestre', 'sequences');
    }

    private function eleve(School $school, Classe $classe, string $nom): Eleve
    {
        return $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $school->id, 'classe_id' => $classe->id,
            'nom_complet' => $nom, 'sexe' => 'M', 'statut' => 'actif',
        ]));
    }

    private function matiere(School $school, Classe $classe, string $nom, float $coefficient = 1): ClasseMatiere
    {
        return ClasseMatiere::create([
            'classe_id' => $classe->id, 'statut' => 'actif', 'coefficient' => $coefficient,
            'matiere_id' => Matiere::create(['school_id' => $school->id, 'nom' => $nom, 'statut' => 'actif'])->id,
        ]);
    }

    private function noteMatiere(ClasseMatiere $affectation, Eleve $eleve, Sequence $sequence, float $valeur): void
    {
        Note::create([
            'eleve_id' => $eleve->id, 'classe_matiere_id' => $affectation->id,
            'sequence_id' => $sequence->id, 'composante' => 'unique', 'valeur' => $valeur,
        ]);
    }

    public function test_secondaire_le_classement_decole_rend_la_moyenne_du_bulletin(): void
    {
        ['school' => $school, 'trimestre' => $trimestre, 'sequences' => [$s1, $s2]] = $this->ecole('secondaire');

        $classeA = Classe::create(['school_id' => $school->id, 'nom' => '6e A']);
        $classeB = Classe::create(['school_id' => $school->id, 'nom' => '6e B']);

        $mathsA = $this->matiere($school, $classeA, 'Maths A', 4);
        $sportA = $this->matiere($school, $classeA, 'Sport A', 1);
        $sportB = $this->matiere($school, $classeB, 'Sport B', 1);

        $alpha = $this->eleve($school, $classeA, 'ALPHA');
        $beta = $this->eleve($school, $classeA, 'BETA');
        $gamma = $this->eleve($school, $classeB, 'GAMMA');
        // Inscrit, noté nulle part : il reste au classement, sans rang.
        $delta = $this->eleve($school, $classeB, 'DELTA');

        // ALPHA : les deux séquences partout.
        $this->noteMatiere($mathsA, $alpha, $s1, 16);
        $this->noteMatiere($mathsA, $alpha, $s2, 14);
        $this->noteMatiere($sportA, $alpha, $s1, 10);
        $this->noteMatiere($sportA, $alpha, $s2, 12);

        // BETA : une seule séquence en maths, aucune note en sport — matière
        // exemptée d'un côté, séquence vide de l'autre : les deux cas que le
        // réglage `empty_cancel` départage.
        $this->noteMatiere($mathsA, $beta, $s1, 18);

        // GAMMA : noté sur les deux séquences, mais seulement en sport.
        $this->noteMatiere($sportB, $gamma, $s1, 15);
        $this->noteMatiere($sportB, $gamma, $s2, 17);

        $service = app(MoyenneService::class);

        foreach (['cancel', 'zero'] as $reglage) {
            Setting::set($school->id, 'empty_cancel', $reglage);
            $classement = $service->classementEcole($school, $trimestre)->keyBy('eleve_id');

            foreach ([$alpha, $beta, $gamma, $delta] as $eleve) {
                $this->assertSame(
                    $service->moyenneGeneraleEleve($eleve, $trimestre)['moyenne'],
                    $classement[$eleve->id]['moyenne'],
                    "Moyenne divergente pour {$eleve->nom_complet} en mode {$reglage}.",
                );
            }

            $this->assertNull($classement[$delta->id]['rang'], 'Un élève sans note ne se classe pas.');
        }
    }

    public function test_les_rangs_decole_suivent_les_moyennes_toutes_classes_confondues(): void
    {
        ['school' => $school, 'trimestre' => $trimestre, 'sequences' => [$s1, $s2]] = $this->ecole('secondaire');

        $eleves = [];
        foreach (['6e' => 12, 'Tle' => 18] as $nom => $valeur) {
            $classe = Classe::create(['school_id' => $school->id, 'nom' => $nom]);
            $affectation = $this->matiere($school, $classe, 'Maths '.$nom, 2);
            $eleve = $this->eleve($school, $classe, 'ELEVE '.$nom);
            $this->noteMatiere($affectation, $eleve, $s1, $valeur);
            $this->noteMatiere($affectation, $eleve, $s2, $valeur);
            $eleves[$nom] = $eleve;
        }

        $classement = app(MoyenneService::class)->classementEcole($school, $trimestre)->keyBy('eleve_id');

        // Le niveau n'entre pas en compte : le terminal à 18 passe devant le
        // sixième à 12, premier de sa classe comme lui.
        $this->assertSame(1, $classement[$eleves['Tle']->id]['rang']);
        $this->assertSame(2, $classement[$eleves['6e']->id]['rang']);
    }

    public function test_primaire_le_classement_decole_rend_la_moyenne_du_bulletin(): void
    {
        ['school' => $school, 'trimestre' => $trimestre, 'sequences' => [$s1, $s2]] = $this->ecole('primaire');

        $ce1 = Classe::create(['school_id' => $school->id, 'nom' => 'CE1']);
        $cm2 = Classe::create(['school_id' => $school->id, 'nom' => 'CM2']);

        $competence = fn (Classe $classe, string $libelle) => ClasseCompetence::create([
            'classe_id' => $classe->id, 'statut' => 'actif', 'notation' => 50, 'evalue_pratique' => false,
            'repartition_volets' => ['oral' => 20, 'ecrit' => 20, 'savoir_etre' => 10],
            'competence_id' => Competence::create([
                'school_id' => $school->id, 'label_fr' => $libelle, 'statut' => 'actif',
            ])->id,
        ]);

        $langue = $competence($ce1, 'Langue CE1');
        $calcul = $competence($ce1, 'Calcul CE1');
        $calculCm2 = $competence($cm2, 'Calcul CM2');

        $alpha = $this->eleve($school, $ce1, 'ALPHA');
        $beta = $this->eleve($school, $ce1, 'BETA');
        $gamma = $this->eleve($school, $cm2, 'GAMMA');

        $note = fn (ClasseCompetence $cc, Eleve $eleve, Sequence $sequence, string $volet, float $valeur) => Note::create([
            'eleve_id' => $eleve->id, 'classe_competence_id' => $cc->id,
            'sequence_id' => $sequence->id, 'composante' => $volet, 'valeur' => $valeur,
        ]);

        foreach ([$s1, $s2] as $sequence) {
            foreach (['oral' => 15, 'ecrit' => 14, 'savoir_etre' => 8] as $volet => $valeur) {
                $note($langue, $alpha, $sequence, $volet, $valeur);
            }
        }

        // Un seul volet noté sur la séquence 2 : le total de séquence n'est
        // pas la somme de tous les volets, juste de ceux qui sont saisis.
        $note($calcul, $alpha, $s2, 'oral', 12);

        // BETA n'a qu'une séquence, et rien du tout en Calcul.
        foreach (['oral' => 18, 'ecrit' => 16] as $volet => $valeur) {
            $note($langue, $beta, $s1, $volet, $valeur);
        }

        foreach ([$s1, $s2] as $sequence) {
            $note($calculCm2, $gamma, $sequence, 'ecrit', 19);
        }

        $service = app(MoyennePrimaireService::class);

        foreach (['cancel', 'zero'] as $reglage) {
            Setting::set($school->id, 'empty_cancel', $reglage);
            $classement = $service->classementEcole($school, $trimestre)->keyBy('eleve_id');

            foreach ([$alpha, $beta, $gamma] as $eleve) {
                $this->assertSame(
                    $service->moyenneGeneraleEleve($eleve, $trimestre)['moyenne'],
                    $classement[$eleve->id]['moyenne'],
                    "Moyenne divergente pour {$eleve->nom_complet} en mode {$reglage}.",
                );
            }
        }
    }

    public function test_un_eleve_dune_autre_ecole_ne_se_glisse_pas_dans_le_classement(): void
    {
        ['school' => $school, 'trimestre' => $trimestre, 'sequences' => [$s1]] = $this->ecole('secondaire');
        ['school' => $voisine] = $this->ecole('secondaire');

        $interne = null;
        foreach ([[$school, 'INTERNE', 10.0], [$voisine, 'VOISIN', 20.0]] as [$ecole, $nom, $valeur]) {
            $classe = Classe::create(['school_id' => $ecole->id, 'nom' => 'Classe '.$nom]);
            $affectation = $this->matiere($ecole, $classe, 'Maths '.$nom);
            $eleve = $this->eleve($ecole, $classe, $nom);
            $this->noteMatiere($affectation, $eleve, $s1, $valeur);
            $interne ??= $eleve;
        }

        $classement = app(MoyenneService::class)->classementEcole($school, $trimestre);

        $this->assertCount(1, $classement);
        $this->assertSame($interne->id, $classement->first()['eleve_id']);
    }

    /**
     * Le rang de matière imprimé sur la synthèse doit être celui du bulletin :
     * `rangsParUnite()` calcule en lot ce que `classementMatiere()` calcule
     * élève par élève, et les deux doivent tomber d'accord — sans quoi un
     * parent lirait deux rangs différents pour la même matière.
     */
    public function test_le_rang_de_matiere_en_lot_est_celui_du_bulletin(): void
    {
        ['school' => $school, 'trimestre' => $trimestre, 'sequences' => [$s1, $s2]] = $this->ecole('secondaire');

        $classe = Classe::create(['school_id' => $school->id, 'nom' => '5e']);
        $maths = $this->matiere($school, $classe, 'Maths', 4);
        $sport = $this->matiere($school, $classe, 'Sport', 1);

        $notes = [
            'PREMIER' => [16, 18],
            'DEUXIEME' => [14, 12],
            'EX AEQUO A' => [10, 10],
            'EX AEQUO B' => [10, 10],
        ];

        foreach ($notes as $nom => [$n1, $n2]) {
            $eleve = $this->eleve($school, $classe, $nom);
            $this->noteMatiere($maths, $eleve, $s1, $n1);
            $this->noteMatiere($maths, $eleve, $s2, $n2);
        }

        // Un élève sans la moindre note de sport : exempté, donc sans rang.
        $sansSport = $this->eleve($school, $classe, 'SANS SPORT');
        $this->noteMatiere($maths, $sansSport, $s1, 9);

        $service = app(MoyenneService::class);

        foreach (['cancel', 'zero'] as $reglage) {
            Setting::set($school->id, 'empty_cancel', $reglage);
            $rangs = $service->rangsParUnite($classe, $trimestre);

            foreach ([$maths, $sport] as $affectation) {
                $attendu = $service->classementMatiere($affectation, $trimestre)->keyBy('eleve_id');

                foreach ($attendu as $eleveId => $ligne) {
                    $this->assertSame(
                        $ligne['rang'],
                        $rangs[$affectation->id][$eleveId]['classe'] ?? null,
                        "Rang de matière divergent pour l'élève {$eleveId} en mode {$reglage}.",
                    );
                }
            }
        }
    }

    public function test_le_rang_de_matiere_decole_compare_les_classes_qui_suivent_la_meme_matiere(): void
    {
        ['school' => $school, 'trimestre' => $trimestre, 'sequences' => [$s1]] = $this->ecole('secondaire');

        $classeA = Classe::create(['school_id' => $school->id, 'nom' => '6e A']);
        $classeB = Classe::create(['school_id' => $school->id, 'nom' => '6e B']);

        // Une seule matière du référentiel, attribuée aux deux classes.
        $matiere = Matiere::create(['school_id' => $school->id, 'nom' => 'Maths', 'statut' => 'actif']);
        $mathsA = ClasseMatiere::create(['classe_id' => $classeA->id, 'matiere_id' => $matiere->id,
            'statut' => 'actif', 'coefficient' => 4]);
        $mathsB = ClasseMatiere::create(['classe_id' => $classeB->id, 'matiere_id' => $matiere->id,
            'statut' => 'actif', 'coefficient' => 4]);

        // Et une matière propre à la classe A : son rang d'école ne peut que
        // valoir son rang de classe, personne d'autre ne la suit.
        $dessin = $this->matiere($school, $classeA, 'Dessin');

        $alpha = $this->eleve($school, $classeA, 'ALPHA');
        $beta = $this->eleve($school, $classeA, 'BETA');
        $gamma = $this->eleve($school, $classeB, 'GAMMA');

        $this->noteMatiere($mathsA, $alpha, $s1, 11);
        $this->noteMatiere($mathsA, $beta, $s1, 9);
        $this->noteMatiere($mathsB, $gamma, $s1, 20);
        $this->noteMatiere($dessin, $alpha, $s1, 5);
        $this->noteMatiere($dessin, $beta, $s1, 15);

        $rangs = app(MoyenneService::class)->rangsParUnite($classeA, $trimestre);

        // GAMMA, dans l'autre classe, prend la tête du classement d'école.
        $this->assertSame(['classe' => 1, 'ecole' => 2], $rangs[$mathsA->id][$alpha->id]);
        $this->assertSame(['classe' => 2, 'ecole' => 3], $rangs[$mathsA->id][$beta->id]);

        // Matière enseignée dans la seule classe A : les deux rangs coïncident.
        $this->assertSame(['classe' => 1, 'ecole' => 1], $rangs[$dessin->id][$beta->id]);
        $this->assertSame(['classe' => 2, 'ecole' => 2], $rangs[$dessin->id][$alpha->id]);
    }
}
