<?php

namespace App\Support\Pdf\Concerns;

use App\Console\Commands\PurgerCacheRendus;
use App\Models\Eleve;
use App\Models\School;
use App\Models\Setting;
use App\Models\Trimestre;
use App\Services\SettingsCatalog;
use App\Services\VisaComposeService;
use App\Support\LangueDocument;
use App\Support\Pdf\CacheRendus;
use App\Support\Pdf\EnTeteHtml;
use App\Support\TitreSignataire;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Primitives communes aux documents mPDF de l'établissement : palette, échappement,
 * résolution des images d'établissement et en-tête bilingue à trois colonnes.
 *
 * Extraites de BulletinGenerator pour que tout nouveau document (statistiques,
 * bilans) parte du même rendu plutôt que d'en recopier une variante.
 */
trait RenduDocument
{
    protected const ACCENT = '#39b54a';

    protected const ARDOISE = '#292F36';

    /** Boîte maximale du logo, en mm — un logo carré/large atteint la largeur, un logo tout en hauteur (fréquent : bannières empilées) plafonne sur la hauteur avant. */
    protected const LOGO_MAX_LARGEUR_MM = 30.0;

    protected const LOGO_MAX_HAUTEUR_MM = 18.0;

    /**
     * Quand vrai, l'anglais est écrit en premier et le français en second sur
     * tous les libellés bilingues du document ({@see bi()}, {@see biEmpile()},
     * {@see biTitre()}). Positionné par le générateur à partir du
     * sous-système de la classe (cf. {@see LangueDocument}).
     */
    protected bool $anglaisDAbord = false;

    /**
     * Les deux langues dans l'ordre de lecture du document : la langue
     * d'instruction d'abord, l'autre ensuite.
     *
     * @return array{0: string, 1: string}
     */
    protected function langues(string $fr, string $en): array
    {
        return $this->anglaisDAbord ? [$en, $fr] : [$fr, $en];
    }

    /**
     * Libellé bilingue en ligne : « Classe / Class ». La couleur distingue la
     * seconde langue sans la hiérarchiser — c'est la POSITION qui porte la
     * langue d'instruction, pas la mise en forme, qui reste identique d'un
     * sous-système à l'autre.
     */
    protected function bi(string $fr, string $en, ?string $couleur = null): string
    {
        [$premier, $second] = $this->langues($fr, $en);

        return $this->e($premier).' <span style="color:'.($couleur ?? self::ACCENT).';">/ '.$this->e($second).'</span>';
    }

    /** Variante empilée pour les en-têtes de colonnes, trop étroites pour une seule ligne. */
    protected function biEmpile(string $fr, string $en, ?string $couleur = null): string
    {
        [$premier, $second] = $this->langues($fr, $en);

        return $this->e($premier).'<br><span style="color:'.($couleur ?? self::ARDOISE).';">'.$this->e($second).'</span>';
    }

    /** Variante compacte, sans espace autour de la barre : « Moy/Av » dans une colonne étroite. */
    protected function biCompact(string $fr, string $en, ?string $couleur = null): string
    {
        [$premier, $second] = $this->langues($fr, $en);

        return $this->e($premier).'<span style="color:'.($couleur ?? self::ARDOISE).';">/'.$this->e($second).'</span>';
    }

    /**
     * Valeur ou légende dans la seule langue du document, là où les libellés
     * de gabarit en portent deux.
     *
     * Un libellé nomme une case et vaut pour les deux lecteurs : il s'écrit
     * donc en français ET en anglais. Une valeur, elle, remplit la case —
     * « Passant(e) », « Félicitations », la glose des codes d'appréciation :
     * la redoubler doublerait la largeur d'une cellule déjà étroite, ou la
     * longueur d'une ligne déjà pleine, sans rien apprendre à personne.
     * Elle suit donc la langue d'instruction de la classe, et elle seule.
     */
    protected function valeur(string $fr, string $en): string
    {
        return $this->langues($fr, $en)[0];
    }

    /** Titre du document sur deux lignes : la première reprend le style accentué `.titre`. */
    protected function biTitre(string $fr, string $en): string
    {
        [$premier, $second] = $this->langues($fr, $en);

        return '<span class="titre">'.$this->e($premier).'</span><br>'
            .'<span class="titre-en">'.$this->e($second).'</span>';
    }

    /**
     * Côté du disque rond, en pixels. 23 mm à l'impression, soit un peu plus
     * de 300 dpi : au-delà on encode puis on décode des pixels que le papier
     * ne rend pas.
     */
    private const PHOTO_RONDE_PX = 280;

