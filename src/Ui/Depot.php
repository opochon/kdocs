<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Travaux;
use Ged\Jonctions\SourceApi;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * Dépôt de fichiers par l'interface (écran « Déposer » du mobile, étape 1).
 *
 * Le fichier reçu (typiquement une photo prise à l'appareil) entre dans la MÊME chaîne d'ingestion que
 * le dépôt de bureau : `Ged\Jonctions\SourceApi` écrit la copie de travail dans la zone d'ingestion puis
 * `Travaux::recevoir` enregistre un travail idempotent — exactement ce que fait la route d'entrée
 * `POST /api/v1/depots` (destination `ingestion`). La porte est ici la session et la permission
 * `documents:traiter`, pas un jeton d'application.
 *
 * Aucune suppression : un doublon est mis de côté, jamais perdu. Une panne d'un fichier n'empêche pas
 * les autres d'entrer, et l'erreur est nommée pour l'écran.
 */
final class Depot
{
    public function __construct(private readonly Config $config)
    {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        return new self(new Config($racine ?? dirname(__DIR__, 2)));
    }

    /**
     * Cause HUMAINE d'un échec de transfert PHP. Aucun code brut (`code 4`) n'atteint l'écran : le
     * message dit ce qui s'est passé et ce que l'utilisateur peut faire.
     */
    public static function messageTransfert(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_NO_FILE => 'Aucun fichier choisi',
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux pour le serveur',
            UPLOAD_ERR_PARTIAL => 'Transfert interrompu : recommencez l’envoi',
            UPLOAD_ERR_NO_TMP_DIR => 'Espace temporaire du serveur indisponible',
            UPLOAD_ERR_CANT_WRITE => 'Écriture du fichier impossible sur le serveur',
            UPLOAD_ERR_EXTENSION => 'Envoi arrêté par une extension du serveur',
            default => 'Transfert du fichier impossible',
        };
    }

    /**
     * @param list<UploadedFileInterface> $fichiers
     * @return list<array{nom:string, travail:?int, erreur:?string}>
     */
    public function recevoir(array $fichiers, string $auteur): array
    {
        if (!class_exists(SourceApi::class)) {
            throw new \RuntimeException('chaîne d’ingestion indisponible (secteur Jonctions absent)');
        }
        $pdo = Base::pdo($this->config);
        $source = new SourceApi(Fabrique::zoneTravail($this->config) . '/api', new Travaux($pdo), $pdo);

        $resultats = [];
        foreach ($fichiers as $fichier) {
            $nom = $fichier->getClientFilename() ?? 'depot';
            try {
                if ($fichier->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException(self::messageTransfert($fichier->getError()));
                }
                if (SourceApi::extensionAutorisee($nom) === null) {
                    throw new \RuntimeException(sprintf('type refusé : « %s » (types acceptés : %s)', $nom,
                        implode(', ', SourceApi::EXTENSIONS)));
                }
                $reception = $source->recevoir($fichier, $nom, ['source' => 'interface', 'auteur' => $auteur], 'web');
                $resultats[] = ['nom' => $nom, 'travail' => (int) $reception['travail'], 'erreur' => null];
            } catch (Throwable $e) {
                $resultats[] = ['nom' => $nom, 'travail' => null, 'erreur' => $e->getMessage()];
            }
        }

        return $resultats;
    }
}
