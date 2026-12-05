<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Config;
use Ged\EspacePartage\EspacePerso;
use Ged\Securite\Droits;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use Ged\Socle\Collaboration;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Registre;
use Ged\Workflows\Circuits;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Commande explicite de démonstration : aucune activation implicite et aucune base d'usage admise. */
final class DemoMaquette
{
    public const COMPTE = 'olivier.p@exemple.test';

    public function __construct(private readonly string $racine)
    {
    }

    public static function verifierDestination(string $base, string $fonds): void
    {
        if (preg_match('/^kged_maquette_[a-z0-9][a-z0-9_]{0,24}$/D', $base) !== 1) {
            throw new InvalidArgumentException('maquette : seule une base dédiée kged_maquette_<nom> est admise');
        }
        if ($fonds === '' || preg_match('#^(?:[A-Za-z]:[\\/]|/)#', $fonds) !== 1 || str_contains($fonds, '..') || is_link($fonds)) {
            throw new InvalidArgumentException('maquette : fonds absolu dédié requis, sans lien ni traversée');
        }
        if (is_dir($fonds) && count(array_diff(scandir($fonds) ?: [], ['.', '..'])) > 0) {
            $marqueur = $fonds . '/.maquette/destination.json';
            $etat = is_file($marqueur) ? json_decode((string) file_get_contents($marqueur), true, 512, JSON_THROW_ON_ERROR) : [];
            if (($etat['base'] ?? '') !== $base || ($etat['fonds'] ?? '') !== str_replace('\\', '/', rtrim($fonds, '/\\'))) {
                throw new InvalidArgumentException('maquette : fonds déjà peuplé sans marqueur correspondant ; aucune écriture');
            }
        }
    }

    /** Identifie le serveur de démonstration sans connexion SQL ni donnée d'usage. */
    public static function estInstance(Config $config): bool
    {
        $base = $config->get('DB_NAME');
        if (preg_match('/^kged_maquette_[a-z0-9][a-z0-9_]{0,24}$/D', $base) !== 1) {
            return false;
        }
        $fonds = str_replace('\\', '/', rtrim($config->chemin('STORAGE_ROOT', 'storage/documents'), '/\\'));
        $fichier = $fonds . '/.maquette/destination.json';
        if (!is_file($fichier)) {
            return false;
        }
        $etat = json_decode((string) file_get_contents($fichier), true);
        return is_array($etat) && ($etat['base'] ?? '') === $base && ($etat['fonds'] ?? '') === $fonds;
    }

