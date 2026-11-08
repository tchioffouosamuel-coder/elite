<?php

namespace Tests\Feature;

use App\Models\BulletinPaie;
use App\Models\Personnel;
use App\Models\Remuneration;
use App\Models\School;
use App\Models\User;
use App\Services\PaieService;
use Database\Seeders\PlanComptableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Libre-service paie : un agent voit ses propres bulletins arrêtés, jamais
 * ceux d'un collègue, et jamais un brouillon — demande client : « Staff
 * should be able to see their monthly pay according to defined details ».
 */
class PersonnelPaieEspaceTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        config(['paie.bareme' => 'legal']);
        $this->seed(PlanComptableSeeder::class);

        $this->school = School::create(['name' => 'Elites Tech', 'code' => 'EBT', 'type' => 'secondaire', 'is_active' => true]);
    }

    private function agentAvecCompte(string $nom): array
    {
        $personnel = Personnel::create([
            'school_id' => $this->school->id, 'nom_complet' => $nom, 'sexe' => 'F', 'statut' => 'actif',
        ]);
        Remuneration::create([
            'school_id' => $this->school->id, 'personnel_id' => $personnel->id,
            'date_effet' => '2024-01-01', 'salaire_base' => 42000,
        ]);
        $user = User::create([
            'name' => $nom, 'email' => strtolower(str_replace(' ', '.', $nom)).'@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $personnel->update(['user_id' => $user->id]);

        return [$personnel, $user];
    }

    public function test_un_agent_ne_voit_que_ses_propres_bulletins_arretes(): void
    {
        [$agent, $userAgent] = $this->agentAvecCompte('AGENT UN');
        [, $userAutre] = $this->agentAvecCompte('AGENT DEUX');

        $service = app(PaieService::class);
        $brouillon = $service->preparer($agent, 2024, 3);
        $arrete = $service->preparer($agent, 2024, 4);
        $service->arreter($arrete);

        $reponse = $this->actingAs($userAgent, 'sanctum')
            ->getJson('/api/v1/mon-espace/paie')
            ->assertOk();

        $ids = collect($reponse->json('data'))->pluck('id')->all();
        $this->assertSame([$arrete->id], $ids);
        $this->assertNotContains($brouillon->id, $ids);

        // Un autre agent de l'école n'y voit rien du tout.
        $this->actingAs($userAutre, 'sanctum')
            ->getJson('/api/v1/mon-espace/paie')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_un_agent_ne_peut_pas_telecharger_le_bulletin_dun_collegue(): void
    {
        [$agent, ] = $this->agentAvecCompte('AGENT TROIS');
        [, $userAutre] = $this->agentAvecCompte('AGENT QUATRE');

        $service = app(PaieService::class);
        $bulletin = $service->preparer($agent, 2024, 4);
        $service->arreter($bulletin);

        $this->actingAs($userAutre, 'sanctum')
            ->get("/api/v1/mon-espace/paie/{$bulletin->id}/pdf")
            ->assertNotFound();
    }

    public function test_un_brouillon_nest_pas_telechargeable_en_libre_service(): void
    {
        [$agent, $userAgent] = $this->agentAvecCompte('AGENT CINQ');

        $brouillon = app(PaieService::class)->preparer($agent, 2024, 4);

        $this->actingAs($userAgent, 'sanctum')
            ->get("/api/v1/mon-espace/paie/{$brouillon->id}/pdf")
            ->assertNotFound();
    }
}
