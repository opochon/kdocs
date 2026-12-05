# Lot v5-smtp-partage — envoi de courriels fiable pour le partage

Date : 05.12.2026 · Agent : DeepCode · Trigramme : OPO · Branche : `v5-smtp-partage`

## Constat de départ

1. `Ged\Jonctions\TransportSmtp` laissait `PHPMailer::$Timeout` à sa valeur par défaut (300 s) :
   un serveur SMTP muet immobilisait la requête du partage pendant cinq minutes.
2. Un partage externe construit son lien à partir de `APP_URL` (`http://127.0.0.1:8870` en local,
   `k-ged.local` sur l'instance de test). Ce lien est inutilisable chez un destinataire externe et
   peut être filtré comme suspect.

## Ce qui change

### 1. Délai SMTP borné et configurable

- `GED_SMTP_DELAI` (défaut **30 s**) est lu par `Mailer::depuisConfig()` et posé sur
  `TransportSmtp::$delai` puis `PHPMailer::$Timeout`. Plancher de sûreté à 1 s.
- Échec nommé : `courriel non remis par le serveur SMTP <hôte>:<port> (délai N s) : <cause>`,
  journalisé par `error_log('[GEDv2 smtp] …')`.
- `TransportSmtp::assainir()` masque le mot de passe (`***`), réduit les blancs et borne à 500
  caractères : aucun secret ni retour à la ligne dans le journal. Testé sans aucun réseau.

### 2. File d'envoi : l'écran ne bloque plus

- Le dialogue/route `POST /partages-courriels` passe `envoiDiffere: true` : le partage est créé,
  le courriel est écrit `en_attente`, la requête rend la main immédiatement.
- Le registre `.ged/partages-courriels.json` ne contient **aucun jeton en clair** : pour un partage
  externe, le lien à jeton est créé au moment de l'envoi par le job, puis seul son condensat reste
  en base. Une entrée en attente peut être révoquée sans lien en base.
- `PartageCourriel::traiterFile(int $limite)` traite une tranche bornée (défaut 5, plafond 50),
  trace `courriel_essais`, met à jour `courriel_statut` / `courriel_erreur` / `courriel_envoye_le`.
- Job court : `php tools/tache.php courriels [--limite=5]`, également appelé à la fin de la passe
  planifiée (`tools/tache.php ingestion`). Aucun démon, aucun appel long côté web.
- « Par moi » affiche « Courriel en file d’envoi » ; « Renvoyer » repart et crée un lien neuf.

### 3. Lien public

- `APP_URL_PUBLIQUE` est la **seule** source du lien externe. `Mailer::urlPubliqueValide()` refuse :
  absence, schéma non http(s), hôte vide/sans point, `localhost`, `127.*`, `0.0.0.0`, `[::1]`,
  `.local`, `.localhost`.
- `Mailer::urlPubliqueDepuisConfig()` rend `null` si la valeur est absente ou refusée.
- Un partage externe est refusé AVANT l'envoi :
  `partage : lien public indisponible — renseignez APP_URL_PUBLIQUE avec une adresse joignable…`.
  Un partage vers un compte existant reste possible (lien de fiche interne).
- Le dialogue « Partager » affiche un bandeau `data-testid="partage-lien-public-indisponible"` AVANT
  l'envoi quand l'adresse publique manque (Twig `url_publique_partage()`, aucune décision de droits
  dans le gabarit : le service refuse aussi).
- `.env.example` documente `APP_URL_PUBLIQUE` et `GED_SMTP_DELAI`.

### 4. Courriel sobre

Objet « `<auteur> vous partage « <titre> »` » (nom de l'expéditeur + nom du document), texte et HTML
avec « Lien de partage », droit, expiration, message éventuel, et la phrase
« Aucun mot de passe ne vous sera demandé. Si vous n’attendiez pas ce partage, ignorez ce message. »
Aucune formule du type « cliquez ici ».

## Oracle d'abord (rouge → vert)

- Écrits d'abord, rouges : `tests/php/Jonctions/SmtpPartageTest.php`,
  nouvelles méthodes de `tests/php/EspacePartage/PartageCourrielTest.php`,
  nouvelles méthodes de `tests/php/Ui/PartageCourrielEcranTest.php`.
- Puis vert après le code. Aucune assertion existante affaiblie ; les deux tests de partage par
  courriel qui supposaient un `APP_URL` local déclarent désormais une `APP_URL_PUBLIQUE` de test.

## Preuves

| Vérification | Résultat |
|---|---|
| `vendor/bin/phpunit tests/php/Jonctions/SmtpPartageTest.php tests/php/Ui/PartageCourrielEcranTest.php` | **11 tests / 65 assertions**, vert |
| `vendor/bin/phpunit tests/php/EspacePartage/PartageCourrielTest.php` | **10 tests / 86 assertions**, vert |
| `vendor/bin/phpunit tests/php/EspacePartage tests/php/Jonctions tests/php/Ui` | **337 tests / 3038 assertions** ; seuls les 3 échecs PDF/A connus (`PdfaEcranTest`) |
| `vendor/bin/phpstan analyse` (niveau 6) | **0 erreur** |
| `php tools/tache.php courriels --limite=1` (base `gedv2_test`, transport fichier) | `{"tache":"courriels","traites":0,"envoyes":0,"echecs":0,"restants":0}` |
| `node tools/ui/verifier-ecrans.mjs --ecrans /partages-avec-moi` | **0 écart** (R1–R13) |
| `php -l` sur les fichiers PHP touchés | aucune erreur |

Suite PHPUnit complète : interrompue à 38 % par un épuisement mémoire dans
`src/Instantanes/Fusion.php` (fichier non modifié par ce lot, hors secteur) ; les suites ciblées
Jonctions, EspacePartage et Ui couvrent seules tout le périmètre du lot et sont vertes hors PDF/A
connus.

## Écrans / captures (comparaison aux maquettes)

- `/partages-avec-moi` → `var/ui/v5-smtp-partage/Partages.png`, comparé à
  `C:\maquettes-kged\captures\Partages.png` : même structure (en-tête unique, menu unique, onglets,
  barre de commandes, tableau, menu « … »). **0 écart** mesuré.
- Dialogue « Partager » (fiche, `?vue=classique`) →
  `var/ui/v5-smtp-partage/Partager.png` (adresse publique valide) et
  `var/ui/v5-smtp-partage/Partager-sans-url-publique.png` (bandeau d'avertissement).
  Même structure de dialogue que le composant validé ; le bandeau est le seul ajout demandé.

## Porte qualité (ECC)

- Analyse statique : PHPStan niveau 6, 0 erreur, baseline inchangée.
- Revue de sécurité : aucun `DELETE` SQL ajouté ; aucun jeton en clair dans le registre ou le
  journal ; l'erreur SMTP masque le mot de passe ; l'URL publique est validée avant toute
  construction de lien ; la décision d'accepter/refuser reste dans le service, pas dans le gabarit.
- Échecs silencieux : échec SMTP nommé, journalisé, visible sur la ligne du partage et reprenable ;
  échec de job de file tracé avec `courriel_essais` et cause.
- TDD : tests écrits rouges avant le code ; tests ajoutés pour chaque fonction nouvelle.

## Fichiers

- `src/Jonctions/TransportSmtp.php`, `src/Jonctions/Mailer.php`
- `src/EspacePartage/PartageCourriel.php`
- `src/Ui/Module.php`, `src/Ui/Ecrans.php`, `src/Ui/Vue.php`
- `templates/partiels/dialogue-partager.twig`, `templates/ecrans/document.twig`,
  `templates/ecrans/partages-avec-moi.twig`
- `tools/tache.php` (commande `courriels`, tranche finale de la passe planifiée)
- `.env.example`
- `tests/php/Jonctions/SmtpPartageTest.php`, `tests/php/EspacePartage/PartageCourrielTest.php`,
  `tests/php/Ui/PartageCourrielEcranTest.php`, `tests/php/Ui/MaquetteFournisseurPartagesTest.php`

## Demandes hors secteur

- Aucune. La file d'envoi réutilise le planificateur existant (`tools/tache.php`) et le registre
  portable du fonds ; aucun contrat partagé ni table nouvelle.

ETAT: fini
