<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DossierScolariteResource extends JsonResource
{
    /**
     * `avecRubriques` n'est demandé que sur la fiche d'un seul dossier (pour
     * l'écran d'encaissement) — l'inclure par défaut alourdirait chaque ligne
     * de la liste de recouvrement, qui n'en a pas l'usage.
     *
     * `masquerMontants` protège la caisse : un enseignant n'a que
     * `eleves.situation` (lecture du statut, jamais les montants), pas
     * `finance.view`. Sans ce drapeau, ce résumé renvoyait tous les montants
     * à quiconque passait ce garde, quel que soit son privilège réel.
     */
    public function __construct(
        $resource,
        private readonly bool $avecRubriques = false,
        private readonly bool $masquerMontants = false,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'eleve' => [
                'id' => $this->eleve?->id,
                'matricule' => $this->eleve?->matricule,
                'nom_complet' => $this->eleve?->nom_complet,
                'classe' => $this->eleve?->classe?->nom,
                'classe_id' => $this->eleve?->classe_id,
                // Sert aux relances : le contact principal de la famille.
                'contact' => $this->whenLoaded('eleve', fn () => $this->eleve->tuteurs->first()?->telephone),
            ],
            'montant_scolarite' => $this->when(! $this->masquerMontants, fn () => $this->montant_scolarite),
            'remise' => $this->when(! $this->masquerMontants, fn () => $this->remise),
            'report_dette' => $this->when(! $this->masquerMontants, fn () => $this->report_dette),
            'frais_annexes' => $this->when(! $this->masquerMontants, fn () => $this->whenLoaded('fraisAnnexes', fn () => $this->fraisAnnexes->map(fn ($f) => [
                'id' => $f->id,
                'libelle' => $f->libelle,
                'montant' => $f->montant,
            ])->values())),
            'bus' => $this->when($this->montant_bus > 0, fn () => [
                'trajet' => $this->bus_actif?->trajet?->nom,
                'option_trajet' => $this->bus_actif?->option_trajet,
                'montant' => $this->when(! $this->masquerMontants, fn () => $this->montant_bus),
                // Coûteux (charge les versements bus) : seulement sur la fiche
                // détaillée, jamais sur la liste de recouvrement. Et soumis au
                // même masquage que les autres montants — une situation
                // mensuelle est un échéancier chiffré, pas un statut.
                'situation_mensuelle' => $this->when(
                    $this->avecRubriques && ! $this->masquerMontants,
                    fn () => $this->bus_actif?->situation_mensuelle,
                ),
            ]),
            'rubriques' => $this->when($this->avecRubriques && ! $this->masquerMontants, fn () => $this->rubriques),
            'total_du' => $this->when(! $this->masquerMontants, fn () => $this->total_du),
            'total_paye' => $this->when(! $this->masquerMontants, fn () => $this->total_paye),
            'reste_a_payer' => $this->when(! $this->masquerMontants, fn () => $this->reste_a_payer),
            'dette_anterieure_restante' => $this->when(! $this->masquerMontants, fn () => $this->dette_anterieure_restante),
            'reste_scolarite_a_payer' => $this->when(! $this->masquerMontants, fn () => $this->reste_scolarite_a_payer),
            'avance' => $this->when(! $this->masquerMontants, fn () => $this->avance),
            'statut_paiement' => $this->statut_paiement,
            'taux_recouvrement' => $this->when(! $this->masquerMontants, fn () => $this->taux_recouvrement),
            'versements' => $this->when(! $this->masquerMontants, fn () => $this->whenLoaded('versements', fn () => $this->versements->map(fn ($v) => [
                'id' => $v->id,
                'numero_recu' => $v->numero_recu,
                'date_versement' => $v->date_versement?->format('Y-m-d'),
                'heure_versement' => $v->created_at?->format('H:i:s'),
                'montant' => $v->montant,
                'mode' => $v->mode,
                // Traçabilité (point 12) : qui a encaissé et quand — `encaisse_par`
                // est posé à la création, jamais modifié après coup.
                'cree_par' => $v->encaisseur?->name,
                'created_at' => $v->created_at?->toAtomString(),
                'annule' => $v->estAnnule(),
                // Un versement ne se modifie jamais : seule l'annulation, tracée
                // ici, constitue la « modification » possible de ce registre.
                'annule_par' => $v->annulePar?->name,
                'annule_le' => $v->annule_le?->toAtomString(),
                'motif_annulation' => $v->motif_annulation,
            ])->values())),
            'observation' => $this->when(! $this->masquerMontants, fn () => $this->observation),
        ];
    }
}
