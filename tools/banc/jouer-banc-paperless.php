<?php

declare(strict_types=1);

date_default_timezone_set('Europe/Zurich');

/**
 * Banc comparatif K-GED / Paperless-ngx sur les mêmes pièces.
 *
 *   php tools/banc/jouer-banc-paperless.php [options]
 *
 * Options :
 *   --base=<dossier>        données du banc (défaut ~/banc-paperless)
 *   --graine=<entier>       graine des plis et des tirages (défaut 20261204)
 *   --plis=<n>              nombre de plis (défaut 5)
 *   --fractions=0.1,0.25,0.5,0.8
 *   --systemes=kg,paperless
 *   --pli=<n>              ne jouer qu'un pli (1-based), pour une répétition rapide
 *   --force                 rejoue les mesures déjà présentes
 *   --preparer-texte        extrait seulement les textes (pdftotext + OCR des scans)
 *
 * Tout ce qui contient le corpus, les textes extraits ou les résultats détaillés vit
 * sous --base, hors du dépôt. Ce script n'écrit dans le dépôt que des scripts et des
 * rapports agrégés (jamais un nom de fichier, un émetteur ou un contenu de pièce).
 */

use Ged\Base;
use Ged\Banc\Metriques;
use Ged\Classement\Apprentissage;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Habitudes;
use Ged\Classement\Schema;
use Ged\Config;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require __DIR__ . '/lib/BancPaperless.php';

const PAPERLESS_IMAGE = 'docker.io/paperlessngx/paperless-ngx:3.5.1';
const PAPERLESS_POD = 'banc-paperless';
const PAPERLESS_APP = 'banc-paperless-app';
const PAPERLESS_BROKER = 'banc-paperless-valkey';
const PAPERLESS_PORT = 8010;

/** @return array<string, string|bool> */
function options(array $argv): array
{
    $o = [
        'base' => getenv('PAPERLESS_BANC_HOME') ?: (getenv('HOME') ?: '.') . '/banc-paperless',
        'graine' => '20261204',
        'plis' => '5',
        'fractions' => '0.10,0.25,0.50,0.80',
        'systemes' => 'kg,paperless',
        'pli' => '',
        'force' => false,
        'preparer-texte' => false,
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if (!str_starts_with($arg, '--')) {
            throw new InvalidArgumentException('argument inattendu : ' . $arg);
        }
        $arg = substr($arg, 2);
        if (!str_contains($arg, '=')) {
            $o[$arg] = true;
            continue;
        }
        [$cle, $valeur] = explode('=', $arg, 2);
        $o[$cle] = $valeur;
    }

    return $o;
}

function ecrireJson(string $fichier, array $donnees): void
{
    $dossier = dirname($fichier);
    if (!is_dir($dossier)) {
        mkdir($dossier, 0775, true);
    }
    $json = json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('JSON impossible pour ' . $fichier);
    }
    file_put_contents($fichier, $json . "\n");
}

/** @return array<string, array<string, mixed>> */
function chargerReference(string $base): array
{
    $fichier = $base . '/reference.json';
    if (!is_file($fichier)) {
        fwrite(STDERR, "référence manquante : $fichier\n");
        exit(3);
    }
    $brut = (string) file_get_contents($fichier);
    if (str_starts_with($brut, "\xEF\xBB\xBF")) {
        $brut = substr($brut, 3);
    }
    $data = json_decode($brut, true);
    if (!is_array($data) || $data === []) {
        throw new RuntimeException('reference.json illisible ou vide');
    }
    $refs = [];
    foreach ($data as $entree) {
        if (!is_array($entree) || !is_string($entree['fichier'] ?? null)) {
            throw new RuntimeException('reference.json : entrée sans fichier');
        }
        $f = $entree['fichier'];
        if (!is_file($base . '/corpus/' . $f)) {
            throw new RuntimeException('pièce absente du corpus : ' . $f);
        }
        $type = trim((string) ($entree['type'] ?? ''));
        $titre = trim((string) ($entree['titre'] ?? ''));
        if ($type === '' || $titre === '') {
            throw new RuntimeException('référence incomplète (type ou titre) : ' . $f);
        }
        $emetteur = trim((string) ($entree['emetteur'] ?? ''));
        $date = trim((string) ($entree['date'] ?? ''));
        $refs[$f] = [
            'fichier' => $f,
            'type' => $type,
            'emetteur' => $emetteur !== '' ? $emetteur : null,
            'date' => $date !== '' ? $date : null,
            'titre' => $titre,
        ];
    }

    return $refs;
}

