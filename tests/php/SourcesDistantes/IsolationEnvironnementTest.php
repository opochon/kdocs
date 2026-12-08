<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\Tests\Edition\SupportEdition;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de non-régression du lot v5-isolation-env : un banc rend l'environnement EXACTEMENT tel qu'il
 * l'a trouvé, y compris quand la variable était absente avant lui.
 *
 * Sans hooks setUp/tearDown : la classe appelle elle-même le banc, pose une sentinelle, agit, puis
 * vérifie que la sentinelle est intacte. Le défaut corrigé était un état de PROCESSUS partagé entre
 * classes (`putenv('STORAGE_ROOT')` sans restauration) : `Apercu\ModuleTest` rendait 404 quand un test
 * de `SourcesDistantes` avait tourné avant lui dans le même processus.
 *
 * La sentinelle rend l'oracle indépendant de l'ordre : si une classe précédente a déjà désarmé la
 * variable, restaurer `false` serait « correct » pour l'ancien code aussi, et l'oracle ne prouverait rien.
 */
final class IsolationEnvironnementTest extends TestCase
{
    use SupportSources;

    /** État explicite posé avant le banc : toutes ces variables doivent être rendues telles quelles. */
    private const SENTINELLES_SOURCES = [
        'GED_SECRETS_CLE' => 'c2VudGluZWxsZS1vcmFjbGU=',
        'STORAGE_ROOT' => 'tests/corpus/apercu/documents',
        'SOURCES_CACHE_DOSSIER' => 'var/oracle-cache',
        'SOURCES_VERROU_DOSSIER' => 'var/oracle-verrous',
        'SOURCES_OAUTH_DOSSIER' => 'var/oracle-oauth',
        'SECURITE_DOSSIER' => 'var/oracle-securite',
        'SOURCES_CLASSEMENT_AUTO' => '0',
    ];

    /** Sentinelle des deux variables du banc Edition. */
    private const SENTINELLES_EDITION = [
        'STORAGE_ROOT' => 'tests/corpus/apercu/documents',
        'SECOURS_ROOT' => 'var/oracle-secours',
    ];

    public function testSourcesDistantesRendentLesVariablesDansLeurEtatDAvant(): void
    {
        $avant = [];
        foreach (array_keys(self::SENTINELLES_SOURCES) as $cle) {
            $avant[$cle] = getenv($cle);
        }
        self::poser(self::SENTINELLES_SOURCES);
        try {
            $pendant = null;
            try {
                $this->setUpSources();
                $pendant = getenv('STORAGE_ROOT');
            } finally {
                $this->tearDownSources();
            }

            self::assertNotSame(self::SENTINELLES_SOURCES['STORAGE_ROOT'], $pendant,
                'le banc a bien posé sa propre racine pendant le test');
            foreach (self::SENTINELLES_SOURCES as $cle => $valeur) {
                self::assertSame($valeur, getenv($cle), $cle . ' rendue à son état d’avant le banc');
            }
        } finally {
            self::rendre($avant);
        }
    }

    /**
     * Même preuve pour SupportEdition. Les deux traits déclarent des propriétés incompatibles (`$pdo`)
     * et PHPUnit ne découvre qu'une classe par fichier : le banc Edition est donc porté par une classe
     * anonyme, qui exécute le VRAI setUpEdition()/tearDownEdition() dans le même processus.
     */
    public function testEditionRendStorageEtSecoursDansLeurEtatDAvant(): void
    {
        $avant = [];
        foreach (array_keys(self::SENTINELLES_EDITION) as $cle) {
            $avant[$cle] = getenv($cle);
        }
        self::poser(self::SENTINELLES_EDITION);
        try {
            $banc = new class ('isolation-environnement-edition') extends TestCase {
                use SupportEdition;

                public function ouvrir(): void
                {
                    $this->setUpEdition();
                }

                public function fermer(): void
                {
                    $this->tearDownEdition();
                }
            };

            $pendantStorage = null;
            $pendantSecours = null;
            try {
                $banc->ouvrir();
                $pendantStorage = getenv('STORAGE_ROOT');
                $pendantSecours = getenv('SECOURS_ROOT');
            } finally {
                $banc->fermer();
            }

            self::assertNotSame(self::SENTINELLES_EDITION['STORAGE_ROOT'], $pendantStorage,
                'le banc Edition a posé son fonds pendant le test');
            self::assertNotSame(self::SENTINELLES_EDITION['SECOURS_ROOT'], $pendantSecours,
                'le banc Edition a posé son espace de secours pendant le test');
            foreach (self::SENTINELLES_EDITION as $cle => $valeur) {
                self::assertSame($valeur, getenv($cle), $cle . ' rendue à son état d’avant le banc Edition');
            }
        } finally {
            self::rendre($avant);
        }
    }

    /** @param array<string, string> $valeurs */
    private static function poser(array $valeurs): void
    {
        foreach ($valeurs as $cle => $valeur) {
            putenv($cle . '=' . $valeur);
        }
    }

    /** @param array<string, string|false> $valeurs */
    private static function rendre(array $valeurs): void
    {
        foreach ($valeurs as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
    }
}
