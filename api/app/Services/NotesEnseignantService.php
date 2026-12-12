<?php

namespace App\Services;

use App\Exports\NotesEnseignantExport;
use App\Exports\NotesEnseignantSheet;
use App\Models\ClasseCompetence;
use App\Models\ClasseMatiere;
use App\Models\Personnel;
use App\Models\Trimestre;
use App\Models\User;
use App\Services\Concerns\EnregistreNotesEnLot;
use App\Support\ModeImportNotes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/** Un seul classeur, relu intégralement avant toute écriture de notes. */
class NotesEnseignantService extends BaseService
{
    use EnregistreNotesEnLot;

    public function __construct(
        private readonly NoteService $secondaire,
        private readonly NotePrimaireService $primaire,
    ) {}

    public function affectations(Personnel $personnel, User $user): Collection
    {
        $secondaire = $personnel->school->type === 'secondaire';
        $model = $secondaire ? ClasseMatiere::class : ClasseCompetence::class;
        $affectations = $model::forSchool($personnel->school_id)->where('statut', 'actif')
            ->where(fn ($q) => $q->where('personnel_id', $personnel->id)
                ->orWhereHas('classe', fn ($c) => $c->where('titulaire_id', $personnel->id)))
            ->with(['classe.school', $secondaire ? 'matiere' : 'competence'])
            ->orderBy('classe_id')->orderBy('id')->get();
        abort_if($affectations->isEmpty(), 422, 'Aucune affectation trouvée pour cet enseignant.');
        foreach ($affectations as $affectation) {
            abort_unless(($secondaire ? $this->secondaire : $this->primaire)->peutSaisir($user, $affectation), 403,
                "Vous n'êtes pas autorisé à gérer les notes de cet enseignant.");
        }

        return $affectations;
    }

    /**
     * Le classeur d'un enseignant, une feuille par affectation.
     *
     * Au secondaire comme au primaire, il couvre désormais TOUT le trimestre :
     * une colonne « Note S1 », une « Note S2 ». L'enseignant tenait jusqu'ici
     * deux fichiers de front, un par séquence, alors que les retouches de la
     * première arrivent encore pendant la seconde — demande d'Elites-tech.
     */
    public function exporter(Collection $affectations, Trimestre $periode, bool $modele = false): NotesEnseignantExport
    {
        $feuilles = [];
        if ($affectations->first() instanceof ClasseMatiere) {
            $entetes = $this->secondaire->entetesClasseur($periode);

            foreach ($affectations as $cm) {
                $lignes = $this->secondaire->lignesExportTrimestre($cm, $periode, $modele)
                    ->map(fn (array $l) => [
                        $l['matricule'],
                        $l['nom_complet'],
                        ...array_map(fn (string $cle) => $l['cellules'][$cle] ?? null, $entetes),
                    ])->all();

                $feuilles[] = new NotesEnseignantSheet(
                    "{$cm->id} {$cm->classe->nom} - {$cm->matiere->nom}",
                    [['Matricule', 'Nom complet', ...$entetes], ...$lignes],
                    colorerColonnes: $modele,
                );
            }
        } else {
            foreach ($affectations->groupBy('classe_id') as $classeId => $competences) {
                $groupes = ['Matricule', 'Nom complet'];
                $colonnes = [null, null];
                $lignes = [];
                foreach ($competences as $cc) {
                    $cellules = $this->cellules($cc, $periode);
                    foreach ($cellules as $i => $colonne) {
                        $groupes[] = $i === 0 ? "{$cc->competence->label_fr} [{$cc->id}]" : null;
                        $colonnes[] = $colonne;
                    }
                    foreach ($this->primaire->lignesExport($cc, $periode, $modele) as $key => $eleve) {
                        $lignes[$key] ??= [$eleve['matricule'], $eleve['nom_complet']];
                        foreach ($cellules as $colonne) {
                            $lignes[$key][] = $eleve['cellules'][$colonne] ?? null;
                        }
                    }
                }
                $feuilles[] = new NotesEnseignantSheet(
                    "{$classeId} {$competences->first()->classe->nom}",
                    [$groupes, $colonnes, ...array_values($lignes)], 2,
                    $modele,
                    // Maternelle : la cellule attend une appréciation, pas un
                    // chiffre. Le classeur la propose au lieu de la faire deviner.
                    $this->primaire->libellesAppreciations($competences->first()),
                );
            }
        }

        return new NotesEnseignantExport($feuilles);
    }

