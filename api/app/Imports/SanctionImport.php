<?php

namespace App\Imports;

use App\Exports\SanctionModeleClasseSheet;
use App\Models\Eleve;
use App\Models\Sanction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Une feuille — donc une classe — du modèle de sanctions
 * ({@see SanctionModeleClasseSheet}). Colonnes attendues :
 * matricule, type, durée (jours), date, motif, commentaire.
 *
 * Rien n'est écrit ici : les lignes reconnues sont collectées dans
 * {@see $lignes} et les lignes fautives dans {@see $erreurs}, à charge pour
 * `DisciplineService::importerSanctionsDepuisExcel()` d'enregistrer les unes
 * et de rapporter les autres. Une ligne sans type est une ligne d'élève
 * laissée telle quelle dans le modèle : elle est ignorée en silence, sans
 * quoi rien ne pourrait être importé sans remplir toute la classe.
 */
class SanctionImport implements ToCollection, WithHeadingRow
{
    /** @var list<array{eleve_id:int, nom_complet:string, type:string, duree_jours:?int, date_sanction:string, motif:string, commentaire:?string}> */
    public array $lignes = [];

    /** @var list<array{ligne:int, message:string, nom:?string}> */
    public array $erreurs = [];

    /** Libellés français acceptés en plus des codes (« Exclusion temporaire » → `exclusion_temporaire`). */
    private const ALIAS_TYPES = [
        'avertissement' => 'avertissement',
        'blame' => 'blame',
        'corvee' => 'corvee',
        'exclusion_temporaire' => 'exclusion_temporaire',
        'exclusion_definitive' => 'exclusion_definitive',
        'autre' => 'autre',
        'warning' => 'avertissement',
        'reprimand' => 'blame',
        'chore' => 'corvee',
        'temporary_exclusion' => 'exclusion_temporaire',
        'permanent_exclusion' => 'exclusion_definitive',
        'other' => 'autre',
    ];

    /**
     * @param  Collection<int, Eleve>  $eleves  élèves de la classe de cette feuille, indexés par id
     * @param  string  $nomClasse  pour situer l'erreur quand le classeur en compte vingt
     */
    public function __construct(
        private readonly Collection $eleves,
        private readonly string $nomClasse,
    ) {}

    public function collection(Collection $rows): void
    {
        foreach ($rows as $index => $row) {
            // L'en-tête occupe la ligne 1 : la première ligne de données est
            // la 2 dans le tableur que l'utilisateur a sous les yeux.
            $numero = $index + 2;

            $type = $this->valeur($row, 'type');
            $motif = $this->valeur($row, 'motif');

            if ($type === null && $motif === null) {
                continue;
            }

            $nom = $this->valeur($row, 'nom_complet');
            $eleve = $this->trouverEleve($this->valeur($row, 'matricule'), $nom);

            if (! $eleve) {
                $this->erreur($numero, $nom, "Aucun élève de {$this->nomClasse} ne correspond à cette ligne.");

                continue;
            }

            $code = self::ALIAS_TYPES[Str::slug((string) $type, '_')] ?? null;

            if ($code === null) {
                $this->erreur($numero, $eleve->nom_complet, 'Type de sanction inconnu : « '.$type.' » (voir la feuille Aide).');

                continue;
            }

            if ($motif === null || mb_strlen($motif) < 10) {
                $this->erreur($numero, $eleve->nom_complet, 'Motif obligatoire, 10 caractères minimum.');

                continue;
            }

            $duree = $this->duree($row);

            if ($code === 'exclusion_temporaire' && ! $duree) {
                $this->erreur($numero, $eleve->nom_complet, 'Une exclusion temporaire demande une durée en jours.');

                continue;
            }

            $date = $this->date($row);

            if ($date === null) {
                $this->erreur($numero, $eleve->nom_complet, 'Date illisible : attendue au format JJ/MM/AAAA ou AAAA-MM-JJ.');

                continue;
            }

            $this->lignes[] = [
                'eleve_id' => $eleve->id,
                'nom_complet' => $eleve->nom_complet,
                'type' => $code,
                // Seule une exclusion temporaire se borne dans le temps : une
                // durée saisie sur une corvée serait affichée partout sans
                // rien vouloir dire.
                'duree_jours' => $code === 'exclusion_temporaire' ? $duree : null,
                'date_sanction' => $date,
                'motif' => $motif,
                'commentaire' => $this->valeur($row, 'commentaire'),
            ];
        }
    }

    private function trouverEleve(?string $matricule, ?string $nom): ?Eleve
    {
        if ($matricule !== null) {
            $trouve = $this->eleves->first(fn (Eleve $e) => $e->matricule !== null && strcasecmp($e->matricule, $matricule) === 0);

            if ($trouve) {
                return $trouve;
            }
        }

        // Tous les élèves n'ont pas de matricule : le nom pré-rempli par le
        // modèle reste alors le seul point d'accroche.
        return $nom === null
            ? null
            : $this->eleves->first(fn (Eleve $e) => Str::slug($e->nom_complet) === Str::slug($nom));
    }

    private function duree(Collection|array $row): ?int
    {
        $brut = $this->valeur($row, 'duree_jours');

        return $brut !== null && is_numeric($brut) && (int) $brut > 0 ? (int) $brut : null;
    }

    /** @return string|null La date au format `Y-m-d`, ou null si elle est illisible. Vide = aujourd'hui. */
    private function date(Collection|array $row): ?string
    {
        $brut = $row['date'] ?? null;

        if ($brut === null || $brut === '') {
            return now()->toDateString();
        }

        if (is_numeric($brut)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $brut))->toDateString();
        }

        $brut = trim((string) $brut);

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $brut)->toDateString();
            } catch (Throwable) {
                continue;
            }
        }

        try {
            return Carbon::parse($brut)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function valeur(Collection|array $row, string $cle): ?string
    {
        $valeur = $row[$cle] ?? null;

        if ($valeur === null) {
            return null;
        }

        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : $valeur;
    }

    private function erreur(int $numero, ?string $nom, string $message): void
    {
        $this->erreurs[] = ['ligne' => $numero, 'nom' => $nom, 'message' => "{$this->nomClasse} — {$message}"];
    }

    /** Codes acceptés, pour les messages d'aide côté API. */
    public static function typesAcceptes(): array
    {
        return Sanction::TYPES;
    }
}
