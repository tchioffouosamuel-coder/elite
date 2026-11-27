<?php

namespace Tests\Feature;

use App\Models\Classe;
use App\Models\ClasseCompetence;
use App\Models\Competence;
use App\Models\FonctionReferentiel;
use App\Models\Personnel;
use App\Models\School;
use App\Models\User;
use App\Services\NotePrimaireService;
use App\Support\CataloguePermissions;
use App\Support\FonctionRoles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Le cas signalé par la direction : une assistante de direction des trois
 * écoles, enseignante par ailleurs, « rattachée aux trois écoles » mais qui
 * ne voit la scolarité que du primaire.
 *
 * Deux filtres se superposent sans se montrer à l'écran, et seul le second
 * explique le symptôme :
 *
 * 1. le **périmètre école** (`User::ecolesAccessibles()`) ;
 * 2. le **bornage par classes** (`Perimetre::estBorne()`), qui ne regarde que
 *    la fonction de l'agent — donc s'applique dans TOUTES ses écoles.
 *
 * Ces cas figent les deux, et le rendu de `compte:perimetre`, qui est ce
 * qu'on lance sur le serveur pour trancher lequel bloque.
 */
class PerimetreCompteMultiEcolesTest extends TestCase
{
    use RefreshDatabase;

    private School $maternelle;

    private School $primaire;

