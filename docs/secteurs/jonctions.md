# Secteur JONCTIONS — K-Time, ClearMyMails, API d'entrée

Agent : DeepCode (V2-08a API d'entrée, V2-08b appairage/destinations/.eml, V2-08c appairage parti de la GED, V2-08d une seule table, lot ged-api-documents) · Juge : Claude Code · Lot en cours : ged-api-documents

## Mission
La GED ne refait pas ce que les produits voisins font déjà ; elle se branche proprement, par API, jamais par la base
d'un autre.
- **ClearMyMails** = le pont lourd du courriel (Gmail, Microsoft 365 / Graph, règles de tri, historique). Il pousse les
  pièces vers la GED par **l'API d'entrée** ; la GED les traite exactement comme le dossier d'ingestion (même chaîne,
  même dédoublonnage, source `cmm`). L'adresse d'ingestion IMAP (secteur Ingestion) reste la porte légère.
- **K-Time** : la GED **détecte** une facture fournisseur (QR suisse, montant, échéance, IBAN) et la **propose** à
  K-Time ; K-Time l'introduit. Jamais d'écriture WinBiz par la GED. Le dépôt K-Time est en **lecture seule** pour nous.
- **API d'entrée** : `POST /api/v1/depots` (fichier + métadonnées facultatives), jeton par application, idempotente
  (même empreinte = même réponse), réponse = identifiant du travail d'ingestion, puis `GET` pour suivre son état.

## Chemins
`src/Jonctions/`, `tests/php/Jonctions/`, `tests/e2e/jonctions.spec.ts`, `docs/api/`,
`templates/ecrans/profil.twig`. Depuis V2-08c, l'écran Application › Appareils reliés a rejoint Mon profil :
`templates/ecrans/appairage.twig` et `templates/ecrans/appareils.twig` sont supprimés, `/appairage` et
`/application/appareils` redirigent vers `/profil`.

## Reprendre de GEDv1
`erpconnect` (détection facture → K-Time), `MailSyncService` (désactivé : ne pas reprendre, CMM le remplace),
l'API REST existante (`/api/documents`) comme liste de courses, pas comme code.
