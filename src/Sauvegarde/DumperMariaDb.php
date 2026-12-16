<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;

/**
 * Dump officiel `mariadb-dump --single-transaction` : la base est photographiée dans UNE transaction
 * (InnoDB), sans verrou de table bloquant pour le service. Le mot de passe ne passe JAMAIS par la
 * ligne de commande : un fichier d'options temporaire, supprimé aussitôt, porte les identifiants.
 */
final class DumperMariaDb implements Dumper
{
    public function __construct(
        private readonly Config $config,
        private readonly ?Binaires $binaires = null,
    ) {
    }

    public function produire(Config $config, string $fichier): void
    {
        $binaires = $this->binaires ?? new Binaires($this->config);
        $dump = $binaires->mariadbDump();
        if ($dump === null) {
            throw new ErreurSauvegarde('mariadb-dump introuvable : installez le client MariaDB'
                . ' ou renseignez SAUVEGARDE_MARIADB_DUMP');
        }
        $base = (string) $config->get('DB_NAME', 'gedv2');
        $options = $this->fichierOptions($config);
        try {
            $resultat = Processus::executer([
                $dump,
                '--defaults-extra-file=' . $options,
                '--single-transaction',
                '--quick',
                '--skip-lock-tables',
                '--no-tablespaces',
                '--routines',
                '--triggers',
                '--events',
                '--default-character-set=utf8mb4',
                $base,
            ], null, $fichier, 600);
        } finally {
            if (is_file($options)) {
                @unlink($options);
            }
        }
        if ($resultat['code'] !== 0) {
            throw new ErreurSauvegarde('mariadb-dump a échoué (code ' . $resultat['code'] . ') : '
                . ($resultat['erreur'] !== '' ? $resultat['erreur'] : 'cause non fournie'));
        }
        if (!is_file($fichier) || filesize($fichier) === 0) {
            throw new ErreurSauvegarde('mariadb-dump n’a produit aucun fichier SQL');
        }
    }

    private function fichierOptions(Config $config): string
    {
        $fichier = tempnam(sys_get_temp_dir(), 'kged-dump-');
        if ($fichier === false) {
            throw new ErreurSauvegarde('mariadb-dump : fichier d’options temporaire impossible');
        }
        $hote = (string) $config->get('DB_HOST', '127.0.0.1');
        $port = (string) $config->get('DB_PORT', '3307');
        $utilisateur = (string) $config->get('DB_USER', 'root');
        $motDePasse = (string) $config->get('DB_PASS');
        $lignes = ["[client]", 'host=' . self::valeurOption($hote), 'port=' . self::valeurOption($port),
            'user=' . self::valeurOption($utilisateur)];
        if ($motDePasse !== '') {
            $lignes[] = 'password=' . self::valeurOption($motDePasse);
        }
        // MariaDB 11.8+ exige TLS par défaut ; un serveur local sans TLS se déclare par DB_SSL=0.
        if ($config->get('DB_SSL', '') === '0') {
            $lignes[] = 'ssl=0';
        }
        if (file_put_contents($fichier, implode("\n", $lignes) . "\n") === false) {
            @unlink($fichier);
            throw new ErreurSauvegarde('mariadb-dump : identifiants temporaires non écrits');
        }
        @chmod($fichier, 0600);

        return $fichier;
    }

    private static function valeurOption(string $valeur): string
    {
        return '"' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $valeur) . '"';
    }
}