    /** @return list<string> */
    private function cellules(ClasseCompetence $cc, Trimestre $trimestre): array
    {
        $colonnes = [];
        foreach ($cc->voletsNotes() as $volet) {
            foreach ($trimestre->sequencesRetenues()->values() as $i => $sequence) {
                $colonnes[] = NotePrimaireService::colonne($volet, $i + 1);
            }
        }

        return $colonnes;
    }

    private function erreurFichier(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }

    public function importer(Collection $affectations, Trimestre $periode, User $user, UploadedFile $file, ModeImportNotes $mode): array
    {
        try {
            $classeur = IOFactory::load($file->getRealPath());
        } catch (Throwable) {
            $this->erreurFichier('Le fichier Excel est illisible. Téléchargez le modèle puis réessayez.');
        }
        $lots = [];
        $erreurs = [];
        $vues = [];
        try {
            foreach ($classeur->getWorksheetIterator() as $feuille) {
                $nom = $feuille->getTitle();
                if (! preg_match('/^(\d+)\s/u', $nom, $match)) {
                    $this->erreurFichier("Feuille non reconnue : {$nom}. Conservez les noms du modèle.");
                }
                $id = (int) $match[1];
                if (isset($vues[$id])) {
                    $this->erreurFichier("Feuille en double : {$nom}.");
                }
                $vues[$id] = true;
                // Valeurs brutes : une formule ne devient jamais une note à notre insu.
                $rows = $feuille->toArray(null, false, false, false);
                if ($affectations->first() instanceof ClasseMatiere) {
                    $cm = $affectations->firstWhere('id', $id);
                    if (! $cm) {
                        $this->erreurFichier("La feuille {$nom} ne correspond pas à cet enseignant.");
                    }
                    [$lignes, $errors] = $this->lireSecondaire($cm, $periode, $rows, $nom);
                    $lots[] = ['affectation' => $cm, 'lignes' => $lignes];
                    array_push($erreurs, ...$errors);
                } else {
                    $competences = $affectations->where('classe_id', $id)->keyBy('id');
                    if ($competences->isEmpty()) {
                        $this->erreurFichier("La classe de la feuille {$nom} n'est pas confiée à cet enseignant.");
                    }
                    array_push($lots, ...$this->lirePrimaire($competences, $periode, $rows, $nom, $erreurs));
                }
            }
        } finally {
            $classeur->disconnectWorksheets();
        }

        $sequences = $periode->sequencesRetenues();

        return $this->enregistrerLots($lots, $sequences, $user, $mode, $erreurs);
    }

    /**
     * Une feuille du secondaire : matricule, nom, puis une colonne par
     * séquence retenue du trimestre.
     *
     * Une colonne laissée vide n'est pas un zéro — la séquence n'est
     * simplement pas touchée. C'est ce qui permet à l'enseignant de renvoyer
     * la même feuille après n'avoir rempli que la seconde séquence.
     *
     * @return array{0: list<array{eleve_id:int, sequence_id:int, valeur:float}>, 1: list<string>}
     */
    private function lireSecondaire(ClasseMatiere $cm, Trimestre $trimestre, array $rows, string $nom): array
    {
        $entetes = array_map(fn ($v) => Str::slug((string) $v, '_'), array_shift($rows) ?? []);

        if (count(array_keys($entetes, 'matricule', true)) !== 1) {
            $this->erreurFichier("{$nom} : colonne matricule absente ou en double.");
        }

        $sequences = $trimestre->sequencesRetenues()->values();
        $colonnes = [];

        foreach ($sequences as $rang => $sequence) {
            $cle = Str::slug(NoteService::colonne($rang + 1), '_');
            $trouvees = array_keys($entetes, $cle, true);

            if (count($trouvees) !== 1) {
                $this->erreurFichier("{$nom} : colonne « ".NoteService::colonne($rang + 1).' » absente ou en double. Conservez les en-têtes du modèle.');
            }

            $colonnes[$sequence->id] = $trouvees[0];
        }

        $matriculeCol = array_search('matricule', $entetes, true);
        $eleves = $cm->classe->eleves()->whereNotNull('matricule')->pluck('id', 'matricule');
        $lignes = [];
        $errors = [];
        $vus = [];

        foreach ($rows as $index => $row) {
            $matricule = trim((string) ($row[$matriculeCol] ?? ''));

            if ($matricule === '') {
                continue;
            }

            $eleveId = $eleves->get($matricule);

            if (! $eleveId) {
                $errors[] = $nom.' — ligne '.($index + 2)." ({$matricule}) : matricule inconnu dans cette classe.";

                continue;
            }

            if (isset($vus[$eleveId])) {
                $this->erreurFichier("{$nom} : matricule en double ({$matricule}).");
            }

            $vus[$eleveId] = true;

            foreach ($colonnes as $sequenceId => $colonne) {
                $valeur = $row[$colonne] ?? null;

                if ($valeur === null || $valeur === '') {
                    continue;
                }

                if (! is_numeric($valeur) || (float) $valeur < 0 || (float) $valeur > 20) {
                    $errors[] = $nom.' — ligne '.($index + 2)." ({$matricule}) : note hors barème (0 à 20) « {$valeur} ».";

                    continue;
                }

                $lignes[] = ['eleve_id' => $eleveId, 'sequence_id' => $sequenceId, 'valeur' => (float) $valeur];
            }
        }

        return [$lignes, $errors];
    }

