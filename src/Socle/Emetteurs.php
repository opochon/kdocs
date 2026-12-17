<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Base;
use Ged\Classement\Correspondance;
use Ged\Classement\EmetteursEnDouble;
use Ged\Classement\Habitudes;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Securite\JournalAudit;
use RuntimeException;
use Throwable;

/**
 * Registre des ÉMETTEURS (modèle Paperless `Correspondent`) : un nom, une règle d'appariement
 * (`Matching` : algorithme, motif, sensibilité à la casse) et un état actif. Comme les étiquettes et
 * la nomenclature, il vit dans le fonds (`.ged/emetteurs.json`) : le dossier fait foi, une
 * reconstruction l'emporte.
 *
 * Le registre ne remplace pas l'historique : `Catalogue::emetteurs` continue de rendre les émetteurs
 * RÉELLEMENT portés par les documents lisibles. La liste exposée est l'union des deux, triée ; le
 * registre seul est ce que les verbes REST modifient.
 *
 * Zéro suppression (règle 4) : un émetteur ne se supprime pas, il se met en veille (`actif = false`) et
 * reste lisible pour les documents qui le portent.
 */
final class Emetteurs
{
    public const FICHIER = 'emetteurs';

    private readonly Registre $registre;

    public function __construct(private readonly Config $config)
    {
        $this->registre = new Registre($config);
    }

    /**
     * @return array{id:int, nom:string, algo:string, motif:string, insensible:bool, actif:bool}
     */
    public function ajouter(string $nom, string $algo = 'aucun', string $motif = '', bool $insensible = true): array
    {
        $matching = new Matching($nom, $motif, self::normaliserAlgo($algo), $insensible);
        foreach ($this->lister(false) as $e) {
            if (mb_strtolower($e['nom']) === mb_strtolower($matching->nom)) {
                throw new RuntimeException("émetteur : « {$matching->nom} » existe déjà");
            }
        }
        $id = 0;
        $this->registre->modifier(self::FICHIER, static function (array $etat) use ($matching, &$id): array {
            $entrees = (array) ($etat['emetteurs'] ?? []);
            $id = self::prochainId($entrees);
            $entrees[] = ['id' => $id] + self::ligne($matching) + ['actif' => true];

            return ['emetteurs' => $entrees];
        });

        return $this->lire($id) ?? throw new RuntimeException('émetteur : création non relue');
    }

    /**
     * Inscription idempotente du classement VALIDÉ (tri automatique ou humain) : la forme lue et la
     * variante sont rattachées au MÊME émetteur canonique, y compris quand elles ne diffèrent que par
     * une forme juridique (SA/AG/GmbH/Ltd), des accents, la casse ou la ponctuation. Aucun doublon
     * n'en naît.
     *
     * `$priorite = 'humain'` (validation dans À traiter) fait foi sur le libellé : une correction
     * humaine remplace la forme canonique existante (« Brico Depot SA » -> « Brico Dépôt SA ») tout
     * en conservant l'ancienne comme variante. En mode lecture (ingestion), un canon déjà établi —
     * notamment par une règle apprise — n'est jamais écrasé par une lecture OCR/IA différente.
     *
     * @return array{id:int, nom:string, algo:string, motif:string, insensible:bool, actif:bool, variantes:list<string>}
     */
    public function assurer(string $nom, ?string $variante = null, string $priorite = 'lecture'): array
    {
        $canonique = Regles::canonicaliserEmetteur(trim($nom));
        if ($canonique === '') {
            throw new RuntimeException('émetteur : nom vide, rien à apprendre');
        }
        $humain = $priorite === 'humain';
        $cle = Regles::normaliser($canonique);
        $variante = trim((string) $variante);
        $trouve = null;

        $this->registre->modifier(self::FICHIER, static function (array $etat) use ($nom, $canonique, $cle, $variante, $humain, &$trouve): array {
            $entrees = (array) ($etat['emetteurs'] ?? []);
            foreach ($entrees as &$e) {
                $e = (array) $e;
                $variantes = array_values(array_map('strval', (array) ($e['variantes'] ?? [])));
                $nomExistant = trim((string) ($e['nom'] ?? ''));
                $memes = self::memeEmetteur($nomExistant, $canonique);
                if (!$memes) {
                    foreach ($variantes as $v) {
                        if (self::memeEmetteur($v, $canonique)) {
                            $memes = true;
                            break;
                        }
                    }
                }
                if (!$memes) {
                    continue;
                }
                if ($humain && $nomExistant !== '' && $nomExistant !== $canonique) {
                    $e['variantes'] = self::ajouterVariante($variantes, $nomExistant, $cle);
                    $e['nom'] = $canonique;
                } else {
                    $e['variantes'] = $variantes;
                }
                $e['variantes'] = self::ajouterVariante($e['variantes'], trim($nom), $cle);
                $e['variantes'] = self::ajouterVariante($e['variantes'], $variante, $cle);
                $trouve = $e;

                return ['emetteurs' => $entrees];
            }
            unset($e);

            $id = self::prochainId($entrees);
            $variantes = self::ajouterVariante([], $variante, $cle);
            $variantes = self::ajouterVariante($variantes, trim($nom), $cle);
            $ligne = ['id' => $id, 'nom' => $canonique, 'algo' => Correspondance::AUCUN, 'motif' => '',
                'insensible' => true, 'actif' => true, 'variantes' => $variantes];
            $entrees[] = $ligne;
            $trouve = $ligne;

            return ['emetteurs' => $entrees];
        });

        return $trouve ?? throw new RuntimeException('émetteur : inscription non relue');
    }

