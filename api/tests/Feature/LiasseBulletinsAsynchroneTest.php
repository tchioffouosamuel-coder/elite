<?php

namespace Tests\Feature;

use App\Jobs\GenererLiasseBulletins;
use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\ClasseMatiere;
use App\Models\DocumentGenere;
use App\Models\Eleve;
use App\Models\FonctionReferentiel;
use App\Models\Matiere;
use App\Models\Note;
use App\Models\Personnel;
use App\Models\School;
use App\Models\Sequence;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\BulletinPrimaireService;
use App\Services\BulletinService;
use App\Support\CataloguePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * La liasse se demande, se fabrique à part, et se retire par un lien signé.
 *
 * Tenue dans la requête, une classe de cinquante élèves dépassait le délai de
 * la passerelle et faisait tuer le conteneur par sa sonde de vivacité : toute
 * l'école perdait l'application le temps qu'un pod revienne.
 */
class LiasseBulletinsAsynchroneTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Classe $classe;

    private Trimestre $trimestre;

    private Sequence $sequence;

    private User $admin;

    private Eleve $eleve;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->school = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
        $annee = AnneeScolaire::create(['school_id' => $this->school->id, 'libelle' => '2026-2027',
            'date_debut' => '2026-09-01', 'date_fin' => '2027-07-31', 'is_active' => true]);
        $this->trimestre = Trimestre::create(['annee_scolaire_id' => $annee->id, 'libelle' => 'Trimestre 1',
            'ordre' => 1, 'date_debut' => '2026-09-01', 'date_fin' => '2026-12-18', 'is_active' => true]);
        $this->sequence = Sequence::create(['trimestre_id' => $this->trimestre->id, 'libelle' => 'Séquence 1', 'ordre' => 1]);

        $this->classe = Classe::create(['school_id' => $this->school->id, 'nom' => 'FORM 4']);

        $this->admin = User::create(['name' => 'Root', 'email' => 'root@test.local', 'password' => 'password',
            'school_id' => $this->school->id, 'is_active' => true]);
        $this->admin->assignRole('super_admin');

        $fonction = FonctionReferentiel::firstOrCreate(['school_id' => $this->school->id, 'label_fr' => 'Enseignant']);
        $prof = Personnel::create(['school_id' => $this->school->id, 'nom_complet' => 'PROF UN',
            'fonction_id' => $fonction->id, 'statut' => 'actif']);
        $matiere = Matiere::create(['school_id' => $this->school->id, 'nom' => 'Mathématiques', 'statut' => 'actif']);
        $cm = ClasseMatiere::create(['classe_id' => $this->classe->id, 'matiere_id' => $matiere->id,
            'personnel_id' => $prof->id, 'statut' => 'actif', 'coefficient' => 2]);

        $this->eleve = $this->inscrireAnneeActive(Eleve::create([
            'school_id' => $this->school->id, 'classe_id' => $this->classe->id,
            'nom_complet' => 'NGONO MARIE', 'matricule' => 'E-1', 'sexe' => 'F', 'statut' => 'actif',
        ]));

        Note::create(['eleve_id' => $this->eleve->id, 'classe_matiere_id' => $cm->id,
            'sequence_id' => $this->sequence->id, 'composante' => 'unique', 'valeur' => 14]);
    }

    private function demander(array $parametres = []): TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/classes/{$this->classe->id}/bulletins/demander", [
                'trimestre_id' => $this->trimestre->id,
            ] + $parametres);
    }

    private function demanderPrimaire(array $parametres = []): TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/classes/{$this->classe->id}/bulletins-primaire/demander", [
                'trimestre_id' => $this->trimestre->id,
            ] + $parametres);
    }

    /** La requête rend la main tout de suite : elle met en file, elle ne compose pas. */
    public function test_la_demande_met_un_travail_en_file_sans_generer(): void
    {
        Queue::fake();

        $this->demander()
            ->assertOk()
            ->assertJsonPath('data.statut', DocumentGenere::EN_ATTENTE)
            ->assertJsonPath('data.lien', null);

        Queue::assertPushed(GenererLiasseBulletins::class, 1);
        $this->assertSame(1, DocumentGenere::count());
        $this->assertNull(DocumentGenere::first()->contenu);
    }

    /**
     * Un double clic ne met pas deux liasses de trente secondes dans la file :
     * la seconde demande suit la première.
     */
    public function test_une_demande_identique_ne_relance_rien(): void
    {
        Queue::fake();

        $premier = $this->demander()->json('data.id');
        $second = $this->demander()->json('data.id');

        $this->assertSame($premier, $second);
        Queue::assertPushed(GenererLiasseBulletins::class, 1);
    }

    /** Le travail compose la liasse et la range ; le lien n'apparaît qu'ensuite. */
    public function test_le_travail_produit_le_pdf_et_ouvre_le_lien(): void
    {
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        $document = DocumentGenere::findOrFail($id);
        $this->assertSame(DocumentGenere::PRET, $document->statut);
        $this->assertStringStartsWith('%PDF', (string) $document->contenu);

        $etat = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/documents-generes/{$id}")
            ->assertOk()
            ->assertJsonPath('data.statut', DocumentGenere::PRET)
            ->json('data');

        $this->assertNotNull($etat['lien']);

        // Le lien signé se suffit à lui-même : aucun jeton d'authentification.
        $reponse = $this->get($etat['lien']);
        $reponse->assertOk();
        $this->assertStringStartsWith('%PDF', $reponse->getContent());
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
    }

    /**
     * Une liasse déjà prête n'est plus resservie : on en refabrique une.
     *
     * Elle l'était tant que les notes n'avaient pas bougé, ce qui épargnait
     * trente secondes à qui rouvrait les mêmes bulletins. Mais une mise en
     * page corrigée, un logo changé, une photo ajoutée ne déplacent pas
     * l'empreinte — et l'école recevait l'ancienne liasse sans comprendre
     * pourquoi sa correction n'apparaissait pas.
     */
    public function test_une_liasse_prete_est_refabriquee(): void
    {
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        Queue::fake();

        $nouveau = $this->demander()->assertOk()->json('data.id');

        $this->assertNotSame($id, $nouveau);
        Queue::assertPushed(GenererLiasseBulletins::class);
    }

    /**
     * Le double clic reste tenu en respect : une génération identique déjà en
     * file n'est pas doublée, l'écran suit celle-là.
     */
    public function test_une_generation_en_cours_nest_pas_doublee(): void
    {
        Queue::fake();

        $premier = $this->demander()->assertOk()->json('data.id');
        $second = $this->demander()->assertOk()->json('data.id');

        $this->assertSame($premier, $second);
        Queue::assertPushed(GenererLiasseBulletins::class, 1);
    }

    /** Une note corrigée change l'empreinte : la liasse d'avant n'est pas resservie. */
    public function test_une_note_modifiee_fait_refabriquer_la_liasse(): void
    {
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        Note::where('eleve_id', $this->eleve->id)->update(['valeur' => 18, 'updated_at' => now()->addMinute()]);

        Queue::fake();

        $this->demander()
            ->assertOk()
            ->assertJsonPath('data.statut', DocumentGenere::EN_ATTENTE);

        Queue::assertPushed(GenererLiasseBulletins::class, 1);
        $this->assertNotSame($id, DocumentGenere::where('statut', DocumentGenere::EN_ATTENTE)->first()->id);
    }

    /**
     * Le lien remis au navigateur part en https, meme quand l'application
     * croit la requete en clair.
     *
     * C'est le cas en production : le proxy termine le TLS sans l'annoncer,
     * Laravel garde le port 443 avec un schema http, et composait un
     * `http://hote:443/...` que nginx refuse par un 400.
     */
    public function test_le_lien_part_en_https_derriere_un_proxy_muet(): void
    {
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        // La forme exacte de la production : http sur le port 443.
        $lien = $this->actingAs($this->admin, 'sanctum')
            ->getJson("http://elites.example.test:443/api/v1/documents-generes/{$id}")
            ->assertOk()
            ->json('data.lien');

        $this->assertStringStartsWith('https://elites.example.test/api/v1/', $lien);
        $this->assertStringNotContainsString(':443', $lien);
    }

    /**
     * La signature ne porte que sur le chemin : elle survit a un schema ou un
     * hote reecrits en route. Signee en absolu, elle dependait d'une valeur
     * que le serveur ne maitrise pas.
     */
    public function test_la_signature_survit_a_un_hote_reecrit(): void
    {
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        // Lien compose sous un hote, puis retire sous un autre.
        $lien = $this->actingAs($this->admin, 'sanctum')
            ->getJson("http://elites.example.test:443/api/v1/documents-generes/{$id}")
            ->json('data.lien');

        $chemin = '/'.ltrim((string) parse_url($lien, PHP_URL_PATH), '/')
            .'?'.parse_url($lien, PHP_URL_QUERY);

        $reponse = $this->get($chemin);
        $reponse->assertOk();
        $this->assertStringStartsWith('%PDF', $reponse->getContent());
    }

    /** Sans signature valable, le fichier ne se retire pas. */
    public function test_le_fichier_exige_une_signature(): void
    {
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        $this->get("/api/v1/documents-generes/{$id}/fichier")->assertForbidden();
    }

    /** Un travail qui meurt le dit, plutôt que de laisser l'écran attendre sans fin. */
    public function test_un_echec_est_rapporte_a_l_ecran(): void
    {
        Queue::fake();
        $id = $this->demander()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, false))
            ->failed(new \RuntimeException('mPDF a rendu l\'âme'));

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/documents-generes/{$id}")
            ->assertOk()
            ->assertJsonPath('data.statut', DocumentGenere::ECHOUE)
            // Le message brut reste en base pour le diagnostic, pas à l'écran.
            ->assertJsonPath('data.lien', null);

        $this->assertStringContainsString('mPDF', DocumentGenere::findOrFail($id)->erreur);
    }

    /**
     * Le primaire a sa propre route, et donc son propre test.
     *
     * Elle n'en avait aucun, et appelait une méthode qui n'existait pas : la
     * suite passait au vert pendant que l'école recevait un 500. Les deux
     * sous-systèmes partagent le service de liasse, mais pas leur contrôleur.
     */
    public function test_la_demande_du_primaire_met_aussi_un_travail_en_file(): void
    {
        Queue::fake();

        $this->demanderPrimaire()
            ->assertOk()
            ->assertJsonPath('data.statut', DocumentGenere::EN_ATTENTE);

        Queue::assertPushed(GenererLiasseBulletins::class, 1);
        // Le type ne remonte pas à l'écran, qui n'en a que faire ; il
        // distingue en revanche les deux liasses en base.
        $this->assertSame('bulletins-primaire', DocumentGenere::sole()->type);
    }

    /** Et son travail compose bien un PDF, pas seulement un identifiant. */
    public function test_le_travail_du_primaire_produit_le_pdf(): void
    {
        $id = $this->demanderPrimaire()->json('data.id');

        (new GenererLiasseBulletins($id, $this->classe->id, $this->trimestre->id, true))
            ->handle(app(BulletinService::class), app(BulletinPrimaireService::class));

        $document = DocumentGenere::findOrFail($id);
        $this->assertSame(DocumentGenere::PRET, $document->statut, (string) $document->erreur);
        $this->assertStringStartsWith('%PDF', (string) $document->contenu);
    }

    /**
     * Les deux sous-systèmes ne se mélangent pas : demander la liasse du
     * primaire puis celle du secondaire donne deux documents distincts.
     */
    public function test_les_deux_sous_systemes_ne_partagent_pas_leur_liasse(): void
    {
        Queue::fake();

        $this->assertNotSame(
            $this->demanderPrimaire()->json('data.id'),
            $this->demander()->json('data.id'),
        );

        Queue::assertPushed(GenererLiasseBulletins::class, 2);
    }

    /** Un document d'une autre école ne se consulte pas. */
    public function test_un_document_hors_perimetre_est_invisible(): void
    {
        Queue::fake();
        $id = $this->demander()->json('data.id');

        $autre = School::create(['name' => 'Autre', 'code' => 'AU', 'type' => 'secondaire', 'is_active' => true]);
        $intrus = User::create(['name' => 'Intrus', 'email' => 'intrus@test.local', 'password' => 'password',
            'school_id' => $autre->id, 'is_active' => true]);
        $intrus->assignRole('super_admin');

        $this->actingAs($intrus, 'sanctum')
            ->withHeader('X-School-Id', (string) $autre->id)
            ->getJson("/api/v1/documents-generes/{$id}")
            ->assertNotFound();
    }
}
