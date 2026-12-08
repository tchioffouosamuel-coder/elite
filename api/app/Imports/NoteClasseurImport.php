<?php

namespace App\Imports;

use App\Models\Sequence;
use App\Services\NoteService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Classeur de notes d'une matière couvrant TOUT le trimestre : `matricule`,
 * `nom complet` (ignorée), puis une colonne « Note S{ordre} » par séquence
 * retenue — même construction que {@see NoteService::lignesExportTrimestre()},
 * pour un aller-retour sans adaptation.
 *
 * Le pendant secondaire de {@see NotePrimaireImport}, qui lit déjà un classeur
 * à plusieurs séquences. L'enseignant du secondaire téléchargeait jusqu'ici un
 * fichier par séquence : les retouches de la séquence 1 arrivant encore
 * pendant la séquence 2, il devait tenir deux fichiers de front.
 *
 * Ne touche pas la base : les lignes reconnues sont seulement collectées dans
 * {@see $lignes}, pour que l'écriture en lot puisse détecter un remplacement
 * de note déjà saisie avant d'écrire quoi que ce soit.
 */
class NoteClasseurImport implements ToCollection, WithHeadingRow
{
    /** @var list<array{eleve_id:int, sequence_id:int, valeur:float}> */
    public array $lignes = [];

    /** @var list<string> */
    public array $erreurs = [];

    /**
     * @param  Collection<string, int>  $eleveIdsParMatricule  matricule => eleve_id, scopé à la classe
     * @param  Collection<int, Sequence>  $sequences  dans l'ordre du trimestre (index 0 = séquence 1)
     */
    public function __construct(
        private readonly Collection $eleveIdsParMatricule,
        private readonly Collection $sequences,
    ) {}

    public function collection(Collection $rows): void
    {
        /** @var array<string, true> $vus */
        $vus = [];

        foreach ($rows as $row) {
            $matricule = trim((string) ($row['matricule'] ?? ''));

            if ($matricule === '') {
                continue;
            }

            $eleveId = $this->eleveIdsParMatricule->get($matricule);

            if ($eleveId === null) {
                $this->erreurs[] = "Matricule inconnu dans cette classe : {$matricule}";

                continue;
            }

            if (isset($vus[$matricule])) {
                $this->erreurs[] = "Matricule en double : {$matricule}";

                continue;
            }

            $vus[$matricule] = true;

            foreach ($this->sequences->values() as $rang => $sequence) {
                $colonne = NoteService::colonne($rang + 1);
                $cle = Str::slug($colonne, '_');

                if (! $row->has($cle)) {
                    continue;
                }

                $brut = $row->get($cle);

                // Cellule vide : l'enseignant n'a rien à dire sur cette
                // séquence-là. Elle n'est ni une erreur, ni un zéro.
                if ($brut === null || $brut === '') {
                    continue;
                }

                if (! is_numeric($brut) || (float) $brut < 0 || (float) $brut > 20) {
                    $this->erreurs[] = "{$matricule} — {$colonne} : note invalide « {$brut} » (0 à 20).";

                    continue;
                }

                $this->lignes[] = [
                    'eleve_id' => $eleveId,
                    'sequence_id' => $sequence->id,
                    'valeur' => (float) $brut,
                ];
            }
        }
    }
}
