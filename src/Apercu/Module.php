<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Config;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Slim\Exception\HttpNotFoundException;

/**
 * Routes du secteur Recherche & aperçu. Chaque route déclare `document.voir` (middleware Permission) :
 * le secteur Droits refusera tout ce qui n'a pas de permission, et l'aperçu n'est pas une exception.
 *
 * Enregistré automatiquement par `src/Kernel.php` : aucune modification du Kernel n'est nécessaire.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        // Détection de l'outil par configuration (M1 Windows, serveur Linux) AVANT toute route d'aperçu.
        Outils::depuisConfig($config);
        ConvertisseurMsg::depuisConfig($config);
        $source = Source::depuis($config);
        $cache = Miniature::dossier($source);

        // Écran d'aperçu : le vrai document remplace la page de papier des maquettes quand un fichier existe.
        $app->get('/documents/{id:[0-9]+}/apercu', function (Requete $req, Reponse $rep, array $args) use ($config, $source, $cache, $vue): Reponse {
            $piece = self::piece($req, $source, $args, $config);
            $cachePiece = self::cachePiece($piece, $cache, $config);
            // Cadre unique : la page autonome écrit le MÊME <head> (kg.css empreintée, thème, nonce,
            // attributs du <body>) et le MÊME pied que les autres écrans. Elle demandait encore
            // bootstrap.min.css, ged.css et bootstrap-ged.css, retirées du produit avec l'ancien
            // moteur : trois 404 par chargement, qui refusaient aussi le style de la page
            // (budget-apercu). Aucune seconde feuille n'est introduite ici.
            $cadre = new \Ged\Ui\Cadre($config->racine());
            $cadre->definirRequete($req);
            error_log('DEBUG-APERCU route atteinte');

            return $vue->rendre($rep, 'partiels/visionneuse.twig', [
                'autonome' => true,
                'piece' => self::vuePiece($piece),
                'rendu' => self::rendu($piece, $cachePiece),
                'cadre_tete' => $cadre->tete(rtrim($piece->titre) . ' · Aperçu', [
                    'ecran' => 'apercu',
                    'csrf' => \Ged\Ui\Ecrans::jetonCsrf($req),
                ]),
                // La visionneuse vit dans le pied : elle lit les `[data-visionneuse]` déjà rendus.
                'cadre_pied' => $cadre->pied([
                    'scripts' => '<script src="/assets/js/visionneuse.js" type="module"></script>',
                ]),
            ]);
        })->add(new Permission());

        // Contenu affichable par la visionneuse : le PDF, l'image, ou leur conversion hors requête.
        $app->get('/documents/{id:[0-9]+}/apercu/fichier', function (Requete $req, Reponse $rep, array $args) use ($source, $cache, $config): Reponse {
            $piece = self::piece($req, $source, $args, $config);

            return self::contenu($rep, $piece, self::cachePiece($piece, $cache, $config));
        })->add(new Permission());

        // Téléchargement du fichier original, jamais transformé.
        $app->get('/documents/{id:[0-9]+}/fichier', function (Requete $req, Reponse $rep, array $args) use ($source, $config): Reponse {
            $piece = self::piece($req, $source, $args, $config);

            return self::servir($rep, $piece->chemin, self::mime($piece), \Ged\Socle\ReponseFlux::disposition($piece->nom()));
        })->add(new Permission());

        // Copie d'archivage PDF/A-2b (lot ged-pdfa-1) : la copie normalisée pour la consultation longue
        // durée, jamais l'original. Un document sans copie prête le dit en 404 nommé, pas un 500.
        $app->get('/documents/{id:[0-9]+}/pdfa', function (Requete $req, Reponse $rep, array $args) use ($source, $config): Reponse {
            $piece = self::piece($req, $source, $args, $config);
            $copie = null;
            try {
                $copie = \Ged\Ingestion\CopieArchivage::depuis($config)->telechargeable($piece->chemin, $piece->id);
            } catch (\Throwable $e) {
                error_log(sprintf('[GEDv2 pdfa] téléchargement impossible pour le document %d : %s', $piece->id, $e->getMessage()));
            }
            if ($copie === null || !is_file($copie)) {
                return self::erreur($rep, 404, 'copie d’archivage PDF/A indisponible');
            }

            return self::servir($rep, $copie, 'application/pdf', \Ged\Socle\ReponseFlux::disposition(basename($copie)));
        })->add(new Permission());

        // Vignette de première page : servie telle quelle, jamais générée dans la requête.
        $app->get('/documents/{id:[0-9]+}/miniature', function (Requete $req, Reponse $rep, array $args) use ($source, $cache, $config): Reponse {
            $piece = self::piece($req, $source, $args, $config);
            $vignette = Miniature::cheminVignette($piece, self::cachePiece($piece, $cache, $config));
            if (!is_file($vignette)) {
                return self::erreur($rep, 404, Outils::MSG_VIGNETTE);
            }

            // Cache COURT et privé : une vignette est stable entre deux affichages, et le dossier de
            // 100 pièces ne doit pas revalider 100 fois la même image. Elle est refaite par le job si
            // le contenu change (nouvelle miniature écrite sous le même nom).
            return self::servir($rep, $vignette, 'image/png')
                ->withHeader('Cache-Control', 'private, max-age=300');
        })->add(new Permission());

        // Explorateur de documents (lot explorateur, 03-12-2026) : routes JSON bornées du secteur. Le
        // module vit dans `src/Explorateur/` et s'enregistre ici pour ne pas modifier le Kernel (contrat
        // commun). Les permissions sont déclarées dans le registre de DroitsRoutes.
        \Ged\Explorateur\Module::enregistrer($app, $config, $vue);
    }

    /** @param array<string, string> $args */
    private static function piece(Requete $req, Source $source, array $args, Config $config): Piece
    {
        $id = (int) ($args['id'] ?? 0);
        // Contrôle de source AVANT toute lecture de fichier : une source non autorisée est un 403
        // nommé et journalisé ; une source hors ligne est un 503 nommé, jamais un 500 muet.
        $session = $req->getAttribute('ged.session');
        $compte = is_array($session) && is_int($session['compte'] ?? null) && $session['compte'] > 0
            ? (int) $session['compte'] : null;
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
        $administrateur = in_array('*', $permissions, true);
        $acteur = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
        $sourceId = 1;
        try {
            $requete = \Ged\Base::pdo($config)->prepare('SELECT source_id FROM documents WHERE id = ? LIMIT 1');
            $requete->execute([$id]);
            $trouve = $requete->fetchColumn();
            if ($trouve !== false && $trouve !== null && (int) $trouve > 0) {
                $sourceId = (int) $trouve;
            }
        } catch (\Throwable) {
            // Base indisponible : la résolution disque reste bornée à la source par défaut.
        }
        $infoSource = (new \Ged\Sources\Sources($config))->exigerAcces($sourceId, $compte, $administrateur, 'aperçu', $acteur);
        if (!$infoSource['disponible']) {
            throw new \Ged\Sources\ErreurSource(503, 'aperçu',
                'source « ' . $infoSource['nom'] . ' » indisponible : le montage est absent');
        }

        $piece = $source->parId($id);
        if ($piece === null || !$piece->existe()) {
            throw new HttpNotFoundException($req, 'Aperçu : document ' . (string) ($args['id'] ?? '?') . ' introuvable.');
        }

        return $piece;
    }

    /** Cache d'aperçu de la source de la pièce (séparé par source, jamais partagé entre deux fonds). */
    private static function cachePiece(Piece $piece, string $cacheDefaut, Config $config): string
    {
        if ($piece->racineSource === null) {
            return $cacheDefaut;
        }
        // Une source documentaire montée (partage existant) n'est jamais écrite par la GED :
        // ses aperçus et vignettes vivent dans le cache applicatif, pas dans le partage.
        try {
            $racine = rtrim(str_replace('\\', '/', $piece->racineSource), '/');
            foreach ((new \Ged\Sources\Sources($config))->tous() as $source) {
                $chemin = rtrim(str_replace('\\', '/', (string) ($source['chemin'] ?? '')), '/');
                if ($chemin !== '' && $chemin === $racine && !$source['est_defaut']) {
                    return rtrim($cacheDefaut, '/') . '/sources/' . substr(sha1($racine), 0, 12);
                }
            }
        } catch (\Throwable) {
            // Base ou schéma absents : le cache de la source reste le repli historique.
        }

        return Miniature::dossierDepuisRacine($piece->racineSource);
    }

    /**
     * Ce que la visionneuse doit charger. Un format non rendable donne un message nommé, jamais un cadre vide.
     *
     * @return array{url:string, categorie:string, pages:int, titre:string, message:string, html?:string}
     */
    private static function rendu(Piece $piece, string $cache): array
    {
        $url = '/documents/' . $piece->id . '/apercu/fichier';
        if ($piece->estPdf()) {
            return ['url' => $url, 'categorie' => 'pdf', 'pages' => $piece->pages, 'titre' => $piece->titre, 'message' => ''];
        }
        if ($piece->estImage()) {
            return ['url' => $url, 'categorie' => 'image', 'pages' => 1, 'titre' => $piece->titre, 'message' => ''];
        }
        if ($piece->estMessage()) {
            // Le message n'est pas une ressource à charger : le HTML est nettoyé ici et rendu en ligne.
            return ['url' => '', 'categorie' => 'message', 'pages' => 1, 'titre' => $piece->titre, 'message' => '', 'html' => self::messageHtml($piece, $cache)];
        }
        if ($piece->estTexte()) {
            // Texte : HTML déjà échappé et mis en cache hors requête ; illisible = cause nommée.
            return ['url' => '', 'categorie' => 'texte', 'pages' => 1, 'titre' => $piece->titre, 'message' => '', 'html' => self::texteHtml($piece, $cache)];
        }
        if ($piece->estBureautique()) {
            // Le PDF de prévisualisation déjà fabriqué hors requête est servi même si LibreOffice
            // n'est plus dans le PATH : le cache est la référence, pas la présence de l'outil. Le cache
            // de l'empreinte courante prime ; l'ancienne clé par identifiant n'est acceptée que si elle
            // est plus récente que le document (nouvelle version = nouvelle conversion).
            if (Miniature::apercuPdfExistant($piece, $cache) !== null) {
                return ['url' => $url, 'categorie' => 'pdf', 'pages' => $piece->pages, 'titre' => $piece->titre, 'message' => ''];
            }
            if (Outils::libreOffice() === null) {
                return ['url' => '', 'categorie' => 'bureautique', 'pages' => $piece->pages, 'titre' => $piece->titre, 'message' => Outils::MSG_LIBREOFFICE];
            }

            return ['url' => $url, 'categorie' => 'pdf', 'pages' => $piece->pages, 'titre' => $piece->titre, 'message' => ''];
        }

        return ['url' => '', 'categorie' => 'inconnu', 'pages' => 0, 'titre' => $piece->titre, 'message' => Outils::MSG_FORMAT];
    }

    private static function contenu(Reponse $rep, Piece $piece, string $cache): Reponse
    {
        if ($piece->estPdf()) {
            return self::servir($rep, $piece->chemin, 'application/pdf');
        }
        if ($piece->estImage()) {
            // Une image est servie par son aperçu borné quand il existe (cache) : jamais une photo
            // entière de plusieurs mégaoctets dans la visionneuse. Le TIFF, non affichable par un
            // navigateur, exige cet aperçu ; son absence est nommée.
            $png = Miniature::apercuImageExistant($piece, $cache);
            if ($png !== null) {
                return self::servir($rep, $png, 'image/png');
            }
            if ($piece->estTiff()) {
                return self::erreur($rep, 501, Outils::MSG_VIGNETTE);
            }

            return self::servir($rep, $piece->chemin, self::mime($piece));
        }
        if ($piece->estMessage()) {
            $rep->getBody()->write(self::messageHtml($piece, $cache));

            return $rep->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        }
        if ($piece->estTexte()) {
            $rep->getBody()->write(self::texteHtml($piece, $cache));

            return $rep->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        }
        if ($piece->estBureautique()) {
            $existant = Miniature::apercuPdfExistant($piece, $cache);
            if ($existant === null) {
                if (Outils::libreOffice() === null) {
                    return self::erreur($rep, 501, Outils::MSG_LIBREOFFICE);
                }
                // Repli à la demande (le cache est normalement posé hors requête par l'ingestion ou
                // `tools/tache.php apercus`). Le PDF publié est atomique et réutilisé ensuite.
                $pdf = Miniature::cheminApercuPdf($piece, $cache);
                $raison = (new Miniature())->genererApercuPdf($piece, $pdf);
                if ($raison !== null) {
                    return self::erreur($rep, 501, $raison);
                }
                $existant = $pdf;
            }

            return self::servir($rep, $existant, 'application/pdf');
        }

        return self::erreur($rep, 415, Outils::MSG_FORMAT);
    }

    private static function servir(Reponse $rep, string $chemin, string $type, ?string $disposition = null): Reponse
    {
        // Flux : le PDF ou l'image n'est jamais chargé entier en mémoire avant l'envoi.
        $rep = \Ged\Socle\ReponseFlux::attacher($rep, $chemin)
            ->withHeader('Content-Type', $type)
            ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');
        if ($disposition !== null) {
            $rep = $rep->withHeader('Content-Disposition', $disposition);
        }

        return $rep;
    }

    private static function erreur(Reponse $rep, int $code, string $cause): Reponse
    {
        $reference = substr(hash('sha256', 'apercu:' . $cause . microtime()), 0, 10);
        $rep->getBody()->write((string) json_encode([
            'etape' => 'GET /documents/{id}/…',
            'cause' => $cause,
            'reference' => $reference,
        ], JSON_UNESCAPED_UNICODE));

        return $rep->withStatus($code)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private static function mime(Piece $piece): string
    {
        return match ($piece->extension) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            'avif' => 'image/avif',
            'tif', 'tiff' => 'image/tiff',
            'eml' => 'message/rfc822',
            'msg' => 'application/vnd.ms-outlook',
            'txt' => 'text/plain; charset=utf-8',
            default => 'application/octet-stream',
        };
    }

    /**
     * Rendu HTML NETTOYÉ d'un message `.eml` ou `.msg`, servi depuis le cache d'empreinte. Le lecteur
     * vit dans le secteur Jonctions (source de la jonction ClearMyMails) ; l'aperçu n'affiche que le
     * HTML assaini (aucun script, aucune ressource distante). La conversion `.msg` est faite côté
     * serveur et mise en cache ; une absence d'outil est une cause nommée.
     */
    private static function messageHtml(Piece $piece, string $cache): string
    {
        $dest = Miniature::cheminMessage($piece, $cache);
        if (!is_file($dest)) {
            $raison = (new Miniature())->genererMessage($piece, $dest);
            if ($raison !== null) {
                return '<p class="visionneuse-message" data-testid="visionneuse-message">'
                    . htmlspecialchars($raison, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>';
            }
        }
        $html = @file_get_contents($dest);

        return is_string($html) && $html !== ''
            ? $html
            : '<p class="visionneuse-message" data-testid="visionneuse-message">' . Miniature::MSG_MESSAGE_ILLISIBLE . '</p>';
    }

    /** Rendu HTML échappé d'un fichier texte, servi depuis le cache d'empreinte. */
    private static function texteHtml(Piece $piece, string $cache): string
    {
        $dest = Miniature::cheminTexte($piece, $cache);
        if (!is_file($dest)) {
            $raison = (new Miniature())->genererTexte($piece, $dest);
            if ($raison !== null) {
                return '<p class="visionneuse-message" data-testid="visionneuse-message">'
                    . htmlspecialchars($raison, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>';
            }
        }
        $html = @file_get_contents($dest);

        return is_string($html) && $html !== ''
            ? $html
            : '<p class="visionneuse-message" data-testid="visionneuse-message">aperçu indisponible : texte illisible</p>';
    }

    /** @return array{id:int, titre:string, categorie:string, pages:int} */
    private static function vuePiece(Piece $piece): array
    {
        return ['id' => $piece->id, 'titre' => $piece->titre, 'categorie' => $piece->categorie, 'pages' => $piece->pages];
    }
}
