<?php

declare(strict_types=1);

/**
 * Génère docs/LICENCES.md : licence de CHAQUE dépendance PHP (composer.lock) et JS (package-lock.json).
 *
 * Commande reproductible :
 *     php tools/banc/licences.php
 * Contrôle (code 1 si le fichier versionné a divergé ou si une licence interdite apparaît) :
 *     php tools/banc/licences.php --verifier
 *
 * Le fichier ne contient ni date ni numéro de machine : deux exécutions sur le même verrouillage
 * produisent exactement le même octet. Aucune connexion réseau, aucune lecture de vendor/.
 */

const RACINE_LICENCES = __DIR__ . '/../..';
const FICHIER_LICENCES = RACINE_LICENCES . '/docs/LICENCES.md';

/** Licences copyleft fortes refusées dans le produit (LGPL reste admise : bibliothèque liée). */
const LICENCES_REFUSEES = ['/^A?GPL-[23]/i'];

/** @return array<string, mixed> */
function chargerJson(string $chemin): array
{
    $brut = file_get_contents($chemin);
    if ($brut === false) {
        throw new RuntimeException("Licences : fichier illisible : $chemin");
    }
    $donnees = json_decode($brut, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($donnees)) {
        throw new RuntimeException("Licences : contenu JSON invalide : $chemin");
    }

    return $donnees;
}

/** @param mixed $licence */
function texteLicence(mixed $licence): string
{
    if (is_string($licence) && trim($licence) !== '') {
        return trim($licence);
    }
    if (is_array($licence)) {
        $valeurs = array_values(array_filter(array_map(
            static fn (mixed $v): string => is_string($v) ? trim($v) : '',
            $licence,
        ), static fn (string $v): bool => $v !== ''));

        return $valeurs === [] ? 'non déclarée' : implode(', ', $valeurs);
    }

    return 'non déclarée';
}

/** @return list<array{nom:string,version:string,licence:string,portee:string}> */
function dependancesPhp(): array
{
    $verrou = chargerJson(RACINE_LICENCES . '/composer.lock');
    $lignes = [];
    foreach ([['packages', 'production'], ['packages-dev', 'développement']] as [$cle, $portee]) {
        $paquets = $verrou[$cle] ?? [];
        if (!is_array($paquets)) {
            continue;
        }
        foreach ($paquets as $paquet) {
            if (!is_array($paquet)) {
                continue;
            }
            $lignes[] = [
                'nom' => (string) ($paquet['name'] ?? '?'),
                'version' => (string) ($paquet['version'] ?? '?'),
                'licence' => texteLicence($paquet['license'] ?? null),
                'portee' => $portee,
            ];
        }
    }
    usort($lignes, static fn (array $a, array $b): int => $a['nom'] <=> $b['nom']);

    return $lignes;
}

/** @return list<array{nom:string,version:string,licence:string,portee:string}> */
function dependancesJs(): array
{
    $chemin = RACINE_LICENCES . '/package-lock.json';
    if (!is_file($chemin)) {
        return [];
    }
    $verrou = chargerJson($chemin);
    $paquets = $verrou['packages'] ?? [];
    if (!is_array($paquets)) {
        return [];
    }
    $lignes = [];
    foreach ($paquets as $cle => $paquet) {
        if (!is_string($cle) || $cle === '' || !is_array($paquet)) {
            // La clé vide est le projet lui-même, pas une dépendance.
            continue;
        }
        $licence = texteLicence($paquet['license'] ?? null);
        if ($licence === 'non déclarée') {
            // Certains verrouillages n'écrivent pas la licence : le paquet installé fait foi.
            $manifeste = RACINE_LICENCES . '/' . $cle . '/package.json';
            if (is_file($manifeste)) {
                $local = chargerJson($manifeste);
                $licence = texteLicence($local['license'] ?? null);
            }
        }
        $lignes[] = [
            'nom' => preg_replace('#^node_modules/#', '', $cle) ?? $cle,
            'version' => (string) ($paquet['version'] ?? '?'),
            'licence' => $licence,
            'portee' => ($paquet['dev'] ?? false) === true ? 'développement' : 'production',
        ];
    }
    usort($lignes, static fn (array $a, array $b): int => [$a['nom'], $a['version']] <=> [$b['nom'], $b['version']]);

    return $lignes;
}