/** @return list<string> */
function fichiersTries(array $refs): array
{
    $fichiers = array_keys($refs);
    usort($fichiers, static fn (string $a, string $b): int => strnatcmp($a, $b));

    return $fichiers;
}

/** Mélange Fisher-Yates déterministe (mt_srand), indépendant de la version de shuffle(). */
function melanger(array $valeurs, int $graine): array
{
    $valeurs = array_values($valeurs);
    mt_srand($graine);
    for ($i = count($valeurs) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$valeurs[$i], $valeurs[$j]] = [$valeurs[$j], $valeurs[$i]];
    }

    return $valeurs;
}

/** @return array<int, list<string>> */
function construirePlis(array $refs, int $graine, int $nbPlis): array
{
    $melange = melanger(fichiersTries($refs), $graine);
    $plis = array_fill(0, $nbPlis, []);
    foreach ($melange as $i => $f) {
        $plis[$i % $nbPlis][] = $f;
    }
    foreach ($plis as &$plisFichiers) {
        usort($plisFichiers, static fn (string $a, string $b): int => strnatcmp($a, $b));
    }
    unset($plisFichiers);

    return $plis;
}

/** @return array{entrainement: list<string>, test: list<string>} */
function partager(array $plis, int $pli, float $fraction, int $graine): array
{
    $test = $plis[$pli];
    $pool = [];
    foreach ($plis as $i => $fichiers) {
        if ($i !== $pli) {
            $pool = array_merge($pool, $fichiers);
        }
    }
    $n = (int) round($fraction * (count($test) + count($pool)));
    $n = max(1, min(count($pool), $n));
    $tirage = melanger($pool, $graine + 1000 * ($pli + 1) + (int) round($fraction * 1000));
    $entrainement = array_slice($tirage, 0, $n);
    usort($entrainement, static fn (string $a, string $b): int => strnatcmp($a, $b));
    usort($test, static fn (string $a, string $b): int => strnatcmp($a, $b));

    return ['entrainement' => $entrainement, 'test' => $test];
}

function textePath(string $base, string $fichier): string
{
    return $base . '/work/texte/' . pathinfo($fichier, PATHINFO_FILENAME) . '.txt';
}

