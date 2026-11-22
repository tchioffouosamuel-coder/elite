<?php

namespace Tests\Unit;

use App\Models\Trimestre;
use App\Support\LibelleTrimestre;
use PHPUnit\Framework\TestCase;

class LibelleTrimestreTest extends TestCase
{
    public function test_le_rang_vient_de_la_colonne_ordre(): void
    {
        $trimestre = new Trimestre(['libelle' => 'Trimestre 1', 'ordre' => 1]);

        $this->assertSame('1er Trimestre', LibelleTrimestre::fr($trimestre));
        $this->assertSame('First Term', LibelleTrimestre::en($trimestre));
    }

    public function test_les_trimestres_suivants_sont_ordinaux_dans_les_deux_langues(): void
    {
        $deux = new Trimestre(['libelle' => 'Trimestre 2', 'ordre' => 2]);
        $trois = new Trimestre(['libelle' => 'Trimestre 3', 'ordre' => 3]);

        $this->assertSame('2e Trimestre', LibelleTrimestre::fr($deux));
        $this->assertSame('Second Term', LibelleTrimestre::en($deux));
        $this->assertSame('3e Trimestre', LibelleTrimestre::fr($trois));
        $this->assertSame('Third Term', LibelleTrimestre::en($trois));
    }

    public function test_un_tableau_sans_ordre_se_rabat_sur_le_chiffre_du_libelle(): void
    {
        $this->assertSame('2e Trimestre', LibelleTrimestre::fr(['libelle' => 'Trimestre 2']));
        $this->assertSame('Second Term', LibelleTrimestre::en(['libelle' => 'Trimestre 2']));
    }

    public function test_un_intitule_sans_chiffre_est_conserve_tel_quel(): void
    {
        $this->assertSame('Session de rattrapage', LibelleTrimestre::fr('Session de rattrapage'));
        $this->assertSame('Session de rattrapage', LibelleTrimestre::en('Session de rattrapage'));
    }

    public function test_un_trimestre_absent_ne_fait_pas_tomber_le_document(): void
    {
        $this->assertSame('', LibelleTrimestre::fr(null));
        $this->assertSame('', LibelleTrimestre::en([]));
    }
}
