<?php

namespace Tests\Feature;

use App\Models\Personnel;
use App\Models\School;
use App\Models\User;
use App\Services\AuthService;
use App\Services\PersonnelService;
use App\Support\Telephone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * Bug signalé par la direction (cas BILANDI BORIS) : changer le numéro d'un
 * agent dans sa fiche personnel ne le changeait pas dans son compte, et
 * l'agent ne pouvait plus se connecter.
 *
 * La cause : le personnel se connecte avec `users.phone`
 * ({@see AuthService::login()}), pas avec `personnels.telephone`. Les deux
 * vivaient séparément — seule l'école était recopiée vers le compte, et
 * encore, uniquement lors d'une mutation.
 *
 * Le rattrapage existant ne pouvait rien : il ne traite que les comptes au
 * numéro vide, et celui-ci portait l'ancien numéro.
 */
class PersonnelTelephoneCompteTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = School::create(['name' => 'Elites Tech', 'code' => 'ET', 'type' => 'secondaire', 'is_active' => true]);
    }

    private function agent(string $nom, ?string $telephone, ?string $telephoneCompte = null): Personnel
    {
        $user = User::create([
            'name' => $nom,
            'email' => Str()->slug($nom).'@elite.test',
            'phone' => $telephoneCompte !== null ? Telephone::normaliser($telephoneCompte) : ($telephone ? Telephone::normaliser($telephone) : null),
            'password' => Hash::make('motdepasse'),
            'school_id' => $this->school->id,
            'is_active' => true,
        ]);

        return Personnel::create([
            'school_id' => $this->school->id,
            'user_id' => $user->id,
            'nom_complet' => $nom,
            'telephone' => $telephone,
            'sexe' => 'M',
            'statut' => 'actif',
        ]);
    }

    private function service(): PersonnelService
    {
        return app(PersonnelService::class);
    }

    public function test_changer_le_numero_de_la_fiche_change_celui_du_compte(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');

        $this->service()->update($boris, ['telephone' => '677123456']);

        $this->assertSame(Telephone::normaliser('677123456'), $boris->user->fresh()->phone);
    }

    /** Le vrai symptôme : l'agent doit pouvoir se connecter avec son nouveau numéro. */
    public function test_l_agent_se_connecte_avec_son_nouveau_numero(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');

        $this->service()->update($boris, ['telephone' => '677123456']);

        $this->assertNotNull(app(AuthService::class)->login('677123456', 'motdepasse'));
    }

    /** Et plus avec l'ancien : le garder ouvrirait une session sur un numéro qui n'est plus le sien. */
    public function test_l_ancien_numero_ne_connecte_plus(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');

        $this->service()->update($boris, ['telephone' => '677123456']);

        $this->assertNull(app(AuthService::class)->login('699000001', 'motdepasse'));
    }

    /** Numéro saisi sous une autre forme : la normalisation doit l'absorber sans fausse écriture. */
    public function test_un_meme_numero_ecrit_autrement_ne_change_rien(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');
        $avant = $boris->user->fresh()->updated_at;

        $this->service()->update($boris, ['telephone' => '+237 699 00 00 01']);

        $this->assertSame(Telephone::normaliser('699000001'), $boris->user->fresh()->phone);
        $this->assertEquals($avant, $boris->user->fresh()->updated_at);
    }

    public function test_effacer_le_numero_de_la_fiche_vide_celui_du_compte(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');

        $this->service()->update($boris, ['telephone' => null]);

        $this->assertNull($boris->user->fresh()->phone);
    }

    /**
     * Donner à un agent le numéro déjà utilisé par un autre compte priverait
     * ce dernier de sa connexion : on refuse, en nommant le titulaire.
     */
    public function test_un_numero_deja_pris_est_refuse_et_nomme_son_titulaire(): void
    {
        $this->agent('NGONO CLAIRE', '677123456');
        $boris = $this->agent('BILANDI BORIS', '699000001');

        try {
            $this->service()->update($boris, ['telephone' => '677123456']);
            $this->fail('Le numéro déjà attribué aurait dû être refusé.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('677123456', $e->getMessage());
            $this->assertStringContainsString('NGONO CLAIRE', $e->getMessage());
        }
    }

    /** Refus = rien d'enregistré : la fiche ne doit pas garder un numéro que le compte ignore. */
    public function test_le_refus_n_enregistre_rien(): void
    {
        $this->agent('NGONO CLAIRE', '677123456');
        $boris = $this->agent('BILANDI BORIS', '699000001');

        try {
            $this->service()->update($boris, ['telephone' => '677123456', 'nom_complet' => 'BILANDI BORIS JUNIOR']);
        } catch (RuntimeException) {
            // attendu
        }

        $boris->refresh();
        $this->assertSame('699000001', $boris->telephone);
        $this->assertSame('BILANDI BORIS', $boris->nom_complet);
        $this->assertSame(Telephone::normaliser('699000001'), $boris->user->fresh()->phone);
    }

    /** Un agent sans compte ouvert ne doit pas faire échouer la modification de sa fiche. */
    public function test_une_fiche_sans_compte_se_modifie_normalement(): void
    {
        $sansCompte = Personnel::create([
            'school_id' => $this->school->id,
            'nom_complet' => 'AGENT SANS COMPTE',
            'telephone' => '699000009',
            'sexe' => 'F',
            'statut' => 'actif',
        ]);

        $this->service()->update($sansCompte, ['telephone' => '677999999']);

        $this->assertSame('677999999', $sansCompte->fresh()->telephone);
    }

    /** Modifier autre chose que le numéro ne doit toucher à rien côté compte. */
    public function test_modifier_un_autre_champ_laisse_le_numero_du_compte(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');

        $this->service()->update($boris, ['sexe' => 'M', 'statut' => 'actif']);

        $this->assertSame(Telephone::normaliser('699000001'), $boris->user->fresh()->phone);
    }

    /**
     * Cas d'origine du décalage : le compte avait été ouvert avec le numéro
     * laissé vide (numéro déjà pris à l'époque, cf. `CompteAgentService::phone()`).
     * Corriger la fiche doit maintenant le remplir.
     */
    public function test_un_compte_au_numero_vide_se_remplit_a_la_premiere_correction(): void
    {
        $boris = $this->agent('BILANDI BORIS', '699000001');
        $boris->user->forceFill(['phone' => null])->save();

        $this->service()->update($boris, ['telephone' => '677123456']);

        $this->assertSame(Telephone::normaliser('677123456'), $boris->user->fresh()->phone);
    }

    // ── Rattrapage des comptes déjà décalés (le cas d'aujourd'hui)

    public function test_le_rattrapage_realigne_un_compte_reste_sur_l_ancien_numero(): void
    {
        // Exactement l'état de BILANDI BORIS : fiche corrigée avant que la
        // synchronisation n'existe, compte resté sur l'ancien numéro.
        $boris = $this->agent('BILANDI BORIS', '677123456', telephoneCompte: '699000001');

        $resultat = app(\App\Services\CompteAgentService::class)->rattraperTelephones($this->school->id);

        $this->assertSame(1, $resultat['maj']);
        $this->assertSame(Telephone::normaliser('677123456'), $boris->user->fresh()->phone);
        $this->assertNotNull(app(AuthService::class)->login('677123456', 'motdepasse'));
    }

    public function test_le_rattrapage_remplit_toujours_un_compte_sans_numero(): void
    {
        $agent = $this->agent('NGONO CLAIRE', '677000002');
        $agent->user->forceFill(['phone' => null])->save();

        $resultat = app(\App\Services\CompteAgentService::class)->rattraperTelephones($this->school->id);

        $this->assertSame(1, $resultat['maj']);
        $this->assertSame(Telephone::normaliser('677000002'), $agent->user->fresh()->phone);
    }

    /** Déjà alignés : le rattrapage ne touche rien et ne signale rien. */
    public function test_le_rattrapage_laisse_les_comptes_deja_alignes(): void
    {
        $this->agent('NGONO CLAIRE', '677000002');

        $resultat = app(\App\Services\CompteAgentService::class)->rattraperTelephones($this->school->id);

        $this->assertSame(0, $resultat['maj']);
        $this->assertSame([], $resultat['ignores']);
    }

    /** Un numéro à réaligner mais déjà pris ailleurs : signalé, pas volé. */
    public function test_le_rattrapage_signale_un_numero_deja_pris(): void
    {
        $this->agent('NGONO CLAIRE', '677123456');
        $boris = $this->agent('BILANDI BORIS', '677123456', telephoneCompte: '699000001');

        $resultat = app(\App\Services\CompteAgentService::class)->rattraperTelephones($this->school->id);

        $this->assertSame(0, $resultat['maj']);
        $this->assertCount(1, $resultat['ignores']);
        $this->assertStringContainsString('NGONO CLAIRE', $resultat['ignores'][0]['motif']);
        $this->assertSame(Telephone::normaliser('699000001'), $boris->user->fresh()->phone);
    }
}