    private School $secondaire;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (CataloguePermissions::codes() as $code) {
            Permission::firstOrCreate(['name' => $code, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->maternelle = School::create(['name' => 'Elites Maternelle', 'code' => 'EM', 'type' => 'maternelle', 'is_active' => true]);
        $this->primaire = School::create(['name' => 'Elites Primaire', 'code' => 'EP', 'type' => 'primaire', 'is_active' => true]);
        $this->secondaire = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
    }

    /**
     * @param  list<School>  $ecolesSupplementaires
     */
    private function agent(string $labelFonction, ?string $role, array $ecolesSupplementaires = []): User
    {
        $fonction = FonctionReferentiel::create([
            'school_id' => $this->primaire->id,
            'label_fr' => $labelFonction,
        ]);
        $fonction->synchroniserPermissions($role ? RolePermissionSeeder::permissionsDuRole($role) : []);

        $user = User::create([
            'name' => 'NGOSSIBA ODESTINE', 'email' => 'odestine@elites.test', 'password' => 'password',
            'school_id' => $this->primaire->id, 'is_active' => true,
        ]);

        Personnel::create([
            'school_id' => $this->primaire->id,
            'user_id' => $user->id,
            'fonction_id' => $fonction->id,
            'nom_complet' => 'NGOSSIBA ODESTINE',
            'sexe' => 'F',
            'statut' => 'actif',
        ]);

        $user->schools()->sync(collect($ecolesSupplementaires)->pluck('id'));

        return $user->fresh();
    }

    public function test_sans_ecoles_supplementaires_le_compte_ne_voit_que_son_ecole_principale(): void
    {
        $agent = $this->agent('Assistante de direction', null);

        $this->assertSame(['Elites Primaire'], $agent->ecolesAccessibles()->pluck('name')->all());
    }

    public function test_les_ecoles_attribuees_ouvrent_le_perimetre_des_trois_etablissements(): void
    {
        $agent = $this->agent('Assistante de direction', null, [$this->maternelle, $this->secondaire]);

        $this->assertEqualsCanonicalizing(
            ['Elites Maternelle', 'Elites Primaire', 'Elites Tech'],
            $agent->ecolesAccessibles()->pluck('name')->all(),
        );
    }

    /**
     * Le cœur du problème : attribuer les trois écoles ne suffit pas tant que
     * la fonction est « Enseignante ». Le bornage ne connaît pas les écoles —
     * il ramène le compte à ses seules classes, qui vivent dans une seule
     * d'entre elles.
     */
    public function test_une_enseignante_reste_bornee_a_ses_classes_malgre_les_trois_ecoles(): void
    {
        $agent = $this->agent('Enseignante', 'enseignant', [$this->maternelle, $this->secondaire]);
        $saClasse = Classe::create(['school_id' => $this->primaire->id, 'nom' => 'CM2']);
        $saClasse->update(['titulaire_id' => $agent->personnel->id]);
        Classe::create(['school_id' => $this->secondaire->id, 'nom' => 'Form 1']);

        $this->assertCount(3, $agent->ecolesAccessibles());
        $this->assertTrue($agent->perimetre()->estBorne());
        $this->assertSame([$saClasse->id], $agent->perimetre()->classes());
    }

    /** Une fonction de direction n'est pas bornée : les trois écoles s'ouvrent réellement. */
    public function test_une_fonction_non_bornee_voit_toutes_les_classes_des_trois_ecoles(): void
    {
        $agent = $this->agent('Assistante de direction', null, [$this->maternelle, $this->secondaire]);

        $this->assertFalse($agent->perimetre()->estBorne());
        $this->assertNull($agent->perimetre()->classes());
    }

    /**
     * « Assistante de direction » doit être reconnue du référentiel, sans
     * quoi le groupe de privilèges par défaut reste vide et la fonction
     * n'ouvre rien — le poste paraît alors inutilisable, et la tentation est
     * de remettre l'agent « Enseignante », ce qui le borne à nouveau.
     */
    public function test_la_fonction_assistante_de_direction_herite_du_groupe_econome(): void
    {
        $this->assertSame('econome', FonctionRoles::role('Assistante de direction'));
        $this->assertSame('econome', FonctionRoles::role('ASSISTANT DE DIRECTION'));

        $agent = $this->agent('Assistante de direction', FonctionRoles::role('Assistante de direction'), [$this->maternelle, $this->secondaire]);

        $this->assertTrue($agent->aLaPermission('finance.view'));
        $this->assertFalse($agent->perimetre()->estBorne());
        $this->assertFalse($agent->estEnseignant());
    }

    /**
     * Elle garde pourtant la saisie des notes de la classe dont elle est
     * titulaire : c'est le titulariat qui l'ouvre, pas l'étiquette de la
     * fonction. C'est ce qui rend le changement de fonction sans perte.
     */
    public function test_assistante_de_direction_titulaire_saisit_toujours_les_notes_de_sa_classe(): void
    {
        $agent = $this->agent('Assistante de direction', 'econome', [$this->maternelle, $this->secondaire]);
        $saClasse = Classe::create([
            'school_id' => $this->primaire->id, 'nom' => 'CM2', 'titulaire_id' => $agent->personnel->id,
        ]);
        $competence = Competence::create(['school_id' => $this->primaire->id, 'label_fr' => 'Langue', 'statut' => 'actif']);
        $attribution = ClasseCompetence::create([
            'classe_id' => $saClasse->id, 'competence_id' => $competence->id, 'notation' => 20, 'statut' => 'actif',
        ]);

        $this->assertTrue(app(NotePrimaireService::class)->estEnseignantAssigne($agent, $attribution));
    }

    public function test_la_commande_nomme_le_bornage_comme_cause_du_blocage(): void
    {
        $agent = $this->agent('Enseignante', 'enseignant', [$this->maternelle, $this->secondaire]);
        Classe::create(['school_id' => $this->primaire->id, 'nom' => 'CM2', 'titulaire_id' => $agent->personnel->id]);

        $sortie = $this->lancer('NGOSSIBA');

        // Les trois écoles sont bien ouvertes — ce n'est donc pas là que ça coince…
        $this->assertStringContainsString('Elites Maternelle', $sortie);
        $this->assertStringContainsString('Elites Tech', $sortie);
        // … mais sur le bornage, que la commande nomme et explique.
        $this->assertStringContainsString('Borné', $sortie);
        $this->assertStringContainsString('CM2', $sortie);
        $this->assertStringContainsString('les ajouter ne suffira pas', $sortie);
    }

    public function test_la_commande_signale_une_ecole_manquante_au_rattachement(): void
    {
        $this->agent('Assistante de direction', null);

        $sortie = $this->lancer('odestine@elites.test');

        $this->assertStringContainsString('Attribuer des écoles', $sortie);
        $this->assertStringNotContainsString('Borné', $sortie);
    }

    /** Une école désactivée disparaît du périmètre sans bruit : la commande le dit. */
    public function test_la_commande_signale_une_ecole_desactivee(): void
    {
        $this->agent('Assistante de direction', null, [$this->maternelle, $this->secondaire]);
        $this->secondaire->update(['is_active' => false]);

        $sortie = $this->lancer('NGOSSIBA');

        $this->assertStringContainsString('école désactivée', $sortie);
        $this->assertStringContainsString('Elites Tech', $sortie);
    }

    public function test_la_commande_echoue_proprement_sur_un_compte_introuvable(): void
    {
        $this->artisan('compte:perimetre', ['recherche' => 'personne'])->assertFailed();
    }

    /**
     * `Artisan::call()` plutôt que `$this->artisan()` : on veut lire la
     * sortie entière d'un bloc, pas la faire correspondre ligne à ligne.
     */
    private function lancer(string $recherche): string
    {
        Artisan::call('compte:perimetre', ['recherche' => $recherche]);

        return Artisan::output();
    }
}
