<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dérogation ponctuelle à usage unique : une fois accordée par la direction,
 * elle laisse l'enseignant assigné ressaisir les notes d'une séquence déjà
 * complète — {@see NoteService::peutModifierSequence()} au secondaire,
 * {@see NotePrimaireService::peutModifierSequence()} au primaire/maternelle
 * — puis se consomme dès cette ressaisie (`consommerAutorisation()`).
 *
 * `classe_matiere_id` (secondaire) et `classe_competence_id`
 * (primaire/maternelle) sont mutuellement exclusifs : une dérogation porte
 * sur l'un ou l'autre, jamais les deux.
 */
class NoteAutorisation extends Model
{
    protected $fillable = ['classe_matiere_id', 'classe_competence_id', 'sequence_id', 'personnel_id', 'accordee_par_id', 'consommee_le'];

    protected function casts(): array
    {
        return ['consommee_le' => 'datetime'];
    }

    public function classeMatiere(): BelongsTo
    {
        return $this->belongsTo(ClasseMatiere::class);
    }

    public function classeCompetence(): BelongsTo
    {
        return $this->belongsTo(ClasseCompetence::class);
    }

    public function sequence(): BelongsTo
    {
        return $this->belongsTo(Sequence::class);
    }

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class);
    }

    public function accordeePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accordee_par_id');
    }
}
