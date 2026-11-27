<?php

use App\Models\DesktopProvisioningEcole;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Même geste qu'au 2026_10_08 pour `saisie_ouverte` : les séquences
     * étaient déjà synchronisées avant l'ajout de `notes_publiees` et
     * `classement_publie` au registre ({@see \App\Support\Sync\RegistreSync}).
     * Le delta se fait sur `updated_at` — une séquence inchangée côté
     * serveur ne repartirait donc jamais, et les postes existants
     * resteraient sans ces deux colonnes. Remettre le curseur à zéro force
     * un reclonage complet.
     */
    public function up(): void
    {
        if (! config('sync.local_replica')) {
            return;
        }

        DesktopProvisioningEcole::query()->update(['curseur_sync' => null]);
    }

    public function down(): void
    {
        //
    }
};
