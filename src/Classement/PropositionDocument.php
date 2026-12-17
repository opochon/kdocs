<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * SOURCE UNIQUE de la proposition de classement d'un document (lot v4-coherence).
 *
 * Le `.meta.json` (le dossier) fait foi ; les colonnes de l'index n'en sont qu'une copie
 * reconstructible, qui peut retarder. Cette méthode est la SEULE à composer la proposition
 * (type, émetteur, date, titre, dossier, score, raison) : À traiter, le widget « À classer », la
 * fiche document et l'API la lisent toutes, sans jamais recalculer un champ de leur côté.
 *
 * Une valeur absente le reste : la proposition ne complète jamais avec le nom du fichier pour un
 * type, ni avec l'année courante pour une date. Les manques sont nommés dans `manques`, ce qui
 * permet au garde-fou de validation de refuser le geste avec une cause claire.
 */
final class PropositionDocument
{
    /**
     * @param array<string, mixed> $ligne ligne d'index (colonnes `documents`) ou tableau portant `meta`
     * @return array{type:string, emetteur:string, date:string, titre:string, dossier:string,
     *               score:?float, confiance:?int, raison:string, source:string, preuve:string,
     *               suggestions:list<array<string, mixed>>, regles_appliquees:list<array<string, mixed>>,
     *               statut:string, manques:list<string>}
     */
    public static function depuisLigne(array $ligne): array
    {
        $meta = self::meta($ligne['meta'] ?? null);
        $chemin = str_replace('\\', '/', trim((string) ($ligne['chemin_relatif'] ?? '')));

        $type = self::texte($meta['type'] ?? null) ?? self::texte($ligne['type'] ?? null) ?? '';
        $emetteur = self::texte($meta['emetteur'] ?? null) ?? self::texte($ligne['emetteur'] ?? null) ?? '';
        $date = self::date($meta['date'] ?? null) ?? self::date($ligne['date_document'] ?? null) ?? '';
        $titre = self::titre($meta['titre'] ?? null)
            ?? self::titre($ligne['titre'] ?? null)
            ?? self::texte($ligne['nom'] ?? null)
            ?? 'Sans titre';

        $classement = is_array($meta['classement'] ?? null) ? $meta['classement'] : [];
        $source = self::texte($classement['source'] ?? null) ?? '';
        $score = isset($classement['confiance']) && is_numeric($classement['confiance'])
            ? round(max(0.0, min(1.0, (float) $classement['confiance'])), 4) : null;
        $confiance = $score === null ? null : (int) round($score * 100);
        $preuve = self::texte($classement['preuve'] ?? null) ?? '';
        $raison = self::texte($meta['raison'] ?? null)
            ?? ($source === '' ? 'aucune proposition automatique' : 'à contrôler');

        $manques = [];
        if ($date === '') {
            $manques[] = 'date';
        }
        if ($emetteur === '') {
            $manques[] = 'emetteur';
        }

        $dossier = self::dossier($meta, $type, $emetteur, $date, $chemin);
        $suggestions = self::suggestions($meta, $classement, $type, $dossier, $source, $preuve);

        return [
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'titre' => $titre,
            'dossier' => $dossier,
            'score' => $score,
            'confiance' => $confiance,
            'raison' => $raison,
            'source' => $source,
            'preuve' => $preuve,
            'suggestions' => $suggestions,
            'regles_appliquees' => self::reglesAppliquees($suggestions, $classement, $preuve),
            'statut' => self::texte($meta['statut'] ?? null) ?? self::texte($ligne['statut'] ?? null) ?? '',
            'manques' => $manques,
        ];
    }

    /**
     * Règles explicites qui ont réellement produit la proposition, dans l'ordre des suggestions.
     * Chaque entrée porte l'identifiant, le champ et le libellé de condition ; un ancien classement
     * qui ne range que des identifiants dans `classement.regles` garde sa preuve comme libellé.
     *
     * @param list<array<string, mixed>> $suggestions
     * @param array<string, mixed> $classement
     * @return list<array{id:string, champ:string, raison:string}>
     */
    private static function reglesAppliquees(array $suggestions, array $classement, string $preuve): array
    {
        $regles = [];
        $vues = [];
        foreach ($suggestions as $suggestion) {
            $raison = trim((string) ($suggestion['raison'] ?? ''));
            $ids = [];
            $regleId = trim((string) ($suggestion['regle_id'] ?? ''));
            if ($regleId !== '') {
                $ids[] = $regleId;
            }
            foreach ((array) ($suggestion['regles_ids'] ?? []) as $autre) {
                if (is_string($autre) && trim($autre) !== '') {
                    $ids[] = trim($autre);
                }
            }
            foreach (array_values(array_unique($ids)) as $id) {
                $cle = $id . '|' . (string) ($suggestion['champ'] ?? '');
                if (isset($vues[$cle])) {
                    continue;
                }
                $vues[$cle] = true;
                $regles[] = ['id' => $id, 'champ' => (string) ($suggestion['champ'] ?? ''), 'raison' => $raison];
            }
        }
        if ($regles === []) {
            foreach ((array) ($classement['regles'] ?? []) as $id) {
                $id = trim((string) $id);
                if ($id !== '') {
                    $regles[] = ['id' => $id, 'champ' => '', 'raison' => $preuve];
                }
            }
        }

        return $regles;
    }