function lireTexte(string $base, string $fichier): string
{
    $path = textePath($base, $fichier);
    if (!is_file($path)) {
        return '';
    }
    $brut = str_replace("", "
", (string) file_get_contents($path));
    $brut = (string) preg_replace('/[^\S
]+/', ' ', $brut);
    $brut = (string) preg_replace('/
{2,}/', "
", $brut);

    return trim($brut);
}

/** Un texte sans aucune lettre ni chiffre est un scan à océriser, pas un texte. */
function texteUtile(string $texte): bool
{
    return preg_match('/[\p{L}\p{N}]/u', $texte) === 1;
}

/**
 * Prépare les textes hors dépôt : pdftotext partout, puis OCR Tesseract (même moteur que
 * la chaîne K-GED) uniquement pour les PDF sans texte. Les durées sont conservées pour
 * imputer le temps de lecture/OCR au temps par pièce de K-GED.
 *
 * @param array<string, array<string, mixed>> $refs
 * @return array<string, array{moteur:string, duree_s:float}>
 */
function preparerTextes(string $base, array $refs, bool $force): array
{
    $dossier = $base . '/work/texte';
    if (!is_dir($dossier)) {
        mkdir($dossier, 0775, true);
    }
    $indexFichier = $base . '/work/texte/index.json';
    $index = [];
    if (is_file($indexFichier)) {
        $decode = json_decode((string) file_get_contents($indexFichier), true);
        if (is_array($decode)) {
            $index = $decode;
        }
    }

    $aOcr = [];
    foreach ($refs as $f => $ref) {
        $path = textePath($base, $f);
        if (!$force && isset($index[$f]) && is_file($path) && filesize($path) > 0) {
            continue;
        }
        $pdf = $base . '/corpus/' . $f;
        $debut = hrtime(true);
        $sortie = shell_exec('pdftotext -layout ' . escapeshellarg($pdf) . ' -');
        $duree = (hrtime(true) - $debut) / 1e9;
        $sortie = is_string($sortie) ? $sortie : '';
        if (texteUtile($sortie)) {
            file_put_contents($path, $sortie);
            $index[$f] = ['moteur' => 'pdftotext', 'duree_s' => round($duree, 3)];
        } else {
            $index[$f] = ['moteur' => 'aucun', 'duree_s' => round($duree, 3)];
            $aOcr[] = $f;
        }
    }

    if ($aOcr !== []) {
        $script = $base . '/work/ocr.sh';
        $contenu = <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
for f in "$@"; do
  b=$(basename "$f" .pdf)
  out="/work/texte/$b.txt"
  tmp=$(mktemp -d)
  t0=$(date +%s%N)
  pdftoppm -r 300 -png "$f" "$tmp/p"
  : > "$out"
  for img in "$tmp"/p-*.png; do
    tesseract "$img" stdout -l fra+eng 2>/dev/null >> "$out" || true
  done
  t1=$(date +%s%N)
  rm -rf "$tmp"
  printf '%s\t%s\n' "$b" "$(( (t1 - t0) / 1000000 ))" >> /work/ocr-durees.tsv
done
SH;
        file_put_contents($script, $contenu . "\n");
        chmod($script, 0755);
        $durees = $base . '/work/ocr-durees.tsv';
        file_put_contents($durees, '');
        $args = array_map(static fn (string $f): string => '/corpus/' . $f, $aOcr);
        $cmd = 'podman run --rm -e HOME=/tmp --entrypoint /bin/bash '
            . '-v ' . escapeshellarg($base . '/corpus:/corpus:ro,Z') . ' '
            . '-v ' . escapeshellarg($base . '/work:/work:Z') . ' '
            . escapeshellarg(PAPERLESS_IMAGE) . ' /work/ocr.sh '
            . implode(' ', array_map('escapeshellarg', $args));
        exec($cmd . ' 2>&1', $log, $code);
        if ($code !== 0) {
            throw new RuntimeException("OCR des scans en échec (code $code) :\n" . implode("\n", array_slice($log, -10)));
        }
        foreach (file($durees, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligne) {
            $parts = explode("\t", $ligne);
            if (count($parts) !== 2) {
                continue;
            }
            $f = $parts[0] . '.pdf';
            if (isset($refs[$f])) {
                $texte = lireTexte($base, $f);
                $index[$f] = [
                    'moteur' => $texte !== '' ? 'tesseract-ocr' : 'aucun',
                    'duree_s' => round(((int) $parts[1]) / 1000, 3),
                ];
            }
        }
    }

    ksort($index);
    ecrireJson($indexFichier, $index);

    return $index;
}

/**
 * Fabrique une copie PDF avec couche texte des pièces scannées, avec le même Tesseract que
 * la chaîne K-GED. Les deux systèmes reçoivent alors le même texte pour les scans ; le temps
 * OCR mesuré est ajouté aux deux temps par pièce. Évite aussi un blocage reproductible
 * d'OCRMYPDF sur une pièce du corpus.
 *
 * @param array<string, array{moteur:string, duree_s:float}> $textes
 * @return array<string, string> fichier d'origine => PDF océrisé
 */
function preparerPdfScans(string $base, array $textes): array
{
    $scans = [];
    foreach ($textes as $f => $meta) {
        if (($meta['moteur'] ?? '') === 'tesseract-ocr') {
            $scans[] = $f;
        }
    }
    if ($scans === []) {
        return [];
    }
    $dossier = $base . '/work/corpus-ocr';
    if (!is_dir($dossier)) {
        mkdir($dossier, 0775, true);
    }
    $script = $base . '/work/ocr-pdf.sh';
    $contenu = <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
mkdir -p /work/corpus-ocr
for f in "$@"; do
  b=$(basename "$f" .pdf)
  out="/work/corpus-ocr/$b.pdf"
  [ -s "$out" ] && continue
  tmp=$(mktemp -d)
  pdftoppm -r 300 -png "$f" "$tmp/p"
  n=0
  for img in "$tmp"/p-*.png; do
    n=$((n + 1))
    base=$(printf '%s/page-%03d' "$tmp" "$n")
    tesseract "$img" "$base" -l fra+eng pdf 2>/dev/null || true
  done
  pdfunite "$tmp"/page-*.pdf "$out" 2>/dev/null || cp "$tmp/page-001.pdf" "$out"
  rm -rf "$tmp"
done
SH;
    file_put_contents($script, $contenu . "
");
    chmod($script, 0755);
    $args = array_map(static fn (string $f): string => '/corpus/' . $f, $scans);
    $cmd = 'podman run --rm -e HOME=/tmp --entrypoint /bin/bash '
        . '-v ' . escapeshellarg($base . '/corpus:/corpus:ro,Z') . ' '
        . '-v ' . escapeshellarg($base . '/work:/work:Z') . ' '
        . escapeshellarg(PAPERLESS_IMAGE) . ' /work/ocr-pdf.sh '
        . implode(' ', array_map('escapeshellarg', $args));
    exec($cmd . ' 2>&1', $log, $code);
    if ($code !== 0) {
        fwrite(STDERR, "préparation des PDF océrisés en échec (code $code) :\n" . implode("\n", array_slice($log, -10)) . "\n");
    }
    $map = [];
    foreach ($scans as $f) {
        $chemin = $dossier . '/' . pathinfo($f, PATHINFO_FILENAME) . '.pdf';
        if (is_file($chemin) && filesize($chemin) > 0) {
            $map[$f] = $chemin;
        }
    }
    $manquants = array_values(array_diff($scans, array_keys($map)));
    if ($manquants !== []) {
        throw new RuntimeException('PDF océrisés manquants pour ' . count($manquants)
            . ' scan(s) : le banc ne peut pas garantir le même texte aux deux systèmes');
    }

    return $map;
}

/**
 * Mesure K-GED telle quelle : classeur réel, sans IA (client inerte), apprentissage par
 * validations humaines simulées sur les pièces d'entraînement.
 *
 * @param array<string, array<string, mixed>> $refs
 * @param list<string> $entrainement
 * @param list<string> $test
 * @param array<string, array{moteur:string, duree_s:float}> $textes
 * @return array<string, mixed>
 */
function jouerKg(string $racine, string $base, array $refs, array $entrainement, array $test, array $textes, array $meta): array
{
    putenv('DB_NAME=gedv2_test');
    putenv('APP_ENV=test');
    $config = new Config($racine);
    if ($config->get('DB_NAME') !== 'gedv2_test') {
        throw new RuntimeException('le banc K-GED n’écrit que sur gedv2_test');
    }
    $pdo = Base::pdo($config);
    Schema::installer($pdo);
    $pdo->exec('DELETE FROM classement_choix');
    $pdo->exec('DELETE FROM classement_modele');

    $habitudes = new Habitudes($pdo);
    $apprentissage = new Apprentissage($config, $pdo);
    $classeur = new ClasseurGed($config, $pdo, new ClientIaNul(), $habitudes, $apprentissage);

    $debut = microtime(true);
    $echantillons = [];
    foreach ($entrainement as $f) {
        $ref = $refs[$f];
        $texte = lireTexte($base, $f);
        $apprentissage->enregistrer($texte, $ref['type']);
        $echantillons[] = ['texte' => $texte, 'type' => $ref['type']];
        if ($ref['emetteur'] !== null) {
            $habitudes->retenirChoix($ref['emetteur'], Habitudes::CHAMP_TYPE, $ref['type'], $f);
            // Signature IBAN/CHE/TVA apprise des pièces validées, comme le fait reconstruire() en
            // production ; le classifieur de texte de l'émetteur, lui, reste hors mesure (passe 2).
            $apprentissage->enregistrerIdentifiants($texte, $ref['emetteur']);
        }
    }
    // Confiance calibrée sur une validation hors échantillon des pièces d'entraînement, comme le
    // fait reconstruire() en production. En dessous du minimum, aucune table n'est inventée.
    $calibration = $apprentissage->calibrer($echantillons);
    $dureeEntrainement = round(microtime(true) - $debut, 2);

    $debutTest = microtime(true);
    $documents = [];
    foreach ($test as $f) {
        $ref = $refs[$f];
        $texte = lireTexte($base, $f);
        $t = microtime(true);
        $p = $classeur->proposer($texte, [], $f);
        $dureeClassement = microtime(true) - $t;
        $dureeTexte = (float) ($textes[$f]['duree_s'] ?? 0.0);
        $documents[] = [
            'fichier' => $f,
            'type_attendu' => $ref['type'],
            'emetteur_attendu' => $ref['emetteur'],
            'date_attendue' => $ref['date'],
            'titre_attendu' => $ref['titre'],
            'type_propose' => $p['type'],
            'emetteur_propose' => $p['emetteur'],
            'date_proposee' => $p['date'],
            'titre_propose' => $p['titre'],
            'valide' => (bool) $p['valide'],
            'source' => $p['source'],
            'raison' => $p['raison'],
            'confiance' => $p['confiance'],
            'duree_s' => round($dureeTexte + $dureeClassement, 3),
            'duree_texte_s' => round($dureeTexte, 3),
            'duree_classement_s' => round($dureeClassement, 3),
            'texte_moteur' => $textes[$f]['moteur'] ?? 'aucun',
        ];
    }

    return $meta + [
        'systeme' => 'kg',
        'mode' => 'sans-ia',
        'entrainement' => count($entrainement),
        'test' => count($test),
        'calibration' => $calibration,
        'duree_entrainement_s' => $dureeEntrainement,
        'duree_test_s' => round(microtime(true) - $debutTest, 2),
        'documents' => $documents,
    ];
}

final class PaperlessApi
{
    private const DELAI_TACHE_S = 600;

    public function __construct(private readonly string $base, private ?string $token = null)
    {
    }

    public function login(string $utilisateur, string $motDePasse): void
    {
        [$code, $raw] = $this->requete('POST', '/api/token/', json_encode([
            'username' => $utilisateur,
            'password' => $motDePasse,
        ], JSON_THROW_ON_ERROR));
        if ($code !== 200) {
            throw new RuntimeException('connexion Paperless impossible (HTTP ' . $code . ')');
        }
        $decode = json_decode($raw, true);
        if (!is_array($decode) || !is_string($decode['token'] ?? null)) {
            throw new RuntimeException('réponse de connexion Paperless sans jeton');
        }
        $this->token = $decode['token'];
    }

    /** @return array{0:int,1:string} */
    public function requete(string $methode, string $chemin, ?string $json = null, ?array $multipart = null, array $entetes = []): array
    {
        $url = str_starts_with($chemin, 'http') ? $chemin : $this->base . $chemin;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl indisponible');
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $methode);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        if ($this->token !== null) {
            $entetes[] = 'Authorization: Token ' . $this->token;
        }
        if ($multipart !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
        } elseif ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
            $entetes[] = 'Content-Type: application/json';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $entetes);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $erreur = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Paperless ' . $methode . ' ' . $chemin . ' : ' . $erreur);
        }
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [$code, (string) $raw];
    }

    /** @return array<string, mixed> */
    public function objet(string $methode, string $chemin, ?array $json = null, ?array $multipart = null): array
    {
        [$code, $raw] = $this->requete($methode, $chemin, $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null, $multipart);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('Paperless ' . $methode . ' ' . $chemin . ' : HTTP ' . $code . ' — ' . mb_substr($raw, 0, 300));
        }
        $decode = json_decode($raw, true);

        return is_array($decode) ? $decode : [];
    }

    /** @return list<array<string, mixed>> */
    public function tous(string $chemin): array
    {
        $url = $chemin . (str_contains($chemin, '?') ? '&' : '?') . 'page_size=100';
        $objets = [];
        while ($url !== '') {
            [$code, $raw] = $this->requete('GET', $url);
            if ($code < 200 || $code >= 300) {
                throw new RuntimeException('Paperless GET ' . $url . ' : HTTP ' . $code . ' — ' . mb_substr($raw, 0, 300));
            }
            $decode = json_decode($raw, true);
            if (!is_array($decode)) {
                throw new RuntimeException('Paperless GET ' . $url . ' : réponse non JSON');
            }
            foreach (($decode['results'] ?? []) as $objet) {
                if (is_array($objet)) {
                    $objets[] = $objet;
                }
            }
            $url = is_string($decode['next'] ?? null) ? $decode['next'] : '';
        }

        return $objets;
    }

    public function supprimer(string $chemin): void
    {
        [$code, $raw] = $this->requete('DELETE', $chemin);
        if ($code === 404) {
            return;
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('Paperless DELETE ' . $chemin . ' : HTTP ' . $code . ' — ' . mb_substr($raw, 0, 300));
        }
    }

    /** @return array<string, mixed> */
    public function attendreTache(string $uuid): array
    {
        $fin = microtime(true) + self::DELAI_TACHE_S;
        do {
            [$code, $raw] = $this->requete('GET', '/api/tasks/?task_id=' . rawurlencode($uuid));
            if ($code === 200) {
                $decode = json_decode($raw, true);
                $tache = is_array($decode) ? ($decode['results'][0] ?? null) : null;
                if (is_array($tache) && in_array(($tache['status'] ?? ''), ['success', 'failure'], true)) {
                    return $tache;
                }
            }
            usleep(300000);
        } while (microtime(true) < $fin);

        throw new RuntimeException('tâche Paperless ' . $uuid . ' non terminée après ' . self::DELAI_TACHE_S . ' s');
    }

    /** @param array<string, mixed> $champs @return array<string, mixed> */
    public function envoyer(string $pdf, array $champs, ?string $nomOrigine = null): array
    {
        $multipart = $champs;
        $multipart['document'] = new CURLFile($pdf, 'application/pdf', $nomOrigine ?? basename($pdf));
        [$code, $raw] = $this->requete('POST', '/api/documents/post_document/', null, $multipart);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('envoi Paperless HTTP ' . $code . ' — ' . mb_substr($raw, 0, 300));
        }
        $uuid = json_decode($raw, true);
        if (!is_string($uuid) || $uuid === '') {
            throw new RuntimeException('envoi Paperless : réponse sans identifiant de tâche');
        }

        return $this->attendreTache($uuid);
    }
}

