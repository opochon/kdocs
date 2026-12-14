<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Psr\Http\Message\UploadedFileInterface;

/**
 * Réception des fichiers déposés depuis l'écran « Dépôt fichier ».
 *
 * Les fichiers arrivent dans le dépôt SURVEILLÉ (le dossier fait foi) : le scan suivant les
 * empreinte et la veille les suit comme n'importe quel fichier du serveur de fichiers. Aucun
 * écrasement : un nom déjà présent reçoit un suffixe, jamais de suppression silencieuse.
 *
 * Les refus sont NOMMÉS (nom vide, chemin relatif, erreur d'envoi, taille dépassée, écriture
 * impossible) : l'écran peut dire quel fichier n'est pas entré et pourquoi.
 */
final class Reception
{
    /** Taille maximale d'un fichier déposé (50 Mo) : au-delà, le geste est refusé et nommé. */
    public const TAILLE_MAX = 52428800;

    /**
     * @param array<array-key, UploadedFileInterface> $fichiers
     * @return list<array{nom:string, taille:int, ok:bool, cause:?string}>
     */
    public function deposer(array $fichiers, string $racine): array
    {
        if (!is_dir($racine)) {
            throw new \RuntimeException('dépôt surveillé introuvable : ' . $racine);
        }

        $resultats = [];
        // Sérialiser le contrôle et le choix du nom entre deux envois web.
        $verrou = @fopen($racine . '/.reception.lock', 'c');
        if ($verrou === false) {
            throw new \RuntimeException('dépôt surveillé : verrou de réception inaccessible');
        }
        try {
            if (!flock($verrou, LOCK_EX)) {
                throw new \RuntimeException('dépôt surveillé : verrouillage de la réception impossible');
            }
            $parTaille = [];
            foreach (Arborescence::parcourir($racine) as $info) {
                if (!is_link($info['absolu'])) {
                    $parTaille[$info['taille']][] = $info['absolu'];
                }
            }
            foreach ($fichiers as $fichier) {
                $resultat = $this->deposerUn($fichier, $racine, $parTaille);
                if ($resultat['ok']) {
                    $parTaille[$resultat['taille']][] = $racine . '/' . $resultat['nom'];
                } else {
                    error_log('[dépôt surveillé] refus : ' . $resultat['cause']);
                }
                $resultats[] = $resultat;
            }
        } finally {
            fclose($verrou);
        }

        return $resultats;
    }

    /**
     * @param array<int, list<string>> $parTaille
     * @return array{nom:string, taille:int, ok:bool, cause:?string}
     */
    private function deposerUn(UploadedFileInterface $fichier, string $racine, array $parTaille): array
    {
        $nom = self::nomSur((string) $fichier->getClientFilename());
        $taille = (int) ($fichier->getSize() ?? 0);
        if ($nom === null) {
            return ['nom' => (string) $fichier->getClientFilename(), 'taille' => $taille, 'ok' => false,
                'cause' => 'nom de fichier vide ou masqué'];
        }
        if ($fichier->getError() !== UPLOAD_ERR_OK) {
            return ['nom' => $nom, 'taille' => $taille, 'ok' => false,
                'cause' => 'envoi interrompu (code ' . $fichier->getError() . ')'];
        }
        if ($taille > self::TAILLE_MAX) {
            return ['nom' => $nom, 'taille' => $taille, 'ok' => false,
                'cause' => 'taille supérieure à ' . self::tailleLisible(self::TAILLE_MAX)];
        }

        $destination = self::destination($racine, $nom);
        if ($destination === null) {
            return ['nom' => $nom, 'taille' => $taille, 'ok' => false, 'cause' => 'destination impossible'];
        }
        try {
            $flux = $fichier->getStream();
            $flux->rewind();
            $hash = hash_init('sha256');
            $taille = 0;
            while (true) {
                $bloc = $flux->read(65536);
                if ($bloc === '') {
                    if (!$flux->eof()) {
                        throw new \RuntimeException('lecture interrompue');
                    }
                    break;
                }
                $taille += strlen($bloc);
                if ($taille > self::TAILLE_MAX) {
                    throw new \RuntimeException('taille excessive');
                }
                hash_update($hash, $bloc);
            }
            $flux->rewind();
            $empreinte = hash_final($hash);
            foreach ($parTaille[$taille] ?? [] as $existant) {
                if (Arborescence::empreinte($existant) === $empreinte) {
                    return ['nom' => $nom, 'taille' => $taille, 'ok' => false,
                        'cause' => 'doublon : contenu déjà présent dans le dépôt'];
                }
            }
            $fichier->moveTo($destination);
        } catch (\Throwable $e) {
            return ['nom' => $nom, 'taille' => $taille, 'ok' => false, 'cause' => 'écriture impossible : ' . $e->getMessage()];
        }

        return ['nom' => basename($destination), 'taille' => $taille, 'ok' => true, 'cause' => null];
    }

    /** Nom sûr : basename portable, sans caractère de contrôle, sans nom masqué. */
    public static function nomSur(string $nom): ?string
    {
        $nom = str_replace('\\', '/', $nom);
        $nom = basename($nom);
        $nom = preg_replace('/[\x00-\x1F\x7F]/u', '', $nom) ?? '';
        $nom = trim($nom);
        if ($nom === '' || $nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
            return null;
        }

        return $nom;
    }

    /** Destination sans écrasement : « facture.pdf », puis « facture (2).pdf », etc. */
    private static function destination(string $racine, string $nom): ?string
    {
        $racine = rtrim(str_replace('\\', '/', $racine), '/');
        $info = pathinfo($nom);
        $base = (string) $info['filename'];
        $extension = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        for ($i = 1; $i <= 999; ++$i) {
            $candidat = $racine . '/' . ($i === 1 ? $base . $extension : $base . ' (' . $i . ')' . $extension);
            if (!file_exists($candidat) && !is_link($candidat)) {
                return $candidat;
            }
        }

        return null;
    }

    private static function tailleLisible(int $octets): string
    {
        return $octets >= 1048576 ? round($octets / 1048576) . ' Mo' : round($octets / 1024) . ' Ko';
    }
}
