<?php

declare(strict_types=1);

namespace Ged\Tests\Gouvernance;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * LOT outil1 — quarantaine datée des échecs connus.
 *
 * tests/echecs-connus.txt ne peut plus être une liste permanente : chaque entrée porte un
 * propriétaire et une date d'expiration (AAAA-MM-JJ). Dès qu'une entrée est expirée, ce test
 * passe au rouge dans la suite par défaut (gedv2) et dans la suite ciblée `gouvernance`.
 *
 * Format d'une ligne (une entrée par ligne, commentaires # admis) :
 *   Classe\Tests::methode | proprietaire=<nom> | expire=AAAA-MM-JJ | raison=<texte>
 *
 * Le fichier peut être redirigé par ECHECS_CONNUS_FICHIER (démonstration d'une entrée expirée).
 */
final class EchecsConnusTest extends TestCase
{
    private function chemin(): string
    {
        $force = getenv('ECHECS_CONNUS_FICHIER');
        if (is_string($force) && trim($force) !== '') {
            return trim($force);
        }

        return dirname(__DIR__, 2) . '/tests/echecs-connus.txt';
    }

    /**
     * @return list<array{ligne: int, test: string, proprietaire: string, expire: string, raison: string}>
     */
    private function lireEntrees(): array
    {
        $chemin = $this->chemin();
        self::assertFileExists($chemin, 'Fichier de quarantaine absent : ' . $chemin);
        $lignes = file($chemin, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lignes, 'Lecture impossible de ' . $chemin);

        $entrees = [];
        foreach ($lignes as $index => $brute) {
            $ligne = trim($brute);
            if ($ligne === '' || str_starts_with($ligne, '#')) {
                continue;
            }
            $numero = $index + 1;
            $champs = array_map('trim', explode('|', $ligne));
            $test = $champs[0] ?? '';
            // Deux formes, celles que rend train-outils.py : PHPUnit « Classe\\Tests::methode »,
            // Playwright « fichier\\spec\\ts::titre du test » (titre libre, sans « | »).
            self::assertMatchesRegularExpression(
                '/^(?:[A-Za-z0-9_\\\\]+::[A-Za-z0-9_]+|[A-Za-z0-9_-]+(?:\\\\[A-Za-z0-9_-]+)*\\\\spec\\\\ts::[^|]+)$/uD',
                $test,
                sprintf('ligne %d : test attendu sous la forme Classe\\Tests::methode ou fichier\\spec\\ts::titre (obtenu « %s »)', $numero, $test),
            );

            $meta = [];
            foreach (array_slice($champs, 1) as $champ) {
                if (preg_match('/^([a-z_]+)=(.+)$/D', $champ, $m) === 1) {
                    $meta[$m[1]] = trim($m[2]);
                }
            }

            self::assertArrayHasKey(
                'proprietaire',
                $meta,
                sprintf('ligne %d (%s) : propriétaire manquant (proprietaire=<nom>)', $numero, $test),
            );
            self::assertMatchesRegularExpression(
                '/^[A-Za-z0-9_.-]+$/D',
                $meta['proprietaire'],
                sprintf('ligne %d (%s) : propriétaire invalide « %s »', $numero, $test, $meta['proprietaire']),
            );
            self::assertArrayHasKey(
                'expire',
                $meta,
                sprintf('ligne %d (%s) : date d\'expiration manquante (expire=AAAA-MM-JJ)', $numero, $test),
            );
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $meta['expire']);
            self::assertTrue(
                $date !== false && $date->format('Y-m-d') === $meta['expire'],
                sprintf('ligne %d (%s) : date d\'expiration invalide « %s »', $numero, $test, $meta['expire']),
            );

            $entrees[] = [
                'ligne' => $numero,
                'test' => $test,
                'proprietaire' => $meta['proprietaire'],
                'expire' => $meta['expire'],
                'raison' => $meta['raison'] ?? '',
            ];
        }

        return $entrees;
    }

    public function testChaqueEntreePorteUnProprietaireEtUneDateDExpiration(): void
    {
        $entrees = $this->lireEntrees();
        $tests = array_column($entrees, 'test');
        self::assertSame(
            count($tests),
            count(array_unique($tests)),
            'Une même classe::méthode ne doit apparaître qu\'une fois dans tests/echecs-connus.txt',
        );
    }

    public function testAucuneEntreeDeLaQuarantaineNEstExpiree(): void
    {
        $aujourdHui = (new DateTimeImmutable('today'))->format('Y-m-d');
        $expirees = [];
        foreach ($this->lireEntrees() as $entree) {
            if ($entree['expire'] < $aujourdHui) {
                $expirees[] = sprintf(
                    'ligne %d : %s (propriétaire %s, expirée le %s)',
                    $entree['ligne'],
                    $entree['test'],
                    $entree['proprietaire'],
                    $entree['expire'],
                );
            }
        }

        self::assertSame(
            [],
            $expirees,
            "Quarantaine expirée : corriger le test ou prolonger l'entrée avec son propriétaire.\n- "
                . implode("\n- ", $expirees),
        );
    }
}
