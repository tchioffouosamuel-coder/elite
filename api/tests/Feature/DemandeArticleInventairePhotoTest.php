<?php

namespace Tests\Feature;

use App\Models\DemandeArticleInventaire;
use App\Models\Personnel;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Une demande de matériel/besoin signalé par le personnel peut désormais
 * porter une photo à l'appui — demande client : « should be written, snap
 * and add into the platform for validation ».
 */
class DemandeArticleInventairePhotoTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_personnel_peut_joindre_une_photo_a_sa_demande(): void
    {
        Storage::fake('public');

        $school = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $user = User::create([
            'name' => 'Agent', 'email' => 'agent.demande@test.local', 'password' => 'password',
            'school_id' => $school->id, 'is_active' => true,
        ]);
        Personnel::create([
            'school_id' => $school->id, 'user_id' => $user->id,
            'nom_complet' => 'Agent Demande', 'matricule' => 'AG-001',
        ]);

        $photo = UploadedFile::fake()->image('materiel.jpg');

        $reponse = $this->actingAs($user, 'sanctum')
            ->post('/api/v1/mon-espace/inventaire/demandes', [
                'nom' => 'Chaise de bureau',
                'categorie' => 'mobilier',
                'quantite' => 1,
                'photo' => $photo,
            ])
            ->assertCreated();

        $demande = DemandeArticleInventaire::firstOrFail();
        $this->assertNotNull($demande->photo_path);
        Storage::disk('public')->assertExists($demande->photo_path);
        $this->assertSame($demande->photo_path, $reponse->json('data.photo_path'));
    }

    public function test_la_demande_reste_valide_sans_photo(): void
    {
        $school = School::create(['name' => 'Elites Tech 2', 'code' => 'ET2', 'type' => 'secondaire', 'is_active' => true]);
        $user = User::create([
            'name' => 'Agent 2', 'email' => 'agent2.demande@test.local', 'password' => 'password',
            'school_id' => $school->id, 'is_active' => true,
        ]);
        Personnel::create([
            'school_id' => $school->id, 'user_id' => $user->id,
            'nom_complet' => 'Agent Sans Photo', 'matricule' => 'AG-002',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/mon-espace/inventaire/demandes', [
                'nom' => 'Tableau blanc',
                'categorie' => 'pedagogique',
                'quantite' => 2,
            ])
            ->assertCreated()
            ->assertJsonPath('data.photo_path', null);
    }
}
