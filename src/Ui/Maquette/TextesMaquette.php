<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

/**
 * Textes de DONNÉES figés dans les gabarits transposés.
 *
 * Les pages de `templates/maquette/pages/` sont générées depuis les maquettes. Elles
 * contiennent des libellés d'interface (à garder) et des valeurs d'exemple (comptes,
 * dates, montants, états système) qui ne doivent JAMAIS s'afficher comme des données
 * réelles sur un écran branché.
 *
 * Cette classe extrait uniquement les fragments qui ressemblent à une DONNÉE :
 * nombre, date, adresse électronique, chemin, extension de fichier, nom propre avec
 * initiale, séparateur de données (`·`, `›`, `✕`) ou terme de plateforme. Les libellés
 * d'interface et les phrases d'explication restent hors de la liste. L'oracle
 * transversal et le garde-fou de rendu appellent la MÊME méthode : aucune liste n'est
 * recopiée à la main dans les tests.
 */
final class TextesMaquette
{
    /**
     * Textes qui contiennent un séparateur ou un mot de plateforme mais restent des
     * libellés d'interface, pas des valeurs de la maquette.
     *
     * @var list<string>
     */
    public const LIBELLES = [
        '100 %',
        'N° · titre',
        'Montant CHF',
        'Documents ›',
        'Ce bilan reste disponible dans Accueil ›',
        '↑ ↓ naviguer · Entrée valider · S passer',
        'Exporter (CSV)',
        'N° d’archive',
    ];

    /**
     * Écrans dont les onglets `k-tab` sont rendus par `Ecran::appliquerDonneesReelles`
     * avec un libellé et un compteur RÉELS (ou sans compteur quand il n'existe pas).
     * L'extraction ignore leurs anciens libellés, mais l'oracle vérifie séparément la
     * valeur réellement rendue.
     *
     * @var list<string>
     */
    public const ONGLETS_REELS = ['Instantanes', 'Archives', 'Partages', 'Workflows', 'Metadonnees'];

    public static function ongletsReels(string $ecran): bool
    {
        return in_array($ecran, self::ONGLETS_REELS, true);
    }

    /**
     * Extraits de données figées d'un gabarit de page, sans Twig ni style.
     *
     * @return list<string>
     */
    public static function duGabarit(string $racine, string $ecran, bool $ignorerOnglets = false): array
    {
        $fichier = $racine . '/templates/maquette/pages/' . $ecran . '.twig';
        $source = @file_get_contents($fichier);
        if (!is_string($source) || $source === '') {
            return [];
        }
        $source = (string) preg_replace('/<(style|script)\b[^>]*>.*?<\/\1>/is', ' ', $source);
        if ($ignorerOnglets) {
            $source = (string) preg_replace('/<button class="k-tab"[^>]*>.*?<\/button>/is', ' ', $source);
        }

        $trouves = [];
        if (preg_match_all('/>([^<>]+)</u', $source, $morceaux) > 0) {
            foreach ($morceaux[1] as $morceau) {
                $texte = (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}/su', ' ', $morceau);
                $texte = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($texte, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($texte === '' || in_array($texte, self::LIBELLES, true)) {
                    continue;
                }
                if (!self::estDonnee($texte)) {
                    continue;
                }
                $trouves[$texte] = true;
            }
        }

        // Une clé de tableau purement numérique (« 2026 ») est convertie en entier par
        // PHP : on la remet en chaîne pour que le filtre et le test comparent du texte.
        $liste = array_map('strval', array_keys($trouves));
        usort($liste, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $liste;
    }

    /**
     * Vrai si le fragment ressemble à une donnée de la maquette et non à un libellé.
     */
    public static function estDonnee(string $texte): bool
    {
        $texte = trim($texte);
        $longueur = mb_strlen($texte);
        if ($longueur < 4) {
            return false;
        }
        // Une phrase longue est une explication d'interface, pas une valeur de ligne.
        if ($longueur > 90 && preg_match('/\d{1,2}\.\d{1,2}\.\d{2,4}/', $texte) !== 1) {
            return false;
        }
        if (preg_match('/\d/', $texte) === 1) {
            return true;
        }
        if (preg_match('/[A-Za-zÀ-ÿ0-9._%+\-]+@[A-Za-zÀ-ÿ0-9.\-]+\.[A-Za-z]{2,}/u', $texte) === 1) {
            return true;
        }
        if (preg_match('/\.(pdf|docx?|xlsx?|pptx?|png|jpe?g|csv|eml|zip|txt)\b/iu', $texte) === 1) {
            return true;
        }
        if (str_contains($texte, '\\')) {
            return true;
        }
        if (preg_match('/\b(Windows|Linux|NTFS|VSS|Btrfs|ZFS|LVM|KARBONIC|auditd|SHA-256|PDF\/A)\b/u', $texte) === 1
            && $longueur < 80) {
            return true;
        }
        // États système : ils sont LUS (2FA, dernière connexion, veille) ou affichés
        // « non configuré ». Une phrase de la maquette ne doit pas les inventer.
        if (preg_match('/Double authentification|dernière connexion|Veille (active|suspendue)|Bonjour\s+[A-ZÀ-Ý]/u', $texte) === 1
            && $longueur < 80) {
            return true;
        }
        // « Marie B. », « Luc R. » : nom suivi d'une initiale.
        if (preg_match('/[A-ZÀ-Ý][a-zà-ÿ]+\s+[A-ZÀ-Ý]\./u', $texte) === 1) {
            return true;
        }
        if (str_contains($texte, '✕') && $longueur < 80) {
            return true;
        }
        // Un chemin court de dossier (« Atelier › Plans ») est une donnée ; un lien de
        // navigation plus long (« Ce bilan … Accueil › ») reste un libellé.
        if (str_contains($texte, '›') && $longueur < 30) {
            return true;
        }
        // « Ce navigateur · Windows » ou « Reçu · » : le séparateur seul ne suffit pas,
        // il faut un mot capitalisé ou un terme de plateforme déjà traité plus haut.
        if (str_contains($texte, '·') && $longueur < 30 && preg_match('/[A-ZÀ-Ý]/u', $texte) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Valeur affichée à la place d'une donnée de maquette non branchée.
     */
    public static function remplacement(string $texte): string
    {
        if (preg_match('/Windows|Linux|NTFS|VSS|Btrfs|ZFS|LVM|authentification|connexion|session|navigateur|Téléphone|Surveillance|Audit/iu', $texte) === 1) {
            return 'non configuré';
        }

        return '—';
    }
}
