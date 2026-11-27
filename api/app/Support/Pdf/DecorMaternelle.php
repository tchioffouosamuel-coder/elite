<?php

namespace App\Support\Pdf;

use Illuminate\Support\Facades\Storage;

/**
 * Cadre décoratif des bulletins de maternelle.
 *
 * La direction veut retrouver les bulletins illustrés que l'école
 * confectionnait à la main : deux bandes colorées sur les côtés et un arc-en-ciel
 * en tête de page. Le décor est **dessiné**, pas importé : une image PNG générée
 * par GD puis posée en fond de page (`@page { background-image }`), ce qui
 * laisse le flux du contenu intact — la grille d'appréciations, déjà dense en
 * tableaux imbriqués, n'a pas à être réemballée dans un cadre.
 *
 * Trois thèmes, comme demandé. Ils sont volontairement **géométriques** : un
 * décor livré avec le logiciel ne peut pas reprendre de personnages sous
 * licence (ceux du modèle fourni appartiennent à leurs ayants droit), et une
 * école qui dispose de ses propres illustrations passe par le thème
 * « personnalisé », qui lit l'image téléversée pour l'établissement.
 *
 * Le PNG est mis en cache sur le disque public : il ne dépend que du thème,
 * et le regénérer à chaque bulletin de chaque élève coûterait cher pour un
 * résultat identique.
 */
class DecorMaternelle
{
    /** Thèmes dessinés par cette classe, hors « aucun » et « personnalise ». */
    public const THEMES_DESSINES = ['etoiles', 'ballons', 'crayons'];

    /** A4 à ~96 dpi : assez fin pour l'impression, assez léger pour le cache. */
    private const LARGEUR = 794;

    private const HAUTEUR = 1123;

    /** Largeur des bandes latérales, en pixels de l'image. */
    private const BANDE = 52;

    /**
     * Palette de l'arc-en-ciel et des motifs, en RGB. Des teintes franches :
     * le bulletin circule souvent en photocopie couleur de qualité moyenne.
     *
     * @var list<array{int, int, int}>
     */
    private const COULEURS = [
        [214, 48, 49],
        [230, 126, 34],
        [241, 196, 15],
        [39, 174, 96],
        [41, 128, 185],
        [142, 68, 173],
        [231, 76, 60],
    ];

    /**
     * Chemin absolu du PNG du thème, généré au besoin. `null` pour « aucun »
     * ou pour un thème inconnu — l'appelant n'ajoute alors aucun fond.
     */
    public static function chemin(?string $theme): ?string
    {
        if ($theme === null || ! in_array($theme, self::THEMES_DESSINES, true)) {
            return null;
        }

        $relatif = 'decors/maternelle-'.$theme.'.png';
        $absolu = Storage::disk('public')->path($relatif);

        if (! is_file($absolu)) {
            Storage::disk('public')->put($relatif, self::dessiner($theme));
        }

        return $absolu;
    }

    /**
     * Règle `@page` à insérer dans la feuille de style du document.
     *
     * `background-image-resize: 6` étire l'image sur la page entière, marges
     * comprises — c'est la seule valeur qui couvre les bandes latérales, qui
     * vivent justement dans la marge.
     */
    public static function css(?string $cheminAbsolu): string
    {
        if ($cheminAbsolu === null || ! is_file($cheminAbsolu)) {
            return '';
        }

        return '@page{background-image:url("'.$cheminAbsolu.'");background-image-resize:6;}';
    }

    /** Marges gauche/droite à réserver pour que le texte ne monte pas sur les bandes. */
    public static function margeLateraleMm(): float
    {
        // 210 mm de large pour self::LARGEUR pixels : la bande vaut cette
        // fraction de la page, plus 2 mm d'air avant le contenu.
        return round(self::BANDE * 210 / self::LARGEUR, 1) + 2;
    }