function secretAdmin(string $base): string
{
    $fichier = $base . '/secrets.env';
    if (!is_file($fichier)) {
        throw new RuntimeException('secrets du banc absents : lancez tools/banc/paperless.sh start');
    }
    foreach (file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligne) {
        if (str_starts_with($ligne, 'PAPERLESS_ADMIN_PASSWORD=')) {
            return trim(substr($ligne, strlen('PAPERLESS_ADMIN_PASSWORD=')), " \t\"'");
        }
    }

    throw new RuntimeException('mot de passe admin absent de secrets.env');
}

function demarrerPaperless(string $racine, string $base): PaperlessApi
{
    $script = $racine . '/tools/banc/paperless.sh';
    exec('bash ' . escapeshellarg($script) . ' start 2>&1', $log, $code);
    if ($code !== 0) {
        throw new RuntimeException("Paperless ne démarre pas :\n" . implode("\n", array_slice($log, -20)));
    }
    $api = new PaperlessApi('http://127.0.0.1:' . PAPERLESS_PORT);
    $api->login('banc', secretAdmin($base));

    return $api;
}

/** @return array{0: array<string,int>, 1: array<string,int>} */
function creerTaxonomie(PaperlessApi $api, array $refs, array $entrainement): array
{
    $types = [];
    $emetteurs = [];
    foreach ($entrainement as $f) {
        $types[$refs[$f]['type']] = true;
        if ($refs[$f]['emetteur'] !== null) {
            $emetteurs[$refs[$f]['emetteur']] = true;
        }
    }
    $idsTypes = [];
    foreach (array_keys($types) as $nom) {
        $idsTypes[$nom] = creerObjet($api, 'document_types', $nom);
    }
    $idsEmetteurs = [];
    foreach (array_keys($emetteurs) as $nom) {
        $idsEmetteurs[$nom] = creerObjet($api, 'correspondents', $nom);
    }

    return [$idsTypes, $idsEmetteurs];
}

