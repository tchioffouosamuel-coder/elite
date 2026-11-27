<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Setting;
use App\Support\Pdf\Concerns\RenduDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Le papier à en-tête des deux établissements porte, sous les mentions
 * ministérielles, une bande sur toute la largeur : l'arrêté (ou
 * l'autorisation) d'ouverture, puis l'adresse et les contacts.
 *
 * Ces données étaient déjà saisissables mais n'étaient imprimées nulle part :
 * les documents générés étaient donc moins complets que le papier qu'ils
 * remplacent. Ces cas figent la bande et, surtout, son absence quand rien
 * n'est renseigné — un établissement qui n'a pas saisi ces champs ne doit pas
 * hériter d'une ligne vide.
 */
class EnTeteBandeauLegalTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = School::create([
            'name' => 'Elites Maternelle et Primaire', 'code' => 'EMP', 'type' => 'primaire', 'is_active' => true,
        ]);
    }

    /** Accès au rendu protégé du trait, sans passer par un PDF complet. */
    private function rendu(): object
    {
        return new class
        {
            use RenduDocument;

            public function bandeau(School $school): string
            {
                return $this->bandeauLegal($school);
            }

            public function enTete(School $school): string
            {
                return $this->enTeteEcole($school);
            }
        };
    }

    public function test_sans_aucune_donnee_la_bande_est_absente(): void
    {
        $this->assertSame('', $this->rendu()->bandeau($this->school));
        $this->assertStringNotContainsString('colspan="3"', $this->rendu()->enTete($this->school));
    }

    public function test_l_arrete_de_creation_est_imprime(): void
    {
        Setting::set($this->school->id, 'numero_arrete_ouverture', 'ARRÊTÉ N° 214/A/501/A/MINEDUB DU 05 SEPTEMBRE 2014');

        $this->assertStringContainsString(
            'ARRÊTÉ N° 214/A/501/A/MINEDUB DU 05 SEPTEMBRE 2014',
            $this->rendu()->bandeau($this->school),
        );
    }

    /**
     * Le secondaire porte une « autorisation d'ouverture » là où l'école de
     * base porte un « arrêté de création » : on imprime celui qui est
     * renseigné, sans présumer du type d'établissement.
     */
    public function test_a_defaut_d_arrete_l_autorisation_prend_le_relais(): void
    {
        Setting::set($this->school->id, 'numero_autorisation_ouverture', 'OPENING ORDER N° 586/MINESEC 22/11/2023');

        $this->assertStringContainsString(
            'OPENING ORDER N° 586/MINESEC 22/11/2023',
            $this->rendu()->bandeau($this->school),
        );
    }

    public function test_adresse_telephone_et_courriel_sont_reunis_sur_une_ligne(): void
    {
        $this->school->update([
            'address' => 'Carrefour Ngaïkada Bertoua, BP 725',
            'phone' => '699784441',
            'email' => 'elitesbertoua2@gmail.com',
        ]);

        $bandeau = $this->rendu()->bandeau($this->school);

        $this->assertStringContainsString(
            'Carrefour Ngaïkada Bertoua, BP 725 — Tél. 699784441 — elitesbertoua2@gmail.com',
            $bandeau,
        );
    }

    /** Un champ vide ne laisse pas de séparateur orphelin (« — — »). */
    public function test_les_champs_vides_ne_laissent_pas_de_separateur_orphelin(): void
    {
        $this->school->update(['address' => 'Bertoua', 'phone' => null, 'email' => null]);

        $bandeau = $this->rendu()->bandeau($this->school);

        $this->assertStringContainsString('Bertoua', $bandeau);
        $this->assertStringNotContainsString('—', $bandeau);
    }

    public function test_la_bande_se_greffe_bien_au_bas_de_l_en_tete(): void
    {
        $this->school->update(['address' => 'Bertoua']);

        $enTete = $this->rendu()->enTete($this->school);

        $this->assertStringContainsString('colspan="3"', $enTete);
        // Sous les trois colonnes, pas au-dessus.
        $this->assertGreaterThan(
            strpos($enTete, 'width:20%'),
            strpos($enTete, 'colspan="3"'),
        );
    }
}
