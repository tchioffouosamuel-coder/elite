<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un document fabriqué en arrière-plan : son état, puis son contenu.
 *
 * Le cycle est volontairement court — `en_attente`, `en_cours`, puis `pret`
 * ou `echoue`. L'écran interroge l'état jusqu'à ce qu'il se fixe, et récupère
 * alors le fichier par un lien signé, sans jeton d'authentification à porter.
 */
class DocumentGenere extends Model
{
    use HasUuids;

    protected $table = 'documents_generes';

    public const EN_ATTENTE = 'en_attente';

    public const EN_COURS = 'en_cours';

    public const PRET = 'pret';

    public const ECHOUE = 'echoue';

    /** Durée de vie d'un document produit, en heures. */
    public const CONSERVATION_HEURES = 48;

    protected $fillable = [
        'school_id', 'demande_par', 'type', 'libelle', 'nom_fichier',
        'empreinte', 'statut', 'progression', 'erreur', 'contenu', 'taille',
        'pret_le', 'expire_le',
    ];

    /**
     * Le contenu est un blob de plusieurs mégaoctets : le charger à chaque
     * lecture d'état reviendrait à promener la liasse entière pour afficher
     * une barre de progression.
     */
    protected $hidden = ['contenu'];

    protected function casts(): array
    {
        return [
            'progression' => 'integer',
            'taille' => 'integer',
            'pret_le' => 'datetime',
            'expire_le' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'demande_par');
    }

    public function scopeForSchool(Builder $query, int|array $schoolId): Builder
    {
        return is_array($schoolId) ? $query->whereIn('school_id', $schoolId) : $query->where('school_id', $schoolId);
    }

    /**
     * Documents encore servables pour cette empreinte : prêts, non expirés,
     * et dont le contenu n'a pas été purgé.
     */
    public function scopeReutilisable(Builder $query, string $empreinte): Builder
    {
        return $query->where('empreinte', $empreinte)
            ->where('statut', self::PRET)
            ->whereNotNull('contenu')
            ->where(fn (Builder $q) => $q->whereNull('expire_le')->orWhere('expire_le', '>', now()));
    }

    /**
     * Une demande identique déjà en file ou en cours : inutile d'en lancer une
     * seconde, l'écran peut suivre celle-là. Sans ce garde-fou, un double clic
     * met deux liasses de trente secondes dans la file.
     */
    public function scopeEnCoursPour(Builder $query, string $empreinte): Builder
    {
        return $query->where('empreinte', $empreinte)
            ->whereIn('statut', [self::EN_ATTENTE, self::EN_COURS])
            // Un travail que personne n'a terminé en une heure est perdu :
            // worker tué, déploiement au mauvais moment. On en relance un.
            ->where('updated_at', '>', now()->subHour());
    }

    public function estPret(): bool
    {
        return $this->statut === self::PRET && $this->contenu !== null;
    }

    public function marquerPret(string $contenu): void
    {
        $this->forceFill([
            'statut' => self::PRET,
            'progression' => 100,
            'contenu' => $contenu,
            'taille' => strlen($contenu),
            'erreur' => null,
            'pret_le' => now(),
            'expire_le' => Carbon::now()->addHours(self::CONSERVATION_HEURES),
        ])->save();
    }

    public function marquerEchoue(string $raison): void
    {
        $this->forceFill([
            'statut' => self::ECHOUE,
            // Le message brut d'une exception peut porter un chemin de serveur
            // ou un fragment de requête : on garde de quoi diagnostiquer sans
            // le montrer tel quel à l'écran.
            'erreur' => mb_substr($raison, 0, 2000),
        ])->save();
    }
}
