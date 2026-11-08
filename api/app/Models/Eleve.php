<?php

namespace App\Models;

use App\Models\Concerns\FiltreParPerimetre;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Eleve extends Model
{
    use FiltreParPerimetre;

    protected $fillable = [
        'school_id',
        'user_id',
        'classe_id',
        'numero_ordre',
        'matricule',
        'matricule_national',
        'nom_complet',
        'sexe',
        'date_naissance',
        'lieu_naissance',
        'nationalite',
        'region_origine',
        'departement_origine',
        'numero_acte_naissance',
        'lieu_delivrance_acte',
        'officier_etat_civil',
        'refugie',
        'deplace_interne',
        'bororo',
        'baka',
        'handicap',
        'type_handicap',
        'adresse',
        'photo_path',
        'photo_tenue_path',
        'groupe_sanguin',
        'situation_sanitaire',
        'aptitude',
        'allergies',
        'redoublant',
        'ecole_precedente',
        'lieu_ecole_precedente',
        'moyenne_entree',
        'rang_entree',
        'statut',
        'alerte_absence_declenchee_le',
    ];

    protected function casts(): array
    {
        return [
            'date_naissance' => 'date',
            'redoublant' => 'boolean',
            'refugie' => 'string',
            'deplace_interne' => 'string',
            'bororo' => 'string',
            'baka' => 'string',
            'handicap' => 'string',
            'alerte_absence_declenchee_le' => 'date:Y-m-d',
        ];
    }

    public function scopeForSchool(Builder $query, int|array $schoolId): Builder
    {
        return is_array($schoolId) ? $query->whereIn('school_id', $schoolId) : $query->where('school_id', $schoolId);
    }

    /**
     * Restreint aux élèves ayant une préinscription (en attente ou validée)
     * pour l'année scolaire active de leur propre école — même définition
     * que `PreinscriptionService::estPreinscritAnneeActive()`, mais en
     * sous-requête pour filtrer une liste plutôt que tester un élève à la
     * fois. Sert à limiter les listes d'élèves à ceux réellement engagés pour
     * l'année en cours, hors tableau de bord et page des dettes antérieures
     * (qui doivent au contraire voir tout le monde).
     */
    public function scopePreinscritAnneeActive(Builder $query): Builder
    {
        return $this->filtrerPreinscriptionAnneeActive($query, ['en_attente', 'validee']);
    }

    /**
     * Élèves inscrits pour l'année active : préinscription **validée** pour
     * l'année scolaire active de leur école. C'est le filtre de toutes les
     * listes de travail (classes, notes, appels, bulletins, discipline,
     * transport, listes imprimées…) — une préinscription encore en attente
     * n'y fait pas encore apparaître l'élève. Seuls l'infirmerie, les
     * archives, les préinscriptions, la recherche globale, le tableau de bord
     * et les outils de correction de données voient tout le monde.
     */
    public function scopeInscritAnneeActive(Builder $query): Builder
    {
        return $this->filtrerPreinscriptionAnneeActive($query, ['validee']);
    }

    /** @param  list<string>  $statuts */
    private function filtrerPreinscriptionAnneeActive(Builder $query, array $statuts): Builder
    {
        return $query->whereExists(function ($sous) use ($statuts) {
            $sous->selectRaw('1')
                ->from('preinscriptions')
                ->whereColumn('preinscriptions.eleve_id', 'eleves.id')
                ->whereIn('preinscriptions.statut', $statuts)
                ->whereExists(function ($annee) {
                    $annee->selectRaw('1')
                        ->from('annee_scolaires')
                        ->whereColumn('annee_scolaires.id', 'preinscriptions.annee_scolaire_id')
                        ->whereColumn('annee_scolaires.school_id', 'eleves.school_id')
                        ->where('annee_scolaires.is_active', true);
                });
        });
    }

    /**
     * Fiches jamais engagées et sans la moindre trace d'activité : jamais
     * préinscrites (aucune ligne `preinscriptions`, quel que soit son
     * statut ou son année), sans classe, et absentes de toutes les tables
     * qui accrochent un historique réel à l'élève (notes, présences,
     * sanctions, dossier de scolarité et versements, transport, infirmerie,
     * observations, décisions de conseil de classe…). En pratique, les
     * doublons vides laissés par un import massif mal dédupliqué — jamais
     * un ancien élève parti, qui aurait lui un dossier de scolarité même
     * sans classe pour l'année active. Sert de base à la suppression en
     * lot (cf. EleveService::supprimerNonPreinscritsSansHistorique) : sans
     * suppression douce sur ce modèle, chaque table listée ici doit être
     * vérifiée avant tout DELETE, la contrainte étrangère cascadant sinon
     * silencieusement l'historique avec la fiche.
     */
    public function scopeNonPreinscritSansHistorique(Builder $query): Builder
    {
        // Une table par ligne : nom de table, colonne portant l'id élève.
        $tablesHistorique = [
            ['preinscriptions', 'eleve_id'],
            ['notes', 'eleve_id'],
            ['absence_trimestres', 'eleve_id'],
            ['sanctions', 'eleve_id'],
            ['presences', 'eleve_id'],
            ['dossiers_scolarite', 'eleve_id'],
            ['visites_infirmerie', 'eleve_id'],
            ['bus_affectations', 'eleve_id'],
            ['revendications', 'eleve_id'],
            ['moratoires', 'eleve_id'],
            ['remises', 'eleve_id'],
            ['dettes_anterieures', 'eleve_id'],
            ['justifications_absences', 'eleve_id'],
            ['observations', 'eleve_id'],
            ['modifications_eleves', 'eleve_id'],
            ['conseil_classe_decisions', 'eleve_id'],
            ['historiques_scolarite_eleves', 'eleve_id'],
            ['ventes_fournitures', 'eleve_id'],
        ];

        $query->whereNull('classe_id');

        foreach ($tablesHistorique as [$table, $colonne]) {
            $query->whereNotExists(function ($sous) use ($table, $colonne) {
                $sous->selectRaw('1')->from($table)->whereColumn("{$table}.{$colonne}", 'eleves.id');
            });
        }

        return $query;
    }

    /** Format YYELITES-NNNN : année sur deux chiffres puis ordre global. */
    public static function genererMatricule(int $schoolId): string
    {
        $annee = now()->format('y');
        $plusGrandNumero = static::query()
            ->where('matricule', 'like', $annee.'ELITES-%')
            ->pluck('matricule')
            ->map(fn (?string $matricule) => preg_match('/^\d{2}ELITES-(\d{4})$/', (string) $matricule, $matches) ? (int) $matches[1] : 0)
            ->max();

        return $annee.'ELITES-'.str_pad((string) ($plusGrandNumero + 1), 4, '0', STR_PAD_LEFT);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** Compte de connexion du portail élève, quand l'accès a été ouvert — cf. CompteEleveService. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function classe(): BelongsTo
    {
        return $this->belongsTo(Classe::class);
    }

    public function historiquesScolarite(): HasMany
    {
        return $this->hasMany(HistoriqueScolariteEleve::class);
    }

    /**
     * Classe de l'élève pour une année scolaire donnée — pour un reçu ou tout
     * autre document qui doit rester juste même rejoué longtemps après.
     *
     * `classe_id` sur la fiche élève ne porte que la classe ACTUELLE : au
     * passage en classe supérieure (cf. ConseilClasseService::valider()),
     * elle change, et un élève diplômé ou exclu la perd (mise à `null`). Un
     * reçu d'un versement ancien, réimprimé après ce passage, afficherait
     * alors « — » au lieu de la classe réellement fréquentée au moment du
     * paiement. `historiques_scolarite_eleves` fige justement « cet élève,
     * cette année-là, telle classe » : on s'y réfère d'abord pour une année
     * révolue, et seulement à `classe_id` en direct pour l'année active (où
     * aucun historique n'existe encore puisque le conseil ne l'a pas validée).
     */
    public function classeLibellePour(?AnneeScolaire $annee): ?string
    {
        if ($annee !== null && ! $annee->is_active) {
            $historique = $this->relationLoaded('historiquesScolarite')
                ? $this->historiquesScolarite->firstWhere('annee_scolaire_id', $annee->id)
                : HistoriqueScolariteEleve::where('eleve_id', $this->id)->where('annee_scolaire_id', $annee->id)->first();

            if ($historique) {
                return $historique->classe_nom;
            }
        }

        return $this->classe?->nom;
    }

    public function preinscriptions(): HasMany
    {
        return $this->hasMany(Preinscription::class);
    }

    public function tuteurs(): BelongsToMany
    {
        return $this->belongsToMany(Tuteur::class, 'eleve_tuteur')
            ->withPivot(['lien_parente', 'is_principal', 'voir_resultats'])
            ->withTimestamps();
    }

    public function busAffectations(): HasMany
    {
        return $this->hasMany(BusAffectation::class);
    }

    /** Âge en années révolues à la date du jour — nul si la date de naissance n'est pas renseignée. */
    public function getAgeAttribute(): ?int
    {
        return $this->date_naissance?->age;
    }
}
