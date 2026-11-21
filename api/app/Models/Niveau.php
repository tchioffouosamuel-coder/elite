<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Niveau extends Model
{
    public $timestamps = true;

    protected $fillable = ['code', 'name_fr', 'name_en', 'sous_system_id', 'school_id'];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /**
     * La colonne de la table `niveaux` s'appelle `sous_system_id` (sans « e »),
     * pas `sous_systeme_id` : sans clé étrangère explicite, Eloquent cherchait
     * une colonne inexistante et la relation revenait toujours vide.
     */
    public function sousSysteme(): BelongsTo
    {
        return $this->belongsTo(SousSysteme::class, 'sous_system_id');
    }
}
