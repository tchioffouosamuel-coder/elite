<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Une photo à l'appui de la demande (matériel reçu, prêt, besoin signalé) —
 * demande client : « should be written, snap and add into the platform for
 * validation ». Facultative : le texte seul reste valable, la photo est un
 * complément de preuve pour qui valide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demandes_articles_inventaire', function (Blueprint $table) {
            $table->string('photo_path')->nullable()->after('donnees');
        });
    }

    public function down(): void
    {
        Schema::table('demandes_articles_inventaire', function (Blueprint $table) {
            $table->dropColumn('photo_path');
        });
    }
};
