<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SequenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ordre' => $this->ordre,
            'libelle' => $this->libelle,
            'saisie_ouverte' => (bool) $this->saisie_ouverte,
            'notes_publiees' => (bool) $this->notes_publiees,
            'classement_publie' => (bool) $this->classement_publie,
        ];
    }
}
