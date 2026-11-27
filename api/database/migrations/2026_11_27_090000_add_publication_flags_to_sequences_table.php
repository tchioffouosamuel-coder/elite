<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ce que les familles voient d'une séquence, séparé de ce que le personnel
 * peut y saisir.
 *
 * `saisie_ouverte` gouvernait les deux jusqu'ici : les notes d'une séquence
 * apparaissaient dans l'espace parents dès qu'elles existaient, et le
 * classement avec. La direction veut pouvoir montrer ou cacher l'un et
 * l'autre séquence par séquence — typiquement laisser les notes visibles
 * mais retenir le classement jusqu'au conseil.
 *
 * Deux drapeaux distincts plutôt qu'un seul : une note est un fait sur
 * l'enfant, un rang est une comparaison aux autres. Les établissements ne
 * les ouvrent pas au même moment.
 *
 * `true` par défaut, comme `saisie_ouverte` — l'existant continue de
 * s'afficher exactement comme avant la migration, et c'est la fermeture qui
 * devient un geste explicite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sequences', function (Blueprint $table) {
            $table->boolean('notes_publiees')->default(true)->after('saisie_ouverte');
            $table->boolean('classement_publie')->default(true)->after('notes_publiees');
        });
    }

    public function down(): void
    {
        Schema::table('sequences', function (Blueprint $table) {
            $table->dropColumn(['notes_publiees', 'classement_publie']);
        });
    }
};
