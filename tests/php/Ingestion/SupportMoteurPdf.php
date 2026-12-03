<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Config;
use Ged\Ingestion\EditeurPdf;
use Ged\Tests\Support\MoteurPdf;

/**
 * Garde commune des oracles qui écrivent de VRAIS PDF (édition, retouche de pages).
 *
 * Quand PyMuPDF est présent, l'interpréteur est posé dans l'environnement et toutes les assertions
 * du test s'exécutent. Quand il est absent, le test est SAUTÉ avec une cause nommée : jamais une
 * `ValueError` de `proc_open` sur un programme vide, jamais une assertion retirée.
 */
trait SupportMoteurPdf
{
    /** Interpréteur qui sait importer PyMuPDF ; saute le test, nommément, s'il n'existe pas. */
    protected function pythonPdf(Config $config): string
    {
        $python = MoteurPdf::resoudre($config);
        if ($python === null) {
            self::markTestSkipped(
                EditeurPdf::MOTEUR_ABSENT
                . ' : PyMuPDF introuvable (CMD4_PYTHON vide, ou interpréteur configuré sans PyMuPDF)',
            );
        }
        if ($python !== $config->get('CMD4_PYTHON')) {
            // Les objets déjà construits lisent la configuration à l'appel : on les recrée après.
            putenv('CMD4_PYTHON=' . $python);
        }

        return $python;
    }
}
