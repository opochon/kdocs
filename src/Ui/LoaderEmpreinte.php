<?php

declare(strict_types=1);

namespace Ged\Ui;

use Twig\Loader\FilesystemLoader;

/**
 * Chargeur de gabarits dont la CLÉ DE CACHE porte l'empreinte du CONTENU du gabarit.
 *
 * Twig ne juge la fraîcheur d'un gabarit compilé que sur la date des fichiers. Une copie d'arbre rend
 * cette date menteuse : la porte d'acceptation copie les sources en gardant leur date et recopie `var/`
 * à l'heure de la copie, si bien que le cache paraît plus récent que le gabarit qu'il contient. Twig
 * servait alors un compilé d'une AUTRE version : `layout.twig` d'avant le cadre v5 lisait `ecran` sans
 * garde, et dix classes de tests tombaient (« Variable "ecran" does not exist »).
 *
 * Deux textes différents n'ont jamais la même clé, donc jamais le même fichier compilé : une copie ne
 * peut plus servir l'autre. Le chargeur n'est posé que hors production et seulement quand un cache est
 * configuré (`Ged\Ui\Vue`) : en production rien n'est relu, le contrat du lot v3-perf est inchangé.
 *
 * Les fichiers compilés d'un ancien texte ne sont plus lus ; `var/cache/twig` reste un cache de
 * développement, jetable et hors dépôt.
 */
final class LoaderEmpreinte extends FilesystemLoader
{
    /** @var array<string, string> chemin résolu du gabarit => empreinte de son texte (mémo du processus) */
    private array $empreintes = [];

    public function getCacheKey(string $name): string
    {
        $chemin = parent::getCacheKey($name);
        // Un gabarit n'est pas réécrit sous un processus vivant : l'empreinte est calculée une fois par rendu.
        $empreinte = $this->empreintes[$chemin] ??= hash('xxh128', $this->getSourceContext($name)->getCode());

        return $chemin . '#' . $empreinte;
    }
}
