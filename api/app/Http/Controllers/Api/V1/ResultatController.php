<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\ClassementExport;
use App\Exports\PalmaresExport;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Classe;
use App\Models\School;
use App\Models\Setting;
use App\Models\SousSysteme;
use App\Models\Trimestre;
use App\Services\MoyennePrimaireService;
use App\Services\MoyenneService;
use App\Support\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Dompdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class ResultatController extends Controller
{
    public function __construct(
        private readonly MoyenneService $service,
        private readonly MoyennePrimaireService $servicePrimaire,
    ) {}

    public function remplissage(Request $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($classeId);
        $trimestre = $this->resolveTrimestre($request, $classe->school_id);

        return ApiResponse::success([
            'trimestre' => ['id' => $trimestre->id, 'libelle' => $trimestre->libelle],
            'matieres' => $this->service->remplissageClasse($classe, $trimestre),
        ]);
    }

    public function classement(Request $request, int $classeId): JsonResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($classeId);
        $trimestre = $this->resolveTrimestre($request, $classe->school_id);

        return ApiResponse::success([
            'trimestre' => ['id' => $trimestre->id, 'libelle' => $trimestre->libelle],
            'eleves' => $this->classementRows($classe, $trimestre),
        ]);
    }

    public function exportClassement(Request $request, int $classeId): BinaryFileResponse
    {
        $classe = Classe::forSchool(Tenant::schoolIds())->findOrFail($classeId);
        $trimestre = $this->resolveTrimestre($request, $classe->school_id);

        return Excel::download(
            new ClassementExport($this->classementRows($classe, $trimestre)),
            "classement-{$classe->nom}-{$trimestre->libelle}.xlsx"
        );
    }

    public function palmares(Request $request): JsonResponse
    {
        ['trimestre' => $trimestre, 'rows' => $rows, 'multi_ecoles' => $multiEcoles] = $this->palmaresRows($request);

        $eleves = $rows->map(fn ($row) => [
            'eleve_id' => $row['eleve']->id,
            'nom_complet' => $row['eleve']->nom_complet,
            'classe' => $row['eleve']->classe?->nom,
            // L'école n'a de sens que si le palmarès en couvre plusieurs :
            // sur une école unique, la colonne répéterait la même valeur.
            'ecole' => $multiEcoles ? $row['eleve']->classe?->school?->name : null,
            'moyenne' => $row['moyenne'],
            'heures_non_justifiees' => $row['heures_non_justifiees'],
        ]);

        return ApiResponse::success([
            'trimestre' => ['id' => $trimestre->id, 'libelle' => $trimestre->libelle],
            'multi_ecoles' => $multiEcoles,
            'eleves' => $eleves,
        ]);
    }

    public function exportPalmares(Request $request): BinaryFileResponse
    {
        ['trimestre' => $trimestre, 'rows' => $rows, 'multi_ecoles' => $multiEcoles] = $this->palmaresRows($request);

        return Excel::download(new PalmaresExport($rows, $multiEcoles), "palmares-{$trimestre->libelle}.xlsx");
    }

    public function palmaresPdf(Request $request): Response
    {
        ['trimestre' => $trimestre, 'rows' => $rows, 'ecole' => $ecole, 'multi_ecoles' => $multiEcoles]
            = $this->palmaresRows($request);
        $classeId = $request->integer('classe_id') ?: null;

        $pdf = Pdf::loadView('pdf.palmares', [
            'school' => $ecole,
            'trimestre' => $trimestre,
            'eleves' => $rows,
            'classeLabel' => $classeId ? Classe::find($classeId)?->nom : null,
            'multiEcoles' => $multiEcoles,
            // Les seuils sont réglés école par école : sur un palmarès qui en
            // couvre plusieurs, en afficher un seul annoncerait une règle
            // qui ne s'applique pas à tout le tableau.
            'seuilMoyenne' => $multiEcoles ? null : Setting::get($ecole->id, 'honour_roll', 14),
            'seuilAbsences' => $multiEcoles ? null : Setting::get($ecole->id, 'honour_attendance_max', 20),
        ])->setPaper('a4', 'portrait');

        // La police n'est enregistrée qu'après `loadView` : la façade `Pdf`
        // résout une instance Dompdf neuve à chaque appel statique (voir son
        // `__callStatic`), donc l'enregistrer sur une résolution séparée
        // n'aurait aucun effet sur le PDF réellement généré ci-dessous.
        $this->enregistrerPoliceMontserrat($pdf->getDomPDF());

        return $pdf->stream("palmares-{$trimestre->libelle}.pdf");
    }

    /**
     * dompdf n'embarque pas Montserrat : on l'enregistre à la volée depuis les
     * fichiers du dépôt (`resources/fonts/montserrat`), mis en cache une fois
     * pour toutes dans `storage/fonts` par le mécanisme natif de FontMetrics.
     */
    private function enregistrerPoliceMontserrat(Dompdf $dompdf): void
    {
        if (! is_dir(storage_path('fonts'))) {
            mkdir(storage_path('fonts'), 0755, true);
        }

        $dossier = resource_path('fonts/montserrat');
        $fichiers = [
            ['style' => 'normal', 'weight' => 'normal', 'file' => 'Montserrat-Regular.ttf'],
            ['style' => 'normal', 'weight' => 'bold', 'file' => 'Montserrat-Bold.ttf'],
            ['style' => 'italic', 'weight' => 'normal', 'file' => 'Montserrat-Italic.ttf'],
            ['style' => 'italic', 'weight' => 'bold', 'file' => 'Montserrat-BoldItalic.ttf'],
        ];

        $metriques = $dompdf->getFontMetrics();
        foreach ($fichiers as $police) {
            $metriques->registerFont(
                ['family' => 'Montserrat', 'style' => $police['style'], 'weight' => $police['weight']],
                'file://'.str_replace('\\', '/', $dossier.'/'.$police['file'])
            );
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function classementRows(Classe $classe, Trimestre $trimestre): Collection
    {
        return $this->service->classementGeneral($classe, $trimestre)->map(fn ($row) => [
            'eleve_id' => $row['eleve']->id,
            'nom_complet' => $row['eleve']->nom_complet,
            'moyenne' => $row['moyenne'],
            'rang' => $row['rang'],
            'cote' => $this->service->lettreCote($row['moyenne']),
            'mention' => $this->service->mentionTravail($classe->school_id, $row['moyenne']),
        ]);
    }

    /**
     * Le palmarès couvre tout le périmètre du compte, pas une seule école :
     * dans un complexe, le primaire et le secondaire sont des établissements
     * distincts, et un compte qui les voit tous les deux attend un seul
     * tableau d'honneur — pas celui de son école de rattachement pendant que
     * le filtre de classe, lui, propose les classes des deux.
     *
     * Chaque école garde cependant ses propres règles : son trimestre actif,
     * son moteur de notation (matières au secondaire, compétences au primaire)
     * et ses seuils d'admission au palmarès. On les interroge une à une, puis
     * on fusionne — les moyennes sont sur 20 des deux côtés, donc comparables.
     *
     * `classe_id` ou `trimestre_id` désignent chacun une école précise et
     * ramènent donc le palmarès à celle-là.
     *
     * @return array{trimestre: Trimestre, rows: Collection, ecole: School, multi_ecoles: bool}
     */
    private function palmaresRows(Request $request): array
    {
        $classeId = $request->integer('classe_id') ?: null;
        $sousSystemeId = $request->integer('sous_systeme_id') ?: null;
        $trimestreId = $request->integer('trimestre_id') ?: null;

        $perimetre = Tenant::schoolIds();
        $trimestreDemande = null;

        if ($classeId) {
            $perimetre = [(int) Classe::forSchool($perimetre)->findOrFail($classeId)->school_id];
        } elseif ($trimestreId) {
            // Un trimestre appartient à une année, donc à une école : le
            // demander nommément, c'est désigner cette école.
            $trimestreDemande = Trimestre::whereHas('anneeScolaire', fn ($q) => $q->whereIn('school_id', $perimetre))
                ->with('anneeScolaire')->findOrFail($trimestreId);
            $perimetre = [(int) $trimestreDemande->anneeScolaire->school_id];
        }

        $sousSystemesParEcole = $this->sousSystemesEquivalents($sousSystemeId, $perimetre);
        $ecoles = School::whereIn('id', $perimetre)->orderBy('id')->get();

        $rows = collect();
        $trimestre = null;

        foreach ($ecoles as $ecole) {
            // Une école sans sous-système équivalent à celui demandé n'a aucune
            // classe à présenter : la sauter, surtout pas l'interroger sans
            // filtre — elle verserait tous ses élèves dans le classement.
            if ($sousSystemeId !== null && ! $sousSystemesParEcole->has($ecole->id)) {
                continue;
            }

            $periode = $trimestreDemande ?? Trimestre::whereHas(
                'anneeScolaire', fn ($q) => $q->where('school_id', $ecole->id)
            )->where('is_active', true)->first();

            if ($periode === null) {
                continue; // école dont l'année n'est pas encore ouverte
            }

            $trimestre ??= $periode;

            // Le secondaire note par matière (MoyenneService) ; le primaire et
            // la maternelle par compétence (MoyennePrimaireService).
            $service = $ecole->estSecondaire() ? $this->service : $this->servicePrimaire;

            $rows = $rows->concat($service->palmares(
                $ecole->id, $periode, $classeId, $sousSystemesParEcole->get($ecole->id),
            ));
        }

        abort_if($trimestre === null, 404, "Aucun trimestre actif n'est ouvert sur le périmètre demandé.");

        $ecoleReference = $ecoles->firstWhere('id', Tenant::schoolId()) ?? $ecoles->first();

        return [
            'trimestre' => $trimestre,
            'rows' => $rows->sortByDesc('moyenne')->values(),
            'ecole' => $ecoleReference,
            'multi_ecoles' => $ecoles->count() > 1,
        ];
    }

    /**
     * Le sous-système choisi, traduit dans chaque école du périmètre.
     *
     * « Anglophone » existe une fois par établissement, avec un identifiant
     * différent à chaque fois : filtrer tout un complexe sur l'identifiant
     * retenu dans le menu ne retiendrait que l'école qui le porte. C'est le
     * CODE qui désigne la même réalité partout.
     *
     * @param  list<int>  $perimetre
     * @return Collection<int, int> identifiant du sous-système, par école
     */
    private function sousSystemesEquivalents(?int $sousSystemeId, array $perimetre): Collection
    {
        if ($sousSystemeId === null) {
            return collect();
        }

        $code = SousSysteme::forSchool(Tenant::schoolIds())->findOrFail($sousSystemeId)->code;

        return SousSysteme::whereIn('school_id', $perimetre)->where('code', $code)
            ->pluck('id', 'school_id');
    }

    /**
     * `$schoolId` vient de la ressource déjà résolue par l'appelant (classe,
     * ou repli d'établissement pour un rapport sans classe) : chercher un
     * trimestre sans lui reviendrait à retomber sur l'école par défaut du
     * périmètre, indépendamment de la ressource réellement visée.
     */
    private function resolveTrimestre(Request $request, int $schoolId): Trimestre
    {
        $query = Trimestre::whereHas('anneeScolaire', fn ($q) => $q->where('school_id', $schoolId));

        if ($trimestreId = $request->integer('trimestre_id')) {
            return $query->findOrFail($trimestreId);
        }

        return $query->where('is_active', true)->firstOrFail();
    }
}
