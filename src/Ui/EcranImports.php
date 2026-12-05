<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Config;
use Ged\Ingestion\Imports;
use PDO;
use Throwable;

/**
 * Écran « Mes imports » : le bilan d'un glisser-déposer reste consultable après coup. Il reprend les
 * compteurs du panneau « Import terminé », la liste des pièces à vérifier (lien vers À traiter filtré),
 * les doublons avec leurs trois gestes, et les pièces classées avec leur dossier.
 */
final class EcranImports
{
    public function __construct(private readonly Config $config, private readonly PDO $pdo)
    {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        $config = new Config($racine ?? dirname(__DIR__, 2));

        return new self($config, \Ged\Base::pdo($config));
    }

    /**
     * @return array<string, mixed>
     */
    public function donnees(int $selection, string $csrf, string $erreurDemandee = '', string $message = '', ?string $auteur = null): array
    {
        try {
            Imports::installer($this->pdo);
        } catch (Throwable $e) {
            error_log('Mes imports : table du bilan indisponible — ' . $e->getMessage());
        }
        $imports = new Imports($this->config, $this->pdo);
        $recents = [];
        $bilan = null;
        $erreur = null;
        try {
            $recents = $imports->lister(30, $auteur);
            $choisi = $selection;
            if ($choisi < 1 && $recents !== []) {
                $choisi = (int) $recents[0]['id'];
            }
            if ($choisi > 0 && in_array($choisi, array_map('intval', array_column($recents, 'id')), true)) {
                $bilan = $imports->bilan($choisi);
            }
        } catch (Throwable $e) {
            $erreur = 'Bilans d’import illisibles : ' . $e->getMessage();
            error_log('Mes imports : ' . $e->getMessage());
        }

        return [
            'ecran' => 'imports',
            'recents' => $recents,
            'bilan' => $bilan,
            'selection' => $bilan['id'] ?? 0,
            'csrf' => $csrf,
            'erreur' => $erreur ?? ($erreurDemandee !== '' ? $erreurDemandee : null),
            'message' => $message,
        ];
    }
}