function creerObjet(PaperlessApi $api, string $ressource, string $nom): int
{
    [$code, $raw] = $api->requete('POST', '/api/' . $ressource . '/', json_encode([
        'name' => $nom,
        'matching_algorithm' => 6,
        'match' => '',
        'is_insensitive' => true,
    ], JSON_THROW_ON_ERROR));
    if ($code >= 200 && $code < 300) {
        $decode = json_decode($raw, true);
        if (is_array($decode) && isset($decode['id'])) {
            return (int) $decode['id'];
        }
    }
    foreach ($api->tous('/api/' . $ressource . '/') as $objet) {
        if (is_array($objet) && ($objet['name'] ?? null) === $nom) {
            return (int) $objet['id'];
        }
    }

    throw new RuntimeException('création ' . $ressource . ' « ' . $nom . ' » : HTTP ' . $code . ' — ' . mb_substr($raw, 0, 200));
}

function remettreAZeroPaperless(PaperlessApi $api): void
{
    $documents = $api->tous('/api/documents/');
    if ($documents !== []) {
        $ids = array_values(array_map(static fn (array $d): int => (int) $d['id'], $documents));
        $reponse = $api->objet('POST', '/api/documents/bulk_edit/', ['documents' => $ids, 'method' => 'delete']);
        if (is_string($reponse['task_id'] ?? null)) {
            $tache = $api->attendreTache($reponse['task_id']);
            if (($tache['status'] ?? '') !== 'success') {
                throw new RuntimeException('suppression des documents Paperless en échec : ' . json_encode($tache, JSON_UNESCAPED_UNICODE));
            }
        }
    }
    foreach (['correspondents', 'document_types', 'tags', 'storage_paths'] as $ressource) {
        foreach ($api->tous('/api/' . $ressource . '/') as $objet) {
            $api->supprimer('/api/' . $ressource . '/' . (int) $objet['id'] . '/');
        }
    }
    exec('podman exec ' . escapeshellarg(PAPERLESS_APP) . ' rm -f /usr/src/paperless/data/classification_model.pickle 2>&1', $log, $code);
    if ($code !== 0) {
        throw new RuntimeException('suppression du modèle Paperless impossible : ' . implode("\n", $log));
    }
    exec('podman exec ' . escapeshellarg(PAPERLESS_BROKER) . ' valkey-cli FLUSHALL 2>&1', $log, $code);
    if ($code !== 0) {
        throw new RuntimeException('vidage du cache Paperless impossible : ' . implode("\n", $log));
    }
}