    /** @return array<string, mixed> */
    public function semer(string $base, string $fonds, string $sources): array
    {
        self::verifierDestination($base, $fonds);
        $fonds = str_replace('\\', '/', rtrim($fonds, '/\\'));
        if (!is_file($sources . '/sources/Piece.dc.html')) {
            throw new InvalidArgumentException('maquette : source Piece.dc.html introuvable');
        }
        // Tout état annexe est aussi isolé : journaux, ingestion, versions et instantanés.
        foreach (self::environnement($base, $fonds) as $cle => $valeur) {
            putenv($cle . '=' . $valeur);
        }
        $config = new Config($this->racine);
        $serveur = BaseYii::pdoServeur($config);
        $tables = $serveur->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
        $tables->execute([$base]);
        if ((int) $tables->fetchColumn() > 0 && !is_file($fonds . '/.maquette/destination.json')) {
            throw new RuntimeException('maquette : base déjà peuplée sans fonds associé ; aucune écriture');
        }
        self::dossier($fonds . '/.maquette');
        self::dossier($fonds . '/.instantanes');
        $verrou = fopen($fonds . '/.instantanes/commande.lock', 'c');
        if ($verrou === false || !flock($verrou, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('maquette : une préparation est déjà en cours');
        }
        try {
            self::json($fonds . '/.maquette/destination.json', ['base' => $base, 'fonds' => $fonds]);
            $manifeste = $fonds . '/.maquette/manifest.json';
            $processus = proc_open(['node', $this->racine . '/tools/ui/exporter-maquette.mjs', $sources, $fonds . '/.maquette'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->racine);
            if (!is_resource($processus)) {
                throw new RuntimeException('maquette : exporteur Node impossible à démarrer');
            }
            fclose($pipes[0]);
            $sortie = stream_get_contents($pipes[1]); $erreur = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($processus) !== 0) {
                throw new RuntimeException('maquette : export des sources/PDF échoué : ' . $erreur . $sortie);
            }
            $source = json_decode((string) file_get_contents($fonds . '/.maquette/sources.json'), true, 512, JSON_THROW_ON_ERROR);
            Base::assurerBase($config);
            ApplicateurMigrations::mettreAJour(BaseYii::connexion($config));
            $pdo = Base::pdo($config);
            $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)')
                ->execute([self::COMPTE, password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), 'admin']);
            $requete = $pdo->prepare('SELECT id FROM comptes WHERE identifiant = ?');
            $requete->execute([self::COMPTE]); $compte = (int) $requete->fetchColumn();
            (new Droits($config, $pdo))->affecterRole('administrateur', $compte);
            $depot = new DepotFichiers($config);
            $ids = [];
            foreach ($source['pieces'] as $piece) {
                $id = $this->deposer($pdo, $depot, $fonds, $piece);
                $ids[$piece['origine']][] = $id;
                $ids['titres'][$piece['titre']] = $id;
            }
            $this->arbre($source['valeurs']['Main']['tree'], $fonds);
            $this->annexes($config, $source['valeurs'], $ids, $compte);
            $this->archivesEtCorbeille($config, $ids);
            $this->conflit($config, $ids['Fiche'][0]);
            $resultat = ['base' => $base, 'fonds' => $fonds, 'compte' => self::COMPTE, 'documents' => $ids,
                'empreintes' => $source['empreintes'], 'ecarts_sources' => $source['ecarts'],
                'note' => 'Les huit pièces définies par ATraiter sont semées ; quatre pièces annoncées n’ont aucune définition source.'];
            self::json($manifeste, $resultat);
            return $resultat;
        } finally {
            flock($verrou, LOCK_UN); fclose($verrou);
        }
    }

    /** @return array<string, string> */
    public static function environnement(string $base, string $fonds): array
    {
        return ['DB_NAME' => $base, 'APP_ENV' => 'test', 'STORAGE_ROOT' => $fonds, 'GED_MAIL_TRANSPORT' => 'fichier',
            'SECURITE_DOSSIER' => $fonds . '/.runtime/securite', 'INGESTION_DOSSIER' => $fonds . '/.runtime/entrant',
            'INGESTION_TRAVAIL' => $fonds . '/.runtime/ingestion', 'DEPOT_SEPARE' => $fonds . '/.runtime/versions',
            'DEPOT_EXPORT' => $fonds . '/.runtime/export', 'SECOURS_ROOT' => $fonds . '/.runtime/secours',
            'GED_MAIL_DOSSIER' => $fonds . '/.runtime/mails', 'TWIG_CACHE' => $fonds . '/.runtime/twig',
            'INSTANTANES_ROOT' => $fonds . '/.instantanes',
            'INGESTION_RELAIS_WEB_BUDGET' => '0'];
    }

    /** @param array<string, mixed> $piece */
    private function deposer(PDO $pdo, DepotFichiers $depot, string $fonds, array $piece): int
    {
        $requete = $pdo->prepare('SELECT id FROM documents WHERE titre = ? AND JSON_UNQUOTE(JSON_EXTRACT(meta, \'$.origine_maquette\')) = ? LIMIT 1');
        $requete->execute([$piece['titre'], $piece['origine']]);
        $id = (int) $requete->fetchColumn();
        if ($id > 0) {
            return $id;
        }
        $date = \DateTimeImmutable::createFromFormat('!d.m.Y', (string) $piece['date']);
        $statut = $piece['origine'] === 'ATraiter' ? 'a_controler' : match ($piece['statut']) {
            'Classé auto' => 'classe_auto', 'À contrôler' => 'a_controler', default => 'valide',
        };
        $id = $depot->deposer($fonds . '/.maquette/' . $piece['pdf'], [
            'titre' => $piece['titre'], 'type' => $piece['type'], 'emetteur' => $piece['emetteur'],
            'date' => $date ? $date->format('Y-m-d') : null, 'dossier' => $piece['dossier'],
            'montant' => (float) preg_replace('/[^0-9.]/', '', (string) ($piece['montantNu'] ?? $piece['montant'])),
            'statut' => $statut, 'source' => 'maquette', 'numero' => $piece['num'],
            'origine_maquette' => $piece['origine'],
            'texte' => $piece['texte'] ?? $piece['titre'] . "\n" . ($piece['raison'] ?? ''),
            'classement' => ['source' => 'ia', 'confiance' => ((int) ($piece['score'] ?? 95)) / 100,
                'raison' => $piece['raison'] ?? 'Données fictives de la maquette', 'preuve' => $piece['raison'] ?? ''],
        ]);
        $depot->mettreAJour($id, ['id' => $id], self::COMPTE);
        self::dossier($fonds . '/.apercu');
        if (!copy($fonds . '/.maquette/' . $piece['miniature'], $fonds . '/.apercu/' . $id . '.vignette.png')) {
            throw new RuntimeException('maquette : miniature non copiée');
        }
        return $id;
    }

    /** @param list<array<string, mixed>> $arbre */
    private function arbre(array $arbre, string $fonds): void
    {
        $annee = '';
        foreach ($arbre as $noeud) {
            $label = (string) $noeud['label'];
            if (preg_match('/^20\d{2}$/D', $label) === 1 || $label === 'Sans date') {
                $annee = $label; $chemin = $label;
            } else {
                $chemin = $annee . '/' . $label;
            }
            self::dossier($fonds . '/' . $chemin);
        }
    }

    /**
     * @param array<string, mixed> $valeurs
     * @param array<string, mixed> $ids
     */
    private function annexes(Config $config, array $valeurs, array $ids, int $compte): void
    {
        $circuits = new Circuits(Base::pdo($config));
        foreach ($valeurs['Workflows']['circuits'] as $i => $circuit) {
            $etats = array_map(static fn (array $e): array => ['nom' => $e['n'], 'libelle' => $e['n']], $circuit['etapes']);
            $existant = $circuits->parNom($circuit['nom']);
            $id = $existant === null ? $circuits->creer(['nom' => $circuit['nom'], 'actif' => true, 'etats' => $etats, 'transitions' => []]) : (int) $existant['id'];
            if ($i < 3 && $existant === null) {
                $circuits->demarrer($id, $ids['ATraiter'][$i], $etats[0]['nom'], self::COMPTE);
            }
        }
        $espace = new EspacePerso($config);
        foreach ($ids['Favoris'] as $id) {
            if (!$espace->estFavori(self::COMPTE, $id)) {
                $espace->ajouterFavori(self::COMPTE, $id);
            }
        }
        foreach ($ids['Recents'] as $id) {
            $espace->enregistrerConsultation(self::COMPTE, $id);
        }
        $collaboration = new Collaboration($config);
        foreach ($ids['Partages'] as $i => $id) {
            if ($collaboration->partages($id) === []) {
                $collaboration->partagerInterne($id, 'compte', $compte, $valeurs['Partages']['rows'][$i]['par']);
            }
        }
        // Les données sans adaptateur produit restent dans le fonds et portent leur origine exacte.
        // Elles ne sont jamais injectées dans le HTML pour simuler un écran conforme.
        (new Registre($config))->modifier('maquette-sources', static fn (): array => $valeurs);
        $audit = new \Ged\Securite\JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        $marqueur = $config->chemin('STORAGE_ROOT', 'storage/documents') . '/.maquette/journaux-semes.json';
        if (!is_file($marqueur)) {
            foreach ($valeurs['Journaux']['lignes'] as $ligne) {
                $audit->ajouter((string) $ligne['a'], (string) $ligne['p'], ['objet' => $ligne['o'], 'source' => $ligne['src']]);
            }
            self::json($marqueur, ['nombre' => count($valeurs['Journaux']['lignes'])]);
        }
    }

    /**
     * @param array<string, mixed> $ids
     */
    private function archivesEtCorbeille(Config $config, array $ids): void
    {
        $depot = new DepotFichiers($config);
        foreach ($ids['Corbeille'] as $id) {
            $fiche = $depot->fiche($id);
            if ($fiche !== null && $fiche['supprime_le'] === null) {
                $depot->miseALaCorbeille($id, self::COMPTE);
            }
        }
        $scelleur = new \Ged\Archivage\Scelleur($depot, new \Ged\Archivage\TsaSimulee(),
            new \Ged\Archivage\HorlogeSysteme(), new \Ged\Archivage\Retention($depot->racine(), new \Ged\Archivage\HorlogeSysteme()));
        foreach ($ids['Archives'] as $id) {
            $scelleur->sceller($id, self::COMPTE);
        }
        $instantanes = new \Ged\Instantanes\DepotInstantanes($config);
        if ($instantanes->registre() === []) {
            $instantanes->creer(self::COMPTE, 'applicatif');
        }
    }

    private function conflit(Config $config, int $document): void
    {
        $extraction = new \Ged\Fiche\Extraction($config);
        if ($extraction->conflits($document) !== []) {
            return;
        }
        $depot = new DepotFichiers($config);
        $fiche = $depot->fiche($document);
        if ($fiche === null) {
            throw new RuntimeException('maquette : document de conflit introuvable');
        }
        $source = $depot->cheminAbsolu((string) $fiche['chemin_relatif']);
        $copie = $config->chemin('STORAGE_ROOT', 'storage/documents') . '/.maquette/copie-extraite.pdf';
        if (!copy($source, $copie)) {
            throw new RuntimeException('maquette : copie extraite impossible');
        }
        // Trois versions conservées et une vraie extraction concurrente ; aucun conflit injecté dans le DOM.
        $depot->remplacerContenu($document, $copie, 'Marie B.');
        $depot->remplacerContenu($document, $copie, self::COMPTE);
        $extraction->extraire($document, self::COMPTE, 1440, 'Copie de démonstration');
        $depot->remplacerContenu($document, $copie, 'Marie B.');
        $extraction->reintegrer($document, $copie, self::COMPTE, 'Version de démonstration conservée');
    }

    private static function dossier(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException('maquette : création de dossier impossible : ' . $path);
        }
    }

    /** @param array<mixed> $valeur */
    private static function json(string $path, array $valeur): void
    {
        if (file_put_contents($path, json_encode($valeur, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('maquette : écriture impossible : ' . $path);
        }
    }
}
