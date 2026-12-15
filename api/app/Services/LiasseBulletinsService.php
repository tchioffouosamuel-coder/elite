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
 * Demande de liasse : mettre un travail en file, sauf s'il y tourne déjà.
 *
 * Une liasse déjà produite n'est plus resservie. Elle l'était tant que
 * l'empreinte — notes, observations, appréciations — n'avait pas bougé, ce
 * qui épargnait trente secondes à qui rouvrait les mêmes bulletins. Mais
 * cette empreinte ne voit que les données : une mise en page corrigée, un
 * logo changé, une photo ajoutée ne la déplacent pas d'un cheveu, et l'école
 * recevait l'ancienne liasse sans comprendre pourquoi sa correction
 * n'apparaissait pas. Un document faux servi instantanément vaut moins qu'un
 * document juste servi en trente secondes.
 *
 * Reste le garde-fou contre le double clic : une génération identique déjà
 * en file n'est pas doublée, l'écran suit celle-là.
 */
class LiasseBulletinsService extends BaseService
{
    public function demander(Classe $classe, Trimestre $trimestre, ?User $user, bool $primaire, bool $forcer = false): DocumentGenere
    {
        $empreinte = $this->empreinte($classe, $trimestre, $primaire);

        if (! $forcer) {
            $enCours = DocumentGenere::forSchool([(int) $classe->school_id])
                ->enCoursPour($empreinte)->latest()->first();

            if ($enCours !== null) {
                return $enCours;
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
     * Ce qui distingue une demande d'une autre, le temps qu'elle tourne.
     *
     * Elle ne sert plus à resservir un document : seulement à reconnaître
     * qu'une demande identique est déjà en file, pour qu'un double clic ne
     * mette pas deux liasses de trente secondes à la suite.
     *
     * La classe et le trimestre ne suffiraient pas : une note corrigée en
     * cours de génération fait une autre liasse, et l'écran doit suivre la
     * sienne. On y joint donc l'état des trois tables que le bulletin lit et
     * qui bougent au quotidien — notes, observations, appréciations de
     * séquence — par leur dernière modification et leur nombre. Le nombre
     * compte autant que la date : une suppression ne déplace aucune date.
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
