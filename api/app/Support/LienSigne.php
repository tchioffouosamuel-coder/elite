<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Facades\URL;

/**
 * Liens signes et temporaires, composes pour un navigateur.
 *
 * Laravel signe par defaut l'URL entiere, schema et hote compris. Or ce sont
 * les deux valeurs que le serveur ne maitrise pas : derriere un proxy qui
 * termine le TLS sans l'annoncer, l'application croit chaque requete en clair
 * tout en gardant le port 443, et composait un `http://hote:443/...` que
 * nginx refuse par un 400 << The plain HTTP request was sent to HTTPS port >>.
 *
 * La signature ne porte donc que sur le chemin et la requete, et les routes
 * correspondantes se valident en `signed:relative`. Elle reste valable quelle
 * que soit la facon dont la passerelle reecrit le schema, le port ou l'hote,
 * aujourd'hui comme apres une correction de leur part. Ne reste a composer
 * que l'adresse remise au navigateur.
 */
class LienSigne
{
    /**
     * @param  array<string, mixed>  $parametres
     */
    public static function temporaire(string $route, DateTimeInterface $expiration, array $parametres = []): string
    {
        return self::racine().URL::temporarySignedRoute($route, $expiration, $parametres, absolute: false);
    }

    /**
     * L'origine a remettre au navigateur.
     *
     * Le port 443 est celui du HTTPS par definition : une requete qui arrive
     * la sans que l'application la voie chiffree vient d'un proxy muet, et le
     * lien doit repartir en https. Partout ailleurs - le developpement local
     * sur un autre port, par exemple - on suit ce que la requete annonce.
     */
    private static function racine(): string
    {
        $requete = request();

        return $requete->getPort() === 443 && ! $requete->isSecure()
            ? 'https://'.$requete->getHost()
            : rtrim($requete->getSchemeAndHttpHost(), '/');
    }
}