/**
 * Mesure Paperless-ngx : création de la taxonomie avec matching « Auto », entraînement
 * du classifieur, puis ingestion à blanc des pièces de test et relevé de ce qu'il propose.
 *
 * @param array<string, array<string, mixed>> $refs
 * @param list<string> $entrainement
 * @param list<string> $test
 * @return array<string, mixed>
 */
function jouerPaperless(string $base, array $refs, array $entrainement, array $test, PaperlessApi $api, array $meta, array $pdfScans, array $textes): array
{
    remettreAZeroPaperless($api);
    [$idsTypes, $idsEmetteurs] = creerTaxonomie($api, $refs, $entrainement);

    $debutEnvois = microtime(true);
    foreach ($entrainement as $f) {
        $ref = $refs[$f];
        $champs = ['title' => $ref['titre']];
        if ($ref['date'] !== null) {
            $champs['created'] = $ref['date'];
        }
        if ($ref['emetteur'] !== null) {
            $champs['correspondent'] = (string) $idsEmetteurs[$ref['emetteur']];
        }
        $champs['document_type'] = (string) $idsTypes[$ref['type']];
        $tache = $api->envoyer($pdfScans[$f] ?? ($base . '/corpus/' . $f), $champs, $f);
        if (($tache['status'] ?? '') !== 'success') {
            throw new RuntimeException('ingestion d’entraînement en échec pour ' . $f . ' : ' . json_encode($tache, JSON_UNESCAPED_UNICODE));
        }
    }
    $dureeEnvois = round(microtime(true) - $debutEnvois, 2);

    $debutClassifieur = microtime(true);
    exec('podman exec --user paperless ' . escapeshellarg(PAPERLESS_APP) . ' document_create_classifier 2>&1', $log, $code);
    $dureeClassifieur = round(microtime(true) - $debutClassifieur, 2);
    if ($code !== 0) {
        throw new RuntimeException("entraînement Paperless en échec :\n" . implode("\n", array_slice($log, -20)));
    }

    $nomsTypes = array_flip($idsTypes);
    $nomsEmetteurs = array_flip($idsEmetteurs);
    $documents = [];
    foreach ($test as $f) {
        $ref = $refs[$f];
        $tache = $api->envoyer($pdfScans[$f] ?? ($base . '/corpus/' . $f), [], $f);
        if (($tache['status'] ?? '') !== 'success') {
            throw new RuntimeException('ingestion de test en échec pour ' . $f . ' : ' . json_encode($tache, JSON_UNESCAPED_UNICODE));
        }
        $documentId = (int) ($tache['result_data']['document_id'] ?? 0);
        if ($documentId <= 0) {
            throw new RuntimeException('Paperless n’a pas rendu l’identifiant du document pour ' . $f);
        }
        $doc = $api->objet('GET', '/api/documents/' . $documentId . '/');
        $typeName = isset($doc['document_type']) ? ($nomsTypes[(int) $doc['document_type']] ?? null) : null;
        $emetteurName = isset($doc['correspondent']) ? ($nomsEmetteurs[(int) $doc['correspondent']] ?? null) : null;
        $dateProposee = trim((string) ($doc['created'] ?? ''));
        $titrePropose = trim((string) ($doc['title'] ?? ''));
        $documents[] = [
            'fichier' => $f,
            'type_attendu' => $ref['type'],
            'emetteur_attendu' => $ref['emetteur'],
            'date_attendue' => $ref['date'],
            'titre_attendu' => $ref['titre'],
            'type_propose' => $typeName,
            'emetteur_propose' => $emetteurName,
            'date_proposee' => $dateProposee !== '' ? $dateProposee : null,
            'titre_propose' => $titrePropose,
            // Paperless applique sa proposition : « validé seul » = type ET émetteur attribués.
            'valide' => $typeName !== null && $emetteurName !== null,
            'source' => $typeName !== null || $emetteurName !== null ? 'auto' : 'aucun',
            'raison' => null,
            'duree_s' => round((float) ($tache['duration_seconds'] ?? 0.0)
                + (($textes[$f]['moteur'] ?? '') === 'tesseract-ocr' ? (float) ($textes[$f]['duree_s'] ?? 0.0) : 0.0), 3),
            'duree_ocr_s' => ($textes[$f]['moteur'] ?? '') === 'tesseract-ocr' ? (float) ($textes[$f]['duree_s'] ?? 0.0) : 0.0,
            'attente_s' => round((float) ($tache['wait_time_seconds'] ?? 0.0), 3),
            'texte_moteur' => 'paperless',
        ];
    }

    return $meta + [
        'systeme' => 'paperless',
        'mode' => 'auto',
        'entrainement' => count($entrainement),
        'test' => count($test),
        'duree_envois_entrainement_s' => $dureeEnvois,
        'duree_classifieur_s' => $dureeClassifieur,
        'duree_entrainement_s' => round($dureeEnvois + $dureeClassifieur, 2),
        'documents' => $documents,
    ];
}

