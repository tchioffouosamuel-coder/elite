<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un élève transféré d'un autre établissement en cours de cursus n'a pas de
 * bulletin chez nous pour l'année précédente : `ecole_precedente` existait
 * déjà (capturé par la préinscription parent) mais sans sa localisation, ni
 * de place pour y reporter moyenne/rang obtenus là-bas — demande client
 * (point 10 et suivant). `moyenne_entree`/`rang_entree` sont purement
 * déclaratifs : ils n'entrent dans aucun calcul de moyenne ou de classement
 * ici, juste un repère affiché sur la fiche.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eleves', function (Blueprint $table) {
            $table->string('lieu_ecole_precedente')->nullable()->after('ecole_precedente');
            $table->decimal('moyenne_entree', 5, 2)->nullable()->after('lieu_ecole_precedente');
            $table->string('rang_entree', 50)->nullable()->after('moyenne_entree');
        });
    }

    public function down(): void
    {
        Schema::table('eleves', function (Blueprint $table) {
            $table->dropColumn(['lieu_ecole_precedente', 'moyenne_entree', 'rang_entree']);
        });
    }
};
