<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\SequenceResource;
use App\Models\Sequence;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SequenceController extends Controller
{
    public function saisie(Request $request, int $id): JsonResponse
    {
        abort_if($request->user()->estEnseignant(), 403,
            "Un enseignant ne peut pas ouvrir ou fermer la saisie des notes.");
        $data = $request->validate(['saisie_ouverte' => ['required', 'boolean']]);

        return ApiResponse::success(new SequenceResource($this->basculer($id, $data)));
    }

    /**
     * Ce que les familles voient de cette séquence — indépendant de la
     * saisie, qui relève de {@see saisie()} : une séquence close à la saisie
     * reste normalement visible, et une séquence encore en cours de
     * remplissage peut légitimement être cachée.
     *
     * Les deux drapeaux sont facultatifs et modifiables séparément : l'usage
     * courant est de retenir le classement en laissant les notes visibles.
     */
    public function publication(Request $request, int $id): JsonResponse
    {
        abort_if($request->user()->estEnseignant(), 403,
            "Un enseignant ne peut pas publier ou retirer les résultats d'une séquence.");

        $data = $request->validate([
            'notes_publiees' => ['sometimes', 'boolean'],
            'classement_publie' => ['sometimes', 'boolean'],
        ]);

        abort_if($data === [], 422, 'Aucun changement de publication demandé.');

        return ApiResponse::success(new SequenceResource($this->basculer($id, $data)));
    }

    /** @param  array<string, bool>  $data */
    private function basculer(int $id, array $data): Sequence
    {
        return DB::transaction(function () use ($id, $data) {
            $sequence = Sequence::whereHas('trimestre.anneeScolaire',
                fn ($q) => $q->whereIn('school_id', Tenant::schoolIds()))
                ->lockForUpdate()->findOrFail($id);
            $sequence->update($data);

            return $sequence;
        });
    }
}
