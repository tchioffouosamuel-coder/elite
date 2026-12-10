<?php

use App\Console\Commands\PurgerDocumentsGeneres;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documents produits en arrière-plan, et le fichier lui-même.
 *
 * Une liasse de bulletins demande une trentaine de secondes à mPDF pour une
 * classe de cinquante-quatre élèves. Tenue dans une requête HTTP, elle
 * occupait un worker tout ce temps, dépassait le délai de la passerelle, et
 * la sonde de vivacité finissait par prendre le conteneur pour mort — toute
 * l'école perdait l'application le temps qu'un pod revienne. La demande est
 * donc découplée du rendu : l'écran reçoit un identifiant tout de suite, et
 * le fichier se fabrique derrière.
 *
 * Le contenu est stocké en base plutôt que sur disque. Les pods n'ont pas de
 * volume commun : un fichier écrit par le processus qui l'a produit serait
 * illisible depuis le pod web qui doit le servir. Une liasse pèse environ un
 * mégaoctet, et {@see PurgerDocumentsGeneres} les
 * efface passé leur date d'expiration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents_generes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('demande_par')->nullable()->constrained('users')->nullOnDelete();

            $table->string('type', 60);
            $table->string('libelle');
            $table->string('nom_fichier');

            /*
             * Empreinte de ce qui est demandé (type, classe, trimestre, élèves).
             * Deux demandes identiques dont le fichier est encore valide
             * partagent le même document : rouvrir une liasse ne la refabrique
             * pas, c'est tout l'intérêt de la garder.
             */
            $table->string('empreinte', 64)->index();

            $table->string('statut', 20)->default('en_attente');
            $table->unsignedTinyInteger('progression')->default(0);
            $table->text('erreur')->nullable();

            // `longBlob` et non `binary` : une liasse dépasse les 64 Ko d'un
            // blob ordinaire, et peut atteindre quelques mégaoctets.
            $table->binary('contenu')->nullable();
            $table->unsignedInteger('taille')->nullable();

            $table->timestamp('pret_le')->nullable();
            $table->timestamp('expire_le')->nullable()->index();
            $table->timestamps();

            $table->index(['school_id', 'statut']);
        });

        // Laravel écrit `blob` pour `binary()` ; une liasse ne tient pas dans
        // les 64 Ko que cela réserve sous MySQL.
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            Schema::getConnection()->statement('ALTER TABLE documents_generes MODIFY contenu LONGBLOB NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('documents_generes');
    }
};
