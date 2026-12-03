<?php

declare(strict_types=1);

/**
 * Pose le vocabulaire Bootstrap 5.3 sur les gabarits Twig, de facon mecanique et rejouable.
 *
 * Regle : on AJOUTE les classes Bootstrap a cote des classes GED existantes (data-testid, JS et tests
 * restent valides), on ne retire rien. Rejouer le script ne duplique rien (idempotent).
 *   btn            -> btn btn-sm + primaire:btn-primary | danger:btn-outline-danger | sinon btn-outline-secondary
 *   span.chip      -> badge + ok:text-bg-success | warn:text-bg-warning | danger:text-bg-danger | sinon badge-neutre
 *   carte, volet   -> card ; volet-tete -> card-header ; alerte -> alert + ok|warn|erreur
 *   table          -> table table-sm table-hover align-middle ; muted -> text-body-secondary
 *   input texte    -> form-control form-control-sm ; select -> form-select form-select-sm ;
 *   textarea       -> form-control form-control-sm ; case/radio -> form-check-input
 *
 * Usage : php tools/ui/bootstrapiser.php [--verifier]   (--verifier : code 1 si un gabarit n'est pas a jour)
 */

$racine = dirname(__DIR__, 2) . '/templates';
$verifier = in_array('--verifier', $argv, true);

/** @param list<string> $cl @param list<string> $ajout @return list<string> */
function ajouter(array $cl, array $ajout): array
{
    foreach ($ajout as $a) {
        if (!in_array($a, $cl, true)) {
            $cl[] = $a;
        }
    }
    return $cl;
}

/** @param list<string> $cl @return list<string> */
function classesPour(string $balise, array $cl, string $attributs): array
{
    $a = static fn (string $c): bool => in_array($c, $cl, true);
    if ($a('btn')) {
        $cl = ajouter($cl, ['btn-sm']);
        if ($a('primaire')) {
            $cl = ajouter($cl, ['btn-primary']);
        } elseif ($a('danger')) {
            $cl = ajouter($cl, ['btn-outline-danger']);
        } elseif (!$a('btn-primary') && !$a('btn-outline-danger')) {
            $cl = ajouter($cl, ['btn-outline-secondary']);
        }
    }
    if ($a('chip') && $balise === 'span') {
        $cl = ajouter($cl, ['badge']);
        $cl = ajouter($cl, [$a('ok') ? 'text-bg-success' : ($a('warn') ? 'text-bg-warning' : ($a('danger') ? 'text-bg-danger' : 'badge-neutre'))]);
    }
    if ($a('carte') || $a('volet')) {
        $cl = ajouter($cl, ['card']);
    }
    if ($a('volet-tete')) {
        $cl = ajouter($cl, ['card-header']);
    }
    if ($a('alerte')) {
        $cl = ajouter($cl, ['alert', $a('ok') ? 'alert-success' : ($a('warn') ? 'alert-warning' : ($a('erreur') ? 'alert-danger' : 'alert-info'))]);
    }
    if ($a('table') && $balise === 'table') {
        $cl = ajouter($cl, ['table-sm', 'table-hover', 'align-middle']);
    }
    if ($a('muted')) {
        $cl = ajouter($cl, ['text-body-secondary']);
    }
    if ($balise === 'input') {
        $type = preg_match('/\btype="([a-z]+)"/i', $attributs, $m) ? strtolower($m[1]) : 'text';
        if (in_array($type, ['checkbox', 'radio'], true)) {
            $cl = ajouter($cl, ['form-check-input']);
        } elseif (!in_array($type, ['hidden', 'file', 'submit', 'button', 'image', 'reset', 'color', 'range'], true)
            && !in_array('champ-fichier', $cl, true)) {
            $cl = ajouter($cl, ['form-control', 'form-control-sm']);
        }
    }
    if ($balise === 'select') {
        $cl = ajouter($cl, ['form-select', 'form-select-sm']);
    }
    if ($balise === 'textarea') {
        $cl = ajouter($cl, ['form-control', 'form-control-sm']);
    }
    return $cl;
}

function traiter(string $source): string
{
    // Balises ouvrantes ; une expression Twig dans la balise ne contient jamais de ">".
    return (string) preg_replace_callback('/<(input|select|textarea|button|a|span|div|section|article|aside|table|p|details|form|header|li|td|th)\b([^>]*)>/i',
        static function (array $m): string {
            $balise = strtolower($m[1]);
            $attr = $m[2];
            if (preg_match('/\sclass="([^"]*)"/', $attr, $c)) {
                $brut = $c[1];
                if (str_contains($brut, '{{') || str_contains($brut, '{%')) {
                    // Classe calculee : on ne complete que les jetons statiques de tete.
                    $parts = preg_split('/(\{\{.*?\}\}|\{%.*?%\})/', $brut, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$brut];
                    $statiques = array_values(array_filter(preg_split('/\s+/', trim((string) $parts[0])) ?: [], 'strlen'));
                    $nouveaux = classesPour($balise, $statiques, $attr);
                    if ($nouveaux === $statiques) {
                        return $m[0];
                    }
                    $parts[0] = implode(' ', $nouveaux) . (count($parts) > 1 ? ' ' : '');
                    $neuf = implode('', $parts);
                } else {
                    $cl = array_values(array_filter(preg_split('/\s+/', trim($brut)) ?: [], 'strlen'));
                    $nouveaux = classesPour($balise, $cl, $attr);
                    if ($nouveaux === $cl) {
                        return $m[0];
                    }
                    $neuf = implode(' ', $nouveaux);
                }
                return '<' . $m[1] . str_replace('class="' . $brut . '"', 'class="' . $neuf . '"', $attr) . '>';
            }
            if (in_array($balise, ['input', 'select', 'textarea'], true)) {
                $nouveaux = classesPour($balise, [], $attr);
                if ($nouveaux !== []) {
                    $classe = ' class="' . implode(' ', $nouveaux) . '"';
                    // Le type reste le premier attribut (les tests et la lecture humaine s'y attendent) :
                    // la classe se place juste apres lui, sinon en tete.
                    if (preg_match('/^\s+type="[^"]*"/', $attr, $t)) {
                        return '<' . $m[1] . $t[0] . $classe . substr($attr, strlen($t[0])) . '>';
                    }
                    return '<' . $m[1] . $classe . $attr . '>';
                }
            }
            return $m[0];
        }, $source);
}

$aJour = true;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS));
$n = 0;
foreach ($it as $f) {
    if (!$f->isFile() || $f->getExtension() !== 'twig') {
        continue;
    }
    $chemin = $f->getPathname();
    $avant = (string) file_get_contents($chemin);
    $apres = traiter($avant);
    if ($apres !== $avant) {
        $aJour = false;
        if (!$verifier) {
            file_put_contents($chemin, $apres);
            $n++;
            echo 'bootstrapise : ' . substr($chemin, strlen($racine) + 1) . PHP_EOL;
        } else {
            echo 'pas a jour : ' . substr($chemin, strlen($racine) + 1) . PHP_EOL;
        }
    }
}
echo ($verifier ? ($aJour ? 'tous les gabarits portent le vocabulaire Bootstrap' : 'gabarits a bootstrapiser') : "$n gabarit(s) modifie(s)") . PHP_EOL;
exit($verifier && !$aJour ? 1 : 0);
