<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EleveResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'matricule' => $this->matricule,
            'matricule_national' => $this->matricule_national,
            'nom_complet' => $this->nom_complet,
            'numero_ordre' => $this->numero_ordre,
            'sexe' => $this->sexe,
            'date_naissance' => $this->date_naissance?->format('Y-m-d'),
            'age' => $this->age,
            'lieu_naissance' => $this->lieu_naissance,
            'nationalite' => $this->nationalite,
            'adresse' => $this->adresse,
            'numero_acte_naissance' => $this->numero_acte_naissance,
            'ecole_precedente' => $this->ecole_precedente,
            'lieu_ecole_precedente' => $this->lieu_ecole_precedente,
            'moyenne_entree' => $this->moyenne_entree !== null ? (float) $this->moyenne_entree : null,
            'rang_entree' => $this->rang_entree,
            'refugie' => $this->refugie,
            'deplace_interne' => $this->deplace_interne,
            'photo_url' => $this->photo_path ? asset('storage/' . $this->photo_path) : null,
            'groupe_sanguin' => $this->groupe_sanguin,
            'situation_sanitaire' => $this->situation_sanitaire,
            'aptitude' => $this->aptitude,
            'allergies' => $this->allergies,
            'redoublant' => (bool) $this->redoublant,
            'statut' => $this->statut,
            'non_reinscrit_annee_active' => (bool) ($this->non_reinscrit_annee_active ?? false),
            'preinscription_active' => (bool) ($this->preinscription_active ?? false),
            'total_versements' => (int) ($this->total_versements ?? 0),
            'montant_paye' => $this->when($this->montant_paye !== null, fn() => (int) $this->montant_paye),
            'dette' => $this->when($this->dette !== null, fn() => (int) $this->dette),
            'school_id' => $this->school_id,
            'school' => $this->whenLoaded('school', fn() => $this->school ? [
                'id' => $this->school->id,
                'name' => $this->school->name,
                'code' => $this->school->code,
                'type' => $this->school->type,
            ] : null),
            'classe' => $this->whenLoaded('classe', fn() => $this->classe ? [
                'id' => $this->classe->id,
                'nom' => $this->classe->nom,
                'niveau' => $this->classe->relationLoaded('niveau') ? $this->classe->niveau?->name_fr : null,
            ] : null),
            'tuteurs' => TuteurResource::collection($this->whenLoaded('tuteurs')),
        ];
    }
}
