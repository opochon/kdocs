<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;

/**
 * Rejeu du dump par le client officiel MariaDB. Le fichier SQL est fourni sur l'entrée standard
 * (aucune valeur de saisie dans l'argv), les identifiants passent par un fichier d'options
 * temporaire. Toute erreur du client est NOMMÉE avec son code et sa sortie d'erreur.
 */
final class RestaurateurMariaDb implements RestaurateurBase
{
    public function __construct(
        private readonly Config $config,
        private readonly ?Binaires $binaires = null,
    ) {
    }

    public function rejouer(string $fichierSql, Config $config): void
    {
        if (!is_file($fichierSql) || filesize($fichierSql) === 0) {
            throw new ErreurSauvegarde('restauration de la base : dump SQL absent ou vide — ' . $fichierSql);
        }
        $binaires = $this->binaires ?? new Binaires($this->config);
        $client = $binaires->client();
        if ($client === null) {
            throw new ErreurSauvegarde('client MariaDB introuvable : installez-le ou renseignez SAUVEGARDE_MARIADB_CLIENT');
        }
        $base = (string) $config->get('DB_NAME', 'gedv2');
        $options = $this->fichierOptions($config);
        $sortie = tempnam(sys_get_temp_dir(), 'kged-restauration-');
        if ($sortie === false) {
            @unlink($options);
            throw new ErreurSauvegarde('restauration de la base : fichier de sortie temporaire impossible');
        }
        try {
            $resultat = Processus::executer([
                $client,
                '--defaults-extra-file=' . $options,
                '--default-character-set=utf8mb4',
                $base,
            ], $fichierSql, $sortie, 900);
        } finally {
            if (is_file($options)) {
                @unlink($options);
            }
            if (is_file($sortie)) {
                @unlink($sortie);
            }
        }
        if ($resultat['code'] !== 0) {
            throw new ErreurSauvegarde('le client MariaDB a refusé le dump (code ' . $resultat['code'] . ') : '
                . ($resultat['erreur'] !== '' ? $resultat['erreur'] : 'cause non fournie'));
        }
    }

    private function fichierOptions(Config $config): string
    {
        $fichier = tempnam(sys_get_temp_dir(), 'kged-restauration-options-');
        if ($fichier === false) {
            throw new ErreurSauvegarde('restauration de la base : fichier d’options temporaire impossible');
        }
        $lignes = ['[client]',
            'host="' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $config->get('DB_HOST', '127.0.0.1')) . '"',
            'port="' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $config->get('DB_PORT', '3307')) . '"',
            'user="' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $config->get('DB_USER', 'root')) . '"',
        ];
        $motDePasse = (string) $config->get('DB_PASS');
        if ($motDePasse !== '') {
            $lignes[] = 'password="' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $motDePasse) . '"';
        }
        if ($config->get('DB_SSL', '') === '0') {
            $lignes[] = 'ssl=0';
        }
        if (file_put_contents($fichier, implode("\n", $lignes) . "\n") === false) {
            @unlink($fichier);
            throw new ErreurSauvegarde('restauration de la base : identifiants temporaires non écrits');
        }
        @chmod($fichier, 0600);

        return $fichier;
    }
}
