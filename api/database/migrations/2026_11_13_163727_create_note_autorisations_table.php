<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dérogation ponctuelle : une fois les notes d'une séquence complètes,
     * l'enseignant assigné ne peut plus les ressaisir de lui-même — la
     * direction (admin_ecole/admin_college/censeur_sg) lui ouvre une
     * réautorisation ici, à usage unique, plutôt que de modifier les notes
     * à sa place.
     *
     * Secondaire (classe_matiere_id) et primaire/maternelle
     * (classe_competence_id) partagent cette même table : l'un des deux est
     * renseigné, jamais les deux — {@see \App\Models\NoteAutorisation}.
     */
    public function up(): void
    {
        Schema::create('note_autorisations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classe_matiere_id')->nullable()->constrained('classe_matieres')->cascadeOnDelete();
            $table->foreignId('classe_competence_id')->nullable()->constrained('classe_competences')->cascadeOnDelete();
            $table->foreignId('sequence_id')->constrained('sequences')->cascadeOnDelete();
            $table->foreignId('personnel_id')->constrained('personnels')->cascadeOnDelete();
            $table->foreignId('accordee_par_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('consommee_le')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('note_autorisations');
    }
};
