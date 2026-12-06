<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Registre des sauvegardes : un JSON À CÔTÉ DES ARCHIVES (`<destination>/.sauvegarde/registre.json`).
 * Il porte la dernière réussite, la dernière tentative et le dernier échec NOMMÉ. Aucune écriture
 * n'écrase une entrée existante autrement qu'en ajoutant la nouvelle en tête.
 */
final class RegistreSauvegardes
{
    public const DOSSIER = '.sauvegarde';
    public const FICHIER = 'registre.json';

    public function __construct(private readonly string $destination)
    {
    }

    /** @return array{archives:list<array<string,mixed>>, derniere_reussite:?string, derniere_tentative:?string, dernier_echec:?array<string,string>} */
    public function lire(): array
    {
        $defaut = ['archives' => [], 'derniere_reussite' => null, 'derniere_tentative' => null, 'dernier_echec' => null];
        $fichier = $this->fichier();
        if (!is_file($fichier)) {
            return $defaut;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode)) {
            error_log('[GEDv2 sauvegarde] registre illisible : ' . $fichier);

            return $defaut;
        }
        $archives = is_array($decode['archives'] ?? null) ? array_values(array_filter($decode['archives'], 'is_array')) : [];
        usort($archives, static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        return [
            'archives' => $archives,
            'derniere_reussite' => isset($decode['derniere_reussite']) ? (string) $decode['derniere_reussite'] : null,
            'derniere_tentative' => isset($decode['derniere_tentative']) ? (string) $decode['derniere_tentative'] : null,
            'dernier_echec' => is_array($decode['dernier_echec'] ?? null) ? $decode['dernier_echec'] : null,
        ];
    }

    /** @param array<string, mixed> $entree */
    public function enregistrerReussite(array $entree): void
    {
        $etat = $this->lire();
        $date = (string) ($entree['date'] ?? self::maintenant());
        $entree['date'] = $date;
        $entree['etat'] = 'reussie';
        array_unshift($etat['archives'], $entree);
        $etat['derniere_reussite'] = $date;
        $etat['derniere_tentative'] = $date;
        $this->ecrire($etat);
    }

    /** @param array<string, mixed> $contexte */
    public function enregistrerEchec(string $message, array $contexte = []): void
    {
        $etat = $this->lire();
        $date = self::maintenant();
        array_unshift($etat['archives'], array_merge($contexte, [
            'fichier' => '',
            'date' => $date,
            'taille' => 0,
            'documents' => 0,
            'etat' => 'echec',
            'message' => $message,
        ]));
        $etat['derniere_tentative'] = $date;
        $etat['dernier_echec'] = ['date' => $date, 'message' => $message];
        $this->ecrire($etat);
    }

    /** @return array<string, mixed>|null */
    public function derniereReussite(): ?array
    {
        foreach ($this->lire()['archives'] as $archive) {
            if (($archive['etat'] ?? '') === 'reussie') {
                return $archive;
            }
        }

        return null;
    }

    /** @param list<array<string,mixed>> $archives */
    public function remplacerArchives(array $archives): void
    {
        $etat = $this->lire();
        $etat['archives'] = $archives;
        $this->ecrire($etat);
    }

    public function fichier(): string
    {
        return rtrim(str_replace('\\', '/', $this->destination), '/') . '/' . self::DOSSIER . '/' . self::FICHIER;
    }

    public static function maintenant(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('c');
    }

    /** @param array<string, mixed> $etat */
    private function ecrire(array $etat): void
    {
        $dossier = dirname($this->fichier());
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurSauvegarde('registre des sauvegardes : dossier impossible — ' . $dossier);
        }
        $json = json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new ErreurSauvegarde('registre des sauvegardes : encodage impossible');
        }
        $temoin = $this->fichier() . '.tmp';
        if (file_put_contents($temoin, $json . "\n") === false) {
            throw new ErreurSauvegarde('registre des sauvegardes : écriture impossible — ' . $temoin);
        }
        if (!@rename($temoin, $this->fichier())) {
            @unlink($this->fichier());
            if (!@rename($temoin, $this->fichier())) {
                @unlink($temoin);
                throw new ErreurSauvegarde('registre des sauvegardes : remplacement impossible — ' . $this->fichier());
            }
        }
    }
}