    /**
     * Suggestion expliquée, avec repli pour les pièces antérieures au lot v5-suggestion-regles :
     * une pièce dont le `.meta.json` ne porte pas encore `classement.suggestions` reçoit une
     * raison dérivée de sa source et de sa preuve, jamais une raison inventée.
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $classement
     * @return list<array<string, mixed>>
     */
    private static function suggestions(array $meta, array $classement, string $type, string $dossier,
        string $source, string $preuve): array
    {
        $stockees = is_array($classement['suggestions'] ?? null) ? $classement['suggestions'] : [];
        $propres = [];
        foreach ($stockees as $suggestion) {
            if (is_array($suggestion) && isset($suggestion['champ'])) {
                $propres[] = $suggestion;
            }
        }
        $libelles = ['ia' => 'IA', 'habitude' => 'Habitude', 'regle' => 'Contenu', 'apprentissage' => 'Apprentissage',
            'correspondance' => 'Règle', 'regle+apprentissage' => 'Contenu + apprentissage', 'humain' => 'Humain'];
        $libelle = $libelles[$source] ?? ($source !== '' ? ucfirst($source) : 'Proposition');
        $raison = $preuve !== '' ? $preuve : $libelle;
        $champs = array_column($propres, 'champ');
        if (!in_array('type', $champs, true)) {
            $propres[] = ['champ' => 'type', 'libelle' => 'Catégorie', 'valeur' => $type,
                'source' => $source, 'raison' => $raison];
        }
        if (!in_array('dossier', $champs, true)) {
            $propres[] = ['champ' => 'dossier', 'libelle' => 'Dossier', 'valeur' => $dossier,
                'source' => $source !== '' ? $source : 'contenu',
                'raison' => 'dérivé : catégorie, émetteur et date'];
        }
        if (!in_array('etiquettes', $champs, true)) {
            $valeurs = self::etiquettes($meta['etiquettes'] ?? null);
            $propres[] = ['champ' => 'etiquettes', 'libelle' => 'Étiquettes', 'valeur' => implode(', ', $valeurs),
                'valeurs' => $valeurs, 'source' => $source, 'raison' => $raison,
                'raisons' => array_fill_keys($valeurs, $raison)];
        }

        return $propres;
    }

    /** @return list<string> */
    private static function etiquettes(mixed $valeur): array
    {
        $liste = is_array($valeur) ? $valeur : (is_string($valeur) ? explode(',', $valeur) : []);
        $propres = [];
        foreach ($liste as $etiquette) {
            $etiquette = trim((string) $etiquette);
            if ($etiquette !== '' && !in_array($etiquette, $propres, true)) {
                $propres[] = $etiquette;
            }
        }

        return $propres;
    }

    /**
     * Dossier de rangement prévu, avec la règle du dépôt (année réelle ou `Sans_date`, type connu ou
     * `A classer`, émetteur crédible ou `Emetteur_a_identifier`). Un `dossier` explicite posé par un
     * dépôt direct l'emporte tel quel.
     *
     * @param array<string, mixed> $meta
     */
    private static function dossier(array $meta, string $type, string $emetteur, string $date, string $chemin): string
    {
        $dossier = self::texte($meta['dossier'] ?? null);
        if ($dossier !== null && !str_contains($dossier, '..')) {
            return trim(str_replace('\\', '/', $dossier), '/');
        }
        $prevu = Reclassement::cheminPrevu(
            ['type' => $type, 'emetteur' => $emetteur !== '' ? Regles::nomEmetteurCanonique($emetteur) : '',
                'date' => $date],
            $chemin !== '' ? $chemin : 'document.pdf',
        );

        return dirname($prevu) === '.' ? '' : dirname($prevu);
    }

    /**
     * @param mixed $valeur contenu du `.meta.json` (tableau ou JSON)
     * @return array<string, mixed>
     */
    private static function meta(mixed $valeur): array
    {
        if (is_string($valeur)) {
            $decode = json_decode($valeur, true);
            $valeur = is_array($decode) ? $decode : [];
        }

        return is_array($valeur) ? $valeur : [];
    }

    private static function texte(mixed $valeur): ?string
    {
        if (!is_string($valeur)) {
            return null;
        }
        $valeur = trim($valeur);

        return $valeur !== '' ? $valeur : null;
    }

    private static function date(mixed $valeur): ?string
    {
        if (!is_string($valeur) || preg_match('#^(\d{4})-(\d{2})-(\d{2})#', trim($valeur), $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $m[1] . '-' . $m[2] . '-' . $m[3] : null;
    }

    /** Titre lisible : un libellé purement numérique ou technique laisse la place à son repli. */
    private static function titre(mixed $valeur): ?string
    {
        $titre = self::texte($valeur);
        if ($titre === null || preg_match('/^[\d\s._-]+$/u', $titre) === 1) {
            return null;
        }

        return $titre;
    }
}
