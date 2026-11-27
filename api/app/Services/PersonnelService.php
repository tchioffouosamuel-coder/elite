<?php

namespace App\Services;

use App\Imports\PersonnelImport;
use App\Models\Personnel;
use App\Models\User;
use App\Repositories\PersonnelRepository;
use App\Services\Concerns\TraitePhotoCarree;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class PersonnelService extends BaseService
{
    use TraitePhotoCarree;

    public function __construct(
        private readonly PersonnelRepository $repository,
        private readonly CompteAgentService $comptes,
        private readonly AuthService $auth,
    ) {}

    /** @param int|array<int> $schoolId */
    public function list(int|array $schoolId, array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return $this->repository->paginateForSchool($schoolId, $filters, $perPage);
    }

    /** @param int|array<int> $schoolId */
    public function find(int|array $schoolId, int $id): Personnel
    {
        return $this->repository->query()->forSchool($schoolId)->with(['departement', 'user', 'fonctionReference', 'banqueReference', 'school:id,name,code,type'])->findOrFail($id);
    }

    /**
     * L'accès de l'agent est ouvert dans la foulée : une fiche sans compte est
     * une fiche que personne ne peut utiliser, et l'oubli se découvrait le
     * jour où l'agent essayait de se connecter.
     */
    public function create(int $schoolId, array $attributes, ?int $id = null): Personnel
    {
        return $this->transaction(function () use ($schoolId, $attributes, $id) {
            $attributes = [...$attributes, 'school_id' => $schoolId];
            $personnel = $id === null
                ? $this->repository->create($attributes)
                : $this->repository->createWithId($attributes, $id);
            $this->comptes->assurer($personnel);

            return $personnel->refresh();
        });
    }

    /**
     * Un `school_id` égal à l'école actuelle — ou absent — laisse le
     * rattachement en place ; un autre déplace l'agent dans cette école du
     * complexe, avec son compte de connexion et sans traîner derrière lui les
     * responsabilités qu'il tenait dans l'ancienne (cf. {@see libererAttributions()}).
     */
    public function update(Personnel $personnel, array $attributes): Personnel
    {
        $nouvelleEcole = $attributes['school_id'] ?? null;
        unset($attributes['school_id']);

        if ($nouvelleEcole === null || (int) $nouvelleEcole === $personnel->school_id) {
            // Transaction même sans changement d'école : le numéro de la fiche
            // doit descendre jusqu'au compte, et un conflit de numéro ne doit
            // pas laisser la fiche enregistrée avec une connexion restée sur
            // l'ancien numéro (cf. CompteAgentService::synchroniserTelephone()).
            return $this->transaction(function () use ($personnel, $attributes) {
                $personnel = $this->repository->update($personnel, $attributes);
                $this->comptes->synchroniserTelephone($personnel);

                return $personnel;
            });
        }

        return $this->transaction(function () use ($personnel, $attributes, $nouvelleEcole) {
            $this->libererAttributions($personnel);

            $personnel = $this->repository->update($personnel, [...$attributes, 'school_id' => (int) $nouvelleEcole]);
            $personnel->user?->update(['school_id' => (int) $nouvelleEcole]);
            $this->comptes->synchroniserTelephone($personnel);

            return $personnel->refresh();
        });
    }

    /**
     * Libère les responsabilités nominatives d'un agent qui quitte une école :
     * classes tenues, matières enseignées, tête de département, animation de
     * niveau, conduite d'un véhicule. Toutes sont scopées à l'école qu'il
     * quitte — les garder ferait d'un agent du primaire le titulaire d'une
     * classe du secondaire, et lui en ouvrirait les privilèges.
     *
     * Les traces d'activité (notes saisies, sanctions enregistrées) ne sont
     * pas touchées : elles disent qui a fait quoi, et restent vraies.
     */
    private function libererAttributions(Personnel $personnel): void
    {
        $liens = [
            'classes' => ['titulaire_id', 'professeur_principal_id', 'surveillant_general_id', 'censeur_id', 'conseiller_orientation_id'],
            'classe_matieres' => ['personnel_id'],
            'departements' => ['head_personnel_id'],
            'niveau_scolaires' => ['animateur_personnel_id'],
            'bus_vehicules' => ['chauffeur_id'],
        ];

        foreach ($liens as $table => $colonnes) {
            foreach ($colonnes as $colonne) {
                DB::table($table)->where($colonne, $personnel->id)->update([$colonne => null]);
            }
        }
    }

    /**
     * L'agent sort des effectifs : son compte de connexion est désactivé et
     * ses sessions ouvertes révoquées dans la foulée — sans ça, un agent
     * archivé garderait un accès complet jusqu'à l'expiration naturelle de
     * son jeton (30 jours pour le rafraîchissement), y compris hors ligne.
     */
    public function archive(Personnel $personnel): Personnel
    {
        return $this->transaction(function () use ($personnel) {
            $personnel = $this->repository->update($personnel, ['statut' => 'ex_employe']);

            if ($personnel->user) {
                $personnel->user->update(['is_active' => false]);
                $this->auth->revoquerTousLesJetons($personnel->user);
            }

            return $personnel;
        });
    }

    public function reactivate(Personnel $personnel): Personnel
    {
        return $this->transaction(function () use ($personnel) {
            $personnel = $this->repository->update($personnel, ['statut' => 'actif']);
            $personnel->user?->update(['is_active' => true]);

            return $personnel;
        });
    }

    /**
     * Ouverture manuelle d'un accès — pour les fiches créées avant que
     * l'ouverture soit automatique, ou pour imposer une adresse précise.
     *
     * Aucun rôle n'est attribué, ici non plus : un compte d'agent tient ses
     * droits de sa fonction. Attribuer en plus un rôle rendrait deux agents de
     * même fonction inégaux sans que rien ne l'explique à l'écran.
     */
    public function createLoginAccount(Personnel $personnel, ?string $email = null, ?string $password = null): User
    {
        return $this->transaction(function () use ($personnel, $email, $password) {
            if ($email !== null && trim($email) !== '') {
                $personnel->forceFill(['email' => trim($email)])->save();
            }

            $user = $this->comptes->assurer($personnel);

            if ($user === null) {
                throw new RuntimeException("Cet agent n'est plus en poste : aucun accès ne peut lui être ouvert.");
            }

            // Un mot de passe posé par un administrateur reste provisoire :
            // lui aussi devra être remplacé à la première connexion.
            if ($password !== null && trim($password) !== '') {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'doit_changer_mot_de_passe' => true,
                ])->save();
            }

            return $user;
        });
    }

    /**
     * Les affectations (titulaire, professeur principal, matières…) référencent
     * le personnel en `SET NULL` : elles sont donc simplement libérées, sans
     * bloquer la suppression. Le compte de connexion, lui, n'a pas de raison de
     * survivre à l'agent qu'il représentait.
     */
    /** Point 21 de la punch-list Elites-tech : chaque agent peut téléverser sa propre photo de profil. */
    public function updatePhoto(Personnel $personnel, UploadedFile $file): Personnel
    {
        ['contenu' => $contenu, 'extension' => $extension] = $this->traiterPhotoCarree($file, ['personnel_id' => $personnel->id]);

        $path = 'personnels/photos/' . $personnel->id . '.' . $extension;
        Storage::disk('public')->put($path, $contenu);

        return $this->repository->update($personnel, ['photo_path' => $path]);
    }

    public function deletePhoto(Personnel $personnel): Personnel
    {
        if ($personnel->photo_path) {
            Storage::disk('public')->delete($personnel->photo_path);
        }

        return $this->repository->update($personnel, ['photo_path' => null]);
    }

    public function delete(Personnel $personnel): void
    {
        $this->transaction(function () use ($personnel) {
            if ($personnel->photo_path) {
                Storage::disk('public')->delete($personnel->photo_path);
            }

            $personnel->user?->delete();

            $this->repository->delete($personnel);
        });
    }

    /**
     * Données du fichier du personnel : la liste des agents en poste et sa
     * ventilation. Comme `fichier_du_personnel.php` dans _smapp, le document
     * ne recense que le personnel actif — un fichier destiné à être signé et
     * archivé décrit l'effectif du moment, pas les départs.
     *
     * @return array{
     *     personnels: \Illuminate\Database\Eloquent\Collection<int, Personnel>,
     *     total: int,
     *     avec_acces: int,
     *     par_fonction: array<string, int>,
     *     par_departement: array<string, int>
     * }
     */
    public function fichier(int|array $schoolId): array
    {
        $personnels = Personnel::forSchool($schoolId)
            ->where('statut', 'actif')
            ->with(['departement', 'fonctionReference', 'classesTenues.niveau'])
            ->orderBy('nom_complet')
            ->get();

        $ventilation = static function (Collection $valeurs): array {
            $comptes = $valeurs->countBy()->all();
            arsort($comptes);

            return $comptes;
        };

        return [
            'personnels' => $personnels,
            'total' => $personnels->count(),
            'avec_acces' => $personnels->whereNotNull('user_id')->count(),
            'par_fonction' => $ventilation($personnels->map(fn(Personnel $p) => $p->fonction ?: 'Non précisée')),
            'par_departement' => $ventilation(
                $personnels->map(fn(Personnel $p) => $p->departement?->nom ?: 'Non rattaché')
            ),
        ];
    }

    /**
     * Rapport de rentrée MINEDUB — tableaux 10 à 17 : personnel par grade et
     * par sexe, par type de contrat/statut, agents absents au poste,
     * décédés, admis à la retraite. Le personnel sorti (`ex_employe`) est
     * inclus pour les décès mais pas pour les autres tableaux — un agent
     * décédé n'a pas nécessairement été basculé « ex_employe » entre-temps.
     *
     * @param  int|array<int>  $schoolId
     * @return array{
     *     par_grade: array<string, int>,
     *     par_contrat: array<string, int>,
     *     par_statut_contrat: array<string, int>,
     *     absents_au_poste: \Illuminate\Database\Eloquent\Collection<int, Personnel>,
     *     decedes: \Illuminate\Database\Eloquent\Collection<int, Personnel>,
     *     a_la_retraite: \Illuminate\Database\Eloquent\Collection<int, Personnel>,
     * }
     */
    public function rapportMiseEnPlace(int|array $schoolId): array
    {
        $actifs = Personnel::forSchool($schoolId)->where('statut', 'actif')->get();

        $ventilation = static function (Collection $valeurs): array {
            $comptes = $valeurs->countBy()->all();
            arsort($comptes);

            return $comptes;
        };

        return [
            'par_grade' => $ventilation($actifs->map(fn (Personnel $p) => $p->grade_minedub ?: 'Non précisé')),
            'par_contrat' => $ventilation($actifs->map(fn (Personnel $p) => $p->type_contrat ?: 'Non précisé')),
            'par_statut_contrat' => $ventilation($actifs->map(fn (Personnel $p) => $p->statut_contrat ?: 'Non précisé')),
            'absents_au_poste' => $actifs->whereNotNull('absent_depuis')->values(),
            'decedes' => Personnel::forSchool($schoolId)->whereNotNull('date_deces')->get(),
            'a_la_retraite' => $actifs->filter(fn (Personnel $p) => $p->date_retraite_calculee !== null
                && $p->date_retraite_calculee <= now()->endOfYear()->format('Y-m-d'))->values(),
        ];
    }

    /**
     * @return array{imported: int, updated: int, comptes_ouverts: int, failed: int, errors: array, affectations_non_rattachees: array<string, int>}
     */
    public function importFromExcel(int $schoolId, UploadedFile $file): array
    {
        $import = new PersonnelImport($schoolId);
        Excel::import($import, $file);

        return [
            'imported' => $import->importedCount,
            'updated' => $import->updatedCount,
            'comptes_ouverts' => $import->comptesOuverts,
            'failed' => count($import->failures()),
            'errors' => $import->failures(),
            'affectations_non_rattachees' => $import->affectationsNonRattachees,
        ];
    }
}
