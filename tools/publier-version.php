<?php

declare(strict_types=1);

/**
 * Publication d'une version K-GED côté Karbonic.
 *
 *   php tools/publier-version.php --sortie=/chemin/donnees [options]
 *
 * Construit une archive `.tar.gz` reproductible (code sans .git, sans tests, sans var, sans .env,
 * avec vendor de PRODUCTION installé par Composer `--no-dev --optimize-autoloader`), calcule son
 * SHA-256, la signe en Ed25519 (clé privée HORS dépôt, 600 par défaut
 * /root/.kged-signature/cle.sec), puis met à jour `versions.json` dans le dossier de diffusion.
 *
 * Options :
 *   --source=<dossier>          code source (défaut : racine du dépôt)
 *   --sortie=<dossier>          dossier de diffusion (versions.json + archives/) (défaut : var/publication)
 *   --version=<v>               version publiée (défaut : produit.json)
 *   --notes=<texte>             notes de version
 *   --notes-fichier=<fichier>   notes lues depuis un fichier
 *   --version-minimale=<v>      version minimale de départ (défaut : version publiée précédente, sinon 0.0.0)
 *   --cle-privee=<fichier>      clé privée Ed25519 (défaut : /root/.kged-signature/cle.sec)
 *   --cle-publique=<fichier>    clé publique de contrôle (défaut : distribution/karbonic/cle-publique.pub)
 *   --date=<ISO8601>            date de publication (défaut : maintenant UTC)
 *   --composer=<chemin>         binaire ou composer.phar à utiliser
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Publication;

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help' || $argument === '-h') {
        $options['aide'] = '1';
    } elseif (preg_match('/^--([A-Za-z0-9_-]+)(?:=(.*))?$/', $argument, $trouve) === 1) {
        $options[$trouve[1]] = $trouve[2] ?? '1';
    }
}
if (isset($options['aide'])) {
    $entete = (string) file_get_contents(__FILE__, false, null, 0, 1600);
    $debut = strpos($entete, '/**');
    $fin = strpos($entete, '*/');
    echo $debut !== false && $fin !== false ? substr($entete, $debut, $fin - $debut + 2) . "\n" : "php tools/publier-version.php --sortie=<dossier>\n";
    exit(0);
}

$texte = static function (array $options, string $cle): ?string {
    $valeur = $options[$cle] ?? null;

    return is_string($valeur) && $valeur !== '1' ? $valeur : null;
};

try {
    $source = $texte($options, 'source') ?? $racine;
    $sortie = $texte($options, 'sortie') ?? ($racine . '/var/publication');
    $notes = $texte($options, 'notes') ?? '';
    $fichierNotes = $texte($options, 'notes-fichier');
    if ($fichierNotes !== null) {
        if (!is_file($fichierNotes)) {
            throw ErreurMiseAJour::refus('publication', 'fichier de notes introuvable : ' . $fichierNotes);
        }
        $notes = trim((string) file_get_contents($fichierNotes));
    }
    $clePublique = $texte($options, 'cle-publique') ?? (rtrim($source, '/\\') . '/distribution/karbonic/cle-publique.pub');
    $resultat = (new Publication())->publier(
        $source,
        $sortie,
        $texte($options, 'version'),
        $notes,
        $texte($options, 'version-minimale'),
        $texte($options, 'cle-privee') ?? '/root/.kged-signature/cle.sec',
        $texte($options, 'date'),
        $clePublique,
        $texte($options, 'composer'),
    );
    $json = json_encode(['ok' => true] + $resultat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($json === false ? '{}' : $json) . "\n";
    exit(0);
} catch (ErreurMiseAJour $e) {
    $json = json_encode([
        'ok' => false,
        'etape' => $e->etape,
        'refus' => $e->refus,
        'erreur' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($json === false ? '{}' : $json) . "\n";
    fwrite(STDERR, 'publication : ' . $e->getMessage() . "\n");
    exit($e->refus ? 2 : 1);
} catch (\Throwable $e) {
    $json = json_encode(['ok' => false, 'etape' => 'inattendu', 'refus' => false, 'erreur' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($json === false ? '{}' : $json) . "\n";
    fwrite(STDERR, 'publication : ' . $e->getMessage() . "\n");
    exit(1);
}
