<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\ClassesMetadata\Carte;
use Ged\Classement\Correspondances;
use Ged\Classement\ReglesClassement;
use Ged\Config;

/**
 * Écran Métadonnées de l'administrateur (V2-04) : la nomenclature des types (ajouter, renommer,
 * activer, désactiver — jamais supprimer) et les champs personnalisés typés rattachés à chaque type.
 *
 * Famille M-Files nº 1 (lot ged-mfiles-classes-1) : l'écran gère aussi les LISTES DE VALEURS NOMMÉES
 * (vocabulaires contrôlés qu'une propriété référence) et montre la CARTE DYNAMIQUE de la classe
 * choisie — les propriétés attendues, leur obligation et leur source de valeurs.
 */
final class EcranMetadonnees
{
    private readonly Config $config;
    private readonly Nomenclature $nomenclature;
    private readonly Champs $champs;
    private readonly Listes $listes;
    private readonly Carte $carte;
    private readonly Correspondances $correspondances;

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->nomenclature = new Nomenclature($config);
        $this->champs = new Champs($config);
        $this->listes = new Listes($config);
        $this->carte = new Carte($config);
        $this->correspondances = new Correspondances($config);
    }

    /**
     * Tout ce que `ecrans/metadonnees.twig` attend : les types (y compris désactivés), celui dont on
     * voit les champs (?type=), et les natures proposées à la création d'un champ.
     *
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    public function donnees(array $parametres, string $csrf): array
    {
        // Lecture PURE : un GET n'écrit jamais dans le fonds — le contrat HTTP et la sonde parcourent
        // les routes sur des fonds de test en lecture seule. Un fonds sans nomenclature se reconnaît
        // (graine à poser), les six types livrés se posent par l'action d'administration « graine ».
        $types = $this->nomenclature->lister(false);
        $choisi = null;
        $demande = (int) ($parametres['type'] ?? 0);
        foreach ($types as $t) {
            if ($t['id'] === $demande) {
                $choisi = $t;
            }
        }
        $choisi ??= $types[0] ?? null;
        // Étiquettes ACTIVES ET EN VEILLE (un retrait reste lisible et réactivable) avec leur parente.
        $etiquettes = (new Etiquettes($this->config))->lister(false);
        $documents = $this->documentsParType();
        $couleurs = ['#0f6cbd', '#038387', '#8764b8', '#ca5010', '#498205', '#c4314b'];
        $typesAffiches = [];
        foreach ($types as $position => $type) {
            $nom = (string) $type['nom'];
            $typesAffiches[] = $type + [
                'slug' => Fichiers::slug($nom),
                'documents' => $documents[$nom] ?? 0,
                'couleur' => $couleurs[$position % count($couleurs)],
                'rangement' => 'Année › ' . $nom . ' › Émetteur',
                'indices' => \Ged\Classement\Regles::indicesPourType($nom),
                'workflow' => '—',
            ];
        }
        $choisiComplet = null;
        if ($choisi !== null) {
            foreach ($typesAffiches as $type) {
                if ((int) $type['id'] === (int) $choisi['id']) {
                    $choisiComplet = $type;
                }
            }
        }
        $ongletDemande = (string) ($parametres['onglet'] ?? 'types');
        // Deux onglets voisins portent les mêmes règles du fonds : « correspondances » (lot
        // v5-traiter-import : motif → valeur, ajout et retrait) et « regles-classement » (lot
        // v5-suggestion-regles : condition, résultat, auteur, pièces touchées, essai à blanc).
        $onglets = ['types', 'listes', 'etiquettes', 'emetteurs', 'regles', 'correspondances', 'regles-classement'];
        $onglet = in_array($ongletDemande, $onglets, true) ? $ongletDemande : 'types';
        // Émetteurs : le registre porte les noms canoniques et leurs alias ; les doublons probables
        // sont proposés à l'administrateur (casse, accents, ponctuation, forme juridique, inclusion).
        $emetteurs = new Emetteurs($this->config);
        $comptesEmetteurs = $this->documentsParEmetteur();
        $emetteursRegistre = [];
        foreach ($emetteurs->lister(false) as $emetteur) {
            $emetteur['documents'] = $comptesEmetteurs[$emetteur['nom']] ?? 0;
            $emetteursRegistre[] = $emetteur;
        }
        $doublonsEmetteurs = $emetteurs->doublons($comptesEmetteurs);
        // Règles de CLASSEMENT explicites (lot v5-suggestion-regles) : liste, compteurs de pièces
        // touchées et essai à blanc. Une base indisponible laisse une liste vide nommée à l'écran.
        // Une seule lecture sert le tableau des correspondances, le compteur et la liste détaillée.
        $reglesCorrespondances = [];
        $reglesClassement = [];
        $nombreRegles = 0;
        try {
            $reglesCorrespondances = $this->correspondances->regles();
            $nombreRegles = count($reglesCorrespondances);
            if ($onglet === 'regles-classement') {
                $reglesClassement = (new ReglesClassement($this->config, \Ged\Base::pdo($this->config)))->lister();
            }
        } catch (\Throwable $e) {
            error_log('Métadonnées : règles de classement illisibles — ' . $e->getMessage());
        }

        return [
            'ecran' => 'metadonnees',
            'onglet' => $onglet,
            'bilan' => \Ged\Ui\Maquette::bilan(),   // badge « à traiter » du rail : encore la maquette (branchement : secteur Ingestion)
            'types' => $typesAffiches,
            'compteurs' => [
                'types' => count($typesAffiches),
                'listes' => count($this->listes->lister(false)),
                'etiquettes' => count($etiquettes),
                'regles' => count($this->reglesRangement()),
                'correspondances' => $nombreRegles,
                'regles_classement' => $nombreRegles,
                'emetteurs' => count($emetteursRegistre),
                'doublons_emetteurs' => count($doublonsEmetteurs),
            ],
            'graineAPoser' => $types === [],
            'typeChoisi' => $choisiComplet,
            'champsDuType' => $choisi === null ? [] : $this->champs->pourType($choisi['nom']),
            'natures' => Champs::NATURES,
            // Famille M-Files nº 1 : les listes nommées (avec leurs valeurs retirées, traçables) et la
            // carte dynamique de la classe choisie (propriétés attendues, obligation, source de valeurs).
            'listes' => $this->listes->complet(),
            'listesPourChamp' => $this->listes->lister(false),
            'carteApercu' => $choisi === null ? null : $this->carte->pourClasse($choisi['nom']),
            'etiquettes' => $etiquettes,
            'parentsEtiquettePossibles' => $etiquettes,
            'emetteurs' => $emetteursRegistre,
            'doublonsEmetteurs' => $doublonsEmetteurs,
            'fusionEmetteur' => (string) ($parametres['fusion'] ?? ''),
            'couleurEtiquetteDefaut' => Etiquettes::COULEUR_DEFAUT,
            'correspondances' => $reglesCorrespondances,
            'champsCorrespondance' => Correspondances::CHAMPS,
            'algorithmesCorrespondance' => \Ged\Classement\Correspondance::ALGORITHMES_TEXTUELS,
            'reglesRangement' => $this->reglesRangement(),
            'reglesClassement' => $reglesClassement,
            'testRegle' => (string) ($parametres['teste'] ?? ''),
            'testPieces' => max(0, (int) ($parametres['touchees'] ?? 0)),
            'regleModifiee' => (string) ($parametres['modifiee'] ?? ''),
            'csrf' => $csrf,
        ];
    }

    /**
     * Nombre de documents VIVANTS par type (l'index seul ; une base muette rend zéro, jamais un 500).
     *
     * @return array<string, int>
     */
    private function documentsParType(): array
    {
        try {
            $pdo = \Ged\Base::pdo($this->config);
            $lignes = $pdo->query("SELECT type, COUNT(*) AS n FROM documents WHERE supprime_le IS NULL AND type <> '' GROUP BY type")->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $compte = [];
        foreach ($lignes as $ligne) {
            $compte[(string) $ligne['type']] = (int) $ligne['n'];
        }

        return $compte;
    }

    /**
     * Nombre de pièces VIVANTES par libellé d'émetteur (l'index seul ; base muette = zéro).
     *
     * @return array<string, int>
     */
    private function documentsParEmetteur(): array
    {
        try {
            $pdo = \Ged\Base::pdo($this->config);
            $lignes = $pdo->query("SELECT emetteur, COUNT(*) AS n FROM documents
                WHERE supprime_le IS NULL AND absent_depuis IS NULL
                  AND emetteur IS NOT NULL AND emetteur <> '' GROUP BY emetteur")->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $compte = [];
        foreach ($lignes as $ligne) {
            $compte[(string) $ligne['emetteur']] = (int) $ligne['n'];
        }

        return $compte;
    }

    /**
     * Règles de rangement apprises depuis À traiter (choix humains) : émetteur, champ, valeur et nombre
     * de choix concordants. Lecture seule ; un échec de base rend une liste vide nommée par l'écran.
     *
     * @return list<array{emetteur:string, champ:string, valeur:string, choix:int, maj_le:string}>
     */
    private function reglesRangement(): array
    {
        try {
            $pdo = \Ged\Base::pdo($this->config);
            $lignes = $pdo->query('SELECT emetteur_cle, champ, valeur, COUNT(*) AS choix, MAX(maj_le) AS maj_le'
                . ' FROM classement_choix GROUP BY emetteur_cle, champ, valeur ORDER BY choix DESC, maj_le DESC LIMIT 200')->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        $regles = [];
        foreach ($lignes as $ligne) {
            $regles[] = [
                'emetteur' => (string) ($ligne['emetteur_cle'] ?? ''),
                'champ' => (string) ($ligne['champ'] ?? ''),
                'valeur' => (string) ($ligne['valeur'] ?? ''),
                'choix' => (int) ($ligne['choix'] ?? 0),
                'maj_le' => (string) ($ligne['maj_le'] ?? ''),
            ];
        }

        return $regles;
    }
}
