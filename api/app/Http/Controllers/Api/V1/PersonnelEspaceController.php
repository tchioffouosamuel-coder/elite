<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AvanceSalaire;
use App\Models\BibliothequeDocument;
use App\Models\BudgetPersonnel;
use App\Models\BulletinPaie;
use App\Models\DemandeArticleInventaire;
use App\Models\DemandeAvanceSalaire;
use App\Models\Personnel;
use App\Services\AvanceSalaireService;
use App\Services\BibliothequeService;
use App\Services\BudgetPersonnelService;
use App\Services\DemandeArticleInventaireService;
use App\Services\DemandeAvanceSalaireService;
use App\Support\Perimetre;
use App\Support\Pdf\BudgetPersonnelBilanGenerator;
use App\Support\Pdf\BulletinPaieGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Espace personnel : ce qu'un employé peut faire lui-même sur ses propres
 * avances sur salaire — consulter, demander. Contrairement au portail
 * parent, aucun rôle dédié ne porte ce périmètre (le personnel garde son
 * rôle fonctionnel — enseignant, économe…) : l'accès se fonde uniquement
 * sur la présence d'une fiche `Personnel` liée au compte connecté.
 */
class PersonnelEspaceController extends Controller
{
    public function __construct(
        private readonly AvanceSalaireService $avances,
        private readonly DemandeAvanceSalaireService $demandes,
        private readonly BudgetPersonnelService $budgets,
        private readonly BibliothequeService $bibliotheque,
        private readonly DemandeArticleInventaireService $demandesArticles,
    ) {}

    /**
     * Documents de la bibliothèque numérique visibles pour l'école de
     * l'employé — un document restreint à une classe (cf.
     * `BibliothequeDocument::classes()`) n'apparaît que si l'agent y
     * intervient (titulariat ou affectation matière) ; sans classe rattachée,
     * il reste visible par toute l'école.
     */
    public function bibliotheque(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);
        $classeIds = (new Perimetre($request->user()))->classesEnseignees();

        $documents = $this->bibliotheque->listerPourPersonnel($personnel->school_id, $classeIds);

