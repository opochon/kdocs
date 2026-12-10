<?php

declare(strict_types=1);

namespace Ged\Edition;

use Ged\Config;
use Ged\Jonctions\Jetons;

/**
 * L'agent local K-Docs vu depuis le serveur.
 *
 * Deux responsabilités, aucune table nouvelle :
 *  - l'ARTEFACT publié (`dist/Kdocs.AgentPoste-Installateur.zip`, hors git) que l'application
 *    propose au téléchargement depuis « Réglages › Appareils reliés » ; un artefact absent n'est
 *    jamais un lien mort : le service rend `null` et l'écran nomme la cause ;
 *  - les APPAREILS réellement appairés du compte (jetons `kdocs` actifs), qui décident si le
 *    bouton « Ouvrir dans Word » peut parler à un agent et sinon proposent l'installation.
 *
 * Aucun secret ne sort d'ici : le jeton d'appareil est haché en base et n'est jamais relu.
 */
final class AgentPoste
{
    /** Application des jetons d'appareil de l'agent local (voir `Jetons::creerAppairage`). */
    public const APPLICATION = 'kdocs';

    /** Nom du paquet publié (exécutable unique + installateur PowerShell). */
    public const NOM_ARCHIVE = 'Kdocs.AgentPoste-Installateur.zip';

    /** Nom de l'exécutable à l'intérieur du paquet. */
    public const NOM_EXE = 'Kdocs.AgentPoste.exe';

    /** Nom de l'exécutable du connecteur Rust (binaire unique, sans installateur). */
    public const NOM_CONNECTEUR = 'kdocs-connecteur.exe';

    /** Manifeste de publication des clients (`dist/clients.json`) : version et SHA-256. */
    public const NOM_MANIFESTE = 'clients.json';

    public function __construct(private readonly Config $config, private readonly Jetons $jetons)
    {
    }

    /** Dossier de publication (hors git) : `AGENT_DIST` puis `dist/` à la racine. */
    public function dossierDistribution(): string
    {
        return $this->config->chemin('AGENT_DIST', 'dist');
    }

    /**
     * Le paquet réellement publié, ou `null` s'il n'existe pas encore (aucun lien mort).
     *
     * @return array{chemin:string, nom:string, taille:int, taille_lisible:string, modifie_le:string}|null
     */
    public function archive(): ?array
    {
        $chemin = $this->dossierDistribution() . '/' . self::NOM_ARCHIVE;
        if (!is_file($chemin)) {
            return null;
        }
        $taille = (int) filesize($chemin);
        if ($taille < 1) {
            return null;
        }

        return [
            'chemin' => $chemin,
            'nom' => self::NOM_ARCHIVE,
            'taille' => $taille,
            'taille_lisible' => self::taille($taille),
            'modifie_le' => date('d.m.Y H:i', (int) filemtime($chemin)),
        ];
    }

    /**
     * Le connecteur Rust réellement publié, ou `null` s'il ne l'est pas (aucun lien mort).
     *
     * Le manifeste `dist/clients.json` fait foi : il porte le nom, la version, la taille et
     * l'empreinte SHA-256. Un manifeste absent, illisible, ou dont l'empreinte ne correspond pas au
     * fichier publié est refusé — on ne propose jamais un exécutable dont on ne peut pas prouver
     * l'identité.
     *
     * @return array{chemin:string, nom:string, version:string, systeme:string, taille:int, taille_lisible:string, sha256:string, modifie_le:string}|null
     */
    public function connecteur(): ?array
    {
        $dossier = $this->dossierDistribution();
        $manifeste = $dossier . '/' . self::NOM_MANIFESTE;
        if (!is_file($manifeste)) {
            return null;
        }
        // Un manifeste copié depuis un éditeur Windows peut commencer par un BOM : il ne doit pas
        // faire échouer la lecture.
        $brut = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($manifeste));
        $donnees = json_decode($brut, true);
        if (!is_array($donnees)) {
            error_log('[GEDv2 edition] dist/clients.json n’est pas un JSON valide');

            return null;
        }
        $bloc = $donnees['connecteur'] ?? null;
        if (!is_array($bloc)) {
            return null;
        }
        $nom = (string) ($bloc['nom'] ?? self::NOM_CONNECTEUR);
        $version = trim((string) ($bloc['version'] ?? ''));
        $sha256 = strtolower(trim((string) ($bloc['sha256'] ?? '')));
        $chemin = $dossier . '/' . $nom;
        if ($version === '' || $sha256 === '' || !is_file($chemin)) {
            return null;
        }
        $taille = (int) filesize($chemin);
        if ($taille < 1) {
            return null;
        }
        $reel = strtolower((string) hash_file('sha256', $chemin));
        if (!hash_equals($sha256, $reel)) {
            error_log('[GEDv2 edition] le connecteur publié ne correspond pas à son manifeste (SHA-256)');

            return null;
        }

