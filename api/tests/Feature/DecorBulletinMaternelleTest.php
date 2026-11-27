<?php

namespace Tests\Feature;

use App\Models\Appreciation;
use App\Models\School;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Support\Pdf\BulletinPrimaireGenerator;
use App\Support\Pdf\DecorMaternelle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Demande de la direction : retrouver les bulletins de maternelle illustrés
 * que l'école confectionnait à la main — bandes colorées sur les côtés,
 * arc-en-ciel en tête.
 *
 * Le décor est dessiné par le logiciel puis posé en **fond de page**, pour ne
 * pas toucher au flux d'une grille déjà faite de tableaux imbriqués. Ces cas
 * vérifient surtout les deux choses qui pourraient casser en silence : que
 * mPDF accepte bien la règle `@page`, et que le décor ne déborde pas sur les
 * bulletins qui n'en veulent pas.
 */
class DecorBulletinMaternelleTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->school = School::create([
            'name' => 'Elites Maternelle', 'code' => 'EM', 'type' => 'maternelle', 'is_active' => true,
        ]);
    }

    public function test_chaque_theme_produit_une_image_de_decor(): void
    {
        foreach (DecorMaternelle::THEMES_DESSINES as $theme) {
            $chemin = DecorMaternelle::chemin($theme);

            $this->assertNotNull($chemin, "Le thème {$theme} doit produire une image.");
            $this->assertFileExists($chemin);

            $taille = getimagesize($chemin);
            $this->assertSame('image/png', $taille['mime']);
            $this->assertGreaterThan(400, $taille[0], 'Le décor doit couvrir la largeur de la page.');
        }
    }

    public function test_aucun_et_les_themes_inconnus_ne_produisent_rien(): void
    {
        $this->assertNull(DecorMaternelle::chemin('aucun'));
        $this->assertNull(DecorMaternelle::chemin(null));
        $this->assertNull(DecorMaternelle::chemin('peppa'));
    }

    /** L'image ne dépend que du thème : on ne la regénère pas pour chaque élève. */
    public function test_l_image_est_mise_en_cache(): void
    {
        $premier = DecorMaternelle::chemin('etoiles');
        $empreinte = md5_file($premier);
        $modifieLe = filemtime($premier);

        $second = DecorMaternelle::chemin('etoiles');

        $this->assertSame($premier, $second);
        $this->assertSame($empreinte, md5_file($second));
        $this->assertSame($modifieLe, filemtime($second));
    }

    public function test_la_regle_page_porte_l_image_et_couvre_les_marges(): void
    {
        $css = DecorMaternelle::css(DecorMaternelle::chemin('ballons'));

        $this->assertStringContainsString('@page{background-image:url(', $css);
        // `6` est la seule valeur qui étire le fond sur la page entière,
        // marges comprises — c'est là que vivent les bandes latérales.
        $this->assertStringContainsString('background-image-resize:6', $css);
    }

    public function test_sans_image_la_regle_page_est_vide(): void
    {
        $this->assertSame('', DecorMaternelle::css(null));
        $this->assertSame('', DecorMaternelle::css('/chemin/inexistant.png'));
    }

    /** Le contenu doit se retirer des bandes, sinon le tableau leur passe dessus. */
    public function test_la_marge_reservee_depasse_la_largeur_des_bandes(): void
    {
        $marge = DecorMaternelle::margeLateraleMm();

        $this->assertGreaterThan(10, $marge);
        $this->assertLessThan(30, $marge, "Une marge trop large écraserait la grille d'appréciations.");
    }

    // ── Rendu réel : mPDF accepte-t-il la règle ?

    public function test_le_bulletin_de_maternelle_se_rend_avec_le_decor(): void
    {
        Setting::set($this->school->id, 'decor_bulletin_maternelle', 'etoiles');

        $pdf = (new BulletinPrimaireGenerator)->build($this->donnees('appreciation'));

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_le_bulletin_se_rend_aussi_sans_decor(): void
    {
        Setting::set($this->school->id, 'decor_bulletin_maternelle', 'aucun');

        $pdf = (new BulletinPrimaireGenerator)->build($this->donnees('appreciation'));

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    /**
     * Un bulletin du primaire est noté, pas apprécié : il ne doit pas hériter
     * du décor, même si le réglage de l'établissement en porte un.
     */
    public function test_le_primaire_n_herite_pas_du_decor(): void
    {
        Setting::set($this->school->id, 'decor_bulletin_maternelle', 'crayons');

        $avecDecor = (new BulletinPrimaireGenerator)->build($this->donnees('appreciation'));
        $sansDecor = (new BulletinPrimaireGenerator)->build($this->donnees('note'));

        $this->assertStringStartsWith('%PDF-', $sansDecor);
        // Le fond pèse : un bulletin décoré est sensiblement plus lourd.
        $this->assertGreaterThan(strlen($sansDecor), strlen($avecDecor));
    }

    /**
     * Jeu de données minimal : aucun élève. Il suffit pour ce qui est vérifié
     * ici — que mPDF rende la page et sa règle `@page` — sans traîner toute la
     * fabrique d'une classe notée.
     *
     * @return array<string, mixed>
     */
    private function donnees(string $mode): array
    {
        $annee = \App\Models\AnneeScolaire::firstOrCreate(
            ['school_id' => $this->school->id, 'libelle' => '2026-2027'],
            ['date_debut' => '2026-09-01', 'date_fin' => '2027-07-31', 'is_active' => true],
        );
        $trimestre = Trimestre::firstOrCreate(
            ['annee_scolaire_id' => $annee->id, 'ordre' => 1],
            ['libelle' => 'Trimestre 1', 'date_debut' => '2026-09-01', 'date_fin' => '2026-12-19', 'is_active' => true],
        );
        $classe = \App\Models\Classe::firstOrCreate(
            ['school_id' => $this->school->id, 'nom' => 'Grande Section'],
        );

        return [
            'school' => $this->school,
            'classe' => $classe,
            'trimestre' => $trimestre,
            'annee' => $annee,
            'mode' => $mode,
            'eleves' => [],
            'effectif' => ['garcons' => 0, 'filles' => 0, 'total' => 0],
            'appreciations' => Appreciation::where('school_id', $this->school->id)->get(),
        ];
    }
}
