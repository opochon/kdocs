<?php

declare(strict_types=1);

namespace Ged\Ui;

use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Cadre unique de l'interface : un seul endroit écrit le doctype, le <head>, le thème,
 * le nonce CSP, les attributs du <body>, les notifications, le dépôt global, le dialogue
 * de partage et les pages d'erreur.
 *
 * Les écrans historiques (`templates/layout.twig`) et les écrans transposés
 * (`Ged\Ui\Maquette\Ecran`) passent par les MÊMES partiels `templates/cadre/*.twig`.
 * Le drapeau `historique` ne sert qu'à la transition : il charge encore Bootstrap et les
 * feuilles des 36 écrans classiques, le temps de les retirer. Les écrans transposés ne
 * chargent que `kg.css`.
 */
final class Cadre
{
    private Vue $vue;

    /** @var array<string, mixed> */
    private array $options = [];

    public function __construct(private readonly string $racine)
    {
        $this->vue = new Vue($racine . '/templates');
    }

    /**
     * Ouvre le document : <head> complet puis <body>.
     *
     * @param array{
     *   ecran?:string, csrf?:string, historique?:bool, body_class?:string,
     *   maquette?:bool, tete_extra?:string, donnees_body?:array<string,string>
     * } $options
     */
    public function tete(string $titre, array $options = []): string
    {
        $this->preparer($options);

        return $this->vue->html('cadre/tete.twig', [
            'titre' => $titre,
            'ecran' => $this->options['ecran'] ?? '',
            'csrf' => $this->options['csrf'] ?? '',
            'historique' => ($this->options['historique'] ?? false) === true,
            'maquette' => ($this->options['maquette'] ?? false) === true,
            'body_class' => $this->options['body_class'] ?? '',
            'tete_extra' => $this->options['tete_extra'] ?? '',
            'donnees_body' => $this->donneesBody(),
        ]);
    }

    /**
     * Ferme le document : couche commune (dépôt, notifications, partage), scripts puis
     * </body></html>. `$scripts` est le HTML propre à un écran, déjà empreinté.
     *
     * @param array{historique?:bool, scripts?:string, couche?:string} $options
     */
    public function pied(array $options = []): string
    {
        $historique = ($this->options['historique'] ?? false) === true;

        return $this->vue->html('cadre/pied.twig', [
            'historique' => $historique,
            'scripts' => (string) ($options['scripts'] ?? ''),
            'couche' => (string) ($options['couche'] ?? ''),
        ]);
    }

    /** Contexte de session : rail, permissions, nonce CSP. Une requête absente reste rendable. */
    public function definirRequete(?Requete $requete): void
    {
        $session = $requete?->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) && $session['compte'] > 0 ? (int) $session['compte'] : null;
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $administrateur = in_array('*', $permissions, true);
        $this->vue->definirContexteRail($compte, $administrateur, $permissions);
        $nonce = $requete?->getAttribute('ged.csp_nonce');
        if (is_string($nonce) && $nonce !== '') {
            $this->vue->definirNonceCsp($nonce);
        }
    }

    /** @param array<string, mixed> $options */
    private function preparer(array $options): void
    {
        $this->options = $options;
    }

    /** @return array<string, string> */
    private function donneesBody(): array
    {
        $brut = $this->options['donnees_body'] ?? [];
        if (!is_array($brut)) {
            return [];
        }

        return array_map(static fn (mixed $v): string => (string) $v, $brut);
    }
}