    /** Photos rondes fabriquées pour le rendu en cours, à supprimer une fois le PDF produit. @var list<string> */
    private array $photosTemporaires = [];

    /**
     * Rend une photo d'élève circulaire : recadrage carré centré puis coins
     * passés en transparent, le tout écrit dans un PNG temporaire. mPDF ne
     * sachant pas détourer une image par CSS (`border-radius` ne porte que sur
     * les bordures et les fonds), le disque doit être dans le fichier.
     *
     * Appelle {@see self::nettoyerPhotosTemporaires()} une fois le PDF produit.
     *
     * En cas d'imprévu (GD absent, fichier illisible), on retourne le chemin
     * d'origine : un bulletin avec une photo carrée vaut mieux qu'un bulletin
     * sans photo.
     */
    protected function photoCirculaire(?string $chemin): ?string
    {
        if ($chemin === null || ! function_exists('imagecreatefromstring')) {
            return $chemin;
        }

        /*
         * Le découpage est mémorisé sur disque, et c'est lui qui coûte.
         *
         * Mesuré sur vingt élèves : les photos doublaient le temps de
         * fabrication d'une liasse — décoder le JPEG, le recadrer, l'arrondir
         * et le réencoder, pour chaque élève, à chaque génération. Or le
         * disque rond est une fonction pure de la photo source : à fichier
         * identique, image identique.
         *
         * La clé porte le chemin, la date et la taille du fichier source :
         * une photo remplacée produit une autre clé, sans invalidation à
         * gérer ni risque de servir le visage d'avant. Le fichier mémorisé
         * n'est donc PAS joint aux temporaires de la page — il doit survivre
         * au rendu, c'est tout son intérêt. {@see PurgerCacheRendus} s'en
         * charge.
         */
        $empreinte = 'photo-ronde:'.$chemin.':'.(@filemtime($chemin) ?: 0).':'.(@filesize($chemin) ?: 0).':'.self::PHOTO_RONDE_PX;

        return CacheRendus::cheminMemorise($empreinte, fn () => $this->composerDisque($chemin)) ?? $chemin;
    }

    /**
     * Le disque rond lui-même, en octets PNG. Rend `null` si la source est
     * illisible — l'appelant garde alors l'image d'origine, carrée.
     */
    private function composerDisque(string $chemin): ?string
    {
        $brut = @file_get_contents($chemin);
        $source = $brut !== false ? @imagecreatefromstring($brut) : false;

        if ($source === false) {
            return null;
        }

        $cote = min(imagesx($source), imagesy($source));
        $taille = self::PHOTO_RONDE_PX;

        $disque = imagecreatetruecolor($taille, $taille);
        imagealphablending($disque, false);
        imagesavealpha($disque, true);
        imagecopyresampled(
            $disque,
            $source,
            0, 0,
            intdiv(imagesx($source) - $cote, 2),
            intdiv(imagesy($source) - $cote, 2),
            $taille, $taille,
            $cote, $cote,
        );
        imagedestroy($source);

        // Hors du disque, ligne par ligne : deux rectangles transparents par
        // rangée suffisent, là où un balayage pixel par pixel coûterait un
        // quart de million d'itérations par élève.
        $transparent = imagecolorallocatealpha($disque, 255, 255, 255, 127);
        $rayon = $taille / 2;
        for ($y = 0; $y < $taille; $y++) {
            $dy = $y + 0.5 - $rayon;
            $demiCorde = $rayon * $rayon - $dy * $dy;
            $demiCorde = $demiCorde > 0 ? sqrt($demiCorde) : 0.0;
            $gauche = (int) round($rayon - $demiCorde);
            $droite = (int) round($rayon + $demiCorde);

            if ($gauche > 0) {
                imagefilledrectangle($disque, 0, $y, $gauche - 1, $y, $transparent);
            }
            if ($droite < $taille) {
                imagefilledrectangle($disque, $droite, $y, $taille - 1, $y, $transparent);
            }
        }

        // Compression légère : ce PNG est relu par mPDF, pas transporté sur
        // un réseau. Le compresser à fond paierait du calcul pour des octets
        // que personne ne déplace.
        ob_start();
        $ecrit = @imagepng($disque, null, 1);
        $octets = (string) ob_get_clean();
        imagedestroy($disque);

        return $ecrit && $octets !== '' ? $octets : null;
    }

    /**
     * Images rapatriées pour CE rendu, par chemin de stockage. Un `null`
     * marque une image qu'on a déjà cherchée en vain : logo et filigrane
     * reviennent à chaque page, et une classe de cinquante élèves les
     * redemanderait cinquante fois.
     *
     * @var array<string, string|null>
     */
    private array $imagesDistantes = [];

