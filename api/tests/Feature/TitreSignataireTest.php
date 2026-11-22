<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Setting;
use App\Support\TitreSignataire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TitreSignataireTest extends TestCase
{
    use RefreshDatabase;

    private function ecole(string $type): School
    {
        return School::create(['name' => 'Test '.$type, 'code' => strtoupper($type), 'type' => $type]);
    }

    public function test_la_directrice_signe_en_maternelle_et_au_primaire(): void
    {
        foreach (['maternelle', 'primaire'] as $type) {
            $school = $this->ecole($type);
            $this->assertSame('La Directrice', TitreSignataire::fr($school));
            $this->assertSame('The Head Teacher', TitreSignataire::en($school));
            $this->assertSame('Head Teacher', TitreSignataire::en($school, false));
        }
    }

    public function test_le_chef_detablissement_signe_au_secondaire(): void
    {
        $school = $this->ecole('secondaire');
        $this->assertSame("Le Chef d'Établissement", TitreSignataire::fr($school));
        $this->assertSame('The Principal', TitreSignataire::en($school));
    }

    public function test_le_titre_choisi_dans_les_reglages_prime(): void
    {
        $school = $this->ecole('primaire');
        Setting::set($school->id, 'chef_etablissement_titre', 'Le Directeur');

        $this->assertSame('Le Directeur', TitreSignataire::fr($school));
    }

    public function test_lancien_defaut_du_catalogue_ne_prime_pas_au_primaire(): void
    {
        $school = $this->ecole('primaire');
        Setting::set($school->id, 'chef_etablissement_titre', "Le Chef d'Établissement");

        $this->assertSame('La Directrice', TitreSignataire::fr($school));
    }
}