function resultPath(string $base, string $systeme, float $fraction, int $pli): string
{
    return $base . '/results/' . $systeme . '-f' . (int) round($fraction * 100) . '-p' . ($pli + 1) . '.json';
}

// ---------------------------------------------------------------------------

try {
    $o = options($argv);
    $base = rtrim((string) $o['base'], '/');
    $graine = (int) $o['graine'];
    $nbPlis = max(1, (int) $o['plis']);
    $fractions = array_values(array_filter(array_map('floatval', explode(',', (string) $o['fractions']))));
    sort($fractions);
    $systemes = array_values(array_filter(array_map('trim', explode(',', (string) $o['systemes']))));
    $force = (bool) $o['force'];

    $refs = chargerReference($base);
    printf("Corpus : %d pièces, %d types, graine %d, %d plis\n", count($refs),
        count(array_unique(array_column($refs, 'type'))), $graine, $nbPlis);

    $textes = preparerTextes($base, $refs, $force);
    $avecTexte = count(array_filter($textes, static fn (array $t): bool => $t['moteur'] !== 'aucun'));
    printf("Textes prêts : %d/%d (pdftotext ou OCR Tesseract)\n", $avecTexte, count($refs));
    $pdfScans = preparerPdfScans($base, $textes);
    if ($pdfScans !== []) {
        printf("PDF océrisés communs : %d scan(s)\n", count($pdfScans));
    }
    if ((bool) $o['preparer-texte']) {
        echo "Préparation des textes terminée.\n";
        exit(0);
    }

    $plis = construirePlis($refs, $graine, $nbPlis);
    $api = in_array('paperless', $systemes, true) ? demarrerPaperless($racine, $base) : null;

    foreach ($fractions as $fraction) {
        foreach ($plis as $pli => $_) {
            if ((string) $o['pli'] !== '' && $pli + 1 !== (int) $o['pli']) {
                continue;
            }
            $split = partager($plis, $pli, $fraction, $graine);
            $meta = [
                'fraction' => $fraction,
                'fraction_pct' => (int) round($fraction * 100),
                'pli' => $pli + 1,
                'graine' => $graine,
                'date' => date('c'),
            ];
            foreach ($systemes as $systeme) {
                $chemin = resultPath($base, $systeme, $fraction, $pli);
                if (!$force && is_file($chemin)) {
                    printf("[%s f%d p%d] déjà mesuré, conservé\n", $systeme, $meta['fraction_pct'], $meta['pli']);
                    continue;
                }
                printf("[%s f%d p%d] entraînement %d, test %d…\n", $systeme, $meta['fraction_pct'],
                    $meta['pli'], count($split['entrainement']), count($split['test']));
                $t0 = microtime(true);
                if ($systeme === 'kg') {
                    $resultat = jouerKg($racine, $base, $refs, $split['entrainement'], $split['test'], $textes, $meta);
                } elseif ($systeme === 'paperless') {
                    if ($api === null) {
                        throw new RuntimeException('API Paperless non initialisée');
                    }
                    $resultat = jouerPaperless($base, $refs, $split['entrainement'], $split['test'], $api, $meta, $pdfScans, $textes);
                } else {
                    throw new RuntimeException('système inconnu : ' . $systeme);
                }
                ecrireJson($chemin, $resultat);
                $a = Metriques::agreger($resultat['documents']);
                printf("[%s f%d p%d] %.1f s — 4/4 %.1f %%, type %.1f %%, émetteur %.1f %%, date %.1f %%, titre %.1f %%, %.2f champ(s) à corriger, %.2f s/pièce\n",
                    $systeme, $meta['fraction_pct'], $meta['pli'], microtime(true) - $t0,
                    $a['taux_pct']['tous'], $a['taux_pct']['type'], $a['taux_pct']['emetteur'],
                    $a['taux_pct']['date'], $a['taux_pct']['titre'], $a['champs_a_corriger_moyen'],
                    $a['temps_moyen_s']);
            }
        }
    }

    echo "Mesures terminées. Rapport : php tools/banc/comparer.php --base=" . escapeshellarg($base) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERREUR : ' . $e->getMessage() . "\n");
    exit(1);
}