    /**
     * Mémorise le CANON d'un émetteur déjà nommé par une règle apprise ou une source (dossier source,
     * règle validée) SANS traduire sa forme sociale : « Reichle & De-Massari AG » reste AG, « Hornbach
     * AG » reste AG, « Brico Depot SA » reste SA. Les formes suivantes (SA/AG/GmbH/Ltd, accents,
     * ponctuation) sont rattachées à ce canon par `resoudre()`.
     *
     * @return array{id:int, nom:string, algo:string, motif:string, insensible:bool, actif:bool, variantes:list<string>}
     */
    public function memoriser(string $nom): array
    {
        $canonique = Regles::nomEmetteurCanonique(trim($nom));
        if ($canonique === '') {
            throw new RuntimeException('émetteur : nom vide, rien à mémoriser');
        }
        $cle = Regles::normaliser($canonique);
        $trouve = null;
        $this->registre->modifier(self::FICHIER, static function (array $etat) use ($canonique, $cle, &$trouve): array {
            $entrees = (array) ($etat['emetteurs'] ?? []);
            foreach ($entrees as &$e) {
                $e = (array) $e;
                $variantes = array_values(array_map('strval', (array) ($e['variantes'] ?? [])));
                $memes = self::memeEmetteur((string) ($e['nom'] ?? ''), $canonique);
                if (!$memes) {
                    foreach ($variantes as $v) {
                        if (self::memeEmetteur($v, $canonique)) {
                            $memes = true;
                            break;
                        }
                    }
                }
                if (!$memes) {
                    continue;
                }
                $e['variantes'] = self::ajouterVariante($variantes, $canonique, $cle);
                $trouve = $e;

                return ['emetteurs' => $entrees];
            }
            unset($e);

            $id = self::prochainId($entrees);
            $ligne = ['id' => $id, 'nom' => $canonique, 'algo' => Correspondance::AUCUN, 'motif' => '',
                'insensible' => true, 'actif' => true, 'variantes' => []];
            $entrees[] = $ligne;
            $trouve = $ligne;

            return ['emetteurs' => $entrees];
        });

        return $trouve ?? throw new RuntimeException('émetteur : mémorisation non relue');
    }

