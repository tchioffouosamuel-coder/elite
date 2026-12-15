<?php

namespace Tests\Feature;

use App\Support\Pdf\Concerns\RenduDocument;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Les documents fabriqués en arrière-plan le sont par un worker qui ne partage
 * pas le disque du serveur web : il ne trouvait ni photo, ni logo, ni cachet,
 * et chaque liasse de classe sortait avec des initiales à la place des
 * visages. Faute de volume partagé, l'image est rapatriée par HTTP.
 */
class ImageDistanteRenduTest extends TestCase
{
    private object $rendu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rendu = new class
        {
            use RenduDocument;

            public function chemin(?string $path): ?string
            {
                return $this->cheminImage($path);
            }
        };
    }

    public function test_une_image_absente_du_disque_est_rapatriee(): void
    {
        // L'URL vient de la configuration du disque, pas de `app.url` :
        // `config/filesystems.php` la fige au chargement.
        config(['filesystems.disks.public.url' => 'https://elite.test/storage']);
        Http::fake(['elite.test/*' => Http::response('CONTENU-JPEG', 200)]);

        $fichier = $this->rendu->chemin('eleves/photos/16128.jpg');

        $this->assertNotNull($fichier);
        $this->assertSame('CONTENU-JPEG', file_get_contents($fichier));
    }

    /** Logo et filigrane reviennent à chaque page : une seule requête pour tous. */
    public function test_une_image_nest_rapatriee_quune_fois_par_rendu(): void
    {
        // L'URL vient de la configuration du disque, pas de `app.url` :
        // `config/filesystems.php` la fige au chargement.
        config(['filesystems.disks.public.url' => 'https://elite.test/storage']);
        Http::fake(['elite.test/*' => Http::response('LOGO', 200)]);

        $premier = $this->rendu->chemin('ecoles/999/logo-absent-du-disque.jpg');
        $second = $this->rendu->chemin('ecoles/999/logo-absent-du-disque.jpg');

        $this->assertSame($premier, $second);
        Http::assertSentCount(1);
    }

    /** Une image introuvable n'est pas redemandée, et ne coûte qu'un échec. */
    public function test_un_echec_retombe_sur_le_repli_sans_insister(): void
    {
        // L'URL vient de la configuration du disque, pas de `app.url` :
        // `config/filesystems.php` la fige au chargement.
        config(['filesystems.disks.public.url' => 'https://elite.test/storage']);
        Http::fake(['elite.test/*' => Http::response('', 404)]);

        $this->assertNull($this->rendu->chemin('eleves/photos/absente.jpg'));
        $this->assertNull($this->rendu->chemin('eleves/photos/absente.jpg'));

        Http::assertSentCount(1);
    }

    /**
     * Derrière un proxy qui termine le TLS sans l'annoncer, Laravel compose un
     * `http://hôte:443/...` que nginx refuse par un 400. Sans correction, le
     * rapatriement échouerait toujours — et en silence.
     */
    public function test_le_port_443_en_clair_est_corrige_en_https(): void
    {
        config(['filesystems.disks.public.url' => 'http://elite.test:443/storage']);
        Http::fake(['*' => Http::response('OK', 200)]);

        $this->rendu->chemin('ecoles/999/logo-absent-du-disque.jpg');

        Http::assertSent(fn ($requete) => str_starts_with($requete->url(), 'https://elite.test/')
            && ! str_contains($requete->url(), ':443'));
    }

    /** Un fichier bien présent sur le disque ne déclenche aucune requête. */
    public function test_le_disque_local_prime_sur_le_reseau(): void
    {
        Http::fake();
        $relatif = 'tests/image-locale.txt';
        $absolu = storage_path('app/public/'.$relatif);
        @mkdir(dirname($absolu), 0777, true);
        file_put_contents($absolu, 'local');

        try {
            $this->assertSame($absolu, $this->rendu->chemin($relatif));
            Http::assertNothingSent();
        } finally {
            @unlink($absolu);
        }
    }

    public function test_un_chemin_vide_ne_cherche_rien(): void
    {
        Http::fake();

        $this->assertNull($this->rendu->chemin(null));
        $this->assertNull($this->rendu->chemin(''));
        Http::assertNothingSent();
    }
}
