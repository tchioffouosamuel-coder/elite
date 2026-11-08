<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Eleve;
use App\Support\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEleveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $schoolId = Eleve::query()
            ->whereIn('school_id', Tenant::schoolIds())
            ->whereKey($this->route('id'))
            ->value('school_id');

        return [
            'classe_id' => [
                'nullable',
                Rule::exists('classes', 'id')->where('school_id', $schoolId),
            ],
            'matricule' => ['nullable', 'string', 'max:50'],
            'matricule_national' => ['nullable', 'string', 'max:50', 'unique:eleves,matricule_national,' . $this->route('id')],
            'nom_complet' => ['sometimes', 'required', 'string', 'max:200'],
            'sexe' => ['sometimes', 'required', 'in:M,F'],
            'date_naissance' => ['nullable', 'date'],
            'lieu_naissance' => ['nullable', 'string', 'max:150'],
            'nationalite' => ['nullable', 'string', 'max:100'],
            'adresse' => ['nullable', 'string', 'max:255'],
            'numero_acte_naissance' => ['nullable', 'string', 'max:255'],
            'ecole_precedente' => ['nullable', 'string', 'max:150'],
            'lieu_ecole_precedente' => ['nullable', 'string', 'max:150'],
            'moyenne_entree' => ['nullable', 'numeric', 'min:0', 'max:20'],
            'rang_entree' => ['nullable', 'string', 'max:50'],
            'refugie' => ['nullable', 'in:Oui,Non'],
            'deplace_interne' => ['nullable', 'in:Oui,Non'],
            'bororo' => ['nullable', 'in:Oui,Non'],
            'baka' => ['nullable', 'in:Oui,Non'],
            'redoublant' => ['nullable', 'boolean'],
            'statut' => ['nullable', 'in:actif,parti,exclu'],

            'tuteurs' => ['nullable', 'array'],
            'tuteurs.*.tuteur_id' => ['nullable', 'integer'],
            'tuteurs.*.nom_complet' => ['required_with:tuteurs', 'string', 'max:200'],
            'tuteurs.*.telephone' => ['nullable', 'string', 'max:30'],
            'tuteurs.*.telephones' => ['nullable', 'array'],
            'tuteurs.*.telephones.*.numero' => ['required', 'string', 'max:30'],
            'tuteurs.*.telephones.*.is_principal' => ['nullable', 'boolean'],
            'tuteurs.*.email' => ['nullable', 'email', 'max:150'],
            'tuteurs.*.profession' => ['nullable', 'string', 'max:255'],
            'tuteurs.*.adresse' => ['nullable', 'string', 'max:255'],
            'tuteurs.*.lien_parente' => ['nullable', 'string', 'max:50'],
            'tuteurs.*.is_principal' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Contrairement à la création (cf. StoreEleveRequest::withValidator()),
     * une simple modification ne doit pas exiger 3 numéros : la page rapide
     * d'édition des tuteurs (TuteurEditPage) permet de ne renseigner qu'un
     * seul numéro sans repasser par tout le formulaire d'inscription.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach ($this->input('tuteurs', []) as $index => $tuteur) {
                if (! array_key_exists('telephones', $tuteur ?? [])) {
                    continue;
                }

                if (count($tuteur['telephones'] ?? []) < 1) {
                    $validator->errors()->add("tuteurs.{$index}.telephones", 'Chaque tuteur doit avoir au moins un numéro de téléphone.');
                }
            }
        });
    }
}