    private function lirePrimaire(Collection $competences, Trimestre $trimestre, array $rows, string $nom, array &$erreurs): array
    {
        $groupes = array_shift($rows) ?? [];
        $colonnes = array_shift($rows) ?? [];
        if (Str::slug((string) ($groupes[0] ?? ''), '_') !== 'matricule'
            || Str::slug((string) ($groupes[1] ?? ''), '_') !== 'nom_complet') {
            $this->erreurFichier("{$nom} : les deux premières colonnes doivent être Matricule et Nom complet.");
        }
        $blocs = [];
        $ccId = null;
        for ($i = 2; $i < count($groupes); $i++) {
            if (($groupes[$i] ?? '') !== '' && $groupes[$i] !== null) {
                if (! preg_match('/\[(\d+)\]$/u', (string) $groupes[$i], $match)
                    || ! $competences->has((int) $match[1]) || isset($blocs[(int) $match[1]])) {
                    $this->erreurFichier("{$nom} : compétence inconnue, non attribuée ou en double. Conservez les en-têtes du modèle.");
                }
                $ccId = (int) $match[1];
                $blocs[$ccId] = [];
            }
            $cle = Str::slug((string) ($colonnes[$i] ?? ''), '_');
            if ($ccId === null || ! in_array($cle, array_map(fn ($c) => Str::slug($c, '_'), $this->cellules($competences[$ccId], $trimestre)), true)
                || isset($blocs[$ccId][$cle])) {
                $this->erreurFichier("{$nom} : volet ou séquence non reconnu dans les colonnes du fichier.");
            }
            $blocs[$ccId][$cle] = $i;
        }
        if ($blocs === []) {
            $this->erreurFichier("{$nom} : aucune colonne de compétence reconnue.");
        }
        $matricules = [];
        foreach ($rows as $index => $row) {
            $matricule = NotePrimaireService::normaliser((string) ($row[0] ?? ''));
            if ($matricule === '' && collect(array_slice($row, 2))->contains(fn ($v) => $v !== null && $v !== '')) {
                $erreurs[] = $nom.' — ligne '.($index + 3).' : matricule obligatoire.';
            }
            if ($matricule !== '' && isset($matricules[$matricule])) {
                $this->erreurFichier("{$nom} : matricule en double ({$matricule}).");
            }
            $matricules[$matricule] = true;
        }
        $lots = [];
        foreach ($blocs as $id => $mapping) {
            $import = $this->primaire->preparerImport($competences[$id], $trimestre);
            $import->collection(collect($rows)->filter(fn ($row) => collect($mapping)->contains(fn ($col) => ($row[$col] ?? null) !== null && $row[$col] !== ''))
                ->map(function ($row) use ($mapping) {
                    $ligne = ['matricule' => $row[0] ?? null];
                    foreach ($mapping as $cle => $col) {
                        $ligne[$cle] = $row[$col] ?? null;
                    }

                    return collect($ligne);
                }));
            $lots[] = ['affectation' => $competences[$id], 'lignes' => $import->lignes];
            foreach ($import->erreurs as $erreur) {
                $erreurs[] = "{$nom} — {$competences[$id]->competence->label_fr} : {$erreur}";
            }
        }

        return $lots;
    }
}