    /** Deux libellés désignent-ils le même émetteur (casse, accents, ponctuation, forme sociale) ? */
    private static function memeEmetteur(string $a, string $b): bool
    {
        $a = trim($a);
        $b = trim($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if (Regles::normaliser($a) === Regles::normaliser($b)) {
            return true;
        }
        $cleA = EmetteursEnDouble::cle($a);
        $cleB = EmetteursEnDouble::cle($b);

        return $cleA !== '' && $cleA === $cleB;
    }

    /**
     * Nom canonique d'un émetteur : si le nom (ou une de ses variantes mémorisées) appartient à un
     * émetteur canonique du registre, sa forme canonique est rendue. Sert au classement futur, au
     * filtre par émetteur et à la recherche : un alias fusionné ne crée plus un second dossier.
     */
    public function resoudre(string $nom): string
    {
        $nom = trim($nom);
        if ($nom === '') {
            return '';
        }
        $entrees = $this->entreesBrutes();
        $normalise = Regles::normaliser($nom);
        $compact = EmetteursEnDouble::cle($nom);
        /** @var array<string, int> $scores */
        $scores = [];
        foreach ($entrees as $entree) {
            $id = (int) ($entree['id'] ?? 0);
            $cible = self::cibleEntree($id, $entrees);
            $nomCible = trim((string) $cible);
            if ($nomCible === '') {
                continue;
            }
            $actif = (bool) ($entree['actif'] ?? true) && (int) ($entree['fusionne_dans'] ?? 0) === 0;
            $candidats = array_merge([(string) ($entree['nom'] ?? '')],
                array_map('strval', (array) ($entree['variantes'] ?? [])));
            foreach ($candidats as $candidat) {
                $candidat = trim($candidat);
                if ($candidat === '') {
                    continue;
                }
                $score = 0;
                if ($normalise !== '' && Regles::normaliser($candidat) === $normalise) {
                    $score = $actif ? 4 : 2;
                } elseif ($compact !== '' && EmetteursEnDouble::cle($candidat) === $compact) {
                    $score = $actif ? 3 : 1;
                }
                if ($score > ($scores[$nomCible] ?? 0)) {
                    $scores[$nomCible] = $score;
                }
            }
        }
        if ($scores === []) {
            return $nom;
        }
        arsort($scores);
        $premiers = array_values($scores);
        $noms = array_keys($scores);
        if (count($noms) > 1 && $premiers[0] === $premiers[1]) {
            return $nom;   // deux canoniques également proches : ne rien décider à la place de l'humain
        }

        return (string) $noms[0];
    }

    /**
     * Tous les noms qui désignent le même émetteur canonique (canonique, variantes mémorisées et
     * anciennes entrées fusionnées). Le filtre et la recherche s'appuient dessus pour retrouver les
     * pièces quel que soit le libellé saisi.
     *
     * @return list<string>
     */
    public function nomsEquivalents(?string $nom): array
    {
        $nom = trim((string) $nom);
        if ($nom === '') {
            return [];
        }
        $canonique = $this->resoudre($nom);
        $normalise = Regles::normaliser($canonique);
        $compact = EmetteursEnDouble::cle($canonique);
        $noms = [$canonique, $nom];
        $entrees = $this->entreesBrutes();
        foreach ($entrees as $entree) {
            $cible = self::cibleEntree((int) ($entree['id'] ?? 0), $entrees);
            if ($normalise === '' || (Regles::normaliser($cible) !== $normalise
                && EmetteursEnDouble::cle($cible) !== $compact)) {
                continue;
            }
            $noms[] = (string) ($entree['nom'] ?? '');
            foreach ((array) ($entree['variantes'] ?? []) as $variante) {
                $noms[] = (string) $variante;
            }
        }
        $propres = [];
        $vus = [];
        foreach ($noms as $candidat) {
            $candidat = trim($candidat);
            $cle = mb_strtolower($candidat, 'UTF-8');
            if ($candidat !== '' && !isset($vus[$cle])) {
                $vus[$cle] = true;
                $propres[] = $candidat;
            }
        }

        return $propres;
    }

    /**
     * Groupes de doublons probables (registre actif + émetteurs réellement portés par les pièces),
     * proposés à l'administrateur dans l'écran Métadonnées. Aucun regroupement n'est appliqué ici.
     *
     * @param array<string, int> $usagesDocuments nombre de pièces par libellé d'émetteur
     * @return list<array{membres:list<string>, canonique:string, usages:array<string, int>,
     *               raison:string, registre:list<string>}>
     */
    public function doublons(array $usagesDocuments = []): array
    {
        $noms = [];
        $usages = [];
        foreach ($usagesDocuments as $nom => $nombre) {
            $nom = trim((string) $nom);
            if ($nom !== '') {
                $usages[$nom] = (int) $nombre;
                $noms[] = $nom;
            }
        }
        $registre = [];
        foreach ($this->lister(false) as $emetteur) {
            if (!$emetteur['actif']) {
                continue;
            }
            $nom = trim($emetteur['nom']);
            if ($nom !== '') {
                $registre[] = $nom;
                if (!in_array($nom, $noms, true)) {
                    $noms[] = $nom;
                }
            }
        }
        $groupes = EmetteursEnDouble::groupes($noms, $usages);
        $resultat = [];
        foreach ($groupes as $groupe) {
            $resultat[] = $groupe + ['registre' => array_values(array_intersect($groupe['membres'], $registre))];
        }

        return $resultat;
    }

    /**
     * FUSIONNE des émetteurs dans leur canonique : les pièces des alias passent au canonique (métadonnée
     * et rangement, par le dépôt unitaire), l'alias est mémorisé dans le registre ET dans les habitudes
     * pour le classement futur, et la fusion est journalisée. Rien n'est supprimé : une entrée de
     * registre fusionnée reste lisible, en veille, avec la trace de sa fusion.
     *
     * @param list<string> $aliases
     * @return array{canonique:string, aliases:list<string>, pieces:int, echecs:int}
     */
    public function fusionner(string $canonique, array $aliases, string $auteur): array
    {
        $canonique = Regles::canonicaliserEmetteur(trim($canonique));
        if ($canonique === '') {
            throw new RuntimeException('fusion : le nom canonique est obligatoire');
        }
        $propres = [];
        foreach ($aliases as $alias) {
            $alias = trim((string) $alias);
            if ($alias !== '' && Regles::normaliser($alias) !== Regles::normaliser($canonique)
                && !in_array($alias, $propres, true)) {
                $propres[] = $alias;
            }
        }
        if ($propres === []) {
            throw new RuntimeException('fusion : choisissez au moins un alias différent de l’émetteur canonique');
        }

        $cleCanonique = Regles::normaliser($canonique);
        $compactCanonique = EmetteursEnDouble::cle($canonique);
        $memorises = [];
        $this->registre->modifier(self::FICHIER, static function (array $etat) use (
            $canonique, $cleCanonique, $compactCanonique, $propres, $auteur, &$memorises
        ): array {
            $entrees = array_values(array_map(static fn (mixed $e): array => (array) $e,
                (array) ($etat['emetteurs'] ?? [])));
            $indexCanonique = null;
            foreach ($entrees as $index => $entree) {
                if (Regles::normaliser((string) ($entree['nom'] ?? '')) === $cleCanonique) {
                    $indexCanonique = $index;
                    break;
                }
            }
            if ($indexCanonique === null) {
                foreach ($entrees as $index => $entree) {
                    if (EmetteursEnDouble::cle((string) ($entree['nom'] ?? '')) === $compactCanonique
                        && (bool) ($entree['actif'] ?? true)) {
                        $indexCanonique = $index;
                        break;
                    }
                }
            }
            if ($indexCanonique === null) {
                $id = self::prochainId($entrees);
                $entrees[] = ['id' => $id, 'nom' => $canonique, 'algo' => Correspondance::AUCUN,
                    'motif' => '', 'insensible' => true, 'actif' => true, 'variantes' => []];
                $indexCanonique = array_key_last($entrees);
            }
            $canoniqueId = (int) ($entrees[$indexCanonique]['id'] ?? 0);
            $entrees[$indexCanonique]['actif'] = true;
            $variantes = array_values(array_map('strval', (array) ($entrees[$indexCanonique]['variantes'] ?? [])));

            foreach ($propres as $alias) {
                $cleAlias = Regles::normaliser($alias);
                $compactAlias = EmetteursEnDouble::cle($alias);
                if ($cleAlias !== $cleCanonique && !in_array($alias, $variantes, true)) {
                    $variantes[] = $alias;
                }
                foreach ($entrees as $index => $entree) {
                    if ($index === $indexCanonique) {
                        continue;
                    }
                    $nomEntree = (string) ($entree['nom'] ?? '');
                    if (Regles::normaliser($nomEntree) !== $cleAlias
                        && ($compactAlias === '' || EmetteursEnDouble::cle($nomEntree) !== $compactAlias)) {
                        continue;
                    }
                    if ($nomEntree !== '' && Regles::normaliser($nomEntree) !== $cleCanonique
                        && !in_array($nomEntree, $variantes, true)) {
                        $variantes[] = $nomEntree;
                    }
                    foreach ((array) ($entree['variantes'] ?? []) as $variante) {
                        $variante = trim((string) $variante);
                        if ($variante !== '' && Regles::normaliser($variante) !== $cleCanonique
                            && !in_array($variante, $variantes, true)) {
                            $variantes[] = $variante;
                        }
                    }
                    $entrees[$index]['actif'] = false;
                    $entrees[$index]['fusionne_dans'] = $canoniqueId;
                    $entrees[$index]['fusionne_le'] = gmdate(DATE_ATOM);
                    $entrees[$index]['fusionne_par'] = $auteur;
                }
            }
            $entrees[$indexCanonique]['variantes'] = $variantes;
            $memorises = $variantes;

            return ['emetteurs' => $entrees];
        });

        $pieces = 0;
        $echecs = 0;
        try {
            $pdo = Base::pdo($this->config);
            $depot = new DepotFichiers($this->config);
            $lignes = $pdo->query("SELECT id, emetteur FROM documents
                WHERE supprime_le IS NULL AND absent_depuis IS NULL
                  AND emetteur IS NOT NULL AND emetteur <> ''")->fetchAll();
            foreach ($lignes as $ligne) {
                $documentId = (int) $ligne['id'];
                $nomDocument = trim((string) $ligne['emetteur']);
                if ($nomDocument === $canonique) {
                    continue;
                }
                $concorde = Regles::normaliser($nomDocument) === $cleCanonique
                    || EmetteursEnDouble::cle($nomDocument) === $compactCanonique;
                if (!$concorde) {
                    foreach ($memorises as $alias) {
                        if (Regles::normaliser($nomDocument) === Regles::normaliser($alias)
                            || EmetteursEnDouble::cle($nomDocument) === EmetteursEnDouble::cle($alias)) {
                            $concorde = true;
                            break;
                        }
                    }
                }
                if (!$concorde) {
                    continue;
                }
                try {
                    $depot->mettreAJour($documentId, ['emetteur' => $canonique], $auteur, null, true);
                    $pieces++;
                } catch (Throwable $e) {
                    $echecs++;
                    error_log(sprintf('[GEDv2 émetteurs] fusion pièce %d : %s', $documentId, $e->getMessage()));
                }
            }
            try {
                $habitudes = new Habitudes($pdo);
                foreach ($memorises as $alias) {
                    if (Regles::normaliser($alias) === $cleCanonique) {
                        continue;
                    }
                    $habitudes->retenirChoix($alias, Habitudes::CHAMP_EMETTEUR, $canonique,
                        'fusion-' . substr(hash('sha256', $canonique . '|' . $alias), 0, 32));
                }
            } catch (Throwable $e) {
                error_log('[GEDv2 émetteurs] alias non mémorisé dans les habitudes : ' . $e->getMessage());
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 émetteurs] fusion des pièces impossible : ' . $e->getMessage());
            $echecs++;
        }

        try {
            (new JournalAudit($this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                ->ajouter('emetteur_fusionne', $auteur, [
                    'canonique' => $canonique,
                    'alias' => implode(' | ', $memorises),
                    'pieces' => $pieces,
                    'echecs' => $echecs,
                ]);
        } catch (Throwable $e) {
            error_log('[GEDv2 émetteurs] fusion non journalisée : ' . $e->getMessage());
        }

        return ['canonique' => $canonique, 'aliases' => $memorises, 'pieces' => $pieces, 'echecs' => $echecs];
    }

    /**
     * Entrées brutes du registre, y compris les entrées en veille et les traces de fusion.
     *
     * @return list<array<string, mixed>>
     */
    private function entreesBrutes(): array
    {
        $entrees = [];
        foreach ((array) ($this->registre->lire(self::FICHIER)['emetteurs'] ?? []) as $entree) {
            $entrees[] = (array) $entree;
        }

        return $entrees;
    }

    /**
     * Nom de l'entrée canonique atteinte en suivant les traces de fusion.
     *
     * @param list<array<string, mixed>> $entrees
     */
    private static function cibleEntree(int $id, array $entrees): string
    {
        $parId = [];
        foreach ($entrees as $entree) {
            $parId[(int) ($entree['id'] ?? 0)] = $entree;
        }
        $courant = $id;
        $vus = [];
        while (!isset($vus[$courant])) {
            $vus[$courant] = true;
            $entree = $parId[$courant] ?? null;
            if ($entree === null) {
                return '';
            }
            $suivant = (int) ($entree['fusionne_dans'] ?? 0);
            if ($suivant <= 0 || !isset($parId[$suivant])) {
                return (string) ($entree['nom'] ?? '');
            }
            $courant = $suivant;
        }

        return (string) ($parId[$courant]['nom'] ?? '');
    }

    /**
     * @param list<string> $variantes
     * @return list<string>
     */
    private static function ajouterVariante(array $variantes, string $variante, string $cle): array
    {
        if ($variante !== '' && Regles::normaliser($variante) !== $cle && !in_array($variante, $variantes, true)) {
            $variantes[] = $variante;
        }

        return $variantes;
    }

    public function renommer(int $id, string $nom): void
    {
        $matching = new Matching($nom, '', Correspondance::AUCUN);
        $this->changer($id, ['nom' => $matching->nom]);
    }

    public function definirRegle(int $id, string $algo, string $motif, bool $insensible): void
    {
        $matching = new Matching($this->exiger($id)['nom'], $motif, self::normaliserAlgo($algo), $insensible);
        $this->changer($id, self::ligne($matching));
    }

    /**
     * Algorithme normalisé en constante GEDv2, pour les formulaires qui déclarent la règle
     * `In(Matching::ALGORITHMES)` : l'API accepte les alias Paperless (`none`, `any`, `fuzzy`…)
     * exactement comme `ajouter()` et `definirRegle()`.
     */
    public static function algorithmeNormalise(string $algo): string
    {
        return self::normaliserAlgo($algo);
    }

    /**
     * Algorithme d'appariement : accepte la constante GEDv2 (`MATCH_NONE`…) ou son alias français
     * (`aucun`, `tous`, `un`, `litteral`, `regex`, `flou`, `auto`). Un nom inconnu est refusé par
     * `Matching` ; le défaut GEDv2 est `MATCH_NONE`, un émetteur sans règle.
     */
    private static function normaliserAlgo(string $algo): string
    {
        $alias = [
            '' => Correspondance::AUCUN, 'aucun' => Correspondance::AUCUN, 'none' => Correspondance::AUCUN,
            'tous' => Correspondance::TOUS, 'all' => Correspondance::TOUS,
            'un' => Correspondance::UN, 'any' => Correspondance::UN,
            'litteral' => Correspondance::LITTERAL, 'literal' => Correspondance::LITTERAL,
            'regex' => Correspondance::REGEX, 'flou' => Correspondance::FLOU, 'fuzzy' => Correspondance::FLOU,
            'auto' => Correspondance::AUTO,
        ];

        return $alias[mb_strtolower(trim($algo))] ?? $algo;
    }

    public function definirActif(int $id, bool $actif): void
    {
        $this->changer($id, ['actif' => $actif]);
    }

    /** @return array{id:int, nom:string, algo:string, motif:string, insensible:bool, actif:bool}|null */
    public function lire(int $id): ?array
    {
        foreach ($this->lister(false) as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }

        return null;
    }

    /**
     * @return list<array{id:int, nom:string, algo:string, motif:string, insensible:bool, actif:bool, variantes:list<string>}>
     */
    public function lister(bool $actifsSeuls = true): array
    {
        $entrees = [];
        foreach ((array) ($this->registre->lire(self::FICHIER)['emetteurs'] ?? []) as $e) {
            $e = (array) $e;
            $entrees[] = [
                'id' => (int) $e['id'], 'nom' => (string) $e['nom'],
                'algo' => (string) ($e['algo'] ?? 'aucun'), 'motif' => (string) ($e['motif'] ?? ''),
                'insensible' => (bool) ($e['insensible'] ?? true), 'actif' => (bool) ($e['actif'] ?? true),
                'variantes' => array_values(array_map('strval', (array) ($e['variantes'] ?? []))),
            ];
        }

        return $actifsSeuls ? array_values(array_filter($entrees, static fn (array $e): bool => $e['actif'])) : $entrees;
    }

    /** @return array{id:int, nom:string, algo:string, motif:string, insensible:bool, actif:bool} */
    private function exiger(int $id): array
    {
        return $this->lire($id) ?? throw new RuntimeException("émetteur : aucun émetteur nº $id");
    }

    /** @return array{nom:string, algo:string, motif:string, insensible:bool} */
    private static function ligne(Matching $matching): array
    {
        return ['nom' => $matching->nom, 'algo' => $matching->algorithme,
            'motif' => $matching->motif, 'insensible' => $matching->insensible];
    }

    /** @param array<string, mixed> $champs */
    private function changer(int $id, array $champs): void
    {
        if ($this->lire($id) === null) {
            throw new RuntimeException("émetteur : aucun émetteur nº $id");
        }
        $this->registre->modifier(self::FICHIER, static function (array $etat) use ($id, $champs): array {
            $entrees = (array) ($etat['emetteurs'] ?? []);
            foreach ($entrees as &$e) {
                $e = (array) $e;
                if ((int) ($e['id'] ?? 0) === $id) {
                    foreach ($champs as $cle => $valeur) {
                        $e[$cle] = $valeur;
                    }
                }
            }

            return ['emetteurs' => $entrees];
        });
    }

    /** @param array<mixed> $entrees */
    private static function prochainId(array $entrees): int
    {
        $max = 0;
        foreach ($entrees as $e) {
            $max = max($max, (int) (((array) $e)['id'] ?? 0));
        }

        return $max + 1;
    }
}