    /** Jette les PNG ronds du rendu : mPDF les a lus au WriteHTML, plus personne n'en a besoin. */
    protected function nettoyerPhotosTemporaires(): void
    {
        foreach ($this->photosTemporaires as $fichier) {
            @unlink($fichier);
        }

        $this->photosTemporaires = [];
    }

    /**
     * Les images rapatriées survivent au nettoyage de page : le logo et le
     * filigrane servent à toutes. Elles partent avec le générateur, une fois
     * le document rendu.
     */
    public function __destruct()
    {
        foreach ($this->imagesDistantes as $fichier) {
            if ($fichier !== null) {
                @unlink($fichier);
            }
        }
    }

    /**
     * Champ « Statut » du bulletin. Demande de la direction : un bulletin de
     * premier ou de deuxième trimestre ne décide de rien — il constate une
     * moyenne, donc « Réussi(e) / Échoué(e) » au seuil de passage de
     * l'établissement. Le passage en classe supérieure (« Passant(e) /
     * Redoublant(e) »), lui, ne se tranche qu'au troisième trimestre.
     *
     * Retourne `null` quand il n'y a rien à constater — pas de moyenne avant
     * le troisième trimestre, cas de la maternelle, qui apprécie sans noter :
     * à l'appelant de retirer le champ plutôt que d'afficher un verdict
     * inventé, ou un tiret qui promettrait une valeur à venir.
     */
    protected function statutEleve(Eleve $eleve, Trimestre $trimestre, ?float $moyenne, School $school): ?string
    {
        if ((int) $trimestre->ordre >= 3) {
            return $eleve->redoublant
                ? $this->valeur('Redoublant(e)', 'Repeating')
                : $this->valeur('Passant(e)', 'Promoted');
        }

        if ($moyenne === null) {
            return null;
        }

        $seuil = (float) Setting::get(
            $school->id,
            'passage_moyenne_min',
            SettingsCatalog::default('passage_moyenne_min'),
        );

        return $moyenne >= $seuil
            ? $this->valeur('Réussi(e)', 'Passed')
            : $this->valeur('Échoué(e)', 'Failed');
    }

    protected function e(?string $valeur): string
    {
        return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
    }

    protected function nombre(?float $valeur, int $decimales = 2): string
    {
        return $valeur === null ? '—' : number_format($valeur, $decimales, ',', ' ');
    }

    /**
     * Chemin disque d'une image d'établissement (logo, cachet, signature).
     * mPDF lit le fichier directement : une URL publique obligerait le serveur
     * à se requêter lui-même pendant la génération.
     */
    protected function cheminImage(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $complet = storage_path('app/public/'.ltrim($path, '/'));

        return is_file($complet) ? $complet : $this->rapatrier(ltrim($path, '/'));
    }