    private static function dessiner(string $theme): string
    {
        $image = imagecreatetruecolor(self::LARGEUR, self::HAUTEUR);
        imagealphablending($image, true);
        imagefilledrectangle($image, 0, 0, self::LARGEUR, self::HAUTEUR, imagecolorallocate($image, 255, 255, 255));

        self::arcEnCiel($image);

        /*
         * Les deux bandes portent le même motif, décalé d'un demi-pas à
         * droite pour que la page ne se lise pas comme un tableau à deux
         * colonnes.
         *
         * `$bas` borne les DEUX colonnes, décalage compris : sans lui, le
         * dernier motif de droite tombait à cheval sur le bord et ressortait
         * tronqué.
         */
        $pas = 96;
        $bas = self::HAUTEUR - 56;

        for ($y = 110; $y < $bas; $y += $pas) {
            $rang = intdiv($y, $pas);

            self::motif($image, $theme, intdiv(self::BANDE, 2), $y, self::COULEURS[$rang % count(self::COULEURS)]);

            $yDroite = $y + intdiv($pas, 2);
            if ($yDroite < $bas) {
                self::motif($image, $theme, self::LARGEUR - intdiv(self::BANDE, 2), $yDroite, self::COULEURS[($rang + 3) % count(self::COULEURS)]);
            }
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return $png;
    }

    /** Bandeau de couleurs en tête de page, comme sur les bulletins faits main. */
    private static function arcEnCiel(\GdImage $image): void
    {
        $largeurBande = (int) ceil(self::LARGEUR / count(self::COULEURS));

        foreach (self::COULEURS as $index => [$r, $v, $b]) {
            imagefilledrectangle(
                $image,
                $index * $largeurBande,
                0,
                ($index + 1) * $largeurBande,
                18,
                imagecolorallocate($image, $r, $v, $b),
            );
        }
    }

    /** @param array{int, int, int} $couleur */
    private static function motif(\GdImage $image, string $theme, int $cx, int $cy, array $couleur): void
    {
        [$r, $v, $b] = $couleur;
        $teinte = imagecolorallocate($image, $r, $v, $b);

        match ($theme) {
            'etoiles' => self::etoile($image, $cx, $cy, 18, $teinte),
            'ballons' => self::ballon($image, $cx, $cy, 15, $teinte),
            default => self::crayon($image, $cx, $cy, $teinte),
        };
    }

    private static function etoile(\GdImage $image, int $cx, int $cy, int $rayon, int $couleur): void
    {
        $points = [];

        // Dix sommets alternés : une branche sur deux au rayon intérieur.
        for ($i = 0; $i < 10; $i++) {
            $angle = -M_PI / 2 + $i * M_PI / 5;
            $r = $i % 2 === 0 ? $rayon : $rayon * 0.42;
            $points[] = (int) round($cx + $r * cos($angle));
            $points[] = (int) round($cy + $r * sin($angle));
        }

        imagefilledpolygon($image, $points, $couleur);
    }

    private static function ballon(\GdImage $image, int $cx, int $cy, int $rayon, int $couleur): void
    {
        imagefilledellipse($image, $cx, $cy, $rayon * 2, (int) round($rayon * 2.3), $couleur);
        // La ficelle : deux segments en zigzag, assez pour évoquer le ballon.
        imagesetthickness($image, 2);
        imageline($image, $cx, $cy + $rayon, $cx - 5, $cy + $rayon + 12, $couleur);
        imageline($image, $cx - 5, $cy + $rayon + 12, $cx + 4, $cy + $rayon + 24, $couleur);
        imagesetthickness($image, 1);
    }

    private static function crayon(\GdImage $image, int $cx, int $cy, int $couleur): void
    {
        $corps = 34;
        $demiLargeur = 7;

        imagefilledrectangle($image, $cx - $demiLargeur, $cy - $corps / 2, $cx + $demiLargeur, $cy + $corps / 2, $couleur);
        // La pointe, vers le bas.
        imagefilledpolygon($image, [
            $cx - $demiLargeur, (int) ($cy + $corps / 2),
            $cx + $demiLargeur, (int) ($cy + $corps / 2),
            $cx, (int) ($cy + $corps / 2 + 14),
        ], $couleur);
    }
}