        return ApiResponse::success($documents->map(fn (BibliothequeDocument $d) => [
            'id' => $d->id,
            'titre' => $d->titre,
            'description' => $d->description,
            'fichier_url' => $d->fichier_url,
            'apercu_url' => $d->apercu_url,
            'fichier_nom_original' => $d->fichier_nom_original,
            'taille' => $d->taille,
            'type_mime' => $d->type_mime,
            'created_at' => $d->created_at->format('Y-m-d H:i'),
        ])->values());
    }

    /** Mes avances déjà accordées, et mes demandes en cours ou passées. */
    public function mesAvances(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);

        $avances = $this->avances->lister($personnel->school_id, ['personnel_id' => $personnel->id]);
        $demandes = $this->demandes->pourPersonnel($personnel->id);

        return ApiResponse::success([
            /*
             * Bornes de l'échéancier, livrées avec la liste : le formulaire de
             * demande annonce la mensualité maximale au lieu de laisser
             * l'employé découvrir le plafond par un refus.
             */
            'plafond' => $this->avances->plafond($personnel) ?? ['salaire_brut' => null, 'plafond_mensualite' => null],
            'avances' => $avances->map(fn (AvanceSalaire $a) => [
                'id' => $a->id,
                'montant' => $a->montant,
                'nombre_mois' => $a->nombre_mois,
                'mensualite' => $a->mensualite,
                'mois_debut_remboursement' => $a->mois_debut_remboursement?->format('Y-m-d'),
                'date_avance' => $a->date_avance->format('Y-m-d'),
                'motif' => $a->motif,
                'montant_rembourse' => $a->montant_rembourse,
                'solde' => $a->solde,
                'statut' => $a->statut,
                'echeances' => $a->echeances->map(fn ($e) => [
                    'mois' => $e->mois->format('Y-m-d'),
                    'montant_prevu' => $e->montant_prevu,
                ])->values(),
            ])->values(),
            'demandes' => $demandes->map(fn (DemandeAvanceSalaire $d) => [
                'id' => $d->id,
                'montant' => $d->montant,
                'nombre_mois' => $d->nombre_mois,
                'mensualite' => $d->mensualite,
                'mois_debut_remboursement' => $d->mois_debut_remboursement?->format('Y-m-d'),
                'motif' => $d->motif,
                'statut' => $d->statut,
                'motif_rejet' => $d->motif_rejet,
                'created_at' => $d->created_at->format('Y-m-d H:i'),
                'echeances' => $d->echeances->map(fn ($e) => [
                    'mois' => $e->mois->format('Y-m-d'),
                    'montant_prevu' => $e->montant_prevu,
                ])->values(),
            ])->values(),
        ]);
    }

    public function soumettreDemandeAvance(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);

        $data = $request->validate([
            'montant' => ['required', 'integer', 'min:1'],
            'echeancier' => ['required', 'array', 'min:1'],
            'echeancier.*.mois' => ['required', 'date'],
            'echeancier.*.montant' => ['required', 'integer', 'min:1'],
            'motif' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $demande = $this->demandes->soumettre($personnel, $data);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::created($demande, "Demande transmise, en attente de validation par l'établissement.");
    }

    /**
     * Mes demandes de matériel d'inventaire — tout ce que l'établissement m'a
     * remis pour mon travail — équivalent de {@see mesAvances()} pour cette file.
     */
    public function mesDemandesArticles(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);

        $demandes = $this->demandesArticles->pourPersonnel($personnel->id);

        return ApiResponse::success($demandes->map(fn (DemandeArticleInventaire $d) => [
            'id' => $d->id,
            'donnees' => $d->donnees,
            'photo_url' => $d->photo_path ? asset('storage/'.$d->photo_path) : null,
            'statut' => $d->statut,
            'motif_rejet' => $d->motif_rejet,
            'inventaire_article_id' => $d->inventaire_article_id,
            'created_at' => $d->created_at->format('Y-m-d H:i'),
            'traite_le' => $d->traite_le?->format('Y-m-d H:i'),
        ])->values());
    }

    public function soumettreDemandeArticle(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);

        $data = $request->validate([
            'nom' => ['required', 'string', 'max:150'],
            'categorie' => ['required', 'in:mobilier,informatique,pedagogique,sport,medical,autre'],
            'quantite' => ['required', 'integer', 'min:1'],
            'etat' => ['nullable', 'in:bon,moyen,mauvais,hors_service'],
            'localisation' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'image', 'max:5120'],
        ]);
        $photo = $request->file('photo');
        unset($data['photo']);

        $demande = $this->demandesArticles->soumettre($personnel, $data, $photo);

        return ApiResponse::created($demande, "Demande transmise, en attente de validation par l'établissement.");
    }

    /** Mes budgets alloués, avec ce qui reste disponible sur chacun. */
    public function mesBudgets(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);

        $budgets = $this->budgets->lister($personnel->school_id, $personnel->id);

        return ApiResponse::success([
            'budgets' => $budgets->map(fn (BudgetPersonnel $b) => [
                'id' => $b->id,
                'libelle' => $b->libelle,
                'montant_alloue' => $b->montant_alloue,
                'montant_depense' => $b->montant_depense,
                'solde' => $b->solde,
                'statut' => $b->statut,
                'date_allocation' => $b->date_allocation?->format('Y-m-d'),
                'note_gestion' => $b->note_gestion,
            ])->values(),
        ]);
    }

    /**
     * L'intéressé précise ici comment il compte gérer son enveloppe — un
     * budget qui n'est pas le sien reste invisible : `mesBudgets()` ne remonte
     * déjà que les siens, ici on revérifie avant d'écrire quoi que ce soit.
     */
    public function modifierNoteGestionBudget(Request $request, int $id): JsonResponse
    {
        $budget = $this->monBudget($request, $id);

        $donnees = $request->validate(['note_gestion' => ['required', 'string', 'max:2000']]);

        $budget = $this->budgets->modifierNoteGestion($budget, $donnees['note_gestion']);

        return ApiResponse::success(['note_gestion' => $budget->note_gestion], 'Note de gestion mise à jour.');
    }

    public function bilanBudgetPdf(Request $request, int $id): Response
    {
        $budget = $this->monBudget($request, $id);
        $du = $request->string('du')->toString() ?: null;
        $au = $request->string('au')->toString() ?: null;

        $bilan = $this->budgets->bilan($budget, $du, $au);
        $pdf = (new BudgetPersonnelBilanGenerator)->build($budget, $bilan, $du, $au);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="bilan-budget-' . $budget->id . '.pdf"',
        ]);
    }

    private function monBudget(Request $request, int $id): BudgetPersonnel
    {
        $personnel = $this->moi($request);

        return BudgetPersonnel::where('personnel_id', $personnel->id)->with('personnel', 'school')->findOrFail($id);
    }

    /**
     * Mes bulletins de paie, les plus récents en tête — seulement les
     * bulletins arrêtés (validés ou payés) : un brouillon n'est pas encore
     * un engagement, ses montants peuvent encore changer avant d'être
     * montrés à l'agent (demande client : « staff should be able to see
     * their monthly pay according to defined details »).
     */
    public function mesBulletinsPaie(Request $request): JsonResponse
    {
        $personnel = $this->moi($request);

        $bulletins = BulletinPaie::where('personnel_id', $personnel->id)
            ->arretes()
            ->orderByDesc('annee')->orderByDesc('mois')
            ->get();

        return ApiResponse::success($bulletins->map(fn (BulletinPaie $b) => [
            'id' => $b->id,
            'numero' => $b->numero,
            'periode_libelle' => $b->periode_libelle,
            'annee' => $b->annee,
            'mois' => $b->mois,
            'salaire_brut' => $b->salaire_brut,
            'total_deductions' => $b->total_deductions,
            'net_a_payer' => $b->net_a_payer,
            'statut' => $b->statut,
            'date_paiement' => $b->date_paiement?->format('Y-m-d'),
        ])->values());
    }

    /** PDF de mon propre bulletin de paie — jamais celui d'un collègue, même avec l'id en main. */
    public function bulletinPaiePdf(Request $request, int $id): Response
    {
        $personnel = $this->moi($request);

        $bulletin = BulletinPaie::where('personnel_id', $personnel->id)
            ->arretes()
            ->with('lignes')
            ->findOrFail($id);

        $pdf = (new BulletinPaieGenerator)->build($bulletin);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="bulletin-paie-'.$bulletin->numero.'.pdf"',
        ]);
    }

    private function moi(Request $request): Personnel
    {
        $personnel = $request->user()->personnel;

        if (! $personnel) {
            throw new NotFoundHttpException('Aucune fiche personnel associée à ce compte.');
        }

        return $personnel;
    }
}
