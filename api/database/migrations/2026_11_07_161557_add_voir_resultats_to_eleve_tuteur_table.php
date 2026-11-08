<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un tuteur peut être retiré de la visibilité des résultats d'un enfant
 * précis (ex. séparation parentale, décision administrative) sans lui
 * retirer l'accès au reste du portail (finance, vie scolaire...) ni couper
 * ce droit pour ses autres enfants — d'où un drapeau sur le lien
 * eleve_tuteur plutôt que sur le compte parent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eleve_tuteur', function (Blueprint $table) {
            $table->boolean('voir_resultats')->default(true)->after('is_principal');
        });
    }

    public function down(): void
    {
        Schema::table('eleve_tuteur', function (Blueprint $table) {
            $table->dropColumn('voir_resultats');
        });
    }
};
