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
    /**
     * Deux valeurs de note sont-elles la même ?
     *
     * La base rend une chaîne (« 14.00 ») là où le fichier donne un flottant
     * (14.0) ; les comparer telles quelles ferait réécrire toute une classe à
     * chaque import. Un identifiant d'appréciation, lui, se compare en entier.
     */
    private function memeValeur(mixed $actuelle, mixed $nouvelle): bool
    {
        if ($actuelle === null || $nouvelle === null) {
            return $actuelle === $nouvelle;
        }

        return abs((float) $actuelle - (float) $nouvelle) < 0.0001;
    }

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
                        // Ce que la lecture vient d'apprendre : inutile de le
                        // redemander à la base au moment d'écrire. On garde le
                        // modèle lui-même, pour l'enregistrer sans le relire.
                        'existante' => $existante,
                        'identique' => $existante !== null && $this->memeValeur($actuelle, $nouvelle),
                    ];
                }
            }

            $resultat = ['imported' => 0, 'failed' => count($erreurs), 'errors' => $erreurs,
                'confirmation_requise' => $conflits !== [] && ! $confirmer, 'conflits' => $conflits];

            if ($resultat['confirmation_requise']) {
                return $resultat;
            }

            /*
             * `updateOrCreate()` appelé en boucle faisait une lecture ET une
             * écriture par cellule : près de quatre mille requêtes pour une
             * synthèse de quarante-cinq élèves, assez pour que la passerelle
             * abandonne dès que la classe grossissait. Or la lecture a déjà eu
             * lieu plus haut — on sait, pour chaque cellule, si elle existe et
             * si sa valeur change.
             *
             * Une cellule dont la valeur ne bouge pas n'est pas réécrite du
             * tout : c'est le cas le plus fréquent, un enseignant renvoyant sa
             * feuille après avoir corrigé trois notes sur mille. Les autres
             * s'écrivent en une seule requête, sans la lecture qui la
             * précédait.
             *
             * Tout passe par Eloquent, et pas par le constructeur de requêtes :
             * `insert()` et `update()` en masse n'émettent aucun événement de
             * modèle, et l'historique d'annulation des imports est précisément
             * bâti dessus ({@see \App\Support\Historique\CollecteurActions}).
             * Un import en masse deviendrait alors inannulable — en silence.
             */
            foreach ($ecritures as $ecriture) {
                [$cle, $valeurs] = $ecriture;
                $resultat['imported']++;

                if ($ecriture['identique']) {
                    continue;
                }

                if ($ecriture['existante'] !== null) {
                    $ecriture['existante']->update($valeurs);

                    continue;
                }

                Note::create($cle + $valeurs);
            }

            $resultat['conflits'] = [];

            return $resultat;
        });
    }
}