/**
 * @param list<array{nom:string,version:string,licence:string,portee:string}> $lignes
 */
function rendreTableau(array $lignes): string
{
    $sortie = "| Paquet | Version | Licence | Portée |\n|---|---|---|---|\n";
    foreach ($lignes as $ligne) {
        $sortie .= sprintf("| `%s` | %s | %s | %s |\n",
            $ligne['nom'], $ligne['version'], $ligne['licence'], $ligne['portee']);
    }

    return $sortie;
}

/** @param list<array{nom:string,version:string,licence:string,portee:string}> $lignes */
function licencesRefusees(array $lignes): array
{
    $refusees = [];
    foreach ($lignes as $ligne) {
        foreach (LICENCES_REFUSEES as $motif) {
            if (preg_match($motif, $ligne['licence']) === 1) {
                $refusees[] = $ligne['nom'] . ' (' . $ligne['licence'] . ')';
            }
        }
    }

    return $refusees;
}

function document(): string
{
    $php = dependancesPhp();
    $js = dependancesJs();
    $texte = "# Licences des dépendances\n\n";
    $texte .= "GEDv2 est un produit propriétaire ; il n'intègre **aucune GPL** (licence copyleft forte).\n";
    $texte .= "Les dépendances sont des bibliothèques liées, sous MIT, BSD, Apache ou LGPL, compatibles\n";
    $texte .= "avec une distribution propriétaire. LGPL est admise : la bibliothèque reste remplaçable et\n";
    $texte .= "n'impose pas de publier le code de l'application.\n\n";
    $texte .= "Fichier généré, jamais modifié à la main. Commande reproductible (aucune date, aucun réseau) :\n\n";
    $texte .= "```sh\nphp tools/banc/licences.php\n```\n\n";
    $texte .= "Contrôle de fraîcheur et de conformité (sortie ≠ 0 si divergence) :\n\n";
    $texte .= "```sh\nphp tools/banc/licences.php --verifier\n```\n\n";
    $texte .= "## PHP — " . count($php) . " paquets (`composer.lock`)\n\n" . rendreTableau($php);
    $texte .= "\n## JavaScript — " . count($js) . " paquets (`package-lock.json`)\n\n" . rendreTableau($js);
    $texte .= "\nLes paquets de développement ne sont pas déployés chez le client ; ils figurent ici pour que\n";
    $texte .= "l'audit porte sur l'arbre complet, sans angle mort.\n";

    return $texte;
}

$verification = in_array('--verifier', $argv, true);
$doc = document();
$refusees = licencesRefusees([...dependancesPhp(), ...dependancesJs()]);
if ($refusees !== []) {
    fwrite(STDERR, 'Licences interdites : ' . implode(', ', $refusees) . "\n");
    exit(1);
}

if ($verification) {
    $actuel = is_file(FICHIER_LICENCES) ? (string) file_get_contents(FICHIER_LICENCES) : '';
    if ($actuel !== $doc) {
        fwrite(STDERR, "docs/LICENCES.md a divergé : exécutez php tools/banc/licences.php\n");
        exit(1);
    }
    echo "OK: docs/LICENCES.md à jour, aucune GPL\n";
    exit(0);
}

if (file_put_contents(FICHIER_LICENCES, $doc) === false) {
    fwrite(STDERR, "Impossible d'écrire docs/LICENCES.md\n");
    exit(1);
}
echo 'OK: docs/LICENCES.md — ' . count(dependancesPhp()) . " dépendances PHP, "
    . count(dependancesJs()) . " dépendances JS, aucune GPL\n";