        return [
            'chemin' => $chemin,
            'nom' => $nom,
            'version' => $version,
            'systeme' => (string) ($bloc['systeme'] ?? 'Windows 10 ou ultérieur (64 bits)'),
            'taille' => $taille,
            'taille_lisible' => self::taille($taille),
            'sha256' => $reel,
            'modifie_le' => date('d.m.Y H:i', (int) filemtime($chemin)),
        ];
    }

    /**
     * Commande d'installation du connecteur Rust : elle porte le code d'appairage, jamais un jeton.
     */
    public function commandeConnecteur(string $serveur, string $code, string $verification, string $poste): string
    {
        $args = [
            self::NOM_CONNECTEUR . ' installer',
            '--serveur "' . rtrim(trim($serveur), '/') . '"',
            '--code "' . trim($code) . '"',
            '--verification "' . trim($verification) . '"',
        ];
        if (trim($poste) !== '') {
            $args[] = '--poste "' . trim($poste) . '"';
        }

        return implode(' ', $args);
    }

    /**
     * Appareils K-Docs du compte, actifs d'abord (le plus récent en tête). Le jeton reste en base,
     * haché : cet écran ne montre que l'appareil, la date et le dernier usage.
     *
     * @return list<array{id:int, appareil:string, cree_le:string, derniere_utilisation:?string, actif:bool}>
     */
    public function appareils(?int $compteId, string $compteIdentifiant): array
    {
        $lignes = array_filter(
            $this->jetons->listerAppareils($compteId, $compteIdentifiant),
            static fn (array $ligne): bool => (string) $ligne['application'] === self::APPLICATION,
        );

        return array_values(array_map(static fn (array $ligne): array => [
            'id' => (int) $ligne['id'],
            'appareil' => (string) $ligne['appareil'],
            'cree_le' => self::date((string) $ligne['cree_le']),
            'derniere_utilisation' => $ligne['derniere_utilisation'] === null
                ? null
                : self::date((string) $ligne['derniere_utilisation']),
            'actif' => (bool) $ligne['actif'],
        ], $lignes));
    }

    /** Vrai si au moins un agent K-Docs est appairé et actif pour ce compte. */
    public function appaire(?int $compteId, string $compteIdentifiant): bool
    {
        foreach ($this->appareils($compteId, $compteIdentifiant) as $appareil) {
            if ($appareil['actif']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Commande d'installation affichée à l'utilisateur : elle contient le code d'appairage (secret
     * à usage unique, expirant) mais jamais un jeton. Le poste reste le sien.
     */
    public function commande(string $serveur, string $code, string $verification, string $poste): string
    {
        $serveur = rtrim(trim($serveur), '/');
        $args = [
            'powershell -ExecutionPolicy Bypass -File installer-agent.ps1',
            '-SourceExe .\\' . self::NOM_EXE,
            '-Serveur "' . $serveur . '"',
            '-Code "' . trim($code) . '"',
            '-Verification "' . trim($verification) . '"',
        ];
        if (trim($poste) !== '') {
            $args[] = '-Poste "' . trim($poste) . '"';
        }

        return implode(' ', $args);
    }

    private static function date(string $valeur): string
    {
        $moment = strtotime($valeur);
        if ($moment === false) {
            return $valeur;
        }

        return (new \DateTimeImmutable('@' . $moment))
            ->setTimezone(new \DateTimeZone('Europe/Zurich'))
            ->format('d.m.Y H:i');
    }

    private static function taille(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1024 * 1024) {
            return round($octets / 1024) . ' Ko';
        }

        return round($octets / (1024 * 1024), 1) . ' Mo';
    }
}
