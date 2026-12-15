<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Config;
use Ged\DepotFileserver\DossiersReception;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Expertise;
use Ged\Classement\Nuage\FabriqueNuage;
use Ged\Classement\InfomaniakClient;
use Ged\Contrats\Classeur;
use Ged\Contrats\Depot;
use Ged\Ingestion\Imap\ConnexionDifferee;
use Ged\Ingestion\Imap\ImapBoite;
use Ged\Ingestion\Ocr\Chaine;
use PDO;

/**
 * Assemble le pilote d'ingestion depuis la configuration (.env). Deux portes d'entrée, pas plus :
 *
 *   INGESTION_DOSSIER=…                 dossier surveillé (scanner, synchronisation, glisser-déposer)
 *   INGESTION_IMAP_HOTE=…               adresse d'ingestion (on y envoie ou transfère ses courriels)
 *   INGESTION_IMAP_PORT=993  INGESTION_IMAP_UTILISATEUR=…  INGESTION_IMAP_MOT_DE_PASSE=…
 *   INGESTION_IMAP_EXPEDITEURS=moi@exemple.ch,@exemple.ch   (vide = tout expéditeur accepté)
 *   CMD4_PYTHON=…  CMD4_PRODUIT=…       moteur de découpe (ClearMyDocs v4)
 *
 * Gmail, Microsoft 365 et les règles de tri avancées passent par ClearMyMails, pas par ici.
 */
final class Fabrique
{
    /** @return list<Source> */
    public static function sources(Config $config, PDO $pdo): array
    {
        $travail = self::zoneTravail($config) . '/recus';
        $sources = [];
        $dossierIngestion = '';
        if ($config->get('INGESTION_DOSSIER') !== '') {
            $dossierIngestion = rtrim(str_replace('\\', '/', $config->chemin('INGESTION_DOSSIER', '')), '/');
            $sources[] = new SourceDossier($dossierIngestion, $travail, self::zoneTravail($config) . '/etat-dossier.json');
        }
        // Dossiers de réception désignés dans Dépôt surveillé : leurs pièces arrivent dans « À traiter »
        // sans que l'original soit déplacé ni supprimé du partage.
        $vus = $dossierIngestion !== '' ? [$dossierIngestion => true] : [];
        foreach ((new DossiersReception($config))->sourcesAbsolues() as $reception) {
            $chemin = rtrim(str_replace('\\', '/', $reception['chemin']), '/');
            if ($chemin === '' || isset($vus[$chemin])) {
                continue;
            }
            $vus[$chemin] = true;
            $id = preg_replace('/[^a-z0-9-]+/', '-', strtolower($reception['id'])) ?: substr(hash('sha256', $chemin), 0, 12);
            $sources[] = new SourceReception($chemin, $travail,
                self::zoneTravail($config) . '/etat-reception-' . $id . '.json');
        }
        $hote = $config->get('INGESTION_IMAP_HOTE');
        if ($hote !== '') {
            $utilisateur = $config->get('INGESTION_IMAP_UTILISATEUR');
            $boite = new ConnexionDifferee(static fn () => new ImapBoite(
                $hote,
                (int) $config->get('INGESTION_IMAP_PORT', '993'),
                $utilisateur,
                $config->get('INGESTION_IMAP_MOT_DE_PASSE'),
                $config->get('INGESTION_IMAP_CHIFFREMENT', 'ssl'),
            ), strtolower($utilisateur . '@' . $hote));
            $expediteurs = array_values(array_filter(array_map('trim', explode(',', $config->get('INGESTION_IMAP_EXPEDITEURS')))));
            $sources[] = new SourceAdresse($boite, $pdo, $travail, $expediteurs);
        }

        // API d'entrée (secteur Jonctions) : reprise des fichiers déposés mais pas encore enregistrés après une panne.
        if (class_exists(\Ged\Jonctions\SourceApi::class)) {
            $sources[] = new \Ged\Jonctions\SourceApi(self::zoneTravail($config) . '/api', new Travaux($pdo), $pdo);
        }

        return $sources;
    }

    public static function pilote(Config $config, PDO $pdo, ?Depot $depot, ?Classeur $classeur = null): Pilote
    {
        return new Pilote(new Travaux($pdo), self::sources($config, $pdo), self::decoupeur($config), $depot, $classeur,
            self::zoneTravail($config), $config,
            ($chaine = Chaine::depuisConfig($config)),
            $depot !== null ? new Amelioration($config, $pdo, $depot, $chaine, $classeur) : null,
            self::expertise($config, $pdo, $depot));
    }

    /**
     * Découpe : CMD v4 seulement s'il est configuré ET répond ; sinon la découpe interne, qui ne
     * scinde que sur un séparateur explicite. Un greffon absent ne casse donc rien.
     */
    public static function decoupeur(Config $config): Decoupeur
    {
        $cmd4 = new \Ged\Ingestion\Ocr\Cmd4($config);
        if ($cmd4->configure() && $cmd4->disponible()) {
            $racine = trim($config->get('CMD4_RACINE'));
            if ($racine === '') {
                $racine = $config->get('CMD4_PRODUIT');
            }

            $python = trim($config->get('CMD4_PYTHON'));
            if ($python === '') {
                $python = PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
            }

            return new Cmd4Decoupeur(
                $python,
                $racine,
                (int) $config->get('CMD4_DELAI_S', '900'),
                filter_var($config->get('CMD4_VISION_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN),
            );
        }

        return new DecoupeurInterne();
    }

    /** Niveau 2 : nul tant que `IA_NUAGE=1` n'est pas posé ou qu'aucun fournisseur n'est prêt. */
    public static function expertise(Config $config, PDO $pdo, ?Depot $depot): ?Expertise
    {
        if ($depot === null) {
            return null;
        }
        $client = FabriqueNuage::client($config);

        return $client === null ? null : new Expertise($config, $pdo, $depot, $client);
    }

    /** File d'amélioration OCR (niveau 1) : nulle sans dépôt, inerte sans moteur de vision. */
    public static function amelioration(Config $config, PDO $pdo, ?Depot $depot, ?Classeur $classeur = null): ?Amelioration
    {
        if ($depot === null) {
            return null;
        }

        return new Amelioration($config, $pdo, $depot, Chaine::depuisConfig($config), $classeur);
    }

    /**
     * Le classement de production : d'abord le serveur local compatible OpenAI (`IA_*`), puis la
     * configuration Infomaniak historique si elle est encore active, sinon le client inerte. Aucun
     * moteur n'est requis pour classer : les règles et les habitudes restent le socle.
     */
    public static function classeur(Config $config, PDO $pdo): Classeur
    {
        $local = ClientCompatibleOpenAi::depuisConfig($config);
        if ($local->disponible()) {
            return new ClasseurGed($config, $pdo, $local);
        }
        $infomaniak = new InfomaniakClient($config);

        return new ClasseurGed($config, $pdo, $infomaniak->disponible() ? $infomaniak : new ClientIaNul());
    }

    public static function zoneTravail(Config $config): string
    {
        return $config->chemin('INGESTION_TRAVAIL', 'var/ingestion');
    }
}
