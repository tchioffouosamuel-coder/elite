<?php

namespace App\Services;

use App\Models\InventaireArticle;
use App\Models\Presence;
use App\Models\VisiteInfirmerie;
use App\Models\VisiteInfirmerieMateriel;
use Illuminate\Support\Facades\DB;

/**
 * Le matériel de l'inventaire consommé lors d'une visite doit décrémenter le
 * stock (sinon l'inventaire dérive silencieusement du réel), et une visite
 * modifiée ou supprimée doit rendre ce qu'elle avait pris — d'où la
 * transaction et le passage systématique par restituerStock() avant de
 * toucher aux lignes existantes.
 */
class InfirmerieService
{
    /**
     * @param  array<string, mixed>  $donnees
     * @param  list<int>  $malaiseIds
     * @param  list<array{inventaire_article_id: int, quantite: int}>  $materiels
     */
    public function creer(array $donnees, array $malaiseIds, array $materiels): VisiteInfirmerie
    {
        return DB::transaction(function () use ($donnees, $malaiseIds, $materiels) {
            $visite = VisiteInfirmerie::create($donnees);
            $this->synchroniserMateriels($visite, $materiels);
            $visite->malaises()->sync($malaiseIds);
            $this->recalculerCout($visite);
            $this->justifierAbsencesDuJour($visite);

            return $visite;
        });
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @param  list<int>  $malaiseIds
     * @param  list<array{inventaire_article_id: int, quantite: int}>  $materiels
     */
    public function modifier(VisiteInfirmerie $visite, array $donnees, array $malaiseIds, array $materiels): VisiteInfirmerie
    {
        return DB::transaction(function () use ($visite, $donnees, $malaiseIds, $materiels) {
            $this->restituerStock($visite);
            $visite->materiels()->delete();

            $visite->update($donnees);
            $this->synchroniserMateriels($visite, $materiels);
            $visite->malaises()->sync($malaiseIds);
            $this->recalculerCout($visite);
            // La date a pu changer : on requalifie sur la nouvelle journée.
            $this->justifierAbsencesDuJour($visite);

            return $visite;
        });
    }

    public function supprimer(VisiteInfirmerie $visite): void
    {
        DB::transaction(function () use ($visite) {
            $this->restituerStock($visite);
            $visite->delete();
        });
    }

    /** @param  list<array{inventaire_article_id: int, quantite: int}>  $materiels */
    private function synchroniserMateriels(VisiteInfirmerie $visite, array $materiels): void
    {
        foreach ($materiels as $ligne) {
            $article = InventaireArticle::find($ligne['inventaire_article_id']);

            if (! $article) {
                continue;
            }

            $quantite = (int) $ligne['quantite'];
            $coutUnitaire = (int) ($article->valeur_unitaire ?? 0);

            VisiteInfirmerieMateriel::create([
                'visite_infirmerie_id' => $visite->id,
                'inventaire_article_id' => $article->id,
                'nom' => $article->nom,
                'quantite' => $quantite,
                'cout_unitaire' => $coutUnitaire,
                // Règle de trois : le prix d'une unité multiplié par la quantité prélevée.
                'cout' => $quantite * $coutUnitaire,
            ]);

            $article->decrement('quantite', min($quantite, $article->quantite));
        }
    }

    /**
     * Visite enregistrée pour cet élève ce jour-là, s'il y en a une.
     *
     * Consultée à l'appel ({@see \App\Services\EmploiDuTempsService::enregistrerAppel()})
     * : un élève passé à l'infirmerie et porté absent en classe n'est pas un
     * absent « inconnu », c'est un malade dont l'école elle-même a la trace.
     *
     * La visite est lue directement plutôt que recopiée en justification :
     * une justification appartient à un parent (`tuteur_id` obligatoire), et
     * l'infirmerie n'en est pas un. C'est la visite qui fait foi.
     */
    public function visiteDuJour(int $eleveId, string $date): ?VisiteInfirmerie
    {
        return VisiteInfirmerie::where('eleve_id', $eleveId)
            ->whereDate('date_visite', $date)
            ->latest('date_visite')
            ->first();
    }

    /**
     * Requalifie en maladie les absences déjà pointées ce jour-là pour
     * l'élève de cette visite — le cas courant : l'élève quitte le cours pour
     * l'infirmerie, l'enseignant le porte absent à l'heure suivante, et
     * l'infirmière saisit la visite après coup.
     *
     * Seules les absences encore inexpliquées sont touchées (`motif` vide ou
     * « inconnu ») : un motif saisi par un adulte — permission, raison
     * scolaire — est une décision qu'on n'écrase pas.
     *
     * @return int nombre de pointages requalifiés
     */
    public function justifierAbsencesDuJour(VisiteInfirmerie $visite): int
    {
        $pointages = Presence::where('eleve_id', $visite->eleve_id)
            ->where('statut', 'absent')
            ->where(fn ($q) => $q->whereNull('motif')->orWhere('motif', 'inconnu'))
            ->whereHas('seance', fn ($q) => $q->whereDate('date_seance', $visite->date_visite->toDateString()))
            ->get();

        foreach ($pointages as $pointage) {
            $pointage->update([
                'motif' => 'maladie',
                'justifie' => true,
                'remarque' => trim("Passage à l'infirmerie"
                    .($visite->raison ? ' — '.$visite->raison : '')
                    .($pointage->remarque ? ' · '.$pointage->remarque : '')),
            ]);
        }

        return $pointages->count();
    }

    /** Remet en stock le matériel consommé par cette visite avant de la modifier ou de la supprimer. */
    private function restituerStock(VisiteInfirmerie $visite): void
    {
        $visite->materiels()->with('article')->get()->each(function (VisiteInfirmerieMateriel $ligne) {
            $ligne->article?->increment('quantite', $ligne->quantite);
        });
    }

    private function recalculerCout(VisiteInfirmerie $visite): void
    {
        $coutMateriels = (int) $visite->materiels()->sum('cout');

        $visite->update([
            'cout_materiels' => $coutMateriels,
            'cout_total' => (int) $visite->cout_soins + $coutMateriels + (int) $visite->cout_autre_materiel,
        ]);
    }
}