    /**
     * L'image, rapatriée depuis le stockage public quand elle manque au disque.
     *
     * Les documents fabriqués en arrière-plan le sont par un worker qui ne
     * partage pas le disque du serveur web : il ne trouvait aucune photo,
     * aucun logo, aucun cachet, et chaque liasse de classe sortait avec des
     * initiales à la place des visages. Les fichiers, eux, sont bien là — le
     * serveur web les sert sans broncher.
     *
     * C'est un pansement, pas le remède : le remède est un volume partagé
     * entre les deux. Tant qu'il n'existe pas, mieux vaut un aller-retour
     * réseau par image qu'un bulletin officiel sans photo.
     *
     * Un échec ne coûte rien : on retombe sur le repli d'avant — les
     * initiales — exactement comme aujourd'hui.
     */
    private function rapatrier(string $chemin): ?string
    {
        if (array_key_exists($chemin, $this->imagesDistantes)) {
            return $this->imagesDistantes[$chemin];
        }

        // Mémorisé avant l'appel : une image introuvable ne doit être
        // redemandée ni à la page suivante, ni pour l'élève suivant.
        $this->imagesDistantes[$chemin] = null;

        try {
            $reponse = Http::timeout(5)->get($this->urlPublique($chemin));

            if (! $reponse->successful() || $reponse->body() === '') {
                return null;
            }

            $fichier = tempnam(sys_get_temp_dir(), 'img-');
            file_put_contents($fichier, $reponse->body());

            return $this->imagesDistantes[$chemin] = $fichier;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * L'adresse publique du fichier.
     *
     * Derrière un proxy qui termine le TLS sans l'annoncer, Laravel compose un
     * `http://hôte:443/...` que nginx refuse par un 400 — le port 443 est
     * celui du HTTPS, par définition. Sans cette correction le rapatriement
     * échouerait toujours, et silencieusement.
     */
    private function urlPublique(string $chemin): string
    {
        $url = Storage::disk('public')->url($chemin);
        $parts = parse_url($url);

        return ($parts['port'] ?? null) === 443 && ($parts['scheme'] ?? '') === 'http'
            ? 'https://'.$parts['host'].($parts['path'] ?? '')
            : $url;
    }

    /**
     * Boîte maximale du logo pour ce document, en mm — les documents denses en
     * tableaux (bulletins) la réduisent en la redéfinissant ; les autres
     * gardent ce plafond par défaut.
     *
     * @return array{largeur: float, hauteur: float}
     */
    protected function logoBoiteMax(): array
    {
        return ['largeur' => self::LOGO_MAX_LARGEUR_MM, 'hauteur' => self::LOGO_MAX_HAUTEUR_MM];
    }

    /**
     * Dimensions d'affichage du logo, calculées depuis ses pixels réels plutôt
     * que fixées : un emblème carré/large est borné par la largeur, un logo
     * tout en hauteur (bannières empilées, cas fréquent des cachets d'école)
     * par la hauteur — sans ce second plafond, un tel logo étirait l'en-tête
     * de plusieurs centimètres et poussait un bulletin déjà serré sur une
     * deuxième page.
     *
     * @return array{largeur: float, hauteur: float} en mm
     */
    protected function tailleLogo(string $chemin): array
    {
        $boite = $this->logoBoiteMax();

        $dimensions = @getimagesize($chemin);
        if ($dimensions === false || $dimensions[0] <= 0 || $dimensions[1] <= 0) {
            return ['largeur' => $boite['largeur'], 'hauteur' => $boite['hauteur']];
        }

        $ratio = $dimensions[0] / $dimensions[1];
        $largeur = $boite['largeur'];
        $hauteur = $largeur / $ratio;

        if ($hauteur > $boite['hauteur']) {
            $hauteur = $boite['hauteur'];
            $largeur = $hauteur * $ratio;
        }

        return ['largeur' => round($largeur, 1), 'hauteur' => round($hauteur, 1)];
    }

    /** Repli quand l'établissement n'a pas encore chargé son logo. */
    protected function monogramme(School $school): string
    {
        $mots = preg_split('/\s+/', trim((string) $school->name)) ?: [];
        $lettres = array_map(static fn (string $mot) => mb_substr($mot, 0, 1), array_slice($mots, 0, 3));

        return mb_strtoupper(implode('', $lettres));
    }

    /** Styles partagés : tableaux à en-tête coloré, titres bilingues, utilitaires. */
    protected function stylesBase(): string
    {
        return 'body{font-family:montserrat,sans-serif;font-size:3.2mm;margin:0;padding:0;color:#333}'
            .'table{width:100%;border-collapse:collapse;margin-top:4px;margin-bottom:6px}'
            .'th,td{border:0.5px solid #bdc3c7;text-align:center;padding:1px}'
            .'th{background-color:'.self::ACCENT.';color:#fff;font-weight:bold;font-size:2.6mm}'
            .'.header-table{width:100%;table-layout:fixed;margin-bottom:6px}'
            .'.header-table td{text-align:center;vertical-align:top;border:none;font-size:2.5mm}'
            .'.lh-1{line-height:1.25}'
            .'.no-border,.no-border td,.no-border tr{border:none!important}'
            .'.titre{color:'.self::ACCENT.';text-transform:uppercase;font-weight:bold;font-size:3.8mm}'
            // Même poids et même taille que le titre français : seule la couleur
            // distingue les deux langues, pour éviter qu'un texte anglais en
            // italique/allégé ne soit perçu comme secondaire.
            .'.titre-en{color:'.self::ARDOISE.';text-transform:uppercase;font-weight:bold;font-size:3.8mm}'
            .'.left{text-align:left!important}'
            .'.value{font-weight:bold;color:#000}'
            .'.mini{font-size:2.2mm}'
            .'.legende{font-size:2.1mm;text-align:center;display:block}'
            .'.rouge{color:#ac3527;font-weight:bold}';
    }

    /** En-tête FR/EN de l'établissement, saisi via l'éditeur riche ; replie sur le nom si vide. */
    protected function texteEnTete(?string $valeur, string $repli): string
    {
        $rendu = EnTeteHtml::render($valeur);

        return $rendu !== '' ? $rendu : nl2br($this->e($repli));
    }

    /** Bloc de signature du chef d'établissement : lieu (déduit de l'adresse), date du jour, et cachet/signature scannés ou un espace à signer à la main. */
    protected function signatureChef(School $school): string
    {
        $ville = trim(explode(',', (string) $school->address)[0] ?? '');
        $visa = (new VisaComposeService)->chemin($school);
        $celluleVisa = $visa !== null
            ? '<br><img src="'.$this->e($visa).'" style="height:46px;">'
            : '<br><br><br><br>';

        return '<table class="no-border" style="margin-top:8mm;"><tr>'
            .'<td class="no-border left" style="width:50%;font-size:2.8mm;vertical-align:top;">'
            .'Fait à '.$this->e($ville !== '' ? $ville : '…………').', le '.date('d/m/Y')
            .'</td>'
            .'<td class="no-border" style="width:50%;text-align:center;font-size:2.8mm;">'
            .'<b>'.$this->e(TitreSignataire::fr($school)).'</b><br><i>'.$this->e(TitreSignataire::en($school)).'</i>'.$celluleVisa
            .'<span style="border-top:0.4px solid #000;">Signature et cachet</span>'
            .'</td></tr></table>';
    }

    /** En-tête bilingue à trois colonnes : mentions FR, logo, mentions EN. */
    protected function enTeteEcole(School $school): string
    {
        $logo = $this->cheminImage($school->logo_path);
        $celluleLogo = $logo !== null
            ? (function () use ($logo) {
                $taille = $this->tailleLogo($logo);

                return '<img src="'.$this->e($logo).'" style="width:'.$taille['largeur'].'mm;height:'.$taille['hauteur'].'mm;">';
            })()
            : '<div class="value" style="font-size:5mm;color:'.self::ACCENT.';">'.$this->e($this->monogramme($school)).'</div>';

        return '<table class="header-table"><tr>'
            .'<td style="width:40%;"><div class="lh-1">'.$this->texteEnTete($school->header_fr, $school->name).'</div></td>'
            .'<td style="width:20%;">'.$celluleLogo.'</td>'
            .'<td style="width:40%;"><div class="lh-1">'.$this->texteEnTete($school->header_en, $school->name).'</div></td>'
            .'</tr>'
            .$this->bandeauLegal($school)
            .'</table>';
    }

    /**
     * Bande sous les trois colonnes : l'arrêté/autorisation d'ouverture, puis
     * l'adresse et les contacts — ce que le papier à en-tête de
     * l'établissement porte en pied de bloc, sur toute la largeur.
     *
     * Ces données existaient déjà (réglages `numero_arrete_ouverture` /
     * `numero_autorisation_ouverture`, colonnes `address`/`phone`/`email`)
     * mais n'étaient imprimées nulle part : les documents générés étaient
     * donc moins complets que le papier qu'ils remplacent.
     *
     * Rien à afficher si rien n'est renseigné — pas de ligne vide, et aucun
     * changement pour un établissement qui n'a pas saisi ces champs.
     */
    protected function bandeauLegal(School $school): string
    {
        /*
         * L'école peut écrire cette bande elle-même, comme elle écrit les deux
         * colonnes de l'en-tête : c'est son papier à en-tête, et l'assemblage
         * automatique lui imposait un ordre et une ponctuation. Renseignée,
         * sa saisie remplace tout le reste ; vide, on retombe sur l'assemblage
         * d'origine, et rien ne bouge pour qui n'y a pas touché.
         */
        $saisie = EnTeteHtml::render(Setting::get(
            $school->id,
            'entete_bandeau',
            SettingsCatalog::default('entete_bandeau'),
        ));

        if ($saisie !== '') {
            return '<tr><td colspan="3" style="padding-top:1mm;font-size:2.2mm;line-height:1.3;">'
                .$saisie
                .'</td></tr>';
        }

        $lignes = [];

        // Un établissement du secondaire a une « autorisation d'ouverture »,
        // une école de base un « arrêté de création » : on prend celui qui est
        // renseigné plutôt que de présumer du type.
        $ouverture = trim((string) (
            Setting::get($school->id, 'numero_arrete_ouverture')
            ?: Setting::get($school->id, 'numero_autorisation_ouverture')
        ));
        if ($ouverture !== '') {
            $lignes[] = '<b>'.$this->e($ouverture).'</b>';
        }

        $contacts = array_values(array_filter([
            trim((string) $school->address),
            $school->phone ? 'Tél. '.trim((string) $school->phone) : '',
            trim((string) $school->email),
        ], fn (string $part) => $part !== ''));
        if ($contacts !== []) {
            $lignes[] = $this->e(implode(' — ', $contacts));
        }

        if ($lignes === []) {
            return '';
        }

        return '<tr><td colspan="3" style="padding-top:1mm;font-size:2.2mm;line-height:1.3;">'
            .implode('<br>', $lignes)
            .'</td></tr>';
    }
}
