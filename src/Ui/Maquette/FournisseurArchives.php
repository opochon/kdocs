<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Archivage\EcranArchives;
use Ged\Archivage\Module as ModuleArchivage;
use Ged\Config;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Throwable;

/**
 * Fournisseur de l'écran ARCHIVES : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Archives.js`).
 *
 * La liste vient des justificatifs PDF/A réellement scellés
 * (`Ged\Archivage\EcranArchives`) et passe le MÊME filtre de droits que la
 * route (`ModuleArchivage::filtrerParDroits`) : la bascule ne contourne aucune
 * ACL. L'onglet, le numéro recherché et le détail sélectionné vivent dans
 * `_meta` pour le JS, jamais dans une valeur inventée.
 */
final class FournisseurArchives implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $query = $requete->getQueryParams();

        // Gardes du lot v5-brancher-admin2 : sans identité, RIEN ne se lit (`filtrerParDroits`
        // rend la liste entière quand le compte n'est pas vérifiable : on ne l'appelle donc
        // jamais) ; un lecteur non administrateur dont le compte n'est pas vérifiable est
        // refusé au lieu d'être servi avec la liste complète. La route déjà authentifiée peut
        // rendre l'écran sans session (`GardeCentrale::renduUnitaire` en test) : l'écran reste
        // rendable, vide, et la cause est nommée dans `_meta`.
        $session = $requete->getAttribute('ged.session');
        $lecteur = is_array($session) && trim((string) ($session['utilisateur'] ?? '')) !== '';
        if ($lecteur
            && !in_array('*', (array) ($session['permissions'] ?? []), true)
            && !is_int($session['compte'] ?? null)) {
            throw new RuntimeException('Archives : compte absent pour vérifier les droits');
        }

        $erreur = $lecteur ? null : 'Archives : session utilisateur absente';
        $donnees = ['documents' => [], 'a_echeance' => [], 'types' => [], 'onglet' => 'documents', 'paquets' => [], 'recherche' => ''];
        if ($lecteur) {
            try {
                $donnees = (new EcranArchives($config))->donnees($query);
                $donnees = ModuleArchivage::filtrerParDroits($donnees, $requete, $config);
            } catch (Throwable $e) {
                $erreur = 'Archives : ' . $e->getMessage();
            }
        }

        $onglet = (string) ($donnees['onglet'] ?? 'documents');
        $documents = match ($onglet) {
            'echeances' => (array) ($donnees['a_echeance'] ?? []),
            'paquets' => (array) ($donnees['paquets'] ?? []),
            default => (array) ($donnees['documents'] ?? []),
        };

        $arch = [];
        $premier = null;
        foreach ($documents as $index => $document) {
            if (!is_array($document)) {
                continue;
            }
            $premier ??= $document;
            $arch[] = [
                'n' => (string) ($document['numero_archive'] ?? ''),
                't' => (string) ($document['titre'] ?? ''),
                'ty' => (string) ($document['type'] ?? ''),
                'le' => self::date((string) ($document['scelle_le'] ?? '')),
                'jusq' => self::date((string) ($document['echeance'] ?? '')),
                'f' => (string) ($document['format'] ?? ''),
                'cc' => !empty($document['depassee']) ? '#b10e1c' : '#242424',
                'style' => self::styleLigne($index === 0),
            ];
        }

        $selection = null;
        if (is_array($premier)) {
            $selection = [
                'document_id' => (int) ($premier['document_id'] ?? 0),
                'titre' => (string) ($premier['titre'] ?? ''),
                'numero' => (string) ($premier['numero_archive'] ?? ''),
                'type' => (string) ($premier['type'] ?? ''),
                'format' => (string) ($premier['format'] ?? ''),
                'empreinte' => self::empreinte((string) ($premier['empreinte'] ?? '')),
                'regle' => (string) ($premier['regle'] ?? ''),
                'echeance' => self::date((string) ($premier['echeance'] ?? '')),
                'gel' => !empty($premier['gel_juridique']) ? 'oui' : 'non',
                'chemin_relatif' => (string) ($premier['chemin_relatif'] ?? ''),
            ];
        }

        // Lot v5-destruction : l'onglet « À détruire » n'est proposé qu'à l'administration ; la route
        // revérifie ce droit. Aucun compteur n'est calculé ici (le fonds n'est pas rescanné).
        $destruction = self::administrateur($requete);
        $destructionDonnees = $onglet === 'destruction' ? [
            'a_detruire' => array_values((array) ($donnees['a_detruire'] ?? [])),
            'pvs' => array_values((array) ($donnees['pvs'] ?? [])),
            'durees' => array_values((array) ($donnees['durees'] ?? [])),
            'erreur' => $donnees['erreur'] ?? $erreur,
            'csrf' => \Ged\Ui\Ecrans::jetonCsrf($requete),
        ] : null;

        // Résultat de la vérification d'intégrité demandée : la tâche vit dans le fonds
        // (`.archivage/taches/<id>.json`) et son bilan est rendu tel quel.
        $verification = null;
        $idVerification = (string) ($query['verification'] ?? '');
        if (preg_match('/^[a-f0-9]{24}$/', $idVerification) === 1) {
            $fichierTache = $config->chemin('STORAGE_ROOT', 'storage/documents') . '/.archivage/taches/' . $idVerification . '.json';
            $contenuTache = is_file($fichierTache) ? file_get_contents($fichierTache) : false;
            $tache = is_string($contenuTache) ? json_decode($contenuTache, true) : null;
            if (is_array($tache)) {
                $verification = [
                    'id' => $idVerification,
                    'etat' => (string) ($tache['etat'] ?? ''),
                    'ok' => ($tache['ok'] ?? false) === true,
                    'scellements' => (int) ($tache['scellements'] ?? 0),
                    'ecarts' => array_values(array_map('strval', (array) ($tache['ecarts'] ?? []))),
                ];
            }
        }
        return [
            'arch' => $arch,
            '_meta' => [
                'erreur' => $erreur,
                'onglet' => $onglet,
                'recherche' => (string) ($donnees['recherche'] ?? ''),
                'types' => (array) ($donnees['types'] ?? []),
                'documents' => count((array) ($donnees['documents'] ?? [])),
                'echeances' => count((array) ($donnees['a_echeance'] ?? [])),
                'paquets' => count((array) ($donnees['paquets'] ?? [])),
                'filtres' => (array) ($donnees['filtres'] ?? []),
                'selection' => $selection,
                'csrf' => \Ged\Ui\Ecrans::jetonCsrf($requete),
                'verification' => $verification,
                'verifier_url' => '/archives/verifier',
                'recherche_url' => '/archives',
                'regles_url' => '/perimetre?onglet=conservation',
                'destruction' => $destruction,
                'destruction_donnees' => $destructionDonnees,
            ],
        ];
    }

    private static function administrateur(Requete $requete): bool
    {
        $session = $requete->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true);
    }

    private static function styleLigne(bool $selection): string
    {
        return $selection ? 'kg-row--sel' : '';
    }

    private static function date(string $valeur): string
    {
        $valeur = trim($valeur);
        if ($valeur === '') {
            return '—';
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', substr($valeur, 0, 10));
        if ($date instanceof \DateTimeImmutable) {
            return $date->format('d.m.Y');
        }
        try {
            return (new \DateTimeImmutable($valeur))->format('d.m.Y');
        } catch (Throwable) {
            return $valeur;
        }
    }

    private static function empreinte(string $empreinte): string
    {
        $empreinte = trim($empreinte);

        return $empreinte === '' ? '—' : 'SHA-256 ' . substr($empreinte, 0, 4) . '…' . substr($empreinte, -4);
    }
}
