<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * La production porte déjà ce changement, appliqué sous un autre nom
         * de migration : sa table `migrations` compte 57 lignes absentes de
         * ce dépôt (imports `seed_smapp_*`, migrations renommées depuis), et
         * celle-ci n'y figure pas. Sans cette garde, le prochain `migrate` la
         * rejouerait et échouerait sur un objet existant, emportant avec lui
         * toutes les migrations suivantes.
         */
        if (Schema::hasTable('sous_systemes')) {
            return;
        }

        Schema::create('sous_systemes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code'); // ex: FR, EN, BI
            $table->string('nom'); // ex: Francophone, Anglophone, Bilingue
            $table->text('description')->nullable();
            $table->unsignedInteger('ordre')->default(0);
            $table->timestamps();
            $table->unique(['school_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sous_systemes');
    }
};
