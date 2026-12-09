<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Setting extends Model
{
    protected $fillable = ['school_id', 'key', 'value'];

    /**
     * Réglages déjà lus, le temps de la requête HTTP.
     *
     * `get()` est appelé depuis des boucles profondes — le nombre de séquences
     * d'un trimestre, la règle des séquences vides, le verrou de séquence —
     * et interrogeait la base à chaque fois. L'édition d'une liasse de
     * bulletins de cinquante-quatre élèves y consommait à elle seule plus de
     * quatorze cents requêtes, toutes identiques à quelques clés près.
     *
     * Un réglage ne change pas pendant qu'on répond à une requête ; et quand
     * il change, c'est {@see set()} qui passe, et qui oublie l'entrée.
     *
     * @var array<string, ?string>
     */
    private static array $lus = [];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public static function get(int $schoolId, string $key, string|int|float|null $default = null): ?string
    {
        $cle = $schoolId.':'.$key;

        if (! array_key_exists($cle, self::$lus)) {
            self::$lus[$cle] = static::query()->where('school_id', $schoolId)->where('key', $key)->value('value');
        }

        return self::$lus[$cle] ?? ($default === null ? null : (string) $default);
    }

    public static function set(int $schoolId, string $key, string|int|float $value): void
    {
        static::updateOrCreate(['school_id' => $schoolId, 'key' => $key], ['value' => (string) $value]);

        self::$lus[$schoolId.':'.$key] = (string) $value;
    }

    /**
     * Vide les réglages mémorisés.
     *
     * Utile aux tests, qui écrivent en base sans passer par {@see set()}, et à
     * un processus qui vit longtemps et voudrait repartir d'une page blanche.
     */
    public static function oublierLesReglages(): void
    {
        self::$lus = [];
    }
}
