<?php

declare(strict_types=1);

namespace Ged\DepotTemporaire;

use Ged\Config;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Route du dépôt temporaire (dépassement M-Files, `POST /files`) :
 *
 *   POST /api/v1/depot-temporaire   (multipart `fichier`, facultatif `nom`)
 *     → 201 {id, nom, taille, empreinte, expire_le}
 *
 * Le dépôt est ensuite CONSOMMÉ par la création du document (identifiant dans le corps), une seule
 * fois. Permission `documents:deposer` déclarée dans le registre (garde centrale), CSRF exigé pour
 * un POST : un identifiant de dépôt vaut une écriture.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->post('/api/v1/depot-temporaire', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $fichier = $req->getUploadedFiles()['fichier'] ?? null;
            if ($fichier === null || (int) $fichier->getError() !== UPLOAD_ERR_OK) {
                return self::json($rep, 400, ['cause' => 'fichier manquant ou transfert incomplet']);
            }
            $temporaire = null;
            try {
                $temporaire = (string) $fichier->getStream()->getMetadata('uri');
                $nom = trim((string) ($corps['nom'] ?? ''));
                if ($nom === '') {
                    $nom = (string) $fichier->getClientFilename();
                }
                $session = $req->getAttribute('ged.session');
                $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
                $depot = (new Depot($config))->stocker($temporaire, $nom, $auteur);

                return self::json($rep, 201, $depot);
            } catch (Throwable $e) {
                error_log('[GEDv2 depot-temporaire] POST /api/v1/depot-temporaire : ' . $e->getMessage());

                return self::json($rep, 422, ['cause' => $e->getMessage()]);
            } finally {
                if (is_string($temporaire) && $temporaire !== '' && is_file($temporaire)
                    && str_contains($temporaire, sys_get_temp_dir())) {
                    @unlink($temporaire);
                }
            }
        });
    }

    /** @param array<string, mixed> $corps */
    private static function json(Reponse $rep, int $code, array $corps): Reponse
    {
        $rep->getBody()->write((string) json_encode($corps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($code);
    }
}
