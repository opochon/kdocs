<?php

declare(strict_types=1);

namespace Ged\Ingestion;

/**
 * Assemble des photos de pages (dans l'ordre reçu) en UN seul PDF, avant la chaîne d'ingestion habituelle
 * (le Pilote la fait ensuite passer par le découpeur CMD v4, ou le découpeur interne s'il est injoignable).
 *
 * Outil : ImageMagick (`magick`/`convert`), déjà utilisé par le projet pour les aperçus. Par page :
 * rotation automatique d'après l'EXIF (`-auto-orient`), recadrage simple des marges unies (`-trim`,
 * appliqué seulement s'il conserve au moins 60 % de la page : jamais de page amputée), réduction à A4 300 dpi.
 * Les originaux ne sont jamais modifiés : le PDF est écrit dans un fichier temporaire distinct.
 */
final class AssemblagePages
{
    public const PAGES_MAX = 40;
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

    public static function outil(): ?string
    {
        foreach (['magick', 'convert'] as $nom) {
            $chemin = trim((string) @shell_exec('command -v ' . $nom . ' 2>/dev/null'));
            if ($chemin !== '') {
                return $chemin;
            }
        }

        return null;
    }

    /**
     * @param list<string> $images chemins, dans l'ordre voulu
     * @return string chemin du PDF (fichier temporaire, à retirer par l'appelant)
     * @throws \RuntimeException message nommé
     */
    public function assembler(array $images): string
    {
        if ($images === []) {
            throw new \RuntimeException('aucune page à assembler');
        }
        if (count($images) > self::PAGES_MAX) {
            throw new \RuntimeException('trop de pages (' . count($images) . ', maximum ' . self::PAGES_MAX . ')');
        }
        $outil = self::outil();
        if ($outil === null) {
            throw new \RuntimeException('assemblage impossible : ImageMagick est absent du serveur');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $travail = [];
        $sortie = (string) tempnam(sys_get_temp_dir(), 'pages');
        try {
            foreach ($images as $rang => $image) {
                $type = (string) $finfo->file($image);
                if (!in_array($type, self::TYPES, true)) {
                    throw new \RuntimeException('la page ' . ($rang + 1) . ' n’est pas une image lisible (' . ($type ?: 'type inconnu') . ')');
                }
                $page = (string) tempnam(sys_get_temp_dir(), 'page');
                $travail[] = $page;
                $this->preparer($outil, $image, $page . '.jpg');
                $travail[] = $page . '.jpg';
            }
            $jpegs = array_values(array_filter($travail, static fn (string $f): bool => str_ends_with($f, '.jpg')));
            $commande = array_merge([$outil], $jpegs, ['-units', 'PixelsPerInch', '-density', '300', 'pdf:' . $sortie]);
            [$code, $texte] = self::executer($commande);
            if ($code !== 0 || !is_file($sortie) || filesize($sortie) < 100) {
                throw new \RuntimeException('assemblage PDF échoué : ' . mb_substr(trim($texte), -300));
            }
        } catch (\Throwable $e) {
            @unlink($sortie);
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        } finally {
            foreach ($travail as $f) {
                @unlink($f);
            }
        }

        return $sortie;
    }

    private function preparer(string $outil, string $source, string $cible): void
    {
        $base = [$outil, $source . '[0]', '-auto-orient'];
        // Recadrage : géométrie du contenu hors marges unies ; appliqué si la surface gardée reste ≥ 60 %.
        [$code, $geo] = self::executer(array_merge($base, ['-fuzz', '12%', '-format', '%@', 'info:']));
        $recadrage = [];
        if ($code === 0 && preg_match('/^(\d+)x(\d+)\+(\d+)\+(\d+)$/', trim($geo), $m) === 1) {
            [, $l, $h] = $m;
            [$code2, $dim] = self::executer(array_merge($base, ['-format', '%wx%h', 'info:']));
            if ($code2 === 0 && preg_match('/^(\d+)x(\d+)$/', trim($dim), $d) === 1
                && (int) $d[1] * (int) $d[2] > 0 && ((int) $l * (int) $h) / ((int) $d[1] * (int) $d[2]) >= 0.6) {
                $recadrage = ['-crop', trim($geo), '+repage'];
            }
        }
        [$code, $texte] = self::executer(array_merge($base, $recadrage,
            ['-resize', '2480x3508>', '-background', 'white', '-alpha', 'remove', '-quality', '85', $cible]));
        if ($code !== 0 || !is_file($cible)) {
            throw new \RuntimeException('une page n’a pas pu être préparée : ' . mb_substr(trim($texte), -200));
        }
    }

    /**
     * @param list<string> $commande
     * @return array{0:int, 1:string}
     */
    private static function executer(array $commande): array
    {
        $proc = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
        if (!is_resource($proc)) {
            return [127, 'outil non lançable'];
        }
        $sortie = (string) stream_get_contents($tubes[1]);
        $erreur = (string) stream_get_contents($tubes[2]);
        fclose($tubes[1]);
        fclose($tubes[2]);

        return [proc_close($proc), $sortie . $erreur];
    }
}
