<?php

namespace App\Services;

use App\Jobs\GenererLiasseBulletins;
use App\Models\AppreciationSequence;
use App\Models\Classe;
use App\Models\DocumentGenere;
use App\Models\Note;
use App\Models\ObservationEvaluation;
use App\Models\Trimestre;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Demande de liasse : réutiliser ce qui existe, ou mettre un travail en file.
 *
 * Trois cas, et un seul déclenche une génération. Si une liasse identique est
 * déjà prête et encore valide, on la rend telle quelle — rouvrir des
 * bulletins ne doit pas coûter trente secondes de plus. Si une génération
 * identique est déjà en cours, on rend celle-là plutôt que d'en lancer une
 * seconde, qu'un double clic suffirait sinon à provoquer. Sinon seulement,
 * on crée le document et on met le travail en file.
 */
class LiasseBulletinsService extends BaseService
{
    /**
     * Version de l'empreinte. À changer quand la mise en page évolue : les
     * liasses déjà produites ne correspondent plus au document attendu, et
     * doivent être refabriquées plutôt que resservies.
     */
    private const VERSION = 'v1';

    public function demander(Classe $classe, Trimestre $trimestre, ?User $user, bool $primaire, bool $forcer = false): DocumentGenere
    {
        $empreinte = $this->empreinte($classe, $trimestre, $primaire);

        if (! $forcer) {
            $existant = DocumentGenere::forSchool([(int) $classe->school_id])->reutilisable($empreinte)->latest()->first()
                ?? DocumentGenere::forSchool([(int) $classe->school_id])->enCoursPour($empreinte)->latest()->first();

            if ($existant !== null) {
                return $existant;
            }
        }

        $libelle = 'Bulletins '.$classe->nom.' — '.$trimestre->libelle;

        $document = DocumentGenere::create([
            'school_id' => $classe->school_id,
            'demande_par' => $user?->id,
            'type' => $primaire ? 'bulletins-primaire' : 'bulletins',
            'libelle' => $libelle,
            'nom_fichier' => Str::slug($libelle).'.pdf',
            'empreinte' => $empreinte,
            'statut' => DocumentGenere::EN_ATTENTE,
        ]);

        GenererLiasseBulletins::dispatch(
            $document->id,
            (int) $classe->id,
            (int) $trimestre->id,
            $primaire,
        );

        return $document;
    }

    /**
     * Ce qui distingue une liasse d'une autre.
     *
     * La classe et le trimestre ne suffisent pas : une note corrigée doit
     * donner un nouveau document, sans quoi l'école rouvrirait indéfiniment
     * la version d'avant la correction. On y joint donc l'état des trois
     * tables que le bulletin lit et qui bougent au quotidien — les notes, les
     * observations, les appréciations de séquence — sous la forme de leur
     * dernière modification et de leur nombre. Le nombre compte autant que la
     * date : une suppression ne déplace aucune date de modification.
     */
    private function empreinte(Classe $classe, Trimestre $trimestre, bool $primaire): string
    {
        $sequenceIds = $trimestre->sequencesRetenues()->pluck('id');
        $eleveIds = $classe->eleves()->where('statut', 'actif')->inscritAnneeActive()->pluck('id');

        $notes = Note::whereIn('eleve_id', $eleveIds)->whereIn('sequence_id', $sequenceIds)
            ->selectRaw('COUNT(*) as n, MAX(updated_at) as t')->first();

        $observations = ObservationEvaluation::whereIn('eleve_id', $eleveIds)
            ->where('trimestre_id', $trimestre->id)
            ->selectRaw('COUNT(*) as n, MAX(updated_at) as t')->first();

        $appreciations = AppreciationSequence::whereIn('eleve_id', $eleveIds)
            ->whereIn('sequence_id', $sequenceIds)
            ->selectRaw('COUNT(*) as n, MAX(updated_at) as t')->first();

        return hash('xxh128', implode('|', [
            self::VERSION,
            $primaire ? 'primaire' : 'secondaire',
            $classe->id,
            $trimestre->id,
            // L'effectif et la composition de la classe : un élève inscrit ou
            // parti change la liasse, ses rangs et ses statistiques.
            $eleveIds->sort()->implode(','),
            $notes?->n, $notes?->t,
            $observations?->n, $observations?->t,
            $appreciations?->n, $appreciations?->t,
        ]));
    }
}
