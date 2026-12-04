<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * INSTALLATION de la veille du dépôt fichier : ce que `tools/installer.php` et
 * `tools/mettre-a-niveau.php` appellent, dans cet ordre :
 *
 *   1. manifeste d'empreintes (photographie de départ d'un fonds déjà peuplé) ;
 *   2. premier relevé complet, avec progression (versions + garantie + journal) ;
 *   3. planification système toutes les cinq minutes.
 *
 * En environnement de test (`APP_ENV=test` ou base `gedv2_test`), l'étape 2 se limite au manifeste
 * et AUCUNE tâche système n'est posée : PHPUnit ne doit jamais toucher au crontab du poste ni
 * versionner le corpus partagé. Les tests de bout en bout injectent un ordonnanceur espion.
 */
final class Installation
{
    public function __construct(
        private readonly Veille $veille,
        private readonly Planification $planification,
        private readonly bool $releveComplet = true,
    ) {
    }

    public static function depuisConfig(Config $config, ?Ordonnanceur $ordonnanceur = null): self
    {
        $test = $config->get('APP_ENV', '') === 'test' || $config->get('DB_NAME', 'gedv2') === 'gedv2_test';
        if ($ordonnanceur === null && $test) {
            $ordonnanceur = new OrdonnanceurNeutre();
        }

        return new self(
            Veille::depuisConfig($config),
            Planification::depuisConfig($config, $ordonnanceur),
            !$test,
        );
    }

    public function veille(): Veille
    {
        return $this->veille;
    }

    public function planification(): Planification
    {
        return $this->planification;
    }

    /**
     * @param null|\Closure(int, int):void $progression appelé après chaque fichier du relevé
     * @return array{manifeste:bool, releve:null|array<string, mixed>, planification:array{ok:bool, message:string}}
     */
    public function poser(?\Closure $progression = null): array
    {
        $manifeste = $this->veille->assurerManifeste();
        if (!$this->releveComplet) {
            return [
                'manifeste' => $manifeste,
                'releve' => null,
                'planification' => ['ok' => false, 'message' => 'environnement de test : aucune tâche système n’est posée'],
            ];
        }
        $releve = $this->veille->passer($progression);

        return [
            'manifeste' => $manifeste,
            'releve' => $releve,
            'planification' => $this->planification->poser(),
        ];
    }

    /**
     * Mise à jour : enregistre la planification SANS relancer tout le fonds. En test, ne touche à
     * rien et le dit.
     *
     * @return array{ok:bool, message:string}
     */
    public function planifier(): array
    {
        if (!$this->releveComplet) {
            return ['ok' => false, 'message' => 'environnement de test : aucune tâche système n’est posée'];
        }

        return $this->planification->poser();
    }
}
