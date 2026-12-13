<?php

declare(strict_types=1);

namespace Ged\Socle;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Psr7\Stream;

/**
 * Réponse HTTP servie en FLUX : le fichier est ouvert et remis au corps de la réponse, jamais lu
 * entièrement en mémoire (`file_get_contents` chargeait un PDF ou une archive de plusieurs centaines
 * de Mo avant le premier octet envoyé).
 *
 * Le flux Slim ferme la ressource quand le corps est remplacé, détruit ou envoyé ; aucun descripteur
 * ne fuit. Un fichier illisible est une cause NOMMÉE : l'appelant la traduit en erreur utilisateur.
 */
final class ReponseFlux
{
    /**
     * @param ResponseInterface $reponse réponse à compléter
     * @param string            $chemin  fichier à servir
     *
     * @throws RuntimeException quand le fichier ne peut pas être ouvert en lecture
     */
    public static function attacher(ResponseInterface $reponse, string $chemin): ResponseInterface
    {
        $ressource = @fopen($chemin, 'rb');
        if ($ressource === false) {
            throw new RuntimeException('fichier illisible : ' . basename($chemin));
        }
        $taille = @filesize($chemin);

        $reponse = $reponse->withBody(new Stream($ressource));
        if (is_int($taille) && $taille >= 0) {
            $reponse = $reponse->withHeader('Content-Length', (string) $taille);
        }

        return $reponse;
    }
}
