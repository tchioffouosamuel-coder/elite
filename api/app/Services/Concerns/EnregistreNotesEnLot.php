<?php

namespace App\Services\Concerns;

use App\Models\Appreciation;
use App\Models\ClasseCompetence;
use App\Models\ClasseMatiere;
use App\Models\Note;
use App\Models\Sequence;
use App\Models\User;
use App\Services\NotesEnseignantService;
use App\Services\SyntheseTrimestrielleService;
use Illuminate\Support\Collection;

/**
 * Écriture d'un classeur de notes relu intégralement : tant qu'une ligne
 * valide remplacerait une note déjà saisie et différente, rien n'est écrit
 * avant confirmation explicite du client.
 *
 * Partagé par l'import du classeur d'un enseignant
 * ({@see NotesEnseignantService}) et par celui de la synthèse
 * trimestrielle d'une classe ({@see SyntheseTrimestrielleService}) :
 * les deux déposent des notes sur plusieurs affectations à la fois, avec les
 * mêmes garde-fous — verrou de séquence, détection de remplacement, rapport
 * d'erreurs ligne à ligne.
 */
trait EnregistreNotesEnLot
{
    /**
     * @param  list<array{affectation: ClasseMatiere|ClasseCompetence, lignes: list<array{eleve_id:int, sequence_id:int, composante?:string, valeur?: ?float, appreciation_id?: ?int}>}>  $lots
     * @param  Collection<int, Sequence>  $sequences  séquences couvertes par le classeur, à verrouiller avant toute écriture
     * @param  list<string>  $erreurs  erreurs de lecture déjà collectées (lignes ignorées)
     * @return array{imported: int, failed: int, errors: list<string>, confirmation_requise: bool, conflits: array}
     */
    protected function enregistrerLots(array $lots, Collection $sequences, User $user, bool $confirmer, array $erreurs): array
    {
        return $this->transaction(function () use ($lots, $sequences, $user, $confirmer, $erreurs) {
            $schoolId = $lots[0]['affectation']->classe->school_id;
            abort_if($sequences->isEmpty(), 422, 'Aucune séquence configurée pour ce trimestre.');

            foreach ($sequences->sortBy('id') as $sequence) {
                Sequence::with('trimestre.anneeScolaire')->lockForUpdate()->findOrFail($sequence->id)
                    ->verifierSaisieNotes($user, $schoolId);
            }

            $conflits = [];
            $ecritures = [];
            $appreciations = Appreciation::forSchool($schoolId)->pluck('label_fr', 'id');

            foreach ($lots as $lot) {
                $affectation = $lot['affectation'];
                $secondaire = $affectation instanceof ClasseMatiere;
                $champ = $secondaire ? 'classe_matiere_id' : 'classe_competence_id';
                $maternelle = ! $secondaire && (bool) $affectation->classe?->school?->estMaternelle();
                $existantes = Note::where($champ, $affectation->id)->whereIn('sequence_id', $sequences->pluck('id'))
                    ->lockForUpdate()->get()->keyBy(fn ($n) => "{$n->eleve_id}:{$n->sequence_id}:{$n->composante}");
                $noms = $affectation->classe->eleves()->pluck('nom_complet', 'id');

                foreach ($lot['lignes'] as $ligne) {
                    $sequenceId = $ligne['sequence_id'];
                    $volet = $secondaire ? 'unique' : $ligne['composante'];
                    $existante = $existantes->get("{$ligne['eleve_id']}:{$sequenceId}:{$volet}");
                    $actuelle = $maternelle ? $existante?->appreciation_id : $existante?->valeur;
                    $nouvelle = $maternelle ? $ligne['appreciation_id'] : $ligne['valeur'];

                    if ($actuelle !== null && (float) $actuelle !== (float) $nouvelle) {
                        $conflits[] = [
                            'eleve_id' => $ligne['eleve_id'], 'nom_complet' => $noms->get($ligne['eleve_id']),
                            'classe' => $affectation->classe->nom,
                            'unite' => $secondaire ? $affectation->matiere->nom : $affectation->competence->label_fr,
                            'composante' => $volet,
                            'valeur_actuelle' => $maternelle ? $appreciations->get($actuelle) : (float) $actuelle,
                            'valeur_fichier' => $maternelle ? $appreciations->get($nouvelle) : $nouvelle,
                        ];
                    }

                    $ecritures[] = [
                        ['eleve_id' => $ligne['eleve_id'], $champ => $affectation->id, 'sequence_id' => $sequenceId, 'composante' => $volet],
                        ['valeur' => $maternelle ? null : $nouvelle, 'appreciation_id' => $maternelle ? $nouvelle : null,
                            'saisi_par' => $user->personnel?->id],
                    ];
                }
            }

            $resultat = ['imported' => 0, 'failed' => count($erreurs), 'errors' => $erreurs,
                'confirmation_requise' => $conflits !== [] && ! $confirmer, 'conflits' => $conflits];

            if ($resultat['confirmation_requise']) {
                return $resultat;
            }

            foreach ($ecritures as [$cle, $valeurs]) {
                Note::updateOrCreate($cle, $valeurs);
                $resultat['imported']++;
            }

            $resultat['conflits'] = [];

            return $resultat;
        });
    }
}
