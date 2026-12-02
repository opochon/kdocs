# Secteur RECETTE MÉTIER — corrections de la recette K-GED 0.7.0-rc1 du 02-12-2026

Agent : DeepCode · Juge : à désigner · Lot : recette-rc1-metier

## Mission

Le secteur porte les corrections transverses constatées par un expert GED sur la recette
K-GED 0.7.0-rc1. Il ne crée aucune fonctionnalité nouvelle : il rend le produit conforme à ce que
la GED promet déjà (valeur probante, source de vérité unique, circuits réels, seuil ratifié).

## Chemins (seuls modifiables par ce secteur pour ce lot)

- `src/Securite/JournalAudit.php`, `src/Securite/GardeCentrale.php`, `src/Securite/ConnexionController.php`,
  `src/Securite/Groupes.php` (nouveau service de groupes nommés)
- `src/Socle/Nomenclature.php`, `src/Socle/DepotFichiers.php`, `src/Socle/Indexeur.php`,
  `src/Socle/EcranMetadonnees.php` (lecture de la nomenclature)
- `src/Ui/ATraiter.php`, `src/Ui/Journaux.php`, `src/Ui/Horodatage.php` (nouveau formateur d'affichage),
  `src/Ui/Application.php`, `src/Ui/Maquette.php` (alias de la nomenclature unique)
- `src/Classement/Seuil.php` (nouveau réglage unique), `src/Classement/ClasseurGed.php`
- `src/Workflows/Gabarits.php`, `src/Workflows/Module.php`, `src/Workflows/Ecran.php`,
  `src/Workflows/Moteur.php`, `src/Workflows/Journal.php`, `src/Workflows/Ecouteur.php`,
  `src/Workflows/Admin.php` (historique d'exécution rendu en heure locale)
- `src/Ingestion/Pilote.php` (auteur du dépôt transmis jusqu'au `.meta.json`, pour l'audit)
- `templates/ecrans/a-traiter.twig`, `templates/ecrans/metadonnees.twig`,
  `templates/ecrans/workflows.twig`, `templates/ecrans/journaux.twig`,
  `templates/ecrans/workflows-admin.twig`, `templates/ecrans/workflows-admin-edition.twig`,
  `templates/ecrans/application.twig`
- `public/assets/css/ged.css` (bloc diagramme des transitions du circuit)
- `tools/installer.php` (nomenclature par défaut d'une installation neuve)
- `tests/php/RecetteMetier/`, `tests/php/Workflows/SupportWorkflows.php`,
  `tests/php/Socle/NomenclatureTest.php`, `tests/php/Socle/EcranMetadonneesTest.php`
- `docs/secteurs/recette-metier.md`, `docs/rapports/lots/recette-rc1-metier.md`,
  `.env.example` (seuil documenté), `composer.lock` (audit de dépendances de la porte qualité)

## Oracle d'abord

Chaque défaut a son oracle dans `tests/php/RecetteMetier/` (ou dans le test du secteur concerné
lorsqu'il est plus proche du service) : le test échoue avant le code, puis passe. Aucun oracle ne
s'appuie sur une donnée réelle ; base `gedv2_test` et fonds éphémères uniquement.

## Demandes

- **Secteur Permissions** : `src/Permissions/Moteur.php::transitionner()` construit
  `Ged\Workflows\Moteur` SANS journal d'audit ; une transition faite par l'API de permissions
  (`PUT .../workflowstate`) reste donc hors du journal global. Le correctif est d'une ligne dans
  Permissions (construire `JournalAudit` depuis `Config->chemin('SECURITE_DOSSIER')` et le passer au
  moteur), mais ce chemin n'appartient pas à ce lot : à traiter dans le secteur Permissions.
- **Secteur Banc** : `tools/banc/mesurer-classement.php` garde un repli `0.8` pour l'affichage du
  seuil mesuré ; le produit, lui, lit `Ged\Classement\Seuil`. À aligner sur `Seuil::depuis()` lors
  d'un prochain lot Banc (aucun effet sur le classement réel).
- Aucune demande bloquante. Les constats hors périmètre (par exemple la parité Paperless) restent
  dans leurs secteurs respectifs.
